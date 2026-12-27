<?php

namespace App\Services\Scaffolding;

/**
 * The official installer commands a new app is made with. `larakube new` and `larakube statamic:new`
 * start them inside a builder container; LaraKube Cloud's job is that container already and runs
 * them in place. Both get the command from here, so there is one way an app is made.
 */
final class InstallerCommand
{
    /**
     * The flags `laravel new` is given.
     *
     * @param  list<string>  $forwarded  Flags of the Laravel CLI's own that the caller passes through.
     * @param  bool  $installsNode  Whether the installer installs and builds the browser packages itself.
     *                              On a developer's computer the LaraKube CLI does that afterwards.
     * @return list<string>
     */
    public static function laravelFlags(string $language, ?string $starterKitFlag, array $forwarded = [], bool $installsNode = false): array
    {
        $flags = $forwarded;

        if ($starterKitFlag !== null && $starterKitFlag !== '') {
            $flags[] = $starterKitFlag;
        }

        if ($language === 'php') {
            // Laravel Boost is added when the project is set up, and SQLite lets the first migration
            // run with no database server; the app's real database is chosen later.
            $flags[] = '--no-boost';
            $flags[] = $installsNode ? '--npm' : '--no-node';
            $flags[] = '--database=sqlite';
        }

        return $flags;
    }

    /**
     * `laravel new`, run where the Laravel CLI is installed.
     *
     * @param  list<string>  $flags
     */
    public static function laravel(string $appName, string $language, array $flags): string
    {
        return BuilderImage::laravelNewScript(true, $appName, implode(' ', $flags), $language);
    }

    /**
     * `statamic new`, with the kit and the official flags given.
     *
     * @param  list<string>  $flags  Without their leading dashes: pro, with-config, without-dependencies.
     */
    public static function statamic(string $appName, ?string $starterKit = null, array $flags = [], ?string $license = null): string
    {
        $parts = ['statamic', 'new', $appName];

        if ($starterKit !== null && $starterKit !== '') {
            $parts[] = $starterKit;
        }

        foreach ($flags as $flag) {
            $parts[] = "--{$flag}";
        }

        if ($license !== null && $license !== '') {
            $parts[] = '--license='.$license;
        }

        // Whoever calls this already asked everything; the installer must not ask again.
        $parts[] = '--no-interaction';
        $parts[] = '--no-ascii-art';

        return implode(' ', array_map(fn (string $part): string => preg_match('~^[A-Za-z0-9_./:=@-]+$~', $part) === 1 ? $part : escapeshellarg($part), $parts));
    }
}
