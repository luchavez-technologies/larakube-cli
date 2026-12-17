<?php

namespace App\Support;

use App\Enums\PackageManager;
use Illuminate\Support\Facades\Process;

/**
 * The project's own node_modules folder. Vite and other tools ship a program built for one system,
 * so a folder installed in a Linux container doesn't run on macOS, and the reverse. When the package
 * manager is on this computer the folder belongs to this computer, and containers use their own copy.
 */
final class HostNodeModules
{
    /** Gives a container an empty node_modules of its own, removed with the container. */
    public const string OWN_COPY = '-v /var/www/html/node_modules';

    public static function isMissing(string $projectPath): bool
    {
        $folder = "{$projectPath}/node_modules";

        // A container with its own copy leaves an empty folder behind as the mount point.
        return ! is_dir($folder) || array_diff((array) scandir($folder), ['.', '..']) === [];
    }

    /**
     * Whether npm installed the folder for this system ('darwin', 'linux', …). True when the folder
     * doesn't say, which is the case for the other package managers.
     */
    public static function isFor(string $projectPath, string $system): bool
    {
        $installed = json_decode((string) @file_get_contents("{$projectPath}/node_modules/.package-lock.json"), true);

        foreach ((array) ($installed['packages'] ?? []) as $package) {
            $systems = (array) ($package['os'] ?? []);
            $allowed = array_filter($systems, static fn (string $os): bool => ! str_starts_with($os, '!'));
            if (in_array("!{$system}", $systems, true) || ($allowed !== [] && ! in_array($system, $allowed, true))) {
                return false;
            }
        }

        return true;
    }

    public static function thisSystem(): string
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => 'darwin',
            'Windows' => 'win32',
            default => 'linux',
        };
    }

    public static function canInstallHere(PackageManager $manager): bool
    {
        return Process::run("command -v {$manager->value}")->successful();
    }

    /** Whether a container must bring its own node_modules instead of using the project's. */
    public static function containerNeedsOwnCopy(string $projectPath, PackageManager $manager): bool
    {
        return self::canInstallHere($manager) || ! self::isFor($projectPath, 'linux');
    }

    /** What to run on this computer so the folder works here, or null when it already does. */
    public static function installCommand(string $projectPath, PackageManager $manager): ?string
    {
        if (self::isMissing($projectPath)) {
            return $manager->installCommand();
        }

        if (self::isFor($projectPath, self::thisSystem())) {
            return null;
        }

        // `npm install` keeps the packages of the other system; `npm ci` starts the folder over.
        return file_exists("{$projectPath}/package-lock.json") ? 'npm ci' : $manager->installCommand();
    }
}
