<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Native;

use RuntimeException;

/**
 * Where a native app keeps its sign-ins: the phone's Keychain or Keystore. {@see NativePhpSecureStore} is the
 * NativePHP Mobile one; a test binds an in-memory store.
 */
interface SecureStore
{
    /**
     * The stored value, null when nothing is stored.
     *
     * @throws RuntimeException when the store exists but cannot be read now (a locked phone)
     */
    public function get(string $key): ?string;

    public function put(string $key, string $value): bool;
}
