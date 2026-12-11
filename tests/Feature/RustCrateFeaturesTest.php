<?php

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Services\Scaffolding\RustCrateFeatures;

function rustCrateFeaturesSkeleton(string $dependency): string
{
    return "[package]\nname = \"demo\"\n\n[dependencies]\n{$dependency}\nserde = \"1\"\n";
}

test('the blueprint decides the Laravel Rust crate features', function (): void {
    $config = new ConfigData(name: 'demo', framework: AppFramework::LARAVEL_RUST);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    expect(RustCrateFeatures::required($config))->toBe(['database-postgres']);

    $config->chooseBackend('cache', CacheDriver::REDIS);
    $config->setObjectStorage(StorageDriver::SEAWEEDFS);
    expect(RustCrateFeatures::required($config))->toBe(['database-postgres', 'redis', 's3']);
});

test('features are added to the skeleton dependency and kept', function (): void {
    $toml = rustCrateFeaturesSkeleton('laravel-rust = { version = "0.3", features = ["database-postgres", "redis", "sqs"] }');

    $updated = RustCrateFeatures::enable($toml, ['database-postgres', 's3']);

    expect($updated)->toContain('laravel-rust = { version = "0.3", features = ["database-postgres", "redis", "sqs", "s3"] }')
        ->toContain('serde = "1"')
        ->and(RustCrateFeatures::enable($updated, ['s3']))->toBe($updated);
});

test('a dependency without features, or written as a plain version, gains them', function (): void {
    expect(RustCrateFeatures::enable(rustCrateFeaturesSkeleton('laravel-rust = { version = "0.3" }'), ['s3']))
        ->toContain('laravel-rust = { version = "0.3", features = ["s3"] }')
        ->and(RustCrateFeatures::enable(rustCrateFeaturesSkeleton('laravel-rust = "0.3"'), ['s3']))
        ->toContain('laravel-rust = { version = "0.3", features = ["s3"] }');
});

test('a dependency it cannot edit safely is left alone', function (): void {
    $toml = "[dependencies.laravel-rust]\nversion = \"0.3\"\n";

    expect(RustCrateFeatures::enable($toml, ['s3']))->toBeNull()
        ->and(RustCrateFeatures::enable(rustCrateFeaturesSkeleton('serde = "1"'), ['s3']))->toBeNull();
});
