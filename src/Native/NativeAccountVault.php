<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Native;

use Closure;
use RuntimeException;

/**
 * Every sign-in of a native app in one atomic secure-store item: no tokens or pending PKCE material in SQLite or
 * sessions. The item is named `<cbox-id-client.native.vault>.accounts.v1.<hash of issuer and client>`, the name
 * the apps used before this moved here, so an update keeps everyone signed in.
 *
 * @phpstan-type ListedOrganization array{id: string, name: string, role: ?string, manage: ?bool}
 * @phpstan-type AddableOrganization array{id: string, name: string}
 * @phpstan-type Grant array{subject: string, name: ?string, email: ?string, organization: ?string, organization_name: string, role: string, organizations: list<ListedOrganization>, addable: list<AddableOrganization>, access: string, refresh: ?string, expires: int, needs_login: bool, scopes: list<string>}
 * @phpstan-type Pending array{session: array<mixed>, expires: int, subject: ?string, organization: ?string, silent: bool, new_owner: bool, set_up: bool}
 * @phpstan-type State array{grants: array<string, Grant>, active: ?string, pending: ?Pending, next: ?string}
 */
class NativeAccountVault
{
    public function __construct(private SecureStore $store) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function locked(Closure $operation): mixed
    {
        $lock = fopen(storage_path('framework/mobile-accounts.lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException(self::message('vault_locked'));
        }

        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Whether someone is signed in on this phone, for a tab bar: kept beside the vault on every write, so the bar
     * reads no keychain. Unknown (an older install), the vault says once.
     */
    public function signedIn(): bool
    {
        $known = cache($this->signedInKey());
        if (is_bool($known)) {
            return $known;
        }
        $signedIn = rescue(fn (): bool => $this->read()['grants'] !== [], false, report: false);
        cache()->forever($this->signedInKey(), $signedIn);

        return $signedIn;
    }

    /**
     * The stored state, read the way the apps wrote it. A grant missing what a sign-in needs is left out (signed out),
     * never half-used.
     *
     * @return State
     */
    public function read(): array
    {
        $value = $this->store->get($this->key());
        $stored = $value === null ? [] : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        $stored = is_array($stored) ? $stored : [];

        $grants = [];
        foreach (is_array($stored['grants'] ?? null) ? $stored['grants'] : [] as $key => $grant) {
            $grant = is_string($key) && is_array($grant) ? self::grant($grant) : null;
            if ($grant !== null) {
                $grants[$key] = $grant;
            }
        }
        $active = self::text($stored['active'] ?? null);

        return [
            'grants' => $grants,
            'active' => $active !== null && isset($grants[$active]) ? $active : null,
            'pending' => is_array($stored['pending'] ?? null) ? self::pending($stored['pending']) : null,
            'next' => self::text($stored['next'] ?? null),
        ];
    }

    /** @param State $state */
    public function write(array $state): void
    {
        if (! $this->store->put($this->key(), json_encode($state, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException(self::message('vault_write'));
        }
        cache()->forever($this->signedInKey(), $state['grants'] !== []);
    }

    /**
     * @param  array<mixed>  $grant
     * @return Grant|null
     */
    private static function grant(array $grant): ?array
    {
        $subject = self::text($grant['subject'] ?? null);
        $access = self::text($grant['access'] ?? null);
        if ($subject === null || $access === null) {
            return null;
        }

        return [
            'subject' => $subject, 'name' => self::text($grant['name'] ?? null), 'email' => self::text($grant['email'] ?? null),
            'organization' => self::text($grant['organization'] ?? null),
            'organization_name' => self::text($grant['organization_name'] ?? null) ?? '',
            'role' => self::text($grant['role'] ?? null) ?? '',
            'organizations' => self::organizations($grant['organizations'] ?? null),
            'addable' => self::addable($grant['addable'] ?? null),
            'access' => $access, 'refresh' => self::text($grant['refresh'] ?? null),
            'expires' => is_int($grant['expires'] ?? null) ? $grant['expires'] : 0,
            'needs_login' => ($grant['needs_login'] ?? true) !== false,
            'scopes' => array_values(array_filter(is_array($grant['scopes'] ?? null) ? $grant['scopes'] : [], 'is_string')),
        ];
    }

    /**
     * @param  array<mixed>  $pending
     * @return Pending
     */
    private static function pending(array $pending): array
    {
        $session = is_array($pending['session'] ?? null) ? $pending['session'] : [];

        return [
            'session' => $session, 'expires' => is_int($pending['expires'] ?? null) ? $pending['expires'] : 0,
            'subject' => self::text($pending['subject'] ?? null), 'organization' => self::text($pending['organization'] ?? null),
            'silent' => ($pending['silent'] ?? false) === true, 'new_owner' => ($pending['new_owner'] ?? false) === true,
            'set_up' => ($pending['set_up'] ?? false) === true,
        ];
    }

    /** @return list<ListedOrganization> */
    public static function organizations(mixed $list): array
    {
        $organizations = [];
        foreach (is_array($list) ? $list : [] as $organization) {
            $id = is_array($organization) ? self::text($organization['id'] ?? null) : null;
            if ($id !== null) {
                $manage = $organization['manage'] ?? null;
                $organizations[] = [
                    'id' => $id, 'name' => self::text($organization['name'] ?? null) ?? $id,
                    'role' => self::text($organization['role'] ?? null), 'manage' => is_bool($manage) ? $manage : null,
                ];
            }
        }

        return $organizations;
    }

    /** @return list<AddableOrganization> */
    public static function addable(mixed $list): array
    {
        $addable = [];
        foreach (is_array($list) ? $list : [] as $organization) {
            $id = is_array($organization) ? self::text($organization['id'] ?? null) : null;
            if ($id !== null) {
                $addable[] = ['id' => $id, 'name' => self::text($organization['name'] ?? null) ?? $id];
            }
        }

        return $addable;
    }

    private static function message(string $key): string
    {
        $message = __('cbox-id-client::native.'.$key);

        return is_string($message) ? $message : $key;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function key(): string
    {
        return $this->name().'.accounts.v1.'.hash('sha256', json_encode([
            config('cbox-id-client.issuer'), config('cbox-id-client.client_id'),
        ], JSON_THROW_ON_ERROR));
    }

    private function signedInKey(): string
    {
        return $this->name().'.signed_in';
    }

    private function name(): string
    {
        $name = config('cbox-id-client.native.vault');

        return is_string($name) && $name !== '' ? $name : 'cbox-id';
    }
}
