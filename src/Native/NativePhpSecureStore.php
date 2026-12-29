<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Native;

use RuntimeException;

/** NativePHP Mobile's Keychain (iOS) or Keystore (Android). */
final class NativePhpSecureStore implements SecureStore
{
    /** NativePHP Mobile's facade; this package does not require NativePHP, so it is named, not imported. */
    private const string FACADE = 'Native\\Mobile\\Facades\\SecureStorage';

    public function get(string $key): ?string
    {
        $read = [self::FACADE, 'read'];
        $result = is_callable($read) ? $read($key) : null;
        if (! is_object($result)) {
            throw new RuntimeException(self::message('unlock'));
        }
        if (method_exists($result, 'missing') && $result->missing() === true) {
            return null;
        }
        $value = get_object_vars($result)['value'] ?? null;
        if (! is_string($value)) {
            throw new RuntimeException(self::message('unlock'));
        }

        return $value;
    }

    public function put(string $key, string $value): bool
    {
        $set = [self::FACADE, 'set'];

        return is_callable($set) && $set($key, $value) === true;
    }

    private static function message(string $key): string
    {
        $message = __('cbox-id-client::native.'.$key);

        return is_string($message) ? $message : $key;
    }
}
