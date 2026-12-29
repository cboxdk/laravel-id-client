<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Native;

use Cbox\Id\Client\Enums\Prompt;
use Cbox\Id\Client\Events\NativeAccountRemoved;
use Cbox\Id\Client\Exceptions\AuthenticationFailed;
use Cbox\Id\Client\IdentityClient;
use Cbox\Id\Client\ValueObjects\CboxUser;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sign-in for a NativePHP Mobile app: several people, each in several organizations, kept in the phone's secure
 * store ({@see NativeAccountVault}). A switch to another organization refreshes the person's token into it, and a
 * new scope in config reaches a signed-in person on the next refresh, both without the browser when Cbox ID
 * supports it. Every call names its context; the UI's active selection never authorizes a request.
 *
 * Bind {@see SecureStore} to {@see NativePhpSecureStore} in the app. Set `cbox-id-client.native.resource` to the
 * app's API (RFC 8707) and `native.vault` to the app's name. {@see NativeAccountRemoved} tells the app to delete
 * the files it made for a removed person.
 *
 * @phpstan-import-type Grant from NativeAccountVault
 * @phpstan-import-type State from NativeAccountVault
 * @phpstan-import-type ListedOrganization from NativeAccountVault
 * @phpstan-import-type AddableOrganization from NativeAccountVault
 *
 * @phpstan-type Context array{key: string, organization: ?string, name: string, role: string, active: bool, needs_login: bool}
 * @phpstan-type Account array{subject: string, name: ?string, email: ?string, organizations: list<ListedOrganization>, addable: list<AddableOrganization>, contexts: list<Context>}
 */
class NativeLogin
{
    /** NativePHP Mobile's in-app auth browser, when the app runs on a phone. */
    private const string BROWSER = 'Native\\Mobile\\Facades\\Browser';

    /** OIDC errors a silent request answers with when only the person can go on. */
    private const array NEEDS_PERSON = ['login_required', 'interaction_required', 'consent_required', 'account_selection_required'];

    public function __construct(private NativeAccountVault $vault, private IdentityClient $identity) {}

    /**
     * Only presentation data may cross the native component bridge.
     *
     * @return array{accounts: list<Account>, active: ?string}
     */
    public function overview(): array
    {
        return $this->vault->locked(function (): array {
            $state = $this->vault->read();
            $accounts = [];
            foreach ($state['grants'] as $key => $grant) {
                $subject = $grant['subject'];
                $accounts[$subject] ??= [
                    'subject' => $subject, 'name' => $grant['name'], 'email' => $grant['email'],
                    'organizations' => $grant['organizations'], 'addable' => $grant['addable'], 'contexts' => [],
                ];
                $accounts[$subject]['contexts'][] = [
                    'key' => $key, 'organization' => $grant['organization'],
                    'name' => $grant['organization_name'], 'role' => $grant['role'],
                    'active' => $key === $state['active'], 'needs_login' => $grant['needs_login'],
                ];
            }

            return ['accounts' => array_values($accounts), 'active' => $state['active']];
        });
    }

    /** The login URL to open in the app's auth browser. */
    public function begin(bool $addAccount = false, ?string $subject = null, ?string $organization = null, bool $interactive = false, bool $newOwner = false, bool $setUp = false): string
    {
        // A build without the app's Cbox ID client cannot sign anybody in: say so instead of a broken browser.
        if (! $this->configured()) {
            throw new RuntimeException(self::message('unconfigured'));
        }

        return $this->vault->locked(function () use ($addAccount, $subject, $organization, $interactive, $newOwner, $setUp): string {
            $state = $this->vault->read();
            $person = null;
            if ($subject !== null) {
                foreach ($state['grants'] as $grant) {
                    if ($grant['subject'] === $subject) {
                        $person = $grant;
                    }
                }
                if ($person === null) {
                    throw new RuntimeException(self::message('gone_on_phone'));
                }
            }

            // A saved person opening another organization is a switch, not a new login:
            // ask ID silently with its session, and only show login if ID needs it.
            $silent = ! $addAccount && ! $newOwner && $subject !== null && ! $interactive;
            $session = $this->memorySession();
            $url = $this->withSession($session, fn (): string => $this->identity->redirect(
                prompt: $newOwner ? Prompt::CreateOrganization : ($addAccount ? 'select_account' : ($silent ? 'none' : null)),
                loginHint: $person['email'] ?? null,
                organization: $organization,
            )->getTargetUrl()).'&'.http_build_query(array_filter([
                // Tokens for the app's API (RFC 8707): ID binds the code to it, the API accepts only that audience.
                'resource' => config()->string('cbox-id-client.native.resource', ''),
                'ui_locales' => app()->getLocale(),
            ]));
            $state['pending'] = [
                'session' => $session->all(), 'expires' => time() + 600,
                'subject' => $subject, 'organization' => $organization, 'silent' => $silent, 'new_owner' => $newOwner, 'set_up' => $setUp,
            ];
            $this->vault->write($state);

            return $url;
        });
    }

    /**
     * Finishes the login the auth browser came back from.
     *
     * @param  array<string, mixed>  $query
     * @return string|null the login URL to open when a silent switch needs the person after all
     */
    public function complete(array $query): ?string
    {
        $retry = $this->vault->locked(function () use ($query): ?array {
            $state = $this->vault->read();
            $pending = $state['pending'];
            $received = $query['state'] ?? null;
            $expected = $pending === null ? null : data_get($pending['session'], 'cbox-id-client.state');
            if ($pending === null || ! is_string($received) || ! is_string($expected) || ! hash_equals($expected, $received)) {
                throw new RuntimeException(self::message('stale_login'));
            }

            // Consume BEFORE exchanging: a replay or crash must never reuse this code.
            $state['pending'] = null;
            $this->vault->write($state);
            if ($pending['expires'] < time() || ($query['iss'] ?? null) !== config('cbox-id-client.issuer')) {
                throw new RuntimeException(self::message('expired'));
            }
            if ($pending['silent'] && in_array($query['error'] ?? null, self::NEEDS_PERSON, true)) {
                return ['subject' => $pending['subject'], 'organization' => $pending['organization']];
            }

            $user = $this->withSession($this->memorySession($pending['session']), fn (): CboxUser => $this->identity->authenticate(
                Request::create('/auth/callback', 'GET', $query),
            ));
            if ($pending['subject'] !== null && $user->id !== $pending['subject']) {
                $this->revokeGrant($user->accessToken, $user->refreshToken);
                throw new RuntimeException(self::message('other_user'));
            }

            $key = self::key($user->id, $user->organizationId);
            $previous = $state['grants'][$key] ?? null;
            $state['grants'][$key] = $this->grant($user);
            // Membership lists are a display cache, never authorization for an API call.
            foreach ($state['grants'] as &$grant) {
                if ($grant['subject'] === $user->id) {
                    $grant['organizations'] = $state['grants'][$key]['organizations'];
                    $grant['addable'] = $state['grants'][$key]['addable'];
                }
            }
            unset($grant);
            $state['active'] = $key;
            // A new organization, or one the person asked to set up: the app opens it next.
            $state['next'] = $pending['new_owner'] || $pending['set_up'] ? 'create' : null;
            $this->vault->write($state);
            if ($previous !== null) {
                $this->revokeGrant($previous['access'], $previous['refresh']);
            }

            return null;
        });

        return $retry === null ? null : $this->begin(subject: $retry['subject'], organization: $retry['organization'], interactive: true);
    }

    /**
     * Moves a saved person to another of their organizations without the browser, by refreshing one of their
     * grants into it. Returns the new context key, or null when ID will not switch (older ID, or it refused); the
     * caller then shows the browser login.
     */
    public function switchTo(string $subject, string $organization): ?string
    {
        return $this->vault->locked(function () use ($subject, $organization): ?string {
            if (! $this->identity->supportsOrganizationSwitch()) {
                return null;
            }
            $state = $this->vault->read();
            $from = null;
            foreach ($state['grants'] as $key => $grant) {
                if ($grant['subject'] === $subject && ! $grant['needs_login'] && $grant['refresh'] !== null
                    && ($from === null || $key === $state['active'])) {
                    $from = $key;
                }
            }
            if ($from === null) {
                return null;
            }
            $source = $state['grants'][$from];
            $refresh = $source['refresh'];
            if ($refresh === null) {
                return null;
            }

            // As in renew(): a lost response may already have rotated the token.
            $state = self::needsLogin($state, $from, true);
            $this->vault->write($state);
            try {
                $tokens = $this->identity->refresh($refresh, organization: $organization, scopes: $this->scopes());
            } catch (AuthenticationFailed $e) {
                // ID refused the switch without consuming the token: it still works where it was.
                if (in_array($e->error, ['invalid_request', 'unauthorized_client', 'invalid_grant'], true)) {
                    $state = self::needsLogin($state, $from, false);
                    $this->vault->write($state);
                    // The browser login follows; why ID refused the silent switch is only known here.
                    Log::warning('Cbox ID refused to switch the login to another organization; the browser login follows.', [
                        'organization' => $organization, 'error' => $e->error, 'description' => $e->getMessage(),
                    ]);

                    return null;
                }
                report($e);
                throw $e;
            }
            if (($tokens->claims['sub'] ?? null) !== $subject || ($tokens->claims['org'] ?? null) !== $organization) {
                $this->revokeGrant($tokens->accessToken, $tokens->refreshToken);
                throw new RuntimeException(self::message('other_context'));
            }

            $user = new CboxUser(
                $subject, self::claim($tokens->claims, 'email') ?? $source['email'], self::claim($tokens->claims, 'name') ?? $source['name'],
                $organization, $tokens->claims + ['organizations' => $source['organizations'], 'addable_organizations' => $source['addable']],
                $tokens->accessToken, $tokens->refreshToken, $tokens->idToken, $tokens->expiresIn,
            );
            // The refresh token family moved with the person; the old context's token is spent.
            // Its drafts stay keyed by context and return when the person switches back.
            unset($state['grants'][$from]);
            $key = self::key($subject, $organization);
            $previous = $state['grants'][$key] ?? null;
            $state['grants'][$key] = $this->grant($user);
            $state['active'] = $key;
            $this->vault->write($state);
            if ($previous !== null) {
                $this->revokeGrant($previous['access'], $previous['refresh']);
            }

            return $key;
        });
    }

    /** What the app does after the login that just finished, once: 'create' or null. */
    public function takeNext(): ?string
    {
        return $this->vault->locked(function (): ?string {
            $state = $this->vault->read();
            $next = $state['next'] ?? null;
            if ($next !== null) {
                $state['next'] = null;
                $this->vault->write($state);
            }

            return $next;
        });
    }

    /**
     * The saved context of this person in this organization, made silently when needed: an existing one, else a
     * token switch. Null when only the browser login can make it.
     */
    public function contextFor(string $subject, string $organization): ?string
    {
        foreach ($this->overview()['accounts'] as $account) {
            if ($account['subject'] === $subject) {
                foreach ($account['contexts'] as $context) {
                    if ($context['organization'] === $organization && ! $context['needs_login']) {
                        $this->select($context['key']);

                        return $context['key'];
                    }
                }
            }
        }

        return $this->switchTo($subject, $organization);
    }

    public function cancel(): void
    {
        $this->vault->locked(function (): void {
            $state = $this->vault->read();
            $state['pending'] = null;
            $this->vault->write($state);
        });
    }

    /**
     * Public display identity for an explicit saved context, without credentials.
     *
     * @return array{subject: string, name: ?string, email: ?string, organization: string, organization_name: string}
     */
    public function context(string $key): array
    {
        foreach ($this->overview()['accounts'] as $account) {
            foreach ($account['contexts'] as $context) {
                if ($context['key'] === $key && ! $context['needs_login'] && $context['organization'] !== null) {
                    return [
                        'subject' => $account['subject'], 'name' => $account['name'], 'email' => $account['email'],
                        'organization' => $context['organization'], 'organization_name' => $context['name'],
                    ];
                }
            }
        }
        throw new RuntimeException(self::message('sign_in_again'));
    }

    /**
     * Who a saved context belongs to, also when it needs a login again: the sign-in that renews it asks for them.
     *
     * @return array{subject: string, organization: ?string}|null
     */
    public function owner(string $key): ?array
    {
        foreach ($this->overview()['accounts'] as $account) {
            foreach ($account['contexts'] as $context) {
                if ($context['key'] === $key) {
                    return ['subject' => $account['subject'], 'organization' => $context['organization']];
                }
            }
        }

        return null;
    }

    /** Every caller names its context; the active UI selection never authorizes a request. */
    public function accessToken(string $key, bool $forceRefresh = false): string
    {
        return $this->vault->locked(function () use ($key, $forceRefresh): string {
            $state = $this->vault->read();
            $grant = $state['grants'][$key] ?? null;
            if ($grant === null || $grant['needs_login']) {
                throw new RuntimeException(self::message('sign_in_again'));
            }
            // The app asks for more than this sign-in did (a new screen's scopes). Cbox ID adds them on refresh for
            // a first-party app; only an ID that cannot needs the person to sign in again.
            $missing = array_diff($this->scopes(), $grant['scopes']) !== [];
            if ($missing && ! $this->identity->supportsScopeUpgrade()) {
                $state = self::needsLogin($state, $key, true);
                $this->vault->write($state);

                throw new RuntimeException(self::message('sign_in_again'));
            }
            if (! $forceRefresh && ! $missing && $grant['expires'] > time() + 60) {
                return $grant['access'];
            }
            if ($grant['refresh'] === null) {
                throw new RuntimeException(self::message('sign_in_again'));
            }

            return $this->renew($state, $key);
        });
    }

    /**
     * The API refused `$accessToken`: a newer token when another screen renewed it meanwhile, else one renewal now.
     * Throws (and the grant needs a login) only when Cbox ID refuses the renewal itself.
     */
    public function renewAfterRejection(string $key, string $accessToken): string
    {
        return $this->vault->locked(function () use ($key, $accessToken): string {
            $state = $this->vault->read();
            $grant = $state['grants'][$key] ?? null;
            if ($grant === null || $grant['needs_login'] || $grant['refresh'] === null) {
                throw new RuntimeException(self::message('sign_in_again'));
            }
            if ($grant['access'] !== $accessToken) {
                return $grant['access'];
            }

            return $this->renew($state, $key);
        });
    }

    /** A delayed rejection must not invalidate a freshly renewed grant. */
    public function rejected(string $key, string $accessToken): void
    {
        $this->vault->locked(function () use ($key, $accessToken): void {
            $state = $this->vault->read();
            if (($state['grants'][$key]['access'] ?? null) === $accessToken) {
                $state = self::needsLogin($state, $key, true);
                $this->vault->write($state);
            }
        });
    }

    public function select(string $key): void
    {
        $this->accessToken($key);
        $this->vault->locked(function () use ($key): void {
            $state = $this->vault->read();
            if (! isset($state['grants'][$key]) || $state['grants'][$key]['needs_login']) {
                throw new RuntimeException(self::message('gone'));
            }
            $state['active'] = $key;
            $this->vault->write($state);
        });
    }

    /**
     * Reads the person's organizations again from Cbox ID, for a list that must show one joined on the web since
     * the sign-in, and the ones they own that the app could add. A display cache only; nothing is authorized by it.
     */
    public function refreshOrganizations(string $key): void
    {
        $claims = $this->identity->userinfo($this->accessToken($key));
        if (! is_array($claims['organizations'] ?? null)) {
            return;
        }
        $this->vault->locked(function () use ($key, $claims): void {
            $state = $this->vault->read();
            $subject = $state['grants'][$key]['subject'] ?? null;
            if ($subject === null || ($claims['sub'] ?? null) !== $subject) {
                return;
            }
            $fresh = $this->grant(new CboxUser($subject, null, null, null, $claims, '', null, null, 0));
            foreach ($state['grants'] as &$grant) {
                if ($grant['subject'] === $subject) {
                    $grant['organizations'] = $fresh['organizations'];
                    $grant['addable'] = $fresh['addable'];
                }
            }
            unset($grant);
            $this->vault->write($state);
        });
    }

    /** Cbox ID's end-session URL, back to the app; null in a build without the app's client. */
    public function endSessionUrl(): ?string
    {
        if (! $this->configured()) {
            return null;
        }

        return $this->identity->logoutUrl(returnTo: config()->string('cbox-id-client.redirect', ''));
    }

    /**
     * Ends Cbox ID's session in the app's login browser after a person is removed. That browser is not ephemeral,
     * so without this the next login would sign the same person in again. A closed or failed browser keeps the app
     * signed out anyway.
     */
    public function endBrowserSession(): void
    {
        $url = rescue(fn (): ?string => $this->endSessionUrl(), null, report: false);
        $auth = [self::BROWSER, 'auth'];
        if ($url !== null && is_callable($auth)) {
            rescue(fn (): bool => (bool) $auth($url), false, report: false);
        }
    }

    /** Local removal always happens first. False means remote revocation was unavailable. */
    public function remove(string $subject): bool
    {
        return $this->vault->locked(function () use ($subject): bool {
            $state = $this->vault->read();
            $removed = [];
            foreach ($state['grants'] as $key => $grant) {
                if ($grant['subject'] === $subject) {
                    $removed[] = $grant;
                    unset($state['grants'][$key]);
                    if ($state['active'] === $key) {
                        $state['active'] = null;
                    }
                }
            }
            // An outstanding callback must not silently re-add the removed account.
            $state['pending'] = null;
            $this->vault->write($state);
            if ($removed !== []) {
                event(new NativeAccountRemoved($subject));
            }
            $revoked = true;
            foreach ($removed as $grant) {
                $revoked = $this->revokeGrant($grant['access'], $grant['refresh']) && $revoked;
            }

            return $revoked;
        });
    }

    /**
     * Refreshes the grant's tokens, with the scopes the app asks for now; call inside the vault lock.
     *
     * @param  State  $state
     */
    private function renew(array $state, string $key): string
    {
        $grant = $state['grants'][$key] ?? null;
        $refresh = $grant['refresh'] ?? null;
        if ($grant === null || $refresh === null) {
            throw new RuntimeException(self::message('sign_in_again'));
        }
        // A lost response may already have rotated the token. Never replay it: the grant needs a login until the
        // answer is known. Cbox ID answering 5xx or 429, or the phone not reaching it at all, consumed nothing, so
        // the same login works again; only a refusal (invalid_grant) or an answer lost on the way ends it.
        $state = self::needsLogin($state, $key, true);
        $this->vault->write($state);
        try {
            $tokens = $this->identity->refresh($refresh, scopes: $this->scopes());
        } catch (AuthenticationFailed $e) {
            if ($e->status !== null && ($e->status >= 500 || $e->status === 429)) {
                $this->keepGrant($key, $refresh);
                report($e);
                throw new RuntimeException(self::message('unavailable'), 503, $e);
            }
            Log::info('Cbox ID refused to renew a native sign-in; the person signs in again.', ['error' => $e->error]);
            throw new RuntimeException(self::message('sign_in_again'), 401, $e);
        } catch (ConnectionException $e) {
            if (self::neverSent($e)) {
                $this->keepGrant($key, $refresh);
                throw new RuntimeException(self::message('offline'), 503, $e);
            }
            report($e);
            throw new RuntimeException(self::message('sign_in_again'), 401, $e);
        }
        if (($tokens->claims['sub'] ?? null) !== $grant['subject'] || ($tokens->claims['org'] ?? null) !== $grant['organization']) {
            $this->revokeGrant($tokens->accessToken, $tokens->refreshToken);
            throw new RuntimeException(self::message('other_context'));
        }

        $user = new CboxUser(
            $grant['subject'], self::claim($tokens->claims, 'email') ?? $grant['email'],
            self::claim($tokens->claims, 'name') ?? $grant['name'], $grant['organization'],
            // Refresh ID tokens may omit the directory. Keep its display cache,
            // never old roles or permissions. An explicit empty list still wins.
            $tokens->claims + ['organizations' => $grant['organizations'], 'addable_organizations' => $grant['addable']],
            $tokens->accessToken, $tokens->refreshToken,
            $tokens->idToken, $tokens->expiresIn,
        );
        $state['grants'][$key] = $this->grant($user);
        $this->vault->write($state);

        return $tokens->accessToken;
    }

    /** The refresh never reached Cbox ID or changed nothing there: the grant works as before. */
    private function keepGrant(string $key, string $refresh): void
    {
        $state = $this->vault->read();
        if (($state['grants'][$key]['refresh'] ?? null) === $refresh) {
            $state = self::needsLogin($state, $key, false);
            $this->vault->write($state);
        }
    }

    /** Whether the phone failed before the request left it (no network, no name, refused connection). */
    private static function neverSent(ConnectionException $e): bool
    {
        return preg_match('/cURL error (6|7):|Could not resolve host|Connection timed out after|Resolving timed out|Failed to connect|php_network_getaddresses|Network is unreachable/i', $e->getMessage()) === 1;
    }

    /** @return Grant */
    private function grant(CboxUser $user): array
    {
        $organizations = self::withOwn($user, array_map(fn ($org): array => ['id' => $org->id, 'name' => $org->label(), 'role' => $org->role?->value, 'manage' => $org->role === null ? null : $org->canManage()], $user->organizations()));
        $listed = array_column($organizations, 'id');

        return [
            'subject' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'organization' => $user->organizationId,
            'organization_name' => $user->organization()?->label() ?? self::message('choose_organization'),
            'role' => $user->organization()->role->value ?? '',
            // role is kept so a refresh, which rebuilds the list from here, keeps it; manage: owner or admin, null when ID did not say.
            'organizations' => $organizations,
            // The organizations the person owns that this app is not shown (Cbox ID's `addable_organizations`): what
            // "use one you have" offers. Only an owner may bring an organization into a product.
            // One the person has entered since (a switch, whose token may not say) is listed, not addable.
            'addable' => array_values(array_filter(NativeAccountVault::addable($user->claims['addable_organizations'] ?? null), fn (array $org): bool => ! in_array($org['id'], $listed, true))),
            'access' => $user->accessToken, 'refresh' => $user->refreshToken,
            'expires' => time() + $user->expiresIn, 'needs_login' => false,
            // What the sign-in or refresh asked Cbox ID for; one that asked for less is renewed with more (accessToken).
            'scopes' => $this->scopes(),
        ];
    }

    /**
     * The organization the sign-in is in belongs in the person's list even when the token's directory is older (one
     * joined on the web since, then reached with a switch): the list is a display cache, never authorization.
     *
     * @param  list<ListedOrganization>  $organizations
     * @return list<ListedOrganization>
     */
    private static function withOwn(CboxUser $user, array $organizations): array
    {
        $own = $user->organization();
        if ($own !== null && ! in_array($own->id, array_column($organizations, 'id'), true)) {
            $organizations[] = ['id' => $own->id, 'name' => $own->label(), 'role' => $own->role?->value, 'manage' => $own->role === null ? null : $own->canManage()];
        }

        return $organizations;
    }

    private function revokeGrant(string $access, ?string $refresh): bool
    {
        $success = true;
        foreach (['refresh_token' => $refresh, 'access_token' => $access] as $hint => $token) {
            if ($token !== null) {
                try {
                    $this->identity->revoke($token, $hint);
                } catch (Throwable) {
                    $success = false;
                }
            }
        }

        return $success;
    }

    /** @return list<string> */
    private function scopes(): array
    {
        $scopes = config('cbox-id-client.scopes');

        return array_values(array_filter(is_array($scopes) ? $scopes : [], 'is_string'));
    }

    private static function message(string $key): string
    {
        $message = __('cbox-id-client::native.'.$key);

        return is_string($message) ? $message : $key;
    }

    /** @param array<string, mixed> $claims */
    private static function claim(array $claims, string $name): ?string
    {
        return is_string($claims[$name] ?? null) && $claims[$name] !== '' ? $claims[$name] : null;
    }

    /**
     * The state with one grant marked as needing a login, or not.
     *
     * @param  State  $state
     * @return State
     */
    private static function needsLogin(array $state, string $key, bool $needs): array
    {
        $grant = $state['grants'][$key] ?? null;
        if ($grant !== null) {
            $grant['needs_login'] = $needs;
            $state['grants'][$key] = $grant;
        }

        return $state;
    }

    private function configured(): bool
    {
        return ! blank(config('cbox-id-client.issuer')) && ! blank(config('cbox-id-client.client_id'));
    }

    private static function key(string $subject, ?string $organization): string
    {
        return hash('sha256', json_encode([$subject, $organization], JSON_THROW_ON_ERROR));
    }

    /** @param array<mixed> $data */
    private function memorySession(array $data = []): Store
    {
        $session = new Store('mobile-oidc', new ArraySessionHandler(10));
        $session->replace($data);

        return $session;
    }

    /**
     * Adapts the SDK's web-session API without keeping its PKCE state in a file session.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function withSession(Store $session, Closure $operation): mixed
    {
        $original = app('session');
        $originalStore = app('session.store');
        app()->instance('session', $session);
        app()->instance('session.store', $session);
        try {
            return $operation();
        } finally {
            app()->instance('session', $original);
            app()->instance('session.store', $originalStore);
        }
    }
}
