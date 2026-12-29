<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Native;

use Closure;
use RuntimeException;

/**
 * Every sign-in of a native app in one atomic secure-store item: no tokens or pending PKCE material in SQLite or
 * sessions. The item is named `<cbox-id-client.native.vault>.accounts.v1.<hash of issuer and client>`, the name
 * the apps used before this moved here, so an update keeps everyone signed in.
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
            throw new RuntimeException(__('cbox-id-client::native.vault_locked'));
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
        $signedIn = rescue(fn (): bool => ($this->read()['grants'] ?? []) !== [], false, report: false);
        cache()->forever($this->signedInKey(), $signedIn);

        return $signedIn;
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $value = $this->store->get($this->key());
        if ($value === null) {
            return ['grants' => [], 'active' => null, 'pending' => null];
        }

        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $state */
    public function write(array $state): void
    {
        if (! $this->store->put($this->key(), json_encode($state, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException(__('cbox-id-client::native.vault_write'));
        }
        cache()->forever($this->signedInKey(), ($state['grants'] ?? []) !== []);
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
