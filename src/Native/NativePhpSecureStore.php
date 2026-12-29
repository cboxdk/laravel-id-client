<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Native;

use Native\Mobile\Facades\SecureStorage;
use RuntimeException;

/** NativePHP Mobile's Keychain (iOS) or Keystore (Android). */
final class NativePhpSecureStore implements SecureStore
{
    public function get(string $key): ?string
    {
        $result = SecureStorage::read($key);
        if ($result->missing()) {
            return null;
        }
        if ($result->value === null) {
            throw new RuntimeException(__('cbox-id-client::native.unlock'));
        }

        return $result->value;
    }

    public function put(string $key, string $value): bool
    {
        return SecureStorage::set($key, $value);
    }
}
