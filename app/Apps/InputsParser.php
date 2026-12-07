<?php

namespace App\Apps;

use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Shared input/spec resolution and KEY=VALUE parsing helper for `app:*` commands.
 */
final class InputsParser
{
    /**
     * Resolves an AppSpec from `--path=` or the local app cache (`~/.larakube/apps/{slug}/{release}`).
     */
    public static function resolveSpec(?string $path, string $slug, ?string $release = null): AppSpec
    {
        $trimmedPath = trim((string) $path);
        if ($trimmedPath !== '') {
            return AppSpec::fromDirectory($trimmedPath);
        }

        if ($slug === '') {
            throw new InvalidArgumentException('Pass --app=<slug> or --path=<dir>.');
        }

        $base = home_path(".larakube/apps/{$slug}");
        if ($release !== null && trim($release) !== '') {
            return AppSpec::fromDirectory("{$base}/".trim($release));
        }

        if (is_dir("{$base}/latest")) {
            return AppSpec::fromDirectory("{$base}/latest");
        }

        throw new InvalidArgumentException("No cached release found for '{$slug}'; pass --path=<dir> or download a release first.");
    }

    /**
     * Parses a JSON or YAML inputs file into an associative map.
     *
     * @return array<string, mixed>
     */
    public static function parseFile(?string $file): array
    {
        $trimmed = trim((string) $file);
        if ($trimmed === '') {
            return [];
        }

        if (! is_file($trimmed)) {
            throw new InvalidArgumentException("Inputs file '{$trimmed}' does not exist.");
        }

        $contents = file_get_contents($trimmed);
        if ($contents === false) {
            throw new InvalidArgumentException("Unable to read inputs file '{$trimmed}'.");
        }

        $decoded = json_decode($contents, true);
        if (! is_array($decoded)) {
            $decoded = Yaml::parse($contents);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException("Inputs file '{$trimmed}' must contain a JSON or YAML map.");
        }

        return $decoded;
    }

    /**
     * Parses repeated `KEY=VALUE` CLI flags, casting scalar literals when requested.
     *
     * @param  list<string>  $raw
     * @return array<string, mixed>
     */
    public static function parseKeyValuePairs(array $raw, bool $castScalars = false): array
    {
        $result = [];
        foreach ($raw as $entry) {
            $pos = strpos($entry, '=');
            if ($pos === false || $pos === 0) {
                throw new InvalidArgumentException("Malformed KEY=VALUE option '{$entry}'.");
            }
            $key = substr($entry, 0, $pos);
            $val = substr($entry, $pos + 1);
            $result[$key] = $castScalars
                ? match ($val) {
                    'true' => true,
                    'false' => false,
                    default => $val,
                }
            : $val;
        }

        return $result;
    }
}
