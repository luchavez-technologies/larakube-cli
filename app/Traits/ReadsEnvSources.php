<?php

namespace App\Traits;

use App\Support\EnvKeyClassifier;
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Support\Facades\Process;

/**
 * Read env vars from the two sources LaraKube reconciles: a local `.env` body
 * and a cluster ConfigMap/Secret. Shared by companion re-pointing (which needs
 * the effective values) and by `dotenv`/`dotenv:audit` (which compare them).
 */
trait ReadsEnvSources
{
    /**
     * Parse a .env body the way Laravel reads it (vlucas/phpdotenv): quotes, escapes, and `${VAR}`
     * references expanded from earlier keys in the same file, so `MAIL_FROM_NAME="${APP_NAME}"`
     * reaches the cluster as the app's name, not the literal text. Single-quoted values stay literal.
     * References resolve only within the file, never from this machine's environment; an unknown one is
     * left as written, as phpdotenv does. A file Laravel
     * would reject falls back to a lenient line-by-line read with the same expansion.
     *
     * @return array<string, string>
     */
    protected function parseDotenvVars(string $content): array
    {
        try {
            return array_map(fn (?string $value): string => $value ?? '', Dotenv::parse($content));
        } catch (InvalidFileException) {
            return $this->parseDotenvVarsLeniently($content);
        }
    }

    /**
     * Read a ConfigMap or Secret's `.data` map from the cluster as KEY => value.
     * Secret values are base64-decoded. Returns [] when the object is missing or
     * the cluster is unreachable. `-o json` (not jsonpath '{.data}', which emits
     * non-JSON Go-map syntax) so the payload is parseable. Read-only. $kubectl is
     * the command prefix (e.g. `kubectl --context foo` from contextKubectl());
     * null falls back to plain `kubectl`.
     *
     * @return array<string, string>
     */
    protected function readClusterEnvVars(string $kind, string $name, string $namespace, bool $base64, ?string $kubectl = null): array
    {
        $json = Process::run(
            ($kubectl ?? 'kubectl').' get '.escapeshellarg($kind).' '.escapeshellarg($name)
            .' -n '.escapeshellarg($namespace).' -o json',
        )->output();

        if (trim($json) === '') {
            return [];
        }

        $parsed = json_decode($json, true);
        $data = is_array($parsed) ? ($parsed['data'] ?? null) : null;

        if (! is_array($data)) {
            return [];
        }

        $vars = [];
        foreach ($data as $key => $value) {
            $vars[(string) $key] = $base64 ? (string) base64_decode((string) $value, true) : (string) $value;
        }

        return $vars;
    }

    /**
     * Read cluster secret vars, from the one the project's pods read ('app-secrets' without a
     * project), or else from 'laravel-secrets'.
     *
     * @return array<string, string>
     */
    protected function readCanonicalSecret(string $namespace, ?string $kubectl = null, ?\App\Data\ConfigData $config = null): array
    {
        $first = $config?->getSecretName() ?? 'app-secrets';
        $vars = $this->readClusterEnvVars('secret', $first, $namespace, true, $kubectl);
        if ($vars !== []) {
            return $vars;
        }

        return $this->readClusterEnvVars('secret', 'laravel-secrets', $namespace, true, $kubectl);
    }

    /**
     * Read cluster config vars, from the one the project's pods read ('app-config' without a
     * project), or else from 'laravel-config'.
     *
     * @return array<string, string>
     */
    protected function readCanonicalConfig(string $namespace, ?string $kubectl = null, ?\App\Data\ConfigData $config = null): array
    {
        $first = $config?->getConfigMapName() ?? 'app-config';
        $vars = $this->readClusterEnvVars('configmap', $first, $namespace, false, $kubectl);
        if ($vars !== []) {
            return $vars;
        }

        return $this->readClusterEnvVars('configmap', 'laravel-config', $namespace, false, $kubectl);
    }

    /**
     * The Secret to write a project's secrets to: the one its pods read, or else the one that is there.
     */
    protected function resolveSecretName(string $namespace, ?string $kubectl = null, ?\App\Data\ConfigData $config = null): string
    {
        // The pods of such a project read this one, so an 'app-' one beside it must never win.
        if ($config?->getSecretName() === 'laravel-secrets') {
            return 'laravel-secrets';
        }

        $checkApp = Process::run(
            ($kubectl ?? 'kubectl').' get secret app-secrets -n '.escapeshellarg($namespace).' --ignore-not-found -o name',
        )->output();
        if (trim($checkApp) !== '') {
            return 'app-secrets';
        }

        $checkLaravel = Process::run(
            ($kubectl ?? 'kubectl').' get secret laravel-secrets -n '.escapeshellarg($namespace).' --ignore-not-found -o name',
        )->output();
        if (trim($checkLaravel) !== '') {
            return 'laravel-secrets';
        }

        if ($config !== null && $config->framework !== null && $config->framework !== \App\Enums\AppFramework::LARAVEL) {
            return 'app-secrets';
        }

        return 'laravel-secrets';
    }

    /**
     * The ConfigMap to write a project's settings to: the one its pods read, or else the one that is there.
     */
    protected function resolveConfigMapName(string $namespace, ?string $kubectl = null, ?\App\Data\ConfigData $config = null): string
    {
        // The pods of such a project read this one, so an 'app-' one beside it must never win.
        if ($config?->getConfigMapName() === 'laravel-config') {
            return 'laravel-config';
        }

        $checkApp = Process::run(
            ($kubectl ?? 'kubectl').' get configmap app-config -n '.escapeshellarg($namespace).' --ignore-not-found -o name',
        )->output();
        if (trim($checkApp) !== '') {
            return 'app-config';
        }

        $checkLaravel = Process::run(
            ($kubectl ?? 'kubectl').' get configmap laravel-config -n '.escapeshellarg($namespace).' --ignore-not-found -o name',
        )->output();
        if (trim($checkLaravel) !== '') {
            return 'laravel-config';
        }

        if ($config !== null && $config->framework !== null && $config->framework !== \App\Enums\AppFramework::LARAVEL) {
            return 'app-config';
        }

        return 'laravel-config';
    }

    /**
     * @deprecated Use EnvKeyClassifier::classify() instead.
     *
     * @param  array<int, string>  $knownSecrets
     */
    protected function isSecretKey(string $key, array $knownSecrets): bool
    {
        return EnvKeyClassifier::isSecretByName($key, $knownSecrets);
    }

    /**
     * @deprecated Use EnvKeyClassifier::classify() instead.
     */
    protected function hasEmbeddedCredentials(string $value): bool
    {
        return EnvKeyClassifier::hasEmbeddedCredentials($value);
    }

    /** @return array<string, string> */
    protected function parseDotenvVarsRaw(string $content): array
    {
        return $this->parseDotenvLines($content, expand: false);
    }

    /** @return array<string, string> */
    private function parseDotenvVarsLeniently(string $content): array
    {
        return $this->parseDotenvLines($content, expand: true);
    }

    /** @return array<string, string> */
    private function parseDotenvLines(string $content, bool $expand): array
    {
        $vars = [];

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            $literal = strlen($value) >= 2 && $value[0] === "'" && $value[-1] === "'";

            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            if ($expand && ! $literal) {
                $value = (string) preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/', fn (array $m): string => $vars[$m[1]] ?? $m[0], $value);
            }

            if ($key !== '') {
                $vars[$key] = $value;
            }
        }

        return $vars;
    }
}
