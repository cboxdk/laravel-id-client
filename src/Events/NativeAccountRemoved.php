<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Events;

use Cbox\Id\Client\Native\NativeLogin;

/**
 * A person was removed from a native app ({@see NativeLogin::remove()}): delete what the
 * app kept on the phone for them, such as files it made. Their tokens are already gone from the secure store.
 */
final readonly class NativeAccountRemoved
{
    public function __construct(public string $subject) {}
}
