<?php

use App\Apps\AppSpec;
use App\Apps\CommonsAllocator;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Services\Databases\DatabaseLogin;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\Kubectl;
use App\Services\Storage\StorageLogin;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function commonsAllocatorSpec(string $requires, string $slug = 'planka'): AppSpec
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($dir->path('manifests/shared.yaml'), "apiVersion: v1\nkind: Service\nmetadata:\n  name: \${name}\n");
    file_put_contents($dir->path('app.yaml'), <<<YAML
schema: 1
name: Example
slug: {$slug}
version: 1.0.0
category: utility
description: Test app
namespace: larakube-shared
images:
  app:
    repository: example/app
    tag: 1.0.0
requires:
{$requires}
manifests:
  - file: manifests/shared.yaml
YAML);

    static $keep = [];
    $keep[] = $dir;

    return AppSpec::fromDirectory($dir->path());
}

/** @param  list<string>  $services  What the Commons offers, or null for no Commons at all. */
function commonsAllocatorFakeCommons(?array $services): void
{
    $commons = $services === null ? '' : (string) json_encode(['services' => array_fill_keys($services, ['enabled' => true])]);

    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: $commons),
        '*' => Process::result(),
    ]);
}

/**
 * @param  list<DatabaseLogin>  $logins  Every login the allocator asked for.
 */
function commonsAllocatorWith(array &$logins, ?LoginResult $result = null): CommonsAllocator
{
    return new CommonsAllocator(ensureLogin: function ($plex, DatabaseLogin $login) use (&$logins, $result): LoginResult {
        $logins[] = $login;

        return $result ?? LoginResult::ok(LoginOwner::CLUSTER);
    });
}

test('a required Postgres gets a login named <slug>_<instance>, delivered to the app credentials Secret', function (): void {
    commonsAllocatorFakeCommons(['postgres', 'redis']);
    $logins = [];

    $bindings = commonsAllocatorWith($logins)->allocate(
        Kubectl::forContext('larakube-test'),
        commonsAllocatorSpec("  postgres:\n    source: commons\n  redis:\n    source: commons"),
        'larakube-shared',
        'tasks-example-com',
        [],
        localCluster: false,
    );

    expect($logins)->toHaveCount(1)
        ->and($logins[0]->driver)->toBe(DatabaseDriver::POSTGRESQL)
        ->and($logins[0]->database)->toBe('planka_tasks_example_com')
        ->and($logins[0]->role)->toBe('planka_tasks_example_com')
        ->and($logins[0]->deliveries[0]->namespace)->toBe('larakube-shared')
        ->and($logins[0]->deliveries[0]->secret)->toBe('planka-credentials-tasks-example-com')
        ->and($logins[0]->deliveries[0]->passwordKey)->toBe('db-password')
        ->and($bindings['postgres'])->toMatchArray(['source' => 'commons', 'database' => 'planka_tasks_example_com', 'user' => 'planka_tasks_example_com'])
        ->and($bindings['redis']['db_index'])->toBeInt();

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'plex-registry') && str_contains((string) $process->command, 'apply'));
});

test('without a Plex Commons a required service stops the install with what to do', function (): void {
    commonsAllocatorFakeCommons(null);
    $logins = [];

    expect(fn () => commonsAllocatorWith($logins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  postgres:\n    source: commons"), 'larakube-shared', 'tasks-example-com', [], false))
        ->toThrow(RuntimeException::class, 'Install Plex Commons on this server first');
});

test('a Commons that lacks a required service names it, and a missing optional one is skipped', function (): void {
    commonsAllocatorFakeCommons(['postgres']);
    $logins = [];

    expect(fn () => commonsAllocatorWith($logins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  redis:\n    source: commons"), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "needs redis on the Plex Commons, which doesn't offer it yet");

    $bindings = commonsAllocatorWith($logins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  redis:\n    source: commons\n    optional: true"), 'larakube-shared', 'x', [], false);

    expect($bindings)->not->toHaveKey('redis');
});

/**
 * @param  list<StorageLogin>  $storageLogins  Every storage key the allocator asked for.
 */
function commonsAllocatorWithStorage(array &$storageLogins, ?LoginResult $result = null): CommonsAllocator
{
    return new CommonsAllocator(
        ensureLogin: fn (): LoginResult => LoginResult::ok(LoginOwner::CLUSTER),
        ensureStorageLogin: function ($plex, StorageLogin $login) use (&$storageLogins, $result): LoginResult {
            $storageLogins[] = $login;

            return $result ?? LoginResult::ok(LoginOwner::CLUSTER);
        },
    );
}

test('S3 gets the app its own bucket and its own key, delivered to its own Secret', function (string $service, StorageDriver $driver): void {
    commonsAllocatorFakeCommons(['postgres', $service]);
    $storageLogins = [];

    $bindings = commonsAllocatorWithStorage($storageLogins)->allocate(
        Kubectl::forContext('larakube-test'),
        commonsAllocatorSpec("  s3:\n    source: commons", 'resume'),
        'larakube-shared',
        'cv-example-com',
        [],
        false,
    );

    expect($storageLogins)->toHaveCount(1)
        ->and($storageLogins[0]->driver)->toBe($driver)
        ->and($storageLogins[0]->bucket)->toBe('resume-storage-cv-example-com')
        ->and($storageLogins[0]->namespace)->toBe('larakube-shared')
        ->and($storageLogins[0]->secret)->toBe('resume-storage-cv-example-com')
        ->and($bindings['s3'])->toMatchArray([
            'source' => 'commons',
            'bucket' => 'resume-storage-cv-example-com',
            'host' => "{$service}.larakube-plex.svc.cluster.local",
            'port' => (string) $driver->port(),
            'internal_url' => "http://{$service}.larakube-plex.svc.cluster.local:{$driver->port()}",
            'credentials_secret' => 'resume-storage-cv-example-com',
        ]);

    Process::assertRan(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'resume-storage-cv-example-com') && str_contains(implode(' ', (array) $process->command), 'exec'));
})->with([
    ['seaweedfs', StorageDriver::SEAWEEDFS],
    ['garage', StorageDriver::GARAGE],
]);

test('a reinstall asks for the same bucket and key, so nothing new is created', function (): void {
    commonsAllocatorFakeCommons(['seaweedfs']);
    $storageLogins = [];
    $allocator = commonsAllocatorWithStorage($storageLogins);
    $spec = commonsAllocatorSpec("  s3:\n    source: commons", 'resume');

    $first = $allocator->allocate(Kubectl::forContext('larakube-test'), $spec, 'larakube-shared', 'cv-example-com', [], false);
    $second = $allocator->allocate(Kubectl::forContext('larakube-test'), $spec, 'larakube-shared', 'cv-example-com', [], false);

    expect($second)->toBe($first)
        ->and($storageLogins[1])->toEqual($storageLogins[0]);
});

test('S3 without object storage on the Commons stops when required and is skipped when optional', function (): void {
    commonsAllocatorFakeCommons(['postgres']);
    $storageLogins = [];

    expect(fn () => commonsAllocatorWithStorage($storageLogins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  s3:\n    source: commons"), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "needs s3 on the Plex Commons, which doesn't offer it yet")
        ->and(commonsAllocatorWithStorage($storageLogins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  s3:\n    source: commons\n    optional: true"), 'larakube-shared', 'x', [], false))->toBeEmpty()
        ->and($storageLogins)->toBeEmpty();
});

test('a storage key that fails stops the install with the failed step and its fix', function (): void {
    commonsAllocatorFakeCommons(['seaweedfs']);
    $storageLogins = [];
    $allocator = commonsAllocatorWithStorage($storageLogins, LoginResult::failed(LoginOwner::CLUSTER, 'owner', 'This Commons SeaweedFS predates per-app keys.', 'larakube plex:init (it keeps existing data), then run this command again.'));

    expect(fn () => $allocator->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  s3:\n    source: commons", 'resume'), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "The storage key for 'resume-storage-x' isn't working (owner): This Commons SeaweedFS predates per-app keys. Fix: larakube plex:init");
});

test('a bucket the Commons cannot create stops the install before any key is made', function (): void {
    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['services' => ['seaweedfs' => ['enabled' => true]]])),
        '*exec*' => Process::result(errorOutput: "weed: connection refused\n", exitCode: 1),
        '*' => Process::result(),
    ]);
    $storageLogins = [];

    expect(fn () => commonsAllocatorWithStorage($storageLogins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  s3:\n    source: commons", 'resume'), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "Could not create the storage bucket 'resume-storage-x' on the Plex Commons: weed: connection refused")
        ->and($storageLogins)->toBeEmpty();
});

test('bindings the caller already chose, and external services, are left alone', function (): void {
    commonsAllocatorFakeCommons(['postgres', 'redis']);
    $logins = [];
    $given = [
        'postgres' => ['source' => 'commons', 'database' => 'kept_name'],
        'redis' => ['source' => 'external', 'host' => 'redis.example.com'],
        's3' => ['source' => 'commons', 'bucket' => 'kept-bucket'],
    ];

    $bindings = commonsAllocatorWith($logins)->allocate(
        Kubectl::forContext('larakube-test'),
        commonsAllocatorSpec("  postgres:\n    source: commons\n  redis:\n    source: commons\n  s3:\n    source: commons"),
        'larakube-shared',
        'x',
        $given,
        false,
    );

    expect($logins)->toBeEmpty()->and($bindings)->toBe($given);
});

test('a login that fails stops the install with the failed step and its fix', function (): void {
    commonsAllocatorFakeCommons(['postgres']);
    $logins = [];
    $allocator = commonsAllocatorWith($logins, LoginResult::failed(LoginOwner::OPENBAO, 'deliver', 'OpenBao is sealed', 'larakube openbao:unseal production'));

    expect(fn () => $allocator->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  postgres:\n    source: commons"), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "isn't working (deliver): OpenBao is sealed Fix: larakube openbao:unseal production");
});

test('a data install names its Commons tenant exactly as the built-in command does', function (string $slug, string $host): void {
    $tool = ClusterTool::from($slug);
    $names = ToolInstance::forHost($tool, $host);
    $tenant = commonsAllocatorSpec("  postgres:\n    source: commons", $slug)->commonsTenant($names->instance);

    expect($names->commonsDatabases())->toBe([$tenant]);
})->with([
    ['planka', 'tasks.example.com'],
    ['metabase', 'bi.example.com'],
    ['chatwoot', 'support.example.com'],
    ['umami', 'analytics.example.com'],
    ['kutt', 'go.example.com'],
    ['n8n', 'flow.example.com'],
]);
