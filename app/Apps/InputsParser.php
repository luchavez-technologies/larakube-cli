<?php

namespace App\Apps;

use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Shared input/spec resolution and KEY=VALUE parsing helper for `app:*` commands.
 */
final class InputsParser
{
    /**
     * Resolves an AppSpec from `--path=`, a release already cached (`~/.larakube/apps/{slug}/{release}`),
     * or by downloading and verifying the signed release from LaraKube Cloud. Without a release named,
     * Cloud's latest is fetched first, and the cached `latest` is the fallback when Cloud can't be reached.
     */
    public static function resolveSpec(?string $path, string $slug, ?string $release = null, ?AppReleaseStore $store = null): AppSpec
    {
        $trimmedPath = trim((string) $path);
        if ($trimmedPath !== '') {
            return AppSpec::fromDirectory($trimmedPath);
        }

        if ($slug === '') {
            throw new InvalidArgumentException('Pass --app=<slug> or --path=<dir>.');
        }

        $base = home_path(".larakube/apps/{$slug}");
        $trimmedRelease = $release !== null && trim($release) !== '' ? trim($release) : null;
        if ($trimmedRelease !== null && is_file("{$base}/{$trimmedRelease}/app.yaml")) {
            return AppSpec::fromDirectory("{$base}/{$trimmedRelease}");
        }

        try {
            $downloadedDir = ($store ?? app(AppReleaseStore::class))->download($slug, $trimmedRelease);

            return AppSpec::fromDirectory($downloadedDir);
        } catch (Throwable $e) {
            // Without a version named, LaraKube Cloud's latest wins, so a new release reaches every
            // install (ADR 0060); the last one fetched is used only when Cloud can't be reached.
            if ($trimmedRelease === null && is_file("{$base}/latest/app.yaml")) {
                return AppSpec::fromDirectory("{$base}/latest");
            }

            throw new InvalidArgumentException(
                "No cached release found for '{$slug}' and remote download failed ({$e->getMessage()}).",
                0,
                $e,
            );
        }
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
