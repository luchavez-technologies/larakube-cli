<?php

namespace App\Apps;

use LaraKube\AppSchema\AppSpec;

/** How a package's version reads to people: the app's own version, and the package release beside it. Pure. */
final class AppVersionLabel
{
    public static function for(AppSpec $spec): string
    {
        return $spec->appVersion !== null
            ? "{$spec->appVersion} (package {$spec->version})"
            : "v{$spec->version}";
    }
}
