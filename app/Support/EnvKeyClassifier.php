<?php

namespace App\Support;

use App\Data\ConfigData;
use App\Enums\AppFramework;

final class EnvKeyClassifier
{
    /** @var list<string> */
    public const array SECRET_NAME_PATTERNS = [
        'PASS',
        'SECRET',
        'KEY',
        'TOKEN',
        'PRIVATE',
        'CREDENTIAL',
        'DSN',
    ];

    private AppFramework $framework;

    /** @var array<string, true> */
    private array $plexManagedKeys;

    /** @var array<string, true> */
    private array $componentSecretKeys;

    /** @var array<string, true> */
    private array $componentPublicKeys;

    public function __construct(
        private readonly ConfigData $config,
        private readonly string $environment = 'local',
    ) {
        $this->framework = $this->config->framework ?? AppFramework::LARAVEL;
        $this->plexManagedKeys = array_fill_keys($this->config->getPlexManagedKeys($this->environment), true);
        $this->componentSecretKeys = array_fill_keys(array_keys($this->config->getAllSecretEnvironmentVariables($this->environment)), true);
        $this->componentPublicKeys = array_fill_keys(array_keys($this->config->getAllPublicEnvironmentVariables($this->environment)), true);
    }

    public function classify(string $key, ?string $value = null): EnvKeyClass
    {
        $override = $this->overrides()[$key] ?? [];
        $matchedPrefix = $this->matchingBuildPrefix($key);

        // Laravel Go/Rust use DATABASE_URL for database connection (secret)
        if (($this->framework === AppFramework::LARAVEL_GO || $this->framework === AppFramework::LARAVEL_RUST)
            && $key === 'DATABASE_URL') {
            if (! array_key_exists('secret', $override)) {
                $override['secret'] = true;
            }
        }

        if ($this->framework->isStaticSpa()) {
            $hasSecretOverride = array_key_exists('secret', $override);
            $hasBuildOverride = array_key_exists('build', $override);
            $secret = $hasSecretOverride ? (bool) $override['secret'] : false;
            $build = $hasBuildOverride ? (! $secret && (bool) $override['build']) : ! $secret;
            $reason = ($hasSecretOverride || $hasBuildOverride)
                ? 'override'
                : ($matchedPrefix !== null ? "framework-prefix:{$matchedPrefix}" : 'static-spa');

            return new EnvKeyClass(
                key: $key,
                managed: false,
                secret: $secret,
                build: $build,
                reason: $reason,
            );
        }

        if (isset($this->plexManagedKeys[$key])) {
            $managed = true;
            $managedReason = 'plex-managed';
        } elseif (isset($this->componentSecretKeys[$key])) {
            $managed = true;
            $managedReason = 'component-secret';
        } elseif (isset($this->componentPublicKeys[$key])) {
            $managed = true;
            $managedReason = 'component-public';
        } else {
            $managed = false;
            $managedReason = null;
        }

        if (array_key_exists('secret', $override)) {
            $secret = (bool) $override['secret'];
            $secretReason = 'override';
        } elseif (isset($this->componentSecretKeys[$key])) {
            $secret = true;
            $secretReason = 'component-secret';
        } elseif ($matchedPrefix === null && ($pattern = self::matchingSecretNamePattern($key)) !== null) {
            $secret = true;
            $secretReason = "name:{$pattern}";
        } elseif ($value !== null && ($valueReason = self::embeddedCredentialReason($value)) !== null) {
            $secret = true;
            $secretReason = $valueReason;
        } else {
            $secret = false;
            $secretReason = null;
        }

        if (array_key_exists('build', $override)) {
            $build = ! $secret && (bool) $override['build'];
            $buildReason = 'override';
        } elseif (! $secret && $matchedPrefix !== null) {
            $build = true;
            $buildReason = "framework-prefix:{$matchedPrefix}";
        } else {
            $build = false;
            $buildReason = null;
        }

        $reason = match (true) {
            $secretReason === 'override' || $buildReason === 'override' => 'override',
            $managedReason === 'plex-managed' => 'plex-managed',
            $secretReason !== null => $secretReason,
            $buildReason !== null => $buildReason,
            $managedReason !== null => $managedReason,
            default => 'default',
        };

        return new EnvKeyClass(
            key: $key,
            managed: $managed,
            secret: $secret,
            build: $build,
            reason: $reason,
        );
    }

    /**
     * @param  array<string, string|null>  $pairs
     * @param  array<string, string|null>  $rawPairs  Unexpanded values used to resolve `${VAR}` build references when `$pairs` was already expanded.
     * @return array<string, EnvKeyClass>
     */
    public function classifyAll(array $pairs, array $rawPairs = []): array
    {
        $result = [];

        foreach ($pairs as $key => $value) {
            $keyString = (string) $key;
            $result[$keyString] = $this->classify($keyString, $value === null ? null : (string) $value);
        }

        do {
            $promoted = false;

            foreach ($result as $key => $class) {
                if (! $class->build) {
                    continue;
                }

                $rawValue = (string) ($rawPairs[$key] ?? $pairs[$key] ?? '');
                if (preg_match_all('/\$\{([A-Z0-9_]+)\}/', $rawValue, $refs) === 0) {
                    continue;
                }

                foreach ($refs[1] as $ref) {
                    if (! isset($result[$ref]) || $result[$ref]->secret) {
                        continue;
                    }

                    $refOverride = $this->overrides()[$ref] ?? [];
                    if (array_key_exists('build', $refOverride) && $refOverride['build'] === false) {
                        continue;
                    }

                    if ($result[$ref]->build && $result[$ref]->reason !== 'static-spa') {
                        continue;
                    }

                    $result[$ref] = new EnvKeyClass(
                        key: $ref,
                        managed: $result[$ref]->managed,
                        secret: false,
                        build: true,
                        reason: "reference-of:{$key}",
                    );
                    $promoted = true;
                }
            }
        } while ($promoted);

        return $result;
    }

    public function isPlexManaged(string $key): bool
    {
        return isset($this->plexManagedKeys[$key]);
    }

    /**
     * @return list<string>
     */
    public function plexManagedKeys(): array
    {
        return array_keys($this->plexManagedKeys);
    }

    /**
     * @return list<string>
     */
    public function buildPrefixes(): array
    {
        return $this->framework->publicEnvPrefixes();
    }

    /**
     * @return list<string>
     */
    public static function allFrameworkBuildPrefixes(): array
    {
        $prefixes = [];

        foreach (AppFramework::cases() as $framework) {
            foreach ($framework->publicEnvPrefixes() as $prefix) {
                $prefixes[] = $prefix;
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * @param  array<int, string>  $knownSecrets
     */
    public static function isSecretByName(string $key, array $knownSecrets = []): bool
    {
        return in_array($key, $knownSecrets, true)
            || self::matchingSecretNamePattern($key) !== null;
    }

    public static function hasEmbeddedCredentials(string $value): bool
    {
        return self::embeddedCredentialReason($value) !== null;
    }

    /**
     * Project-level overrides from `.larakube.json` (`envKeys`).
     *
     * @return array<string, array{secret?: bool, build?: bool}>
     */
    private function overrides(): array
    {
        return $this->config->getEnvKeys();
    }

    private function matchingBuildPrefix(string $key): ?string
    {
        foreach ($this->framework->publicEnvPrefixes() as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return $prefix;
            }
        }

        return null;
    }

    private static function matchingSecretNamePattern(string $key): ?string
    {
        foreach (self::SECRET_NAME_PATTERNS as $pattern) {
            if (stripos($key, $pattern) !== false) {
                return $pattern;
            }
        }

        return null;
    }

    private static function embeddedCredentialReason(string $value): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/@\s]*:[^/@\s]+@#i', trim($value, " \t\"'")) === 1) {
            return 'value:url-credentials';
        }

        if (str_contains($value, '"private_key"')) {
            return 'value:service-account';
        }

        if (str_contains($value, '-----BEGIN')) {
            return 'value:pem';
        }

        return null;
    }
}
