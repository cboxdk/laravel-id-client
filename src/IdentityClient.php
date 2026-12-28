<?php

declare(strict_types=1);

namespace Cbox\Id\Client;

use Cbox\Id\Client\ApiKeys\ApiKeyVerifier;
use Cbox\Id\Client\AppCatalog\AppCatalog;
use Cbox\Id\Client\AppCatalog\AppCatalogContext;
use Cbox\Id\Client\AppCatalog\AppCatalogRoutes;
use Cbox\Id\Client\AppCatalog\AppCatalogStore;
use Cbox\Id\Client\AppCatalog\MachineAppCatalog;
use Cbox\Id\Client\Contracts\Principal;
use Cbox\Id\Client\Contracts\VerifiesApiKeys;
use Cbox\Id\Client\Enums\Prompt;
use Cbox\Id\Client\Exceptions\ApiKeyRejected;
use Cbox\Id\Client\Exceptions\ApiKeyVerificationUnavailable;
use Cbox\Id\Client\Exceptions\AuthenticationFailed;
use Cbox\Id\Client\Exceptions\ClientConfigurationException;
use Cbox\Id\Client\Exceptions\InvalidState;
use Cbox\Id\Client\Exceptions\NotConfigured;
use Cbox\Id\Client\Exceptions\PipeLeaseFailed;
use Cbox\Id\Client\SignIn\SignInMode;
use Cbox\Id\Client\SignIn\SignInRoundTrips;
use Cbox\Id\Client\SignIn\SignInRoutes;
use Cbox\Id\Client\Support\ApiUrl;
use Cbox\Id\Client\Support\Discovery;
use Cbox\Id\Client\Support\HttpTimeouts;
use Cbox\Id\Client\Support\IssuedMachineToken;
use Cbox\Id\Client\Support\MachineTokenCache;
use Cbox\Id\Client\Support\MachineTokenRequest;
use Cbox\Id\Client\Support\Pkce;
use Cbox\Id\Client\Tenancy\CurrentPrincipal;
use Cbox\Id\Client\Tenancy\SessionIdentityStore;
use Cbox\Id\Client\ValueObjects\CboxUser;
use Cbox\Id\Client\ValueObjects\Identity;
use Cbox\Id\Client\ValueObjects\LogoutForm;
use Cbox\Id\Client\ValueObjects\Organization;
use Cbox\Id\Client\ValueObjects\PipeToken;
use Cbox\Id\Client\ValueObjects\RefreshedTokens;
use Cbox\Id\Client\ValueObjects\VerifiedApiKey;
use Cbox\Id\Client\Webhooks\StandardWebhookSignature;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Turnkey Cbox ID consumer client. It speaks standard OpenID Connect against a Cbox
 * ID instance — so integrating is a login redirect and a callback, not a rewrite —
 * and adds the two conveniences a hosted-identity product needs: a redirect to the
 * instance's hosted profile-management page, and back-channel helpers (machine
 * tokens, userinfo, introspection, webhook signature verification).
 *
 * Login is hardened by default: PKCE (S256), a CSRF state check, a nonce, and full
 * id_token signature + issuer + audience verification against the instance's JWKS.
 */
class IdentityClient
{
    private const STATE_KEY = 'cbox-id-client.state';

    private const VERIFIER_KEY = 'cbox-id-client.verifier';

    private const NONCE_KEY = 'cbox-id-client.nonce';

    /**
     * The scopes THIS authorization actually asked for.
     *
     * Stashed beside the state and the nonce because `redirect(scopes: …)` accepts a
     * per-call override and the redemption half has to judge the answer against what was
     * asked, not against what the config says. Without it, a caller who overrode the
     * scopes was checked against a configuration they had deliberately stepped around —
     * and once the server stopped returning an `id_token` to a request that never asked
     * for `openid`, that mismatch turned a documented call into an unrecoverable throw.
     */
    private const SCOPES_KEY = 'cbox-id-client.scopes';

    /**
     * The organization THIS authorization asked to be bound to, when it asked.
     *
     * Checked against the `org` the tokens come back with. Cbox ID refuses with
     * `access_denied` when the person is not a member, so a mismatch is not a refusal it
     * forgot — it is a response for a different request than the one this browser made,
     * and a switch to organization B that silently lands in A is exactly the confusion a
     * tenant boundary exists to prevent.
     */
    private const ORGANIZATION_KEY = 'cbox-id-client.organization';

    /**
     * The signature algorithm assumed for a JWKS key that omits `alg`. RFC 7517 §4.4
     * makes `alg` optional, so verification must not depend on the instance emitting
     * it on every key — but the value is pinned here rather than taken from the token.
     */
    private const DEFAULT_JWK_ALG = 'RS256';

    /**
     * @param  array<string, mixed>  $config
     * @param  MachineTokenCache|null  $machineTokens  where {@see machineToken()} keeps its
     *                                                 tokens. The service provider passes one
     *                                                 unless `token_cache.enabled` is false;
     *                                                 without one every call asks Cbox ID.
     */
    public function __construct(
        private readonly array $config,
        private readonly Discovery $discovery,
        private readonly SessionIdentityStore $sessions = new SessionIdentityStore,
        private readonly ?MachineTokenCache $machineTokens = null,
    ) {}

    /**
     * Start a login: redirect the user to Cbox ID's authorize endpoint. Stashes the PKCE
     * verifier, CSRF state and nonce in the session for {@see authenticate()}.
     *
     * `prompt` maps to OIDC `prompt` — `login` forces a fresh sign-in (so the user can
     * authenticate as a different account), `select_account` shows an account chooser,
     * `none` is silent auth — plus Cbox ID's own `select_organization` (always show the
     * hosted organization picker) and `create_organization` (the hosted "create a team"
     * step). `maxAge` forces re-auth if the instance session is older than N seconds;
     * `loginHint` pre-fills the identifier.
     *
     * `idpHint` names a social provider (`google`, `github`) and skips the sign-in page:
     * Cbox ID sends a signed-out person straight to that provider, for an app that draws
     * its own "Continue with Google". A provider the page would not offer is ignored and
     * the page is shown as usual.
     *
     * `organization` binds the grant to that organization: the person must be an active
     * member, or the callback comes back with `access_denied`. `organizationHint` only
     * preselects it in the picker.
     *
     * @param  list<string>|null  $scopes  overrides the configured default scopes
     */
    public function redirect(
        ?array $scopes = null,
        ?string $state = null,
        string|Prompt|null $prompt = null,
        ?int $maxAge = null,
        ?string $loginHint = null,
        ?string $organization = null,
        ?string $organizationHint = null,
        ?string $idpHint = null,
    ): RedirectResponse {
        $verifier = Pkce::verifier();
        $state ??= bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));

        session()->put(self::STATE_KEY, $state);
        session()->put(self::VERIFIER_KEY, $verifier);
        session()->put(self::NONCE_KEY, $nonce);
        session()->put(self::SCOPES_KEY, $scopes ?? $this->scopes());

        if ($organization !== null && $organization !== '') {
            session()->put(self::ORGANIZATION_KEY, $organization);
        } else {
            // A leftover from an abandoned switch must not judge this unrelated login.
            session()->forget(self::ORGANIZATION_KEY);
        }

        $query = http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'scope' => implode(' ', $scopes ?? $this->scopes()),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
            'prompt' => $prompt instanceof Prompt ? $prompt->value : $prompt,
            'max_age' => $maxAge !== null ? (string) $maxAge : null,
            'login_hint' => $loginHint,
            'organization' => $organization,
            'organization_hint' => $organizationHint,
            'idp_hint' => $idpHint,
        ], static fn (?string $v): bool => $v !== null && $v !== ''));

        return new RedirectResponse($this->discovery->endpoint('authorization_endpoint').'?'.$query);
    }

    /**
     * Switch the signed-in person to another organization they belong to.
     *
     * A new authorization bound to that organization rather than a local flag, because
     * the organization is IN the token: `org`, `org_role`, and the roles and permissions
     * resolved there all change with it, and only Cbox ID can re-issue them. With a live
     * Cbox ID session this is a round trip the person does not see. Once your callback
     * runs {@see authenticate()}, the session remembers the new organization.
     *
     * @param  list<string>|null  $scopes
     */
    public function switchOrganization(string $organizationId, ?array $scopes = null, string|Prompt|null $prompt = null): RedirectResponse
    {
        return $this->redirect($scopes, prompt: $prompt, organization: $organizationId);
    }

    /**
     * Send the person to Cbox ID's hosted organization picker.
     *
     * @param  list<string>|null  $scopes
     */
    public function selectOrganization(?array $scopes = null, ?string $organizationHint = null): RedirectResponse
    {
        return $this->redirect($scopes, prompt: Prompt::SelectOrganization, organizationHint: $organizationHint);
    }

    /**
     * Send the person to Cbox ID's hosted "create an organization" step. They become its
     * Owner, and the authorization continues bound to the new organization.
     *
     * @param  list<string>|null  $scopes
     */
    public function createOrganization(?array $scopes = null): RedirectResponse
    {
        return $this->redirect($scopes, prompt: Prompt::CreateOrganization);
    }

    /**
     * Add / switch account: force a fresh sign-in so the user can authenticate as a
     * different Cbox ID account. Sugar over `redirect(prompt: 'login')`.
     *
     * @param  list<string>|null  $scopes
     */
    public function addAccount(?array $scopes = null, ?string $state = null): RedirectResponse
    {
        return $this->redirect($scopes, $state, prompt: 'login');
    }

    /**
     * Send the person to Cbox ID's hosted "create an account" page, and back through the
     * same callback as a sign-in. Sugar over `redirect(prompt: Prompt::Create)`.
     *
     * When the instance says sign-up is not open (its discovery document lists the
     * prompts it supports and `create` is not one of them), this is an ordinary sign-in:
     * asking for `create` there is refused with `invalid_request`, and the hosted sign-in
     * page is where the person reads that an invitation is needed.
     *
     * Never bound to an organization: Cbox ID refuses `prompt=create` with `organization`.
     *
     * @param  list<string>|null  $scopes
     */
    public function signUp(?string $loginHint = null, ?array $scopes = null): RedirectResponse
    {
        return $this->redirect($scopes, prompt: $this->offersSignUp() ? Prompt::Create : null, loginHint: $loginHint);
    }

    /**
     * Whether the instance offers self-service sign-up, from `prompt_values_supported` in
     * its discovery document. An instance that does not publish the list is taken to.
     */
    public function offersSignUp(): bool
    {
        $supported = $this->discovery->document()['prompt_values_supported'] ?? null;

        return ! is_array($supported) || in_array(Prompt::Create->value, $supported, true);
    }

    /** Whether this app sends people to Cbox ID to sign in, or draws its own sign-in page. */
    public function signInMode(): SignInMode
    {
        return SignInMode::configured();
    }

    /**
     * Where to send the browser when your callback could not finish a sign-in.
     *
     * In redirect mode there is no sign-in page to show an error on, and returning to
     * `/login` would start the same sign-in again: with a live Cbox ID session that is a
     * loop the person never sees. This answers with the error page instead
     * (`cbox-id-client.sign_in.error_path`), carrying only an error code.
     *
     * A state that did not match is a stale or repeated callback, not a refusal: that one
     * starts over at `/login`, which stops by itself after too many round trips.
     *
     *     try {
     *         $identity = CboxId::authenticate($request);
     *     } catch (CboxIdException $e) {
     *         return CboxId::signInFailed($e);
     *     }
     */
    public function signInFailed(?Throwable $reason = null): RedirectResponse
    {
        $login = SignInRoutes::path('login_path') ?? '/login';

        if ($reason instanceof InvalidState) {
            return new RedirectResponse(url($login));
        }

        $code = match (true) {
            $reason instanceof AuthenticationFailed => $reason->error,
            $reason instanceof NotConfigured, $reason instanceof ClientConfigurationException => 'sign_in_unavailable',
            default => null,
        };

        session()->flash(SignInRoutes::ERROR_KEY, is_string($code) && preg_match('/\A[a-z_]{1,64}\z/', $code) === 1 ? $code : 'sign_in_failed');

        // An app that draws its own sign-in page has no error page of ours: back to its page.
        $error = SignInMode::configured() === SignInMode::Redirect ? SignInRoutes::path('error_path') : null;

        return new RedirectResponse(url($error ?? $login));
    }

    /**
     * Complete login on your callback route: verify state, exchange the code (with
     * the PKCE verifier), verify the id_token, and return the authenticated user.
     *
     * @throws InvalidState when the state does not match (forged/stale request)
     * @throws AuthenticationFailed on any other failure
     */
    public function authenticate(Request $request): CboxUser
    {
        // Counted whatever the outcome: `/login` in redirect mode stops starting sign-ins
        // that keep coming back here (SignIn\SignInRoundTrips).
        SignInRoundTrips::note(app(Session::class));

        $state = $request->query('state');
        $expected = session()->pull(self::STATE_KEY);
        $verifier = session()->pull(self::VERIFIER_KEY);
        $nonce = session()->pull(self::NONCE_KEY);

        // What we ASKED for, falling back to the configured set for a session started
        // before this key existed — an upgrade mid-flight must not fail a live sign-in.
        $requested = session()->pull(self::SCOPES_KEY);
        $requested = is_array($requested) ? array_values(array_filter($requested, 'is_string')) : $this->scopes();
        $requestedOrganization = session()->pull(self::ORGANIZATION_KEY);

        if (! is_string($state) || ! is_string($expected) || ! hash_equals($expected, $state)) {
            throw InvalidState::because('The login state did not match — the request may be forged or stale.');
        }

        if ($request->has('error')) {
            // After the state check, deliberately: an error nobody's browser asked for is
            // a forged callback, and it gets the same answer as any other.
            $description = $request->query('error_description');

            throw AuthenticationFailed::fromCallback(
                $request->string('error')->toString(),
                is_string($description) ? $description : null,
            );
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '' || ! is_string($verifier)) {
            throw AuthenticationFailed::because('The callback was missing an authorization code.');
        }

        $tokens = $this->exchange($code, $verifier);
        $accessToken = $tokens['access_token'] ?? null;
        $idToken = $tokens['id_token'] ?? null;

        if (! is_string($accessToken)) {
            throw AuthenticationFailed::because('No access token was returned.');
        }

        // AN `openid` REQUEST WITHOUT AN ID_TOKEN IS A PROTOCOL VIOLATION, and refusing it
        // is the difference between an authenticated login and a bearer token.
        //
        // This used to be `is_string($idToken) ? verify() : []`, so a token response that
        // omitted the id_token skipped verification entirely and the subject was taken
        // from UserInfo instead. Nothing failed: the login succeeded, the signature was
        // never checked, and the `nonce` pulled from the session a few lines above was
        // simply never used. An OIDC login degraded silently into an OAuth one — and
        // silently is the problem, because the surface that would tell you is the one
        // that stopped running.
        //
        // Asked of the SCOPES WE REQUESTED rather than of the response: a deployment that
        // has deliberately configured a non-OIDC scope set gets the old behaviour, and one
        // that asked for `openid` gets what OIDC Core §3.1.3.3 promises it.
        if (! is_string($idToken) && in_array('openid', $requested, true)) {
            throw AuthenticationFailed::because('Cbox ID returned no id_token for an OpenID Connect request.');
        }

        $claims = is_string($idToken) ? $this->verifyIdToken($idToken, is_string($nonce) ? $nonce : null) : [];

        // THE SUBJECT IS WHATEVER THE SIGNATURE SAID, and UserInfo cannot move it.
        //
        // This read `$sub` AFTER `array_merge($claims, $userinfo)` — UserInfo second, so
        // its `sub` overwrote the one that arrived inside a signature. Verifying the
        // id_token buys exactly one thing, that its claims are bound to a key, and an
        // unsigned bearer-authenticated response overriding them gives that away: a token
        // response pairing a signed assertion for one person with an access token whose
        // UserInfo answers for another logged in the other. The refusal below even said
        // "The verified token carried no subject", which by then was not what happened.
        //
        // OIDC Core §5.3.2 is explicit: the UserInfo `sub` MUST be verified to match the
        // ID Token's exactly, and on a mismatch the response "MUST NOT be used".
        $verifiedSub = $claims['sub'] ?? null;

        // A CALLBACK IS THE CODE EXCHANGE AND NOTHING ELSE when the verified id_token
        // already answers what the requested scopes promise ({@see idTokenAnswers()}).
        // UserInfo is then one more round trip for claims this request already holds
        // under a signature. It is still asked for an id_token that leaves any of them
        // out (an older Cbox ID mints a minimal one), and everything below applies to
        // its answer exactly as before.
        $userinfo = $this->idTokenAnswers($claims, $requested) ? [] : $this->userinfo($accessToken);
        $userinfoSub = $userinfo['sub'] ?? null;

        if (is_string($verifiedSub) && is_string($userinfoSub) && ! hash_equals($verifiedSub, $userinfoSub)) {
            throw AuthenticationFailed::because('The UserInfo subject does not match the verified id_token.');
        }

        // Enriches (email/name/org a minimal id_token may omit) and never replaces: the
        // verified claims are re-applied on top, so the merge cannot move `sub`, `iss`,
        // `aud` or anything else the signature covered.
        $claims = array_merge($userinfo, $claims);

        $sub = $claims['sub'] ?? null;

        if (! is_string($sub) || $sub === '') {
            throw AuthenticationFailed::because('The verified token carried no subject.');
        }

        if (is_string($requestedOrganization) && $requestedOrganization !== '' && ($claims['org'] ?? null) !== $requestedOrganization) {
            throw AuthenticationFailed::because('Cbox ID bound this sign-in to a different organization than the one requested.');
        }

        $user = new CboxUser(
            id: $sub,
            email: is_string($claims['email'] ?? null) ? $claims['email'] : null,
            name: is_string($claims['name'] ?? null) ? $claims['name'] : null,
            organizationId: is_string($claims['org'] ?? null) ? $claims['org'] : null,
            claims: $claims,
            accessToken: $accessToken,
            refreshToken: is_string($tokens['refresh_token'] ?? null) ? $tokens['refresh_token'] : null,
            idToken: is_string($idToken) ? $idToken : null,
            expiresIn: is_numeric($tokens['expires_in'] ?? null) ? (int) $tokens['expires_in'] : 0,
        );

        if ($this->remembersIdentity()) {
            $this->sessions->remember(Identity::fromPrincipal($user));
        }

        if ($this->appCatalogSignInGrant()) {
            $this->rememberAppCatalogSignIn($user);
        }

        $this->warmAppCatalog($user);

        return $user;
    }

    /**
     * Register the app switcher's routes: the catalog JSON, the grant's authorize and
     * callback, and the sign-in launch. Call it once, from `routes/web.php`. See
     * {@see AppCatalogRoutes}. `CboxId::appCatalogRoutes()` registers them without
     * building this client.
     */
    public function appCatalogRoutes(): void
    {
        AppCatalogRoutes::register();
    }

    /**
     * Prepare the app catalog from a sign-in this request just verified: keep the login
     * access token and the refresh token, sealed, in the session, for the first catalog
     * read to exchange. No network call. {@see authenticate()} does this itself when
     * `app_catalog.enabled` is on; call it when you build the `CboxUser` some other way.
     * In machine mode (the default) there is nothing to prepare and it returns false.
     * Never throws.
     */
    public function rememberAppCatalogSignIn(CboxUser $user): bool
    {
        $session = session()->driver();

        if (! $session instanceof Session) {
            return false;
        }

        try {
            return app(AppCatalog::class)->rememberSignIn($session, $user);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Queue the first read of this person's app catalog, so the switcher opens from a
     * kept copy instead of waiting for Cbox ID ({@see MachineAppCatalog::warm()}). In
     * machine mode only, for a sign-in bound to an organization, and never for a support
     * session. No network call in this request. Off with `app_catalog.warm` false.
     * Never throws: a sign-in does not fail over a catalog.
     */
    private function warmAppCatalog(CboxUser $user): void
    {
        try {
            $catalog = $this->config['app_catalog'] ?? null;

            if (! $this->appCatalogEnabled() || ! is_array($catalog)
                || (is_string($catalog['mode'] ?? null) && strtolower($catalog['mode']) === 'grant')
                || filter_var($catalog['warm'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false
                || $user->id === '' || $user->organizationId === null || $user->organizationId === ''
                || array_key_exists('act', $user->claims)) {
                return;
            }

            app(MachineAppCatalog::class)->warm(new AppCatalogContext($user->id, $user->organizationId));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Exchange a refresh token for fresh tokens (OAuth 2.0 `refresh_token` grant).
     *
     * Cbox ID rotates refresh tokens and detects reuse, so ALWAYS persist the returned
     * `refreshToken` and discard the one you passed — presenting a rotated token again
     * revokes the whole family. Cbox ID only issues a refresh token when the login asked
     * for `offline_access`.
     *
     * A returned id_token is verified (signature, issuer, audience, expiry) before it is
     * handed back; the nonce is not re-checked, because RFC 6749 has none on this leg and
     * OIDC Core §12.2 says a refreshed id_token need not carry one.
     *
     * `remember: true` also refreshes what the session remembers about the person —
     * their organization tier, roles and permissions as they are NOW — by reading
     * UserInfo with the new access token. It refuses to overwrite a different subject.
     *
     * `organization` moves the person to another of their organizations without a browser
     * (a first-party app only; see {@see supportsOrganizationSwitch()}). The new tokens are
     * bound to it, and so is the returned refresh token, so later refreshes need not repeat
     * it. Refused BEFORE anything is sent when the server does not advertise switching, so
     * an older server cannot quietly answer with tokens for the organization being left; a
     * returned id_token naming another organization is refused too. A refusal by the server
     * (`invalid_grant`: not a member, closed or unknown; `unauthorized_client`; `invalid_request`)
     * leaves `$refreshToken` usable.
     *
     * `scopes` names the scopes the app wants now, such as its configured `scopes`. A first-party
     * app is given one it was registered for after the person signed in, with no new login,
     * when the server advertises it ({@see supportsScopeUpgrade()}). Against a server that does
     * not, `scope` is not sent and the tokens keep the scopes of the sign-in: compare
     * `RefreshedTokens::$scope` to decide whether to sign the person in again.
     *
     * @param  list<string>|null  $scopes
     *
     * @throws AuthenticationFailed `isInvalidGrant()` when the person must sign in again
     */
    public function refresh(string $refreshToken, bool $remember = false, ?string $organization = null, ?array $scopes = null): RefreshedTokens
    {
        if ($organization !== null && ($organization === '' || ! $this->supportsOrganizationSwitch())) {
            throw AuthenticationFailed::because($organization === ''
                ? 'The organization to switch to is empty.'
                : 'This Cbox ID does not switch organizations on refresh (refresh_token_organization_switch_supported).');
        }

        $params = [
            'grant_type' => 'refresh_token',
            'client_id' => $this->clientId(),
            'refresh_token' => $refreshToken,
        ];

        if ($organization !== null) {
            $params['organization'] = $organization;
        }

        $scopes = $scopes !== null && $scopes !== [] && $this->supportsScopeUpgrade() ? array_values(array_unique($scopes)) : null;

        if ($scopes !== null) {
            $params['scope'] = implode(' ', $scopes);
        }

        // Public clients too, like revocation: a first-party app with no secret still
        // holds refresh tokens, and the token endpoint accepts it without one.
        $secret = $this->config['client_secret'] ?? null;

        if (is_string($secret) && $secret !== '') {
            $params['client_secret'] = $secret;
        }

        $response = Http::asForm()->timeout($this->timeout())->connectTimeout(HttpTimeouts::connect())->post($this->discovery->endpoint('token_endpoint'), $params);

        if (! $response->successful()) {
            // `invalid_grant` means the token is spent, revoked or replayed; a 5xx means
            // the same token is still good in a moment. The exception keeps which.
            throw AuthenticationFailed::fromResponse('Token refresh failed', $response);
        }

        $tokens = $this->asArray($response->json());
        $accessToken = $tokens['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw AuthenticationFailed::because('The refresh response carried no access token.');
        }

        $idToken = is_string($tokens['id_token'] ?? null) && $tokens['id_token'] !== '' ? $tokens['id_token'] : null;
        $claims = $idToken !== null ? $this->verifyIdToken($idToken, null) : [];

        if ($organization !== null && $idToken !== null && ($claims['org'] ?? null) !== $organization) {
            throw AuthenticationFailed::because('The refreshed tokens are not for the requested organization.');
        }

        $refreshed = new RefreshedTokens(
            accessToken: $accessToken,
            refreshToken: is_string($tokens['refresh_token'] ?? null) && $tokens['refresh_token'] !== '' ? $tokens['refresh_token'] : $refreshToken,
            idToken: $idToken,
            expiresIn: is_numeric($tokens['expires_in'] ?? null) ? (int) $tokens['expires_in'] : 0,
            // RFC 6749 §5.1: an omitted `scope` is the one asked for.
            scope: is_string($tokens['scope'] ?? null) ? $tokens['scope'] : ($scopes !== null ? implode(' ', $scopes) : null),
            claims: $claims,
        );

        if ($remember) {
            $this->rememberRefreshed($refreshed);
        }

        return $refreshed;
    }

    /**
     * Whether this Cbox ID lets `refresh(organization: …)` switch organization, read from its
     * discovery document (`refresh_token_organization_switch_supported`). The server still
     * decides per client: only its first-party apps may switch.
     */
    public function supportsOrganizationSwitch(): bool
    {
        return ($this->discovery->document()['refresh_token_organization_switch_supported'] ?? false) === true;
    }

    /**
     * Whether this Cbox ID gives `refresh(scopes: …)` the scopes a first-party app was
     * registered for after the person signed in, read from its discovery document
     * (`refresh_token_scope_upgrade_supported`).
     */
    public function supportsScopeUpgrade(): bool
    {
        return ($this->discovery->document()['refresh_token_scope_upgrade_supported'] ?? false) === true;
    }

    /**
     * Whoever is acting in this request: a verified bearer token or API key when the
     * route checked one, otherwise the person this session signed in (and only while the
     * same local user is logged in), otherwise null.
     */
    public function principal(): ?Principal
    {
        $request = request();

        return app(CurrentPrincipal::class)->resolve($request->user(), $request);
    }

    /**
     * Ask Cbox ID whether a customer API key is live for this application, and that it
     * carries every permission named. Cached briefly; see {@see ApiKeyVerifier}.
     *
     * @param  list<string>  $requiredPermissions
     *
     * @throws ApiKeyRejected
     * @throws ApiKeyVerificationUnavailable
     */
    public function verifyApiKey(string $key, array $requiredPermissions = []): VerifiedApiKey
    {
        return app(VerifiesApiKeys::class)->verify($key, $requiredPermissions);
    }

    /** The organization the current principal acts for, or null. */
    public function currentOrganization(): ?Organization
    {
        return $this->principal()?->organization();
    }

    /**
     * Remember a principal in the session as the signed-in identity. {@see authenticate()}
     * does this for you unless `cbox-id-client.session.remember` is off.
     */
    public function rememberIdentity(Principal $principal): void
    {
        $this->sessions->remember(Identity::fromPrincipal($principal));
    }

    /**
     * Forget the remembered identity. Laravel's `Logout` event already does this; call
     * it yourself if your application signs people out some other way.
     */
    public function forgetIdentity(): void
    {
        $this->sessions->forget();
    }

    /**
     * The URL of the Cbox ID hosted account/profile page (self-service password,
     * MFA, passkeys, sessions). A signed-in user is authenticated there by their
     * Cbox ID session; `returnTo` is passed so the page can link back to your app.
     */
    public function profileUrl(?string $returnTo = null): string
    {
        $url = rtrim($this->issuer(), '/').$this->accountPath();

        return $returnTo === null ? $url : $url.'?'.http_build_query(['return_to' => $returnTo]);
    }

    public function redirectToProfile(?string $returnTo = null): RedirectResponse
    {
        return new RedirectResponse($this->profileUrl($returnTo));
    }

    /**
     * The URL of Cbox ID's hosted page where a person creates and revokes API keys for YOUR
     * API — `{issuer}{account_path}/api-keys`.
     *
     * `clientId` preselects the app (default: this app); `returnTo` becomes a link back
     * (default: the current URL) — Cbox ID shows it only for an origin that app
     * registered; `organization` picks which of the person's organizations the key acts
     * in. Keys made there are verified with {@see verifyApiKey()} / `cbox-id.api-key`.
     */
    public function apiKeysUrl(?string $clientId = null, ?string $returnTo = null, ?string $organization = null): string
    {
        $configured = $this->config['client_id'] ?? null;

        $query = array_filter([
            'client_id' => $clientId ?? (is_string($configured) ? $configured : null),
            'return_to' => $returnTo ?? request()->fullUrl(),
            'organization' => $organization,
        ], static fn (?string $v): bool => $v !== null && $v !== '');

        $url = rtrim($this->issuer(), '/').$this->accountPath().'/api-keys';

        return $query === [] ? $url : $url.'?'.http_build_query($query);
    }

    public function redirectToApiKeys(?string $clientId = null, ?string $returnTo = null, ?string $organization = null): RedirectResponse
    {
        return new RedirectResponse($this->apiKeysUrl($clientId, $returnTo, $organization));
    }

    /**
     * The hosted page where the signed-in person connects their account at `$provider`
     * (Pipes): `{issuer}/account/connected-services/{provider}/connect`, preselected to
     * this app. They come back to `$returnTo` with
     * `?provider=…&status=connected|cancelled|failed` — honoured only on an origin the app
     * registered; otherwise they land on Connected services.
     */
    public function pipeConnectUrl(string $provider, ?string $returnTo = null): string
    {
        return self::withConnectReturn(
            rtrim($this->issuer(), '/').'/account/connected-services/'.rawurlencode($provider).'/connect',
            $this->clientId(),
            $returnTo,
        );
    }

    public function redirectToPipeConnect(string $provider, ?string $returnTo = null): RedirectResponse
    {
        return new RedirectResponse($this->pipeConnectUrl($provider, $returnTo));
    }

    /**
     * Lease a fresh access token for a person's connected account at `$provider` (Pipes).
     * Cbox ID refreshes it first when it is about to expire, so you never handle a
     * refresh token. Use it, drop it, lease again next time.
     *
     * Without `$accessToken` it leases as this app, with a client-credentials token
     * scoped `vault.lease`, and `$userId` names the person. With a token issued to this
     * app FOR a person, pass it and leave `$userId` out — the lease is theirs.
     *
     *     try {
     *         $token = CboxId::leasePipeToken('github', purpose: 'list-repos', userId: $user->cbox_id);
     *     } catch (PipeNotConnected|PipeReauthorizationRequired $e) {
     *         return redirect($e->connectUrlWith(config('cbox-id-client.client_id'), url()->current()));
     *     }
     *
     * @throws PipeLeaseFailed {@see PipeNotConnected} / {@see PipeReauthorizationRequired}
     *                         (send them to `connectUrl`), {@see PipeTemporarilyUnavailable}
     *                         (retry after `retryAfter`), {@see PipeLeaseDenied} (not granted)
     */
    public function leasePipeToken(string $provider, string $purpose, ?string $userId = null, ?string $accessToken = null): PipeToken
    {
        $token = $accessToken ?? $this->machineToken(['vault.lease']);
        $body = ['purpose' => $purpose];

        if ($userId !== null) {
            $body['user_id'] = $userId;
        }

        // On the /v1 API a lease is a resource of its own, with the provider in the body.
        $api = ApiUrl::for($this->issuer(), $this->apiUrl());

        if ($api->v1) {
            $body = ['provider' => $provider, ...$body];
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout($this->timeout())->connectTimeout(HttpTimeouts::connect())
            ->post($api->to('/pipe-leases', '/vault/pipes/'.rawurlencode($provider).'/token'), $body);

        if (! $response->successful()) {
            if ($accessToken === null && $response->status() === 401) {
                // Our kept machine token was refused (revoked, rotated key): the next call asks for a new one.
                $this->forgetMachineToken(['vault.lease']);
            }

            throw PipeLeaseFailed::fromResponse($response);
        }

        $data = $response->json();

        if (! is_array($data) || ! is_string($data['access_token'] ?? null)) {
            throw new PipeLeaseFailed('The pipe lease answered without an access token.', null, $response->status());
        }

        return PipeToken::fromArray($data);
    }

    /**
     * A connect URL with `client_id` and `return_to` added — the one a lease refusal
     * carries, or one from {@see pipeConnectUrl()}.
     */
    public static function withConnectReturn(string $connectUrl, ?string $clientId = null, ?string $returnTo = null): string
    {
        $parts = parse_url($connectUrl);
        $query = [];
        parse_str(is_array($parts) ? ($parts['query'] ?? '') : '', $query);

        if ($clientId !== null && $clientId !== '') {
            $query['client_id'] = $clientId;
        }

        if ($returnTo !== null && $returnTo !== '') {
            $query['return_to'] = $returnTo;
        }

        $base = strtok($connectUrl, '?');

        return ($base === false ? $connectUrl : $base).($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * The RP-initiated logout URL, or null when the instance advertises none.
     *
     * `client_id` is always sent, even without a `$returnTo`: Cbox ID validates
     * `post_logout_redirect_uri` against the registered allow-list of THAT client
     * (OIDC RP-Initiated Logout 1.0 §2). A request that names no client leaves it
     * no list to check, so it drops the return URL and the user lands on a bare
     * "you are signed out" page. `$idTokenHint` — the user's `id_token`, when you
     * still hold it — is the spec's other way to identify the client, and also
     * tells the server whose session is ending.
     *
     * PASS THE HINT IF YOU WANT "SIGN OUT EVERYWHERE". Cbox ID revokes every session
     * the person holds only when a hint it can VERIFY names the subject holding the
     * browser; with no hint it signs this browser out and leaves their other devices
     * alone. That is deliberate rather than an omission: this endpoint is
     * unauthenticated and reached by a redirect, so a request carrying no proof of who
     * it concerns could otherwise be forged into ending anyone's sessions everywhere.
     * `CboxUser::$idToken` is the value to pass. See laravel-id UPGRADING.md for 1.8.0.
     */
    public function logoutUrl(?string $returnTo = null, ?string $idTokenHint = null): ?string
    {
        try {
            $endpoint = $this->discovery->endpoint('end_session_endpoint');
        } catch (Throwable) {
            return null;
        }

        $params = ['client_id' => $this->clientId()];

        if ($returnTo !== null) {
            $params['post_logout_redirect_uri'] = $returnTo;
        }

        // NEVER A TOKEN THAT NAMES THE PERSON IN A URL. A URL is written to access logs,
        // kept in browser history and sent on as Referer. An id_token minted under the
        // `identity_claims` scope carries email, name, organizations and roles, so it is
        // left out here: the browser arrives with its session cookie and is signed out, by
        // `client_id`. The hint can travel in a request body instead: {@see logoutForm()}.
        if ($idTokenHint !== null && $idTokenHint !== '' && ! $this->namesThePerson($idTokenHint)) {
            $params['id_token_hint'] = $idTokenHint;
        }

        return $endpoint.'?'.http_build_query($params);
    }

    /**
     * RP-initiated logout by POST (OIDC RP-Initiated Logout 1.0 §2): the end-session
     * endpoint and the fields to post to it, with `$idTokenHint` in the body. Return it
     * from the logout route; it renders a page that posts itself. Null when discovery
     * names no end-session endpoint, like {@see logoutUrl()}.
     *
     * This is the way to send the hint when the id_token carries identity claims (the
     * `identity_claims` scope), and it is safe for any id_token.
     */
    public function logoutForm(?string $returnTo = null, ?string $idTokenHint = null): ?LogoutForm
    {
        try {
            $endpoint = $this->discovery->endpoint('end_session_endpoint');
        } catch (Throwable) {
            return null;
        }

        $fields = ['client_id' => $this->clientId()];

        if ($returnTo !== null) {
            $fields['post_logout_redirect_uri'] = $returnTo;
        }

        if ($idTokenHint !== null && $idTokenHint !== '') {
            $fields['id_token_hint'] = $idTokenHint;
        }

        return new LogoutForm($endpoint, $fields);
    }

    /**
     * The id_token claims that may travel in a URL: the protocol's own (OIDC Core §2, RFC
     * 7519 §4.1, Back-Channel Logout's `sid`), the organization the sign-in is bound to, and
     * the keys of the feature flags that are on. None of them says who the person is beyond
     * the opaque `sub`.
     *
     * @var list<string>
     */
    private const array HINT_CLAIMS_SAFE_IN_A_URL = [
        'iss', 'sub', 'aud', 'azp', 'exp', 'iat', 'nbf', 'jti', 'auth_time', 'nonce', 'acr', 'amr',
        'at_hash', 'c_hash', 's_hash', 'sid',
        'org', 'org_name', 'org_role', 'feature_flags',
    ];

    /**
     * Whether an id_token's payload says more about the person than {@see HINT_CLAIMS_SAFE_IN_A_URL}.
     * Read without verifying: the question is what would be written into a URL, not whether
     * to trust it.
     *
     * DENY BY DEFAULT. Any claim that is not on the list keeps the token out of the URL:
     * `email`, `name`, `roles`, `permissions`, `organizations` and `groups` from Cbox ID, the
     * standard profile claims of any other provider, and whatever is added to the ID token
     * next. A token that cannot be read is treated the same way.
     */
    private function namesThePerson(string $idToken): bool
    {
        $segments = explode('.', $idToken);

        if (count($segments) !== 3) {
            return true;
        }

        $payload = base64_decode(strtr($segments[1], '-_', '+/'), true);
        $claims = $payload === false ? null : json_decode($payload, true);

        if (! is_array($claims) || $claims === [] || array_is_list($claims)) {
            return true;
        }

        return array_diff(array_keys($claims), self::HINT_CLAIMS_SAFE_IN_A_URL) !== [];
    }

    /**
     * A machine (client-credentials) access token for calling Cbox ID APIs as your
     * app, not on a user's behalf.
     *
     * The token is reused until shortly before it expires when the client has a token
     * cache, which the service provider gives it by default (`token_cache` in the
     * config). Cbox ID throttles token requests per source address, so asking on every
     * request can starve other apps behind the same address.
     *
     * @param  list<string>  $scopes
     */
    public function machineToken(array $scopes = [], ?string $resource = null): string
    {
        if ($this->machineTokens === null) {
            return $this->requestMachineToken($scopes, $resource)->token;
        }

        return $this->machineTokens->rememberFor(
            $this->machineTokenRequest($scopes, $resource),
            fn (): IssuedMachineToken => $this->requestMachineToken($scopes, $resource),
        );
    }

    /**
     * Renew the machine tokens this app uses that are about to expire, so the next
     * request finds a valid one. `cbox-id:refresh` calls it on a schedule; see
     * {@see MachineTokenCache}. Returns how many were renewed. A token that could not
     * be renewed is reported and the others still are. Never throws.
     */
    public function refreshMachineTokens(): int
    {
        if ($this->machineTokens === null) {
            return 0;
        }

        $renewed = 0;

        try {
            $issuer = $this->config['issuer'] ?? null;
            $due = $this->machineTokens->due(is_string($issuer) ? $issuer : '', $this->clientId());
        } catch (Throwable $error) {
            report($error);

            return 0;
        }

        foreach ($due as $request) {
            try {
                $renewed += (int) $this->machineTokens->renew(
                    $request,
                    fn (): IssuedMachineToken => $this->requestMachineToken($request->scopes, $request->resource),
                );
            } catch (Throwable $error) {
                report($error);
            }
        }

        return $renewed;
    }

    /**
     * Bring what this client keeps of Cbox ID up to date outside a person's request: the
     * discovery document and the JWKS when stale, and the machine tokens about to
     * expire. For the scheduled `cbox-id:refresh`. Never throws: each failure is
     * reported and counted.
     *
     * @return array{discovery: int, machine_tokens: int, failed: int}
     */
    public function refreshKept(): array
    {
        $discovery = 0;
        $failed = 0;

        try {
            $discovery = $this->discovery->refreshStale();
        } catch (Throwable $error) {
            report($error);
            $failed++;
        }

        return ['discovery' => $discovery, 'machine_tokens' => $this->refreshMachineTokens(), 'failed' => $failed];
    }

    /**
     * Drop the cached machine token for these scopes and resource, so the next
     * {@see machineToken()} call asks Cbox ID for a fresh one. Call it when an API
     * refuses the token (a 401). Does nothing when the client has no token cache.
     *
     * @param  list<string>  $scopes
     */
    public function forgetMachineToken(array $scopes = [], ?string $resource = null): void
    {
        if ($this->machineTokens !== null) {
            $this->machineTokens->forget($this->machineTokenKey($this->machineTokens, $scopes, $resource));
        }
    }

    /**
     * @param  list<string>  $scopes
     */
    private function machineTokenKey(MachineTokenCache $cache, array $scopes, ?string $resource): string
    {
        $issuer = $this->config['issuer'] ?? null;

        return $cache->key(is_string($issuer) ? $issuer : '', $this->clientId(), $scopes, $resource);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function machineTokenRequest(array $scopes, ?string $resource): MachineTokenRequest
    {
        $issuer = $this->config['issuer'] ?? null;

        return new MachineTokenRequest(is_string($issuer) ? $issuer : '', $this->clientId(), $scopes, $resource);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function requestMachineToken(array $scopes, ?string $resource): IssuedMachineToken
    {
        $params = [
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
        ];

        if ($scopes !== []) {
            $params['scope'] = implode(' ', $scopes);
        }

        if ($resource !== null) {
            $params['resource'] = $resource;
        }

        $response = Http::asForm()->timeout($this->timeout())->connectTimeout(HttpTimeouts::connect())->post($this->discovery->endpoint('token_endpoint'), $params);

        if (! $response->successful()) {
            throw AuthenticationFailed::fromResponse('Machine token request failed', $response);
        }

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw AuthenticationFailed::because('The token response had no access_token.');
        }

        $expiresIn = $response->json('expires_in');

        return new IssuedMachineToken($token, is_numeric($expiresIn) ? (int) $expiresIn : null);
    }

    /**
     * The OIDC userinfo claims for an access token.
     *
     * @return array<string, mixed>
     */
    public function userinfo(string $accessToken): array
    {
        $response = Http::withToken($accessToken)->timeout($this->timeout())->connectTimeout(HttpTimeouts::connect())->get($this->discovery->endpoint('userinfo_endpoint'));

        if (! $response->successful()) {
            throw AuthenticationFailed::fromResponse('Userinfo request failed', $response);
        }

        return $this->asArray($response->json());
    }

    /**
     * RFC 7662 token introspection (confidential client auth). Returns the raw
     * introspection response; `active` tells you if the token is currently valid.
     *
     * @return array<string, mixed>
     */
    public function introspect(string $token): array
    {
        $response = Http::asForm()
            ->withBasicAuth($this->clientId(), $this->clientSecret())
            ->timeout($this->timeout())->connectTimeout(HttpTimeouts::connect())
            ->post($this->discovery->endpoint('introspection_endpoint'), ['token' => $token]);

        if (! $response->successful()) {
            throw AuthenticationFailed::fromResponse('Introspection request failed', $response);
        }

        return $this->asArray($response->json());
    }

    /**
     * RFC 7009 token revocation (confidential client auth). Revokes an access or
     * refresh token; revoking a refresh token also drops the whole token family, so
     * this is what a real "sign out everywhere" does.
     *
     * Per RFC 7009 the instance answers 200 for an unknown or already-revoked token,
     * so a successful call means "the token is not valid any more", not "it existed".
     * `$tokenTypeHint` (`access_token` / `refresh_token`) only tells the instance
     * which store to search first.
     */
    public function revoke(string $token, ?string $tokenTypeHint = null): void
    {
        // PUBLIC CLIENTS TOO. `clientSecret()` is `requiredString()`, so a deployment
        // configured without one — which is what a first-party app shipping no secret IS —
        // threw before the request left the process, and every sign-out left the refresh
        // token valid for its whole lifetime. Cbox ID's revocation endpoint accepts a
        // public client and advertises `none` among its revocation auth methods; RFC 7009
        // §2.1 scopes each revocation to the calling client, so the only capability this
        // opens is destroying a token you are already holding.
        $params = ['token' => $token, 'client_id' => $this->clientId()];

        if ($tokenTypeHint !== null && $tokenTypeHint !== '') {
            $params['token_type_hint'] = $tokenTypeHint;
        }

        $request = Http::asForm()->timeout($this->timeout())->connectTimeout(HttpTimeouts::connect());
        $secret = $this->config['client_secret'] ?? null;

        if (is_string($secret) && $secret !== '') {
            $request = $request->withBasicAuth($this->clientId(), $secret);
        }

        $response = $request->post($this->discovery->endpoint('revocation_endpoint'), $params);

        if (! $response->successful()) {
            throw AuthenticationFailed::fromResponse('Revocation request failed', $response);
        }
    }

    /**
     * Verify a Cbox ID webhook / action signature (`X-Cbox-Signature: t=..,v1=..`):
     * an HMAC-SHA256 over `"{timestamp}.{raw body}"`, within a freshness window. Use
     * the raw request body, not a re-encoded one.
     */
    public function verifyWebhook(string $payload, ?string $signatureHeader, string $secret, int $toleranceSeconds = 300): bool
    {
        if ($signatureHeader === null || $signatureHeader === '') {
            return false;
        }

        $parts = [];

        foreach (explode(',', $signatureHeader) as $segment) {
            [$key, $value] = array_pad(explode('=', trim($segment), 2), 2, '');
            $parts[$key] = $value;
        }

        $timestamp = $parts['t'] ?? '';
        $signature = $parts['v1'] ?? '';

        if ($timestamp === '' || $signature === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$payload, $secret), $signature);
    }

    /**
     * Verify a delivery signed with the Standard Webhooks scheme (`webhook-id`,
     * `webhook-timestamp`, `webhook-signature`) — an endpoint whose `signature_scheme` is
     * `standard_webhooks`. `$secret` is the endpoint's `whsec_…` secret; a Cbox-scheme hex
     * secret is converted the way Cbox ID converts it when an endpoint changes scheme.
     *
     * @param  array<array-key, mixed>  $headers  e.g. `$request->headers->all()`
     */
    public function verifyStandardWebhook(string $payload, array $headers, string $secret, int $toleranceSeconds = 300): bool
    {
        return StandardWebhookSignature::verify($payload, $headers, StandardWebhookSignature::secretFor($secret), $toleranceSeconds);
    }

    /**
     * @return array<string, mixed>
     */
    private function exchange(string $code, string $verifier): array
    {
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'client_id' => $this->clientId(),
            'code_verifier' => $verifier,
        ];

        // Public clients too, like refresh and revocation: a first-party app with no secret
        // signs in with PKCE alone, and requiring one threw before the request was sent.
        $secret = $this->config['client_secret'] ?? null;

        if (is_string($secret) && $secret !== '') {
            $params['client_secret'] = $secret;
        }

        $response = Http::asForm()->timeout($this->timeout())->connectTimeout(HttpTimeouts::connect())->post($this->discovery->endpoint('token_endpoint'), $params);

        if (! $response->successful()) {
            throw AuthenticationFailed::fromResponse('Token exchange failed', $response);
        }

        return $this->asArray($response->json());
    }

    /**
     * Verify the id_token signature against the JWKS (JWT::decode enforces the
     * signature + expiry), then assert issuer, audience and nonce.
     *
     * @return array<string, mixed>
     */
    private function verifyIdToken(string $idToken, ?string $nonce): array
    {
        $jwks = $this->discovery->jwks();

        // The instance can roll its signing key inside our JWKS cache TTL. Without a
        // refetch on a kid miss, every login fails until the TTL lapses.
        if (! $this->jwksCarriesKid($jwks, $this->idTokenKid($idToken))) {
            $jwks = $this->discovery->refreshJwks() ?? $jwks;
        }

        try {
            $verified = JWT::decode($idToken, JWK::parseKeySet($jwks, self::DEFAULT_JWK_ALG));
            // Match UserInfo's associative JSON shape, including objects inside lists.
            // get_object_vars() alone leaves organizations as stdClass entries.
            $claims = $this->asArray(json_decode(json_encode($verified, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
        } catch (Throwable $e) {
            throw AuthenticationFailed::because('The id_token could not be verified: '.$e->getMessage());
        }

        if (($claims['iss'] ?? null) !== $this->issuer()) {
            throw AuthenticationFailed::because('The id_token issuer did not match.');
        }

        $aud = $claims['aud'] ?? null;

        if ($aud !== $this->clientId() && ! (is_array($aud) && in_array($this->clientId(), $aud, true))) {
            throw AuthenticationFailed::because('The id_token audience did not match.');
        }

        if ($nonce !== null && ($claims['nonce'] ?? null) !== $nonce) {
            throw AuthenticationFailed::because('The id_token nonce did not match — possible replay.');
        }

        return $claims;
    }

    /**
     * The `kid` from an id_token's (unverified) header, or null when it carries none.
     * Only used to decide whether the cached JWKS can possibly hold the signing key —
     * never to choose an algorithm.
     */
    private function idTokenKid(string $idToken): ?string
    {
        $segment = explode('.', $idToken)[0];

        if ($segment === '') {
            return null;
        }

        $remainder = strlen($segment) % 4;
        $padded = $remainder === 0 ? $segment : $segment.str_repeat('=', 4 - $remainder);
        $json = base64_decode(strtr($padded, '-_', '+/'), true);

        if ($json === false) {
            return null;
        }

        $header = json_decode($json, true);
        $kid = is_array($header) ? ($header['kid'] ?? null) : null;

        return is_string($kid) && $kid !== '' ? $kid : null;
    }

    /**
     * @param  array<string, mixed>  $jwks
     */
    private function jwksCarriesKid(array $jwks, ?string $kid): bool
    {
        // No kid to look up — nothing a refetch could improve; let the decoder decide.
        if ($kid === null) {
            return true;
        }

        $keys = $jwks['keys'] ?? null;

        if (! is_array($keys)) {
            return false;
        }

        foreach ($keys as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function asArray(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $out[$key] = $item;
            }
        }

        return $out;
    }

    private function rememberRefreshed(RefreshedTokens $tokens): void
    {
        $current = $this->sessions->identity();
        // The scopes the refreshed tokens were granted, else the configured ones.
        $scopes = is_string($tokens->scope) && $tokens->scope !== ''
            ? array_values(array_filter(explode(' ', $tokens->scope), static fn (string $scope): bool => $scope !== ''))
            : $this->scopes();

        $claims = $this->idTokenAnswers($tokens->claims, $scopes)
            ? $tokens->claims
            : array_merge($this->userinfo($tokens->accessToken), $tokens->claims);
        $subject = $claims['sub'] ?? null;

        // The same person or nobody. A refresh token that answers for someone else is
        // not a refresh of this session, and adopting it would swap identities under a
        // logged-in local user.
        if (! is_string($subject) || ($current !== null && ! hash_equals($current->subject, $subject))) {
            throw AuthenticationFailed::because('The refreshed tokens are for a different subject than this session.');
        }

        $identity = Identity::fromClaims($claims);

        if ($identity !== null) {
            $this->sessions->remember($identity);
        }
    }

    /**
     * Whether a VERIFIED id_token already carries what UserInfo would add, so the round
     * trip can be skipped (`cbox-id-client.userinfo`: `auto`, the default, or `always`).
     *
     * It does when it holds every claim the requested scopes promise:
     *
     *  - `email` scope: `email` (a non-empty string);
     *  - `profile` scope: `name` (a non-empty string);
     *  - `organizations` scope: `organizations` (a list, which may be empty);
     *
     * and at least one claim that only a UserInfo-equivalent id_token has: `email`,
     * `name`, `organizations`, `roles` or `permissions`. That last rule is what tells such
     * a token from the minimal one an older Cbox ID mints (`sub`, `org`, `org_name`,
     * `org_role`), which never carries roles or permissions: for that one UserInfo is
     * the only place they are.
     *
     * So a Cbox ID that puts `email` or `name` in the id_token must put the rest of
     * UserInfo there too: `email_verified`, `org`, `org_name`, `org_role`, `roles` and
     * `permissions` (when the person holds any), and `feature_flags`.
     *
     * A person with no name, or a claim of the wrong type, falls back to UserInfo. That
     * costs a round trip and is never wrong.
     *
     * @param  array<string, mixed>  $claims  the verified id_token's claims
     * @param  list<string>  $scopes  the scopes this authorization asked for
     */
    private function idTokenAnswers(array $claims, array $scopes): bool
    {
        $mode = $this->config['userinfo'] ?? 'auto';

        if (is_string($mode) && strtolower($mode) === 'always') {
            return false;
        }

        $email = is_string($claims['email'] ?? null) && $claims['email'] !== '';
        $name = is_string($claims['name'] ?? null) && $claims['name'] !== '';
        $organizations = is_array($claims['organizations'] ?? null);

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === ''
            || (in_array('email', $scopes, true) && ! $email)
            || (in_array('profile', $scopes, true) && ! $name)
            || (in_array('organizations', $scopes, true) && ! $organizations)) {
            return false;
        }

        return $email || $name || $organizations
            || is_array($claims['roles'] ?? null) || is_array($claims['permissions'] ?? null);
    }

    private function remembersIdentity(): bool
    {
        $session = $this->config['session'] ?? null;

        return ! is_array($session) || ($session['remember'] ?? true) !== false;
    }

    private function issuer(): string
    {
        return $this->requiredString('issuer');
    }

    /** `cbox-id-client.api_url`: the /v1 API's origin, or the empty string for `{issuer}/api/v1`. */
    private function apiUrl(): string
    {
        $url = $this->config['api_url'] ?? null;

        return is_string($url) ? $url : '';
    }

    private function clientId(): string
    {
        return $this->requiredString('client_id');
    }

    private function clientSecret(): string
    {
        return $this->requiredString('client_secret');
    }

    private function redirectUri(): string
    {
        return $this->requiredString('redirect');
    }

    private function accountPath(): string
    {
        $path = $this->config['account_path'] ?? '/account';

        return is_string($path) && $path !== '' ? '/'.rtrim(ltrim($path, '/'), '/') : '/account';
    }

    /**
     * @return list<string>
     */
    private function scopes(): array
    {
        $scopes = $this->config['scopes'] ?? null;

        // A string too — `CBOX_ID_SCOPES="openid profile email organizations"` — for a
        // published config file that predates the env variable and passes it straight on.
        if (is_string($scopes)) {
            $scopes = preg_split('/[\s,]+/', $scopes, -1, PREG_SPLIT_NO_EMPTY);
        }

        $scopes = is_array($scopes) ? array_values(array_filter($scopes, static fn (mixed $s): bool => is_string($s) && $s !== '')) : [];

        $scopes = $scopes === [] ? ['openid', 'profile', 'email'] : $scopes;

        // In grant mode the login token is what the catalog grant is exchanged from, and
        // an exchange never widens: the scope has to be on the login already. In machine
        // mode the app reads the catalog with its own token and the login needs nothing.
        if ($this->appCatalogSignInGrant() && ! in_array(AppCatalogStore::SCOPE, $scopes, true)) {
            $scopes[] = AppCatalogStore::SCOPE;
        }

        return $scopes;
    }

    private function appCatalogEnabled(): bool
    {
        $catalog = $this->config['app_catalog'] ?? null;

        return is_array($catalog) && filter_var($catalog['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Whether a sign-in prepares the catalog's per-person grant: in grant mode, and in
     * machine mode only while Cbox ID has not given this client `app_catalog:resolve`
     * (the catalog fell back to the grant within the last hour).
     */
    private function appCatalogSignInGrant(): bool
    {
        if (! $this->appCatalogEnabled()) {
            return false;
        }

        $catalog = $this->config['app_catalog'] ?? null;
        $mode = is_array($catalog) && is_string($catalog['mode'] ?? null) ? strtolower($catalog['mode']) : 'machine';

        if ($mode === 'grant') {
            return true;
        }

        try {
            return app(AppCatalog::class)->usesSignInGrant();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function timeout(): int
    {
        $timeout = $this->config['http_timeout'] ?? 10;

        return is_numeric($timeout) ? max(1, (int) $timeout) : 10;
    }

    private function requiredString(string $key): string
    {
        $value = $this->config[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw NotConfigured::key($key);
        }

        return $value;
    }
}
