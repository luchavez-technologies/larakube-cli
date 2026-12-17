<?php

use App\Services\Scaffolding\BuilderImage;

test('a PHP version with a published builder image names it in the registry, and others have none', function (): void {
    expect(BuilderImage::php('8.4'))->toBe('ghcr.io/luchavez-technologies/larakube-builder/php:8.4')
        ->and(BuilderImage::php('8.3'))->not->toBeNull()
        ->and(BuilderImage::php('8.2'))->toBeNull()
        ->and(BuilderImage::php('7.4'))->toBeNull();
});

test('a prebuilt builder only runs the Laravel CLI, a plain image installs the pinned CLI first (checksum-verified)', function (): void {
    $prebuilt = BuilderImage::laravelNewScript(true, 'my-app', '--no-boost');
    $fallback = BuilderImage::laravelNewScript(false, 'my-app', '--no-boost');

    expect($prebuilt)->toBe('laravel new my-app --php --no-boost')
        ->and($fallback)->toContain('https://github.com/laravel/cli-releases/releases/download/'.BuilderImage::LARAVEL_CLI_VERSION.'/sha256.sum')
        ->and($fallback)->toContain('sha256sum -c -')
        ->and($fallback)->toContain('bin=$(find "$tmp" -type f -name laravel | head -n1)')
        ->and($fallback)->toContain('install -m 0755 "$bin" /usr/local/bin/laravel')
        ->and($fallback)->toContain('laravel new my-app --php --no-boost')
        ->and($fallback)->not->toContain('composer global require laravel/installer')
        ->and($fallback)->not->toContain('curl | sh');
});

test('new prefers the builder image and keeps the plain image as the fallback', function (): void {
    $source = (string) file_get_contents(base_path('app/Commands/NewCommand.php'));

    expect($source)->toContain('BuilderImage::php(')
        ->toContain('BuilderImage::laravelNewScript($prebuilt')
        ->toContain('Could not pull the prebuilt builder image');
});

test('Go and Rust scaffolding does not receive the PHP-only no-node flag', function (): void {
    $source = (string) file_get_contents(base_path('app/Commands/NewCommand.php'));
    $start = (int) strpos($source, '// Language-specific scaffolding flags');
    $languageSetup = substr($source, $start, (int) strpos($source, '$interactive = ', $start) - $start);

    expect($languageSetup)->toContain('if ($isPhp)')
        ->toContain("\$extraArgs[] = '--no-node';")
        ->not->toContain('} else {');
});

test('Laravel scaffolding runs from the mounted project directory', function (): void {
    $source = (string) file_get_contents(base_path('app/Commands/NewCommand.php'));

    expect($source)->toContain('-v $baseDir:$workdir --workdir $workdir');
});

test('the Python builder names Django\'s image, and Statamic and Django use their builders with a fallback', function (): void {
    expect(BuilderImage::python('3.12'))->toBe('ghcr.io/luchavez-technologies/larakube-builder/python:3.12')
        ->and(BuilderImage::python('3.9'))->toBeNull();

    $statamic = (string) file_get_contents(base_path('app/Commands/Statamic/StatamicNewCommand.php'));
    $django = (string) file_get_contents(base_path('app/Commands/Django/DjangoNewCommand.php'));

    expect($statamic)->toContain('BuilderImage::php(')->toContain('Could not pull the prebuilt builder image')
        ->and($django)->toContain('BuilderImage::python(')->toContain('pip install --no-cache-dir django && ');
});

test('a failed pull is explained by the last line the container engine printed', function (): void {
    expect(BuilderImage::pullFailure("Trying to pull ghcr.io/x...\nError: initializing source docker://ghcr.io/x: unauthorized\n"))->toBe('Error: initializing source docker://ghcr.io/x: unauthorized')
        ->and(BuilderImage::pullFailure(''))->toBe('no reason was given');
});

test('scaffolding keeps package downloads in a named volume, and only Rust mounts the Cargo registry', function (): void {
    $php = BuilderImage::cacheArguments('php');
    $go = BuilderImage::cacheArguments('go');
    $rust = BuilderImage::cacheArguments('rust');

    expect($php)->toContain('-v larakube-scaffold-cache:/larakube-cache')
        ->toContain('-e COMPOSER_CACHE_DIR=/larakube-cache/composer')
        ->toContain('-e npm_config_cache=/larakube-cache/npm')
        ->not->toContain('/dev/null')
        ->not->toContain('cargo')
        ->and($go)->toContain('-e GOMODCACHE=/larakube-cache/go/mod')
        ->toContain('-e GOCACHE=/larakube-cache/go/build')
        ->and($rust)->toContain('-v larakube-scaffold-cargo:/usr/local/cargo/registry')
        ->toContain('-v larakube-scaffold-cargo-build:/usr/local/cargo/build')
        ->toContain('-e CARGO_BUILD_BUILD_DIR=/usr/local/cargo/build/laravel-rust')
        ->not->toContain('CARGO_HOME');
});

test('new passes the download cache to the builder container', function (): void {
    $source = (string) file_get_contents(base_path('app/Commands/NewCommand.php'));

    expect($source)->toContain('BuilderImage::cacheArguments($language)')
        ->not->toContain('COMPOSER_CACHE_DIR=/dev/null');
});

test('the Statamic and WordPress scaffolders and project Composer runs share the download cache', function (string $file): void {
    $source = (string) file_get_contents(base_path($file));

    expect($source)->toContain('BuilderImage::cacheArguments()')
        ->not->toContain('COMPOSER_CACHE_DIR=/dev/null');
})->with([
    'app/Commands/Statamic/StatamicNewCommand.php',
    'app/Commands/Wordpress/WordpressNewCommand.php',
    'app/Traits/InteractsWithDocker.php',
]);
