<?php

namespace App\Services\Scaffolding;

use App\Data\ConfigData;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;

/**
 * Laravel Rust compiles its drivers in through Cargo features on the
 * `laravel-rust` crate (`database-postgres`, `redis`, `s3`). The blueprint
 * decides which drivers the app uses, so the features must follow it, or the
 * app builds without the driver its .env points at.
 *
 * Features are only ever added, never removed: the developer may enable more.
 */
final class RustCrateFeatures
{
    private const CRATE = 'laravel-rust';

    /**
     * @return list<string>
     */
    public static function required(ConfigData $config): array
    {
        $features = [];

        $database = $config->getDatabase();
        if (in_array($database, [DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL, DatabaseDriver::SQLITE], true)) {
            $features[] = match ($database) {
                DatabaseDriver::POSTGRESQL => 'database-postgres',
                DatabaseDriver::MYSQL => 'database-mysql',
                DatabaseDriver::SQLITE => 'database-sqlite',
            };
        }

        if ($config->usesBackend(CacheDriver::REDIS)) {
            $features[] = 'redis';
        }

        if ($config->getObjectStorage() !== null) {
            $features[] = 's3';
        }

        return $features;
    }

    /**
     * Cargo.toml with the features added to the `laravel-rust` dependency, or
     * null when that dependency isn't written in a form this can edit safely.
     *
     * @param  list<string>  $features
     */
    public static function enable(string $cargoToml, array $features): ?string
    {
        $crate = preg_quote(self::CRATE, '/');

        // laravel-rust = "0.3"
        $plain = "/^({$crate}\\s*=\\s*)(\"[^\"]*\")\\s*$/m";
        if (preg_match($plain, $cargoToml)) {
            if ($features === []) {
                return $cargoToml;
            }

            return preg_replace_callback($plain, fn (array $m): string => $m[1].'{ version = '.$m[2].', features = '.self::list($features).' }', $cargoToml, 1);
        }

        // laravel-rust = { version = "0.3", features = [...] }
        $inline = "/^({$crate}\\s*=\\s*\\{)([^\\n}]*)\\}\\s*$/m";
        if (! preg_match($inline, $cargoToml, $match)) {
            return null;
        }

        $body = $match[2];
        if (preg_match('/features\s*=\s*\[([^\]]*)\]/', $body, $current)) {
            preg_match_all('/"([^"]+)"/', $current[1], $names);
            $merged = array_values(array_unique([...$names[1], ...$features]));
            if ($merged === $names[1]) {
                return $cargoToml;
            }
            $body = str_replace($current[0], 'features = '.self::list($merged), $body);
        } else {
            if ($features === []) {
                return $cargoToml;
            }
            $body = rtrim($body).', features = '.self::list($features).' ';
        }

        return preg_replace_callback($inline, fn (array $m): string => $m[1].$body.'}', $cargoToml, 1);
    }

    /**
     * @param  list<string>  $features
     */
    private static function list(array $features): string
    {
        return '['.implode(', ', array_map(fn (string $f): string => "\"{$f}\"", $features)).']';
    }
}
