<?php

use App\Apps\Commons\DatabaseHandler;
use App\Apps\Commons\RedisHandler;
use App\Apps\Commons\StorageHandler;
use App\Apps\CommonsAllocator;
use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Services\Databases\DatabaseLogin;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\Kubectl;
use App\Services\Redis\RedisLogin;
use App\Services\Storage\StorageLogin;
use App\Support\Labels;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function commonsAllocatorSpec(string $requires, string $slug = 'photon'): AppSpec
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
    $ok = fn (): LoginResult => LoginResult::ok(LoginOwner::CLUSTER);

    return new CommonsAllocator(handlers: [
        'database' => new DatabaseHandler(function ($plex, DatabaseLogin $login) use (&$logins, $result): LoginResult {
            $logins[] = $login;

            return $result ?? LoginResult::ok(LoginOwner::CLUSTER);
        }),
        'redis' => new RedisHandler($ok),
        's3' => new StorageHandler($ok),
    ]);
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
        ->and($logins[0]->database)->toBe('photon_tasks_example_com')
        ->and($logins[0]->role)->toBe('photon_tasks_example_com')
        ->and($logins[0]->deliveries[0]->namespace)->toBe('larakube-shared')
        ->and($logins[0]->deliveries[0]->secret)->toBe('photon-credentials-tasks-example-com')
        ->and($logins[0]->deliveries[0]->passwordKey)->toBe('db-password')
        ->and($bindings['postgres'])->toMatchArray(['source' => 'commons', 'database' => 'photon_tasks_example_com', 'user' => 'photon_tasks_example_com'])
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
    $ok = fn (): LoginResult => LoginResult::ok(LoginOwner::CLUSTER);

    return new CommonsAllocator(handlers: [
        'database' => new DatabaseHandler($ok),
        'redis' => new RedisHandler($ok),
        's3' => new StorageHandler(function ($plex, StorageLogin $login) use (&$storageLogins, $result): LoginResult {
            $storageLogins[] = $login;

            return $result ?? LoginResult::ok(LoginOwner::CLUSTER);
        }),
    ]);
}

test('S3 gets the app its own bucket and its own key, delivered to its own Secret', function (string $service, StorageDriver $driver): void {
    commonsAllocatorFakeCommons(['postgres', $service]);
    $storageLogins = [];

    $bindings = commonsAllocatorWithStorage($storageLogins)->allocate(
        Kubectl::forContext('larakube-test'),
        commonsAllocatorSpec("  s3:\n    source: commons", 'photon'),
        'larakube-shared',
        'cv-example-com',
        [],
        false,
    );

    expect($storageLogins)->toHaveCount(1)
        ->and($storageLogins[0]->driver)->toBe($driver)
        ->and($storageLogins[0]->bucket)->toBe('photon-storage-cv-example-com')
        ->and($storageLogins[0]->namespace)->toBe('larakube-shared')
        ->and($storageLogins[0]->secret)->toBe('photon-storage-cv-example-com')
        ->and($bindings['s3'])->toMatchArray([
            'source' => 'commons',
            'bucket' => 'photon-storage-cv-example-com',
            'host' => "{$service}.larakube-plex.svc.cluster.local",
            'port' => (string) $driver->port(),
            'internal_url' => "http://{$service}.larakube-plex.svc.cluster.local:{$driver->port()}",
            'credentials_secret' => 'photon-storage-cv-example-com',
        ]);

    Process::assertRan(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'photon-storage-cv-example-com') && str_contains(implode(' ', (array) $process->command), 'exec'));
})->with([
    ['seaweedfs', StorageDriver::SEAWEEDFS],
    ['garage', StorageDriver::GARAGE],
]);

test('a reinstall asks for the same bucket and key, so nothing new is created', function (): void {
    commonsAllocatorFakeCommons(['seaweedfs']);
    $storageLogins = [];
    $allocator = commonsAllocatorWithStorage($storageLogins);
    $spec = commonsAllocatorSpec("  s3:\n    source: commons", 'photon');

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

    expect(fn () => $allocator->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  s3:\n    source: commons", 'photon'), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "The storage key for 'photon-storage-x' isn't working (owner): This Commons SeaweedFS predates per-app keys. Fix: larakube plex:init");
});

test('a bucket the Commons cannot create stops the install before any key is made', function (): void {
    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['services' => ['seaweedfs' => ['enabled' => true]]])),
        '*exec*' => Process::result(errorOutput: "weed: connection refused\n", exitCode: 1),
        '*' => Process::result(),
    ]);
    $storageLogins = [];

    expect(fn () => commonsAllocatorWithStorage($storageLogins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  s3:\n    source: commons", 'photon'), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "Could not create the storage bucket 'photon-storage-x' on the Plex Commons: weed: connection refused")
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

/**
 * @param  list<RedisLogin>  $redisLogins
 * @param  list<DatabaseLogin>  $databaseLogins
 */
function commonsAllocatorRecording(array &$redisLogins, array &$databaseLogins): CommonsAllocator
{
    $ok = fn (): LoginResult => LoginResult::ok(LoginOwner::CLUSTER);

    return new CommonsAllocator(handlers: [
        'database' => new DatabaseHandler(function ($plex, DatabaseLogin $login) use (&$databaseLogins): LoginResult {
            $databaseLogins[] = $login;

            return LoginResult::ok(LoginOwner::CLUSTER);
        }),
        'redis' => new RedisHandler(function ($plex, RedisLogin $login) use (&$redisLogins): LoginResult {
            $redisLogins[] = $login;

            return LoginResult::ok(LoginOwner::CLUSTER);
        }),
        's3' => new StorageHandler($ok),
    ]);
}

test('Redis gets the app its own login on its own index, delivered to its own Secret, with its pods named', function (): void {
    commonsAllocatorFakeCommons(['redis']);
    $redisLogins = $databaseLogins = [];

    $bindings = commonsAllocatorRecording($redisLogins, $databaseLogins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  redis:\n    source: commons", 'photon'), 'larakube-shared', 'support-example-com', [], false);

    expect($redisLogins)->toHaveCount(1)
        ->and($redisLogins[0]->username)->toBe('photon_support_example_com')
        ->and($redisLogins[0]->namespace)->toBe('larakube-shared')
        ->and($redisLogins[0]->secret)->toBe('photon-redis-support-example-com')
        ->and($redisLogins[0]->redisUrl)->toBeTrue()
        ->and($redisLogins[0]->podSelector)->toBe(Labels::TOOL.'=photon,'.Labels::INSTANCE.'=support-example-com')
        ->and($bindings['redis'])->toMatchArray([
            'source' => 'commons',
            'db_index' => $redisLogins[0]->index,
            'user' => 'photon_support_example_com',
            'credentials_secret' => 'photon-redis-support-example-com',
        ]);
});

test('requires.database takes the first listed engine the Commons offers, and its login goes to its own Secret', function (): void {
    commonsAllocatorFakeCommons(['mysql', 'redis']);
    $redisLogins = $databaseLogins = [];

    $bindings = commonsAllocatorRecording($redisLogins, $databaseLogins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  database:\n    engines: [postgres, mysql, sqlite]", 'photon'), 'larakube-shared', 'bi-example-com', [], false);

    expect($databaseLogins)->toHaveCount(1)
        ->and($databaseLogins[0]->driver)->toBe(DatabaseDriver::MYSQL)
        ->and($databaseLogins[0]->deliveries[0]->secret)->toBe('photon-database-bi-example-com')
        ->and($databaseLogins[0]->deliveries[0]->passwordKey)->toBe('DB_PASSWORD')
        ->and($databaseLogins[0]->deliveries[0]->databaseUrl)->toBeTrue()
        ->and($bindings['database'])->toMatchArray([
            'engine' => 'mysql',
            'database' => 'photon_bi_example_com',
            'host' => 'mysql.larakube-plex.svc.cluster.local',
            'port' => '3306',
            'credentials_secret' => 'photon-database-bi-example-com',
        ]);
});

test('the caller can pick the engine, and SQLite needs no Commons at all', function (): void {
    commonsAllocatorFakeCommons(['postgres', 'mysql']);
    $redisLogins = $databaseLogins = [];
    $spec = commonsAllocatorSpec("  database:\n    engines: [postgres, mysql, sqlite]", 'photon');
    $allocator = commonsAllocatorRecording($redisLogins, $databaseLogins);

    $picked = $allocator->allocate(Kubectl::forContext('larakube-test'), $spec, 'larakube-shared', 'x', ['database' => ['engine' => 'mysql']], false);
    expect($picked['database']['engine'])->toBe('mysql')->and($databaseLogins[0]->driver)->toBe(DatabaseDriver::MYSQL);

    commonsAllocatorFakeCommons(null);
    $databaseLogins = [];
    $fallback = $allocator->allocate(Kubectl::forContext('larakube-test'), $spec, 'larakube-shared', 'x', [], false);
    expect($fallback['database'])->toBe(['source' => 'sqlite', 'engine' => 'sqlite'])->and($databaseLogins)->toBeEmpty();
});

test('a database with no engine the Commons offers names every engine it could use', function (): void {
    commonsAllocatorFakeCommons(['redis']);
    $redisLogins = $databaseLogins = [];

    expect(fn () => commonsAllocatorRecording($redisLogins, $databaseLogins)->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  database:\n    engines: [postgres, mariadb]"), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "needs postgres or mariadb on the Plex Commons, which doesn't offer it yet");
});

test('a kind of Commons service this CLI cannot give yet stops a required install and skips an optional one', function (): void {
    commonsAllocatorFakeCommons(['meilisearch']);
    $redisLogins = $databaseLogins = [];
    $allocator = commonsAllocatorRecording($redisLogins, $databaseLogins);

    expect(fn () => $allocator->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  search:\n    source: commons"), 'larakube-shared', 'x', [], false))
        ->toThrow(RuntimeException::class, "needs search from the Plex Commons, which this LaraKube CLI can't give apps yet")
        ->and($allocator->allocate(Kubectl::forContext('larakube-test'), commonsAllocatorSpec("  search:\n    source: commons\n    optional: true"), 'larakube-shared', 'x', [], false))->toBeEmpty();
});

test('a requirement whose when the inputs turn off gets no Commons login, as for an app installed on SQLite', function (): void {
    commonsAllocatorFakeCommons(['postgres']);
    $logins = [];

    $bindings = commonsAllocatorWith($logins)->allocate(
        Kubectl::forContext('larakube-test'),
        commonsAllocatorSpec("  postgres:\n    source: commons\n    when: \"inputs.db == 'postgres'\"\n    sqlite_alternative: true"),
        'larakube-shared',
        'flow-example-com',
        [],
        localCluster: false,
        inputs: ['db' => 'sqlite'],
    );

    expect($logins)->toBeEmpty()
        ->and($bindings)->not->toHaveKey('postgres');
});

test('a requirement whose when the inputs turn on still gets its Commons login', function (): void {
    commonsAllocatorFakeCommons(['postgres']);
    $logins = [];

    $bindings = commonsAllocatorWith($logins)->allocate(
        Kubectl::forContext('larakube-test'),
        commonsAllocatorSpec("  postgres:\n    source: commons\n    when: \"inputs.db == 'postgres'\"\n    sqlite_alternative: true"),
        'larakube-shared',
        'flow-example-com',
        [],
        localCluster: false,
        inputs: ['db' => 'postgres'],
    );

    expect($logins)->toHaveCount(1)
        ->and($bindings['postgres']['database'])->toBe('photon_flow_example_com');
});

test('needs names what an install will create on the Plex Commons, and nothing for SQLite', function (): void {
    $logins = [];
    $allocator = commonsAllocatorWith($logins);
    $spec = commonsAllocatorSpec("  postgres:\n    source: commons\n    when: \"inputs.db == 'postgres'\"\n    sqlite_alternative: true\n  redis:\n    source: commons");

    expect($allocator->needs($spec, [], ['db' => 'postgres']))->toBe(['database', 'Valkey'])
        ->and($allocator->needs($spec, [], ['db' => 'sqlite']))->toBe(['Valkey'])
        ->and($allocator->needs(commonsAllocatorSpec("  postgres:\n    source: commons\n    when: \"inputs.db == 'postgres'\""), [], ['db' => 'sqlite']))->toBeEmpty();
});

test('an app whose files browsers load directly stops on a Commons storage with no public address', function (): void {
    $spec = commonsAllocatorSpec("  s3:\n    source: commons\n    public_url: required");
    $kubectl = Kubectl::forContext('ctx');
    $allocator = new CommonsAllocator;

    commonsAllocatorFakeCommons(['seaweedfs']);
    expect(fn () => $allocator->assertFilesReachable($kubectl, $spec, []))
        ->toThrow(RuntimeException::class, 'has no public address yet');

    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['services' => ['seaweedfs' => ['enabled' => true, 'host' => 'files.example.com']]])),
        '*' => Process::result(),
    ]);
    $allocator->assertFilesReachable($kubectl, $spec, []);

    // Files kept outside the server, or no object storage at all, are not this check's to judge.
    commonsAllocatorFakeCommons(['seaweedfs']);
    $allocator->assertFilesReachable($kubectl, $spec, ['s3' => ['source' => 'external', 'bucket' => 'b']]);
    commonsAllocatorFakeCommons(['postgres']);
    $allocator->assertFilesReachable($kubectl, $spec, []);

    // An app that never asks for it installs on any storage.
    commonsAllocatorFakeCommons(['seaweedfs']);
    $allocator->assertFilesReachable($kubectl, commonsAllocatorSpec("  s3:\n    source: commons"), []);

    expect(true)->toBeTrue();
});
