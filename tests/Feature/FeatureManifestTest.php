<?php

use App\Data\ConfigData;
use App\Enums\DatabaseDriver;
use App\Enums\FrontendStack;
use App\Enums\LaravelFeature;
use App\Enums\PackageManager;
use App\Enums\ServerVariation;

test('Feature: Kitchen Sink (Queues + Scheduler + Reverb + MCP + Boost)', function (): void {
    $config = new ConfigData(name: 'kitchen-sink');
    $config->setServerVariation(ServerVariation::FPM_NGINX);
    $config->setDatabase(DatabaseDriver::SQLITE);
    $config->addFeature(
        LaravelFeature::QUEUES,
        LaravelFeature::TASK_SCHEDULING,
        LaravelFeature::REVERB,
        LaravelFeature::MCP,
        LaravelFeature::BOOST,
    );
    expect(generateManifests($config))->toMatchSnapshot();
});

test('Feature: Horizon (Auto-resolves Redis)', function (): void {
    $config = new ConfigData(name: 'horizon-auto-redis');
    $config->setServerVariation(ServerVariation::FPM_NGINX);
    $config->setDatabase(DatabaseDriver::SQLITE);
    $config->addFeature(LaravelFeature::HORIZON);

    $manifests = generateManifests($config);
    expect($manifests)->toContain('--- FILE: base/redis-deployment.yaml ---')
        ->toMatchSnapshot();
});

test('Feature: Octane + Postgres (Auto-resolves FrankenPHP)', function (): void {
    $config = new ConfigData(name: 'octane-auto-franken');
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->addFeature(LaravelFeature::OCTANE);

    $manifests = generateManifests($config);
    expect($manifests)->toMatchSnapshot();
});

test('Feature: SSR (Inertia Server-Side Rendering)', function (): void {
    $config = new ConfigData(name: 'ssr-test');
    $config->setServerVariation(ServerVariation::FRANKENPHP);
    $config->setDatabase(DatabaseDriver::SQLITE);
    $config->setFrontend(FrontendStack::REACT);
    $config->setPackageManager(PackageManager::NPM);
    $config->addFeature(LaravelFeature::SSR);

    $manifests = generateManifests($config);

    // SSR pod is production-only — must land in overlays/production, NEVER in base.
    expect($manifests)->toContain('--- FILE: overlays/production/ssr-deployment.yaml ---')
        ->and($manifests)->not->toContain('--- FILE: base/ssr-deployment.yaml ---')
        ->and($manifests)->toContain('node-ssr')
        ->and($manifests)->toContain('containerPort: 13714')
        ->and($manifests)->toContain('imagePullPolicy: Always')
        ->and($manifests)->toMatchSnapshot();
});

test('cloud workloads keep bootstrap/cache in the image, so a new package is loaded on the next deploy', function (): void {
    $config = new ConfigData(name: 'bootstrap-cache');
    $config->setServerVariation(ServerVariation::FPM_NGINX);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->addFeature(LaravelFeature::HORIZON, LaravelFeature::TASK_SCHEDULING, LaravelFeature::REVERB, LaravelFeature::QUEUES);

    $files = [];
    foreach (preg_split('/^--- FILE: (.+) ---$/m', generateManifests($config), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $i => $part) {
        $i % 2 === 0 ? $name = trim($part) : $files[$name] = $part;
    }

    $mounting = array_keys(array_filter($files, fn (string $yaml): bool => str_contains($yaml, 'mountPath: /var/www/html/bootstrap/cache')));

    expect($files)->not->toBeEmpty()
        ->and(array_filter($mounting, fn (string $name): bool => ! str_starts_with($name, 'overlays/local/')))->toBeEmpty();
});

/** @return array<string, string> manifest path => YAML */
function manifestFiles(ConfigData $config): array
{
    $files = [];
    foreach (preg_split('/^--- FILE: (.+) ---$/m', generateManifests($config), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $i => $part) {
        $i % 2 === 0 ? $name = trim($part) : $files[$name] = $part;
    }

    return $files;
}

test('seed-on-deploy seeds from the web pod in cloud environments only', function (): void {
    $config = new ConfigData(name: 'seed-on-deploy');
    $config->setServerVariation(ServerVariation::FPM_NGINX);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->addFeature(LaravelFeature::HORIZON, LaravelFeature::SEED_ON_DEPLOY);

    $files = manifestFiles($config);
    $cloudPatch = $files['overlays/production/deployment-patch.yaml'];
    $webPatch = preg_split('/^---$/m', $cloudPatch)[0];

    expect(substr_count($cloudPatch, 'AUTORUN_LARAVEL_MIGRATION_SEED'))->toBe(1)
        ->and($webPatch)->toContain('name: web')->toContain('AUTORUN_LARAVEL_MIGRATION_SEED')
        ->and(implode("\n", array_filter($files, fn (string $yaml, string $name): bool => ! str_starts_with($name, 'overlays/production/'), ARRAY_FILTER_USE_BOTH)))
        ->not->toContain('AUTORUN_LARAVEL_MIGRATION_SEED');

    $config->removeFeature(LaravelFeature::SEED_ON_DEPLOY);

    expect(generateManifests($config))->not->toContain('AUTORUN_LARAVEL_MIGRATION_SEED');
});

test('every Laravel workload restarts when its secrets or settings change, so a rotated database password is picked up', function (): void {
    $config = new ConfigData(name: 'reloads-on-rotation');
    $config->setServerVariation(ServerVariation::FPM_NGINX);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->addFeature(LaravelFeature::HORIZON, LaravelFeature::REVERB, LaravelFeature::QUEUES);

    $deployments = array_filter(manifestFiles($config), fn (string $yaml, string $name): bool => str_starts_with($name, 'base/')
        && preg_match('/^kind: Deployment$/m', $yaml) === 1
        && str_contains($yaml, 'image: reloads-on-rotation:'), ARRAY_FILTER_USE_BOTH);

    expect(array_keys($deployments))->toContain('base/laravel.yaml', 'base/horizon-deployment.yaml', 'base/reverb-deployment.yaml')
        ->and($deployments)->each->toContain('reloader.stakater.com/auto: "true"');
});

test('the web pod rolls without a gap, except on SQLite where only one pod may open the database', function (DatabaseDriver $database, string $strategy): void {
    $config = new ConfigData(name: 'web-rollout');
    $config->setServerVariation(ServerVariation::FPM_NGINX);
    $config->setDatabase($database);

    expect(manifestFiles($config)['base/laravel.yaml'])->toContain($strategy);
})->with([
    'postgres' => [DatabaseDriver::POSTGRESQL, "type: RollingUpdate\n    rollingUpdate:\n      maxSurge: 1\n      maxUnavailable: 0"],
    'sqlite' => [DatabaseDriver::SQLITE, 'type: Recreate'],
]);
