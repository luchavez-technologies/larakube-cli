<?php

namespace App\Apps;

use App\Services\GuestSpace;
use LaraKube\AppSchema\AppSpec;

/**
 * Where an installed app lives: its own namespace, or a guest's namespace when
 * the install runs for a guest (ADR 0047). Kept out of the shared package
 * because guest spaces are a LaraKube CLI runtime concern.
 */
final class AppNamespace
{
    public static function for(AppSpec $spec, ?string $guestToken = null): string
    {
        $token = $guestToken !== null && trim($guestToken) !== ''
            ? GuestSpace::validateToken($guestToken)
            : GuestSpace::activeToken();

        return $token !== null ? GuestSpace::namespace($token) : $spec->defaultNamespace();
    }
}
