<?php

namespace App\Services\Scaffolding;

use LaraKube\Frameworks\Framework;

/**
 * Prebuilt images the scaffolders run in, with the installer and Node already in place, so a
 * new project does not install them on every run. They are published from the
 * larakube-builder repository (its images.json lists them); a version is listed here once its
 * image exists. Callers fall back to the plain base image when one cannot be pulled.
 */
final class BuilderImage
{
    public const REGISTRY = Framework::BUILDER_REGISTRY;

    /** PHP versions that have a builder image. Scaffolding offers 8.3 and newer. */
    public const PHP_VERSIONS = ['8.6', '8.5', '8.4', '8.3'];

    public const PYTHON_VERSIONS = ['3.12'];

    public const GO_VERSIONS = ['1.27'];

    public const RUST_VERSIONS = ['1.100'];

    /** Pinned Laravel CLI release used by scaffolding fallback installs. */
    public const LARAVEL_CLI_VERSION = 'v0.5.5';

    /** Named volume that keeps package downloads between scaffolding runs. */
    public const CACHE_VOLUME = 'larakube-scaffold-cache';

    /** Named volume for the Cargo registry (Rust keeps it under CARGO_HOME, next to its own binaries). */
    public const CARGO_CACHE_VOLUME = 'larakube-scaffold-cargo';

    /** Named volume for what Cargo compiles, instead of each app's own target folder, so the next app reuses it. */
    public const CARGO_BUILD_VOLUME = 'larakube-scaffold-cargo-build';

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

    /** The Go builder (Go toolchain, Node, Laravel CLI) for a Go version, or null when none is published. */
    public static function go(string $version): ?string
    {
        return in_array($version, self::GO_VERSIONS, true) ? self::REGISTRY.'/go:'.$version : null;
    }

    /** The Rust builder (Rust toolchain, Node, Laravel CLI) for a Rust version, or null when none is published. */
    public static function rust(string $version): ?string
    {
        return in_array($version, self::RUST_VERSIONS, true) ? self::REGISTRY.'/rust:'.$version : null;
    }

    /**
     * What runs inside the container. A builder image already has the Laravel CLI on the PATH.
     * The plain base image downloads the pinned Laravel CLI binary (checksum-verified) instead.
     *
     * The Laravel CLI publishes aarch64-unknown-linux-gnu but no
     * aarch64-unknown-linux-musl asset. On Alpine arm64 we install gcompat so the gnu binary
     * runs. If a future Laravel CLI release adds aarch64-unknown-linux-musl, prefer it on
     * Alpine and drop the gcompat workaround (here and in larakube-builder php/Dockerfile).
     *
     * @param  'php'|'go'|'rust'  $language
     */
    public static function laravelNewScript(bool $prebuilt, string $appName, string $flags, string $language = 'php'): string
    {
        $langFlag = match ($language) {
            'go' => '--go',
            'rust' => '--rust',
            default => '--php',
        };
        $new = trim("laravel new {$appName} {$langFlag} {$flags}");

        if ($prebuilt) {
            return $new;
        }

        $version = self::LARAVEL_CLI_VERSION;
        $base = "https://github.com/laravel/cli-releases/releases/download/{$version}";

        return implode(' && ', [
            'set -eu',
            'arch=$(uname -m)',
            'case "$arch" in x86_64|amd64) target=x86_64-unknown-linux-musl ;; aarch64|arm64) target=aarch64-unknown-linux-gnu ;; *) echo "Unsupported architecture: $arch" >&2; exit 1 ;; esac',
            'if [ "$target" = "aarch64-unknown-linux-gnu" ] && command -v apk >/dev/null 2>&1; then apk add --no-cache gcompat >/dev/null; fi',
            'artifact=laravel-cli-${target}.tar.xz',
            "url={$base}/\${artifact}",
            "sum_url={$base}/sha256.sum",
            'tmp=$(mktemp -d)',
            'curl -fsSL "$url" -o "$tmp/$artifact"',
            'curl -fsSL "$sum_url" -o "$tmp/sha256.sum"',
            '(cd "$tmp" && grep " \*$artifact\$" sha256.sum | sha256sum -c -)',
            'tar -xJf "$tmp/$artifact" -C "$tmp"',
            'bin=$(find "$tmp" -type f -name laravel | head -n1)',
            'install -m 0755 "$bin" /usr/local/bin/laravel',
            'rm -rf "$tmp"',
            $new,
        ]);
    }

    /**
     * Container arguments that point Composer, npm, Yarn, Bun and Go at a named volume, so a
     * retried or second `larakube new` reuses what the first one downloaded. Rust gets the
     * Cargo registry mounted in place, because moving CARGO_HOME would hide the toolchain.
     *
     * @param  'php'|'go'|'rust'  $language
     */
    public static function cacheArguments(string $language = 'php'): string
    {
        $root = '/larakube-cache';
        $arguments = [
            '-v '.self::CACHE_VOLUME.':'.$root,
            "-e COMPOSER_CACHE_DIR={$root}/composer",
            "-e npm_config_cache={$root}/npm",
            "-e YARN_CACHE_FOLDER={$root}/yarn",
            "-e BUN_INSTALL_CACHE_DIR={$root}/bun",
            "-e GOMODCACHE={$root}/go/mod",
            "-e GOCACHE={$root}/go/build",
        ];

        if ($language === 'rust') {
            $arguments[] = '-v '.self::CARGO_CACHE_VOLUME.':/usr/local/cargo/registry';
            $arguments[] = '-v '.self::CARGO_BUILD_VOLUME.':/usr/local/cargo/build';
            $arguments[] = '-e CARGO_BUILD_BUILD_DIR=/usr/local/cargo/build/laravel-rust';
        }

        return implode(' ', $arguments);
    }

    /** Why a pull failed, as the one line worth showing: the last thing the container engine said on stderr. */
    public static function pullFailure(string $errorOutput): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $errorOutput)), fn (string $line): bool => $line !== ''));

        return $lines === [] ? 'no reason was given' : (string) end($lines);
    }
}
