<?php

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use App\Support\EnvKeyClass;
use App\Support\EnvKeyClassifier;

function envKeyClassifierConfig(
    ?AppFramework $framework = AppFramework::LARAVEL,
    array $environments = ['local' => [], 'production' => []],
    ?DatabaseDriver $database = null,
    array $features = [],
): ConfigData {
    $config = ConfigData::from([
        'name' => 'classifier-test',
        'framework' => $framework?->value,
        'environments' => $environments,
    ]);

    if ($database !== null) {
        $config->setDatabase($database);
    }

    foreach ($features as $feature) {
        $config->addFeature($feature);
    }

    return $config;
}

test('component secrets and public vars are classified as managed with accurate secret/build flags', function (): void {
    $config = envKeyClassifierConfig(database: DatabaseDriver::POSTGRESQL);
    $classifier = new EnvKeyClassifier($config, 'production');

    $dbPassword = $classifier->classify('DB_PASSWORD', 'secret');
    $appUrl = $classifier->classify('APP_URL', 'https://app.example.com');

    expect($dbPassword)->toBeInstanceOf(EnvKeyClass::class)
        ->and($dbPassword->managed)->toBeTrue()
        ->and($dbPassword->secret)->toBeTrue()
        ->and($dbPassword->build)->toBeFalse()
        ->and($dbPassword->reason)->toBe('component-secret')
        ->and($appUrl->managed)->toBeTrue()
        ->and($appUrl->secret)->toBeFalse()
        ->and($appUrl->build)->toBeFalse()
        ->and($appUrl->reason)->toBe('component-public');
});

test('plex-managed keys are marked managed with reason plex-managed', function (): void {
    $config = envKeyClassifierConfig(
        environments: [
            'local' => [],
            'staging' => ['plex' => ['postgres']],
        ],
        database: DatabaseDriver::POSTGRESQL,
    );
    $classifier = new EnvKeyClassifier($config, 'staging');

    $dbHost = $classifier->classify('DB_HOST', 'postgres.larakube-plex.svc.cluster.local');
    $dbPassword = $classifier->classify('DB_PASSWORD', 'rotated-secret');

    expect($dbHost->managed)->toBeTrue()
        ->and($dbHost->secret)->toBeFalse()
        ->and($dbHost->build)->toBeFalse()
        ->and($dbHost->reason)->toBe('plex-managed')
        ->and($dbPassword->managed)->toBeTrue()
        ->and($dbPassword->secret)->toBeTrue()
        ->and($dbPassword->build)->toBeFalse()
        ->and($dbPassword->reason)->toBe('plex-managed')
        ->and($classifier->isPlexManaged('DB_HOST'))->toBeTrue()
        ->and($classifier->isPlexManaged('DB_PASSWORD'))->toBeTrue()
        ->and($classifier->isPlexManaged('APP_NAME'))->toBeFalse();
});

test('every secret name pattern is matched case-insensitively', function (): void {
    $classifier = new EnvKeyClassifier(envKeyClassifierConfig(), 'production');

    $cases = [
        'DB_PASS' => 'name:PASS',
        'STRIPE_SECRET' => 'name:SECRET',
        'AIRTABLE_API_KEY' => 'name:KEY',
        'GITHUB_TOKEN' => 'name:TOKEN',
        'RSA_PRIVATE_PEM' => 'name:PRIVATE',
        'LARAKUBE_GOOGLE_PLATFORM_CREDENTIALS' => 'name:CREDENTIAL',
        'SENTRY_DSN' => 'name:DSN',
        'my_api_token' => 'name:TOKEN',
    ];

    foreach ($cases as $key => $expectedReason) {
        $result = $classifier->classify($key, 'some-value');

        expect($result->managed)->toBeFalse()
            ->and($result->secret)->toBeTrue()
            ->and($result->build)->toBeFalse()
            ->and($result->reason)->toBe($expectedReason);
    }
});

test('embedded credentials in values mark non-secret-named keys as secret', function (): void {
    $classifier = new EnvKeyClassifier(envKeyClassifierConfig(), 'production');

    $dbUrl = $classifier->classify('DATABASE_URL', 'postgres://u:p@h/db');
    $redisUrl = $classifier->classify('REDIS_URL', 'redis://redis:6379');
    $pem = $classifier->classify('SIGNING_CERT', "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----");
    $sa = $classifier->classify('SIGNER', '{"type":"service_account","private_key":"-----BEGIN PRIVATE KEY-----"}');

    expect($dbUrl->secret)->toBeTrue()
        ->and($dbUrl->build)->toBeFalse()
        ->and($dbUrl->reason)->toBe('value:url-credentials')
        ->and($redisUrl->secret)->toBeFalse()
        ->and($redisUrl->reason)->toBe('default')
        ->and($pem->secret)->toBeTrue()
        ->and($pem->build)->toBeFalse()
        ->and($pem->reason)->toBe('value:pem')
        ->and($sa->secret)->toBeTrue()
        ->and($sa->build)->toBeFalse()
        ->and($sa->reason)->toBe('value:service-account');
});

test('browser build-prefix keys on server frameworks are build-time even if named with KEY', function (): void {
    $config = envKeyClassifierConfig(features: [LaravelFeature::REVERB]);
    $classifier = new EnvKeyClassifier($config, 'production');

    $viteAppName = $classifier->classify('VITE_APP_NAME', 'My App');
    $viteReverbKey = $classifier->classify('VITE_REVERB_APP_KEY', 'larakubekey');
    $viteWithCreds = $classifier->classify('VITE_LEAK', 'postgres://u:p@h/db');

    expect($viteAppName->secret)->toBeFalse()
        ->and($viteAppName->build)->toBeTrue()
        ->and($viteAppName->reason)->toBe('framework-prefix:VITE_')
        ->and($viteReverbKey->managed)->toBeTrue()
        ->and($viteReverbKey->secret)->toBeFalse()
        ->and($viteReverbKey->build)->toBeTrue()
        ->and($viteReverbKey->reason)->toBe('framework-prefix:VITE_')
        ->and($viteWithCreds->secret)->toBeTrue()
        ->and($viteWithCreds->build)->toBeFalse()
        ->and($viteWithCreds->reason)->toBe('value:url-credentials');
});

test('classifyAll promotes referenced non-secret keys to build-time and never promotes secrets', function (): void {
    $classifier = new EnvKeyClassifier(envKeyClassifierConfig(database: DatabaseDriver::POSTGRESQL), 'production');

    $classified = $classifier->classifyAll([
        'APP_NAME' => 'LaraKube App',
        'VITE_APP_NAME' => '${APP_NAME}',
        'DB_PASSWORD' => 'super-secret',
        'VITE_X' => '${DB_PASSWORD}',
        'CUSTOM_FLAG' => 'true',
    ]);

    expect($classified['VITE_APP_NAME']->build)->toBeTrue()
        ->and($classified['VITE_APP_NAME']->reason)->toBe('framework-prefix:VITE_')
        ->and($classified['APP_NAME']->build)->toBeTrue()
        ->and($classified['APP_NAME']->secret)->toBeFalse()
        ->and($classified['APP_NAME']->reason)->toBe('reference-of:VITE_APP_NAME')
        ->and($classified['DB_PASSWORD']->secret)->toBeTrue()
        ->and($classified['DB_PASSWORD']->build)->toBeFalse()
        ->and($classified['CUSTOM_FLAG']->build)->toBeFalse()
        ->and($classified['CUSTOM_FLAG']->reason)->toBe('default');
});

test('static SPAs mark every key as non-secret and build-time with framework-prefix or static-spa reasons', function (): void {
    $docsClassifier = new EnvKeyClassifier(envKeyClassifierConfig(framework: AppFramework::DOCUSAURUS), 'production');
    $astroClassifier = new EnvKeyClassifier(envKeyClassifierConfig(framework: AppFramework::ASTRO), 'production');

    $algoliaId = $docsClassifier->classify('ALGOLIA_APP_ID', 'L42693MTAB');
    $algoliaKey = $docsClassifier->classify('ALGOLIA_API_KEY', 'search-only-key');
    $astroPublic = $astroClassifier->classify('PUBLIC_POCKETBASE_URL', 'https://data.example.com');
    $astroOther = $astroClassifier->classify('VITE_IGNORED', '1');

    expect($algoliaId->secret)->toBeFalse()
        ->and($algoliaId->build)->toBeTrue()
        ->and($algoliaId->reason)->toBe('static-spa')
        ->and($algoliaKey->secret)->toBeFalse()
        ->and($algoliaKey->build)->toBeTrue()
        ->and($algoliaKey->reason)->toBe('static-spa')
        ->and($astroPublic->secret)->toBeFalse()
        ->and($astroPublic->build)->toBeTrue()
        ->and($astroPublic->reason)->toBe('framework-prefix:PUBLIC_')
        ->and($astroOther->secret)->toBeFalse()
        ->and($astroOther->build)->toBeTrue()
        ->and($astroOther->reason)->toBe('static-spa');
});

test('allFrameworkBuildPrefixes derives unique prefixes from AppFramework without stray ASTRO_', function (): void {
    expect(EnvKeyClassifier::allFrameworkBuildPrefixes())
        ->toBe(['VITE_', 'NEXT_PUBLIC_', 'PUBLIC_'])
        ->not->toContain('ASTRO_');
});

test('matrix: every AppFramework classifies its prefixes as build and server frameworks keep *_SECRET non-build', function (): void {
    foreach (AppFramework::cases() as $framework) {
        $config = envKeyClassifierConfig(framework: $framework);
        $classifier = new EnvKeyClassifier($config, 'production');

        foreach ($framework->publicEnvPrefixes() as $prefix) {
            $prefixed = $classifier->classify("{$prefix}API_URL", 'https://api.example.com');

            expect($prefixed->build)->toBeTrue()
                ->and($prefixed->secret)->toBeFalse()
                ->and($prefixed->reason)->toBe("framework-prefix:{$prefix}");
        }

        $appSecret = $classifier->classify('APP_SECRET', 'secret-value');

        if ($framework->isStaticSpa()) {
            expect($appSecret->secret)->toBeFalse()
                ->and($appSecret->build)->toBeTrue()
                ->and($appSecret->reason)->toBe('static-spa');

            $overriddenSecret = envKeyClassifierConfig(framework: $framework);
            $overriddenSecret->setEnvKeyOverride('CI_SECRET', secret: true);
            $overriddenResult = (new EnvKeyClassifier($overriddenSecret, 'production'))->classify('CI_SECRET', 'shh');

            expect($overriddenResult->secret)->toBeTrue()
                ->and($overriddenResult->build)->toBeFalse();
        } else {
            expect($appSecret->secret)->toBeTrue()
                ->and($appSecret->build)->toBeFalse()
                ->and($appSecret->reason)->toBe('name:SECRET');

            $managedKeys = array_unique([
                ...array_keys($config->getAllPublicEnvironmentVariables('production')),
                ...array_keys($config->getAllSecretEnvironmentVariables('production')),
            ]);

            foreach ($managedKeys as $managedKey) {
                $classifiedManaged = $classifier->classify($managedKey);
                expect($classifiedManaged->managed)->toBeTrue();
            }

            $supportedDbs = array_values(array_filter(
                $framework->supportedDatabaseDrivers(),
                fn (DatabaseDriver $db): bool => $db !== DatabaseDriver::SQLITE,
            ));

            if ($supportedDbs !== []) {
                $db = $supportedDbs[0];
                $plexConfig = envKeyClassifierConfig(
                    framework: $framework,
                    environments: ['local' => [], 'production' => ['plex' => [$db->value]]],
                    database: $db,
                );
                $plexClassifier = new EnvKeyClassifier($plexConfig, 'production');

                foreach ($plexConfig->getPlexManagedKeys('production') as $plexKey) {
                    expect($plexClassifier->classify($plexKey)->managed)->toBeTrue()
                        ->and($plexClassifier->classify($plexKey)->reason)->toBe('plex-managed');
                }
            }
        }
    }
});

test('project envKeys overrides take precedence over automatic classification rules', function (): void {
    $config = envKeyClassifierConfig(database: DatabaseDriver::POSTGRESQL);
    $config->setEnvKeyOverride('CUSTOM_WEBHOOK_URL', secret: true);
    $config->setEnvKeyOverride('ALGOLIA_API_KEY', secret: false, build: true);
    $config->setEnvKeyOverride('APP_NAME', build: false);

    $classifier = new EnvKeyClassifier($config, 'production');

    $classified = $classifier->classifyAll([
        'CUSTOM_WEBHOOK_URL' => 'https://hooks.example.com/abc',
        'ALGOLIA_API_KEY' => 'search-only-key',
        'APP_NAME' => 'My App',
        'VITE_APP_NAME' => '${APP_NAME}',
    ]);

    expect($classified['CUSTOM_WEBHOOK_URL']->secret)->toBeTrue()
        ->and($classified['CUSTOM_WEBHOOK_URL']->build)->toBeFalse()
        ->and($classified['CUSTOM_WEBHOOK_URL']->reason)->toBe('override')
        ->and($classified['ALGOLIA_API_KEY']->secret)->toBeFalse()
        ->and($classified['ALGOLIA_API_KEY']->build)->toBeTrue()
        ->and($classified['ALGOLIA_API_KEY']->reason)->toBe('override')
        ->and($classified['APP_NAME']->build)->toBeFalse()
        ->and($classified['APP_NAME']->reason)->toBe('override');
});

test('static SPAs honor explicit envKeys overrides', function (): void {
    $config = envKeyClassifierConfig(framework: AppFramework::ASTRO);
    $config->setEnvKeyOverride('LOCAL_ONLY_FLAG', build: false);
    $config->setEnvKeyOverride('CI_SECRET', secret: true);

    $classifier = new EnvKeyClassifier($config, 'production');

    $runtimeOnly = $classifier->classify('LOCAL_ONLY_FLAG', '1');
    $secret = $classifier->classify('CI_SECRET', 'shh');

    expect($runtimeOnly->build)->toBeFalse()
        ->and($runtimeOnly->secret)->toBeFalse()
        ->and($runtimeOnly->reason)->toBe('override')
        ->and($secret->secret)->toBeTrue()
        ->and($secret->build)->toBeFalse()
        ->and($secret->reason)->toBe('override');
});
