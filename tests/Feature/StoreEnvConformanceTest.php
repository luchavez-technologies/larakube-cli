<?php

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Services\Onboarding\AppPackage;
use LaraKube\AppSchema\Env\StoreEnv;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/**
 * app-schema's StoreEnv describes what this CLI's packaging does to a store app's env keys, so
 * LaraKube Cloud can draw its store form without running the CLI (ADR 0042, amendment "Shared store
 * rules"). Every combination the store accepts must get the same answer from both.
 */

/** @return array<string, string> every key any part of a store package could touch, and some that are the publisher's */
function storeEnvConformanceExample(ConfigData $config): array
{
    $keys = [];
    foreach (['publish', 'production', 'local'] as $environment) {
        $keys += $config->getAllPublicEnvironmentVariables($environment) + $config->getAllSecretEnvironmentVariables($environment) + array_fill_keys($config->getPlexManagedKeys($environment), '');
    }
    $table = [...StoreEnv::ALWAYS, ...StoreEnv::REDIS, ...StoreEnv::STORAGE, ...array_merge(...array_values(StoreEnv::DATABASE))];
    foreach (StoreEnv::FRAMEWORKS as $framework) {
        $table = [...$table, ...array_keys($framework['forced']), ...array_keys($framework['suggested']), ...$framework['secret']];
    }
    $example = array_map(fn (mixed $value): string => (string) $value, $keys) + array_fill_keys($table, 'x');

    return $example + [
        'LOG_STACK' => 'single', 'SESSION_LIFETIME' => '120', 'REDIS_HOST' => '127.0.0.1', 'DB_HOST' => '127.0.0.1', 'BROADCAST_CONNECTION' => 'log',
        'SITE_TITLE' => 'Hello', 'FOOTER' => '', 'STRIPE_SECRET' => 'sk_test', 'GITHUB_TOKEN' => '', 'VITE_PUSHER_APP_KEY' => 'abc',
        'UPSTREAM_URL' => 'https://user:pw@example.com', 'PLAIN_URL' => 'https://example.com', 'BRAND' => 'Acme', 'PUBLIC_KEY_ID' => 'k1',
    ];
}

it('agrees with app-schema on every store app', function (string $framework, ?string $database, array $cache, ?string $storage): void {
    $blueprint = array_filter([
        'name' => 'conformance',
        'framework' => $framework,
        'database' => $database,
        ...$cache,
        'objectStorage' => $storage,
        'envKeys' => ['BRAND' => ['secret' => true], 'PUBLIC_KEY_ID' => ['secret' => false]],
        'environments' => ['local' => [], 'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/app']]],
    ], fn (mixed $value): bool => $value !== null);
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($folder->path(ConfigData::CONFIG_FILE), json_encode($blueprint, JSON_THROW_ON_ERROR));
    $config = ConfigData::loadFromFile($folder->path());
    $example = storeEnvConformanceExample($config);

    $cli = [];
    foreach (AppPackage::envDefaults($config, $example) as $row) {
        $managed = $row['went_to'] === 'managed';
        $cli[$row['key']] = [
            'key' => $row['key'],
            'set_by_larakube' => $managed,
            'by_default' => $managed ? null : $row['went_to'],
            'secret' => $row['reason'] === 'secret-needs-a-choice',
            'suggested' => $row['value'] ?? null,
        ];
    }
    $shared = collect(StoreEnv::plan($blueprint, $example))->keyBy('key')->all();

    expect($shared)->toEqual($cli);
})->with(function (): array {
    $cases = [];
    foreach (array_keys(StoreEnv::FRAMEWORKS) as $framework) {
        foreach ([null, 'sqlite', 'postgres', 'mysql', 'mariadb'] as $database) {
            foreach (['none' => [], 'redis cache' => ['cacheDriver' => 'redis'], 'redis queue' => ['cacheDriver' => 'database', 'queueDriver' => 'redis'], 'database cache' => ['cacheDriver' => 'database']] as $cacheLabel => $cache) {
                foreach ([null, 'seaweedfs', 'garage'] as $storage) {
                    $cases["{$framework}, ".($database ?? 'no database').", {$cacheLabel}, ".($storage ?? 'no storage')] = [$framework, $database, $cache, $storage];
                }
            }
        }
    }

    return $cases;
});

it('covers exactly the frameworks the store packages', function (): void {
    expect(array_keys(StoreEnv::FRAMEWORKS))->toEqualCanonicalizing(array_map(fn (AppFramework $framework): string => $framework->value, AppPackage::FRAMEWORKS));
});

it('has the same build prefixes as the frameworks themselves', function (): void {
    foreach (AppPackage::FRAMEWORKS as $framework) {
        expect(StoreEnv::framework($framework->value)['build_prefixes'])->toBe($framework->publicEnvPrefixes());
    }
});
