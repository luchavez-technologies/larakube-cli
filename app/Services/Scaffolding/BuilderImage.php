<?php

namespace App\Services\Scaffolding;

/**
 * Prebuilt images the scaffolders run in, with the installer and Node already in place, so a
 * new project does not install them on every run. They are published from the
 * larakube-builder repository (its images.json lists them); a version is listed here once its
 * image exists. Callers fall back to the plain base image when one cannot be pulled.
 */
final class BuilderImage
{
    public const REGISTRY = 'ghcr.io/luchavez-technologies/larakube-builder';

    /** PHP versions that have a builder image. Scaffolding offers 8.3 and newer. */
    public const PHP_VERSIONS = ['8.6', '8.5', '8.4', '8.3'];

    public const PYTHON_VERSIONS = ['3.12'];

    /** The PHP builder (Laravel installer, Statamic CLI, Node, Bun) for a PHP version, or null when none is published. */
    public static function php(string $version): ?string
    {
        return in_array($version, self::PHP_VERSIONS, true) ? self::REGISTRY.'/php:'.$version : null;
    }

    /** The Python builder (Django installed) for a Python version, or null when none is published. */
    public static function python(string $version): ?string
    {
        return in_array($version, self::PYTHON_VERSIONS, true) ? self::REGISTRY.'/python:'.$version : null;
    }

    /** Pinned Laravel CLI release used by scaffolding fallback installs. */
    public const LARAVEL_CLI_VERSION = 'v0.5.2';

    /**
     * What runs inside the container. A builder image already has the Laravel CLI on the PATH.
     * The plain base image downloads the pinned Laravel CLI binary (checksum-verified) instead.
     */
    public static function laravelNewScript(bool $prebuilt, string $appName, string $flags): string
    {
        $new = "laravel new {$appName} --php {$flags}";

        if ($prebuilt) {
            return $new;
        }

        $version = self::LARAVEL_CLI_VERSION;
        $base = "https://github.com/laravel/cli-releases/releases/download/{$version}";

        return implode(' && ', [
            'set -eu',
            'arch=$(uname -m)',
            'case "$arch" in x86_64|amd64) target=x86_64-unknown-linux-musl ;; aarch64|arm64) target=aarch64-unknown-linux-gnu ;; *) echo "Unsupported architecture: $arch" >&2; exit 1 ;; esac',
            "artifact=laravel-cli-\${target}.tar.xz",
            "url={$base}/\${artifact}",
            "sum_url={$base}/sha256.sum",
            'tmp=$(mktemp -d)',
            'curl -fsSL "$url" -o "$tmp/$artifact"',
            'curl -fsSL "$sum_url" -o "$tmp/sha256.sum"',
            '(cd "$tmp" && grep " \*$artifact\$" sha256.sum | sha256sum -c -)',
            'tar -xJf "$tmp/$artifact" -C "$tmp"',
            'install -m 0755 "$tmp/laravel" /usr/local/bin/laravel',
            'rm -rf "$tmp"',
            $new,
        ]);
    }

    /** Why a pull failed, as the one line worth showing: the last thing the container engine said on stderr. */
    public static function pullFailure(string $errorOutput): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $errorOutput)), fn (string $line): bool => $line !== ''));

        return $lines === [] ? 'no reason was given' : (string) end($lines);
    }
}
