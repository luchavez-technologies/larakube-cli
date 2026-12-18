<?php

namespace App\Services\Onboarding;

use App\Data\ConfigData;

/**
 * Keeps a repo's code formatter off the generated files. Every project sets its own style, so matching it
 * isn't possible, and a pull request shouldn't fail the repo's own checks.
 */
final class FormatterIgnores
{
    /** Prettier, Oxfmt and Vite+ all read this file. */
    public const string FILE = '.prettierignore';

    private const array PACKAGES = ['prettier', 'oxfmt', 'vite-plus'];

    private const array PATTERNS = [ConfigData::CONFIG_FILE, '.github/workflows/larakube-*.yml'];

    public static function add(RepoSnapshot $snapshot, string $path): void
    {
        $current = $snapshot->files[self::FILE] ?? '';
        // Known to exist, but its contents weren't handed over: writing it would replace them.
        if ($snapshot->has(self::FILE) && ! isset($snapshot->files[self::FILE])) {
            return;
        }
        if (! $snapshot->has(self::FILE) && ! self::formats($snapshot)) {
            return;
        }

        $missing = array_diff(self::PATTERNS, array_map(trim(...), explode("\n", $current)));
        if ($missing === []) {
            return;
        }

        $separator = $current === '' || str_ends_with($current, "\n") ? '' : "\n";
        file_put_contents("{$path}/".self::FILE, $current.$separator.implode("\n", $missing)."\n");
    }

    private static function formats(RepoSnapshot $snapshot): bool
    {
        $package = json_decode($snapshot->files['package.json'] ?? '', true);
        $installed = is_array($package) ? [...(array) ($package['dependencies'] ?? []), ...(array) ($package['devDependencies'] ?? [])] : [];

        return array_intersect(self::PACKAGES, array_keys($installed)) !== [];
    }
}
