<?php

/**
 * Laravel PHP, Statamic and WordPress are read from larakube/frameworks (ADR 0061): the enum answers with their
 * definitions, and Dockerfile.php is rendered from the package's template.
 */

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\WorkspaceRuntime;
use App\Services\Images\PhpDockerfile;
use Spatie\TemporaryDirectory\TemporaryDirectory;

test('Laravel and Statamic answer from their definitions in the package', function (): void {
    expect(AppFramework::LARAVEL->definition())->not->toBeNull()
        ->and(AppFramework::STATAMIC->definition())->not->toBeNull()
        ->and(AppFramework::LARAVEL->getLabel())->toBe('Laravel')
        ->and(AppFramework::LARAVEL->scaffoldCommand())->toBe('new')
        ->and(AppFramework::LARAVEL->scaffoldArgs())->toBe(['--php', '--fast'])
        ->and(AppFramework::STATAMIC->scaffoldCommand())->toBe('statamic:new')
        ->and(AppFramework::STATAMIC->scaffoldArgs())->toBe(['--fast'])
        ->and(AppFramework::STATAMIC->category())->toBe('cms')
        ->and(AppFramework::LARAVEL->isLaravelCliFramework())->toBeTrue()
        ->and(AppFramework::STATAMIC->isLaravelCliFramework())->toBeFalse();

    foreach ([AppFramework::LARAVEL, AppFramework::STATAMIC] as $framework) {
        expect($framework->isLaravelApp())->toBeTrue()
            ->and($framework->joinsCommons())->toBeTrue()
            ->and($framework->isDeployable())->toBeTrue()
            ->and($framework->isBeta())->toBeFalse()
            ->and($framework->isHidden())->toBeFalse()
            ->and($framework->consoleCommand('about'))->toBe('php artisan about')
            ->and($framework->proxyCommand())->toBe('php artisan')
            ->and($framework->postEnvSetupCommand())->toBe('php artisan key:generate --no-interaction')
            ->and($framework->healthProbePath())->toBe('/up')
            ->and($framework->containerPort())->toBe(80)
            ->and($framework->devCommand())->toBe('composer run dev')
            ->and($framework->workspaceRuntime())->toBe(WorkspaceRuntime::PHP)
            ->and($framework->publicEnvPrefixes())->toBe(['VITE_'])
            ->and($framework->supportedDatabaseDrivers())->toBe([DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL, DatabaseDriver::MARIADB, DatabaseDriver::SQLITE])
            ->and($framework->supportedCacheDrivers())->toBe([CacheDriver::REDIS, CacheDriver::MEMCACHED, CacheDriver::DATABASE])
            ->and($framework->migrateCommand(false))->toBeNull()
            ->and($framework->developmentImage())->toBeNull()
            // Queue workers and the scheduler come from the app's own features, not the server-app engine.
            ->and($framework->runsQueueWorkers())->toBeFalse()
            ->and($framework->usesNpm())->toBeFalse();
    }

    expect(AppFramework::STATAMIC->getPhpExtensions())->toBe(['gd', 'exif'])
        ->and(AppFramework::LARAVEL->getPhpExtensions())->toBeEmpty();
});

test('a project folder is told apart as Laravel, Statamic or WordPress', function (): void {
    $directory = TemporaryDirectory::make();
    $path = $directory->path();

    file_put_contents("{$path}/composer.json", '{"require": {"laravel/framework": "^12.0"}}');
    expect(AppFramework::detect($path))->toBeNull();

    touch("{$path}/artisan");
    expect(AppFramework::detect($path))->toBe(AppFramework::LARAVEL);

    file_put_contents("{$path}/composer.json", '{"require": {"laravel/framework": "^12.0", "statamic/cms": "^5.0"}}');
    expect(AppFramework::detect($path))->toBe(AppFramework::STATAMIC);

    unlink("{$path}/artisan");
    file_put_contents("{$path}/composer.json", '{"require": {"roots/bedrock": "^1.0"}}');
    expect(AppFramework::detect($path))->toBe(AppFramework::WORDPRESS);

    $directory->delete();
});

test('Dockerfile.php is rendered from the package for every PHP framework', function (array $overrides, array $has, array $lacks): void {
    $dockerfile = PhpDockerfile::render(ConfigData::from(['name' => 'docktest', 'serverVariation' => 'frankenphp', 'phpVersion' => '8.4', 'os' => 'alpine', ...$overrides]));

    expect(view()->exists('docker.php'))->toBeFalse();

    foreach ($has as $text) {
        expect($dockerfile)->toContain($text);
    }

    foreach ($lacks as $text) {
        expect($dockerfile)->not->toContain($text);
    }
})->with([
    'a project that names no framework' => [[], ['serversideup/php:8.4-frankenphp-alpine AS base', 'FROM base AS assets', 'apk add --no-cache nodejs npm'], ['install-php-extensions', '{{--']],
    'Statamic' => [['framework' => 'statamic'], ['RUN install-php-extensions gd exif', 'FROM base AS assets'], []],
    'WordPress' => [['framework' => 'wordpress', 'serverVariation' => 'fpm-nginx'], ['mkdir -p web/app/uploads'], ['FROM base AS assets']],
    'a Debian image' => [['os' => 'debian'], ['apt-get update && apt-get install -y --no-install-recommends nodejs npm && rm -rf'], ['&amp;']],
]);

test('WordPress answers from its definition in the package', function (): void {
    $wordpress = AppFramework::WORDPRESS;

    expect($wordpress->definition())->not->toBeNull()
        ->and($wordpress->getLabel())->toBe('WordPress (Bedrock)')
        ->and($wordpress->category())->toBe('cms')
        ->and($wordpress->tech())->toBe('PHP')
        ->and($wordpress->scaffoldCommand())->toBe('wordpress:new')
        ->and($wordpress->isHidden())->toBeTrue()
        ->and($wordpress->isPhp())->toBeTrue()
        ->and($wordpress->isLaravelApp())->toBeFalse()
        ->and($wordpress->joinsCommons())->toBeTrue()
        ->and($wordpress->isDeployable())->toBeTrue()
        ->and($wordpress->supportedDatabaseDrivers())->toBe([DatabaseDriver::MYSQL, DatabaseDriver::MARIADB])
        ->and($wordpress->supportedCacheDrivers())->toBe([CacheDriver::REDIS, CacheDriver::MEMCACHED])
        ->and($wordpress->healthProbePath())->toBe('/wp/wp-includes/version.php')
        ->and($wordpress->proxyCommand())->toBe('wp')
        ->and($wordpress->devCommand())->toBe('php -S 0.0.0.0:8000 -t web')
        ->and($wordpress->workspaceRuntime())->toBe(WorkspaceRuntime::PHP)
        ->and($wordpress->dockerfileView())->toBe(AppFramework::LARAVEL->dockerfileView());
});

test('only PHP frameworks from the package count as PHP', function (): void {
    expect(AppFramework::LARAVEL->isPhp())->toBeTrue()
        ->and(AppFramework::STATAMIC->isPhp())->toBeTrue()
        ->and(AppFramework::LARAVEL_GO->isPhp())->toBeFalse()
        ->and(AppFramework::LARAVEL_RUST->isPhp())->toBeFalse()
        ->and(AppFramework::NEXTJS->isPhp())->toBeFalse();
});
