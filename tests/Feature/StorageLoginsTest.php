<?php

use App\Enums\StorageDriver;
use App\Services\PlexService;
use App\Services\Storage\StorageLogin;
use App\Services\Storage\StorageLogins;
use Illuminate\Support\Facades\Process;

/** Each Commons app gets an S3 key of its own, allowed on its bucket only (plan phase 5). */
function storageLoginsService(): StorageLogins
{
    return new StorageLogins(new PlexService);
}

function storageLoginsGarage(): StorageLogin
{
    return new StorageLogin(StorageDriver::GARAGE, 'shop-local', 'shop-local');
}

function storageLoginsSeaweed(): StorageLogin
{
    return new StorageLogin(StorageDriver::SEAWEEDFS, 'shop-local', 'shop-local');
}

test('a new app gets a generated key, allowed on its bucket in Garage, delivered and checked', function (): void {
    Process::fake([
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: ''),
        '*key info*' => Process::result(exitCode: 1),
        '*run s3-check-*' => Process::result(),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsGarage())->ok)->toBeTrue();

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-s3-keys') && str_contains((string) $p->input, 'shop-local.access'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, '/garage key import --yes -n shop-local GK'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'bucket allow --read --write shop-local --key GK'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'apply') && str_contains((string) $p->input, '"name":"storage-login"') && str_contains((string) $p->input, 'AWS_SECRET_ACCESS_KEY'));
    // The check pod gets the keys on stdin, never in its spec.
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'run s3-check-') && preg_match('/GK[0-9a-f]{24}/', (string) $p->command) === 0 && preg_match('/GK[0-9a-f]{24}/', (string) $p->input) === 1);
});

test('a re-run reuses the key the owner Secret already holds', function (): void {
    Process::fake([
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*key info*' => Process::result(output: 'Key name: shop-local'),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsGarage())->ok)->toBeTrue();

    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-s3-keys'));
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'key import'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, '--key GKexisting'));
});

test('SeaweedFS loads a new key with one restart when the check shows it is missing', function (): void {
    Process::fake([
        '*secret.secretName*' => Process::result(output: 'plex-s3-keys'),
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::sequence()->push(Process::result(exitCode: 22))->push(Process::result()),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsSeaweed())->ok)->toBeTrue();

    Process::assertRanTimes(fn ($p): bool => str_contains((string) $p->command, 'rollout') && str_contains((string) $p->command, 'restart'), 1);
});

test('the check waits for the S3 port to answer after SeaweedFS reports ready', function (): void {
    // Found live: the pod is ready a few seconds before S3 answers, so one check right away failed.
    Process::fake([
        '*secret.secretName*' => Process::result(output: 'plex-s3-keys'),
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::sequence()
            ->push(Process::result(exitCode: 22))
            ->push(Process::result(exitCode: 7))
            ->push(Process::result(exitCode: 7))
            ->push(Process::result()),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsSeaweed())->ok)->toBeTrue();

    Process::assertRanTimes(fn ($p): bool => str_contains((string) $p->command, 'run s3-check-'), 4);
    Process::assertRanTimes(fn ($p): bool => str_contains((string) $p->command, 'rollout') && str_contains((string) $p->command, 'restart'), 1);
});

test('SeaweedFS is not restarted when the key already works', function (): void {
    Process::fake([
        ...storageLoginWorksFakes(),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsSeaweed())->ok)->toBeTrue();

    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'rollout restart'));
});

/** A Commons spec from an older build, with SeaweedFS on its old image. */
function storageLoginsOldCommons(): string
{
    return (string) json_encode(['services' => ['postgres' => ['enabled' => true], 'redis' => ['enabled' => true], 'seaweedfs' => ['enabled' => true, 'image' => 'chrislusf/seaweedfs:4.56']]]);
}

test('a SeaweedFS from an older build is updated in place, keeping its volume, then the key is made', function (): void {
    Process::fake([
        '*get deploy seaweedfs*secret.secretName*' => Process::result(output: ''),
        '*plex-commons*commons*' => Process::result(output: storageLoginsOldCommons()),
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::result(),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsSeaweed())->ok)->toBeTrue();

    // Only SeaweedFS's Deployment, mounting the keys, on its own volume.
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'apply')
        && str_contains((string) $p->input, 'plex-s3-keys')
        && str_contains((string) $p->input, 'claimName: seaweedfs-data')
        && ! str_contains((string) $p->input, 'name: postgres'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'rollout status deployment/seaweedfs'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, '"name":"storage-login"'));
});

test('a SeaweedFS that cannot be updated is reported, with no key handed out', function (): void {
    Process::fake([
        '*get deploy seaweedfs*secret.secretName*' => Process::result(output: ''),
        '*plex-commons*commons*' => Process::result(output: storageLoginsOldCommons()),
        '*rollout status deployment/seaweedfs*' => Process::result(exitCode: 1),
        '*' => Process::result(),
    ]);

    $result = storageLoginsService()->ensure(storageLoginsSeaweed());

    expect($result->ok)->toBeFalse()
        ->and($result->failedStep)->toBe('owner')
        ->and($result->reason)->toContain('did not come back')
        ->and($result->fix)->toContain('plex:update --service=seaweedfs');
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'storage-login'));
});

test('a key that still fails after the restart is reported, not passed', function (): void {
    Process::fake([
        '*secret.secretName*' => Process::result(output: 'plex-s3-keys'),
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::result(exitCode: 22),
        '*' => Process::result(),
    ]);

    $result = storageLoginsService()->ensure(storageLoginsSeaweed());

    expect($result->ok)->toBeFalse()->and($result->failedStep)->toBe('check');
});

test('revoking deletes the Garage key and forgets it in the owner Secret', function (): void {
    Process::fake([
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*' => Process::result(),
    ]);

    storageLoginsService()->revoke(StorageDriver::GARAGE, 'shop-local');

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'key delete --yes GKexisting'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-s3-keys') && str_contains((string) $p->input, '"shop-local.access":null'));
});

test('the Commons SeaweedFS builds a bucket-scoped identity for each app key', function (): void {
    Process::fake(['*' => Process::result()]);
    $yaml = (new PlexService)->renderCommonsManifest(['services' => ['seaweedfs' => ['enabled' => true, 'image' => 'chrislusf/seaweedfs:4.56', 'port' => 8333, 'storage' => '10Gi', 'memory' => '512Mi']]], true);

    expect($yaml)->toContain('secretName: '.StorageLogins::OWNER_SECRET)
        ->toContain('mountPath: /keys')
        ->toContain('\"Read:${BUCKET}\", \"Write:${BUCKET}\", \"WriteAcp:${BUCKET}\", \"List:${BUCKET}\"');
});

/** A key for an app with several buckets: the first is the key's own, the rest are extra. */
function storageLoginsMultiBucket(StorageDriver $driver): StorageLogin
{
    return new StorageLogin(driver: $driver, bucket: 'shop-public', namespace: 'shop-local', extraBuckets: ['shop-private', 'shop-files']);
}

/** The base64-decoded value the owner-Secret patch writes under $key, or null when it writes none. */
function storageLoginsPatchedValue(string $input, string $key): ?string
{
    $encoded = json_decode($input, true)['data'][$key] ?? null;

    return is_string($encoded) ? base64_decode($encoded, true) : null;
}

test('Garage allows the existing key on each of the app\'s buckets', function (): void {
    Process::fake([
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::result(),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsMultiBucket(StorageDriver::GARAGE))->ok)->toBeTrue();

    foreach (['shop-public', 'shop-private', 'shop-files'] as $bucket) {
        Process::assertRan(fn ($p): bool => str_contains((string) $p->command, "bucket allow --read --write {$bucket} --key GKexisting"));
    }
});

test('the extra buckets are patched into the owner Secret, one per line, under the key\'s first bucket', function (): void {
    Process::fake([
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::result(),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsMultiBucket(StorageDriver::GARAGE))->ok)->toBeTrue();

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-s3-keys')
        && storageLoginsPatchedValue((string) $p->input, 'shop-public.buckets') === "shop-private\nshop-files");
});

test('SeaweedFS with extra buckets is updated first when its identity builder predates bucket lists', function (): void {
    Process::fake([
        '*get deploy seaweedfs*secret.secretName*' => Process::result(output: 'plex-s3-keys'),
        '*get deploy seaweedfs*initContainers*' => Process::result(output: '-keys=/keys'),
        '*plex-commons*commons*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    $result = storageLoginsService()->ensure(storageLoginsMultiBucket(StorageDriver::SEAWEEDFS));

    // No Commons spec to update from here, so nothing is written.
    expect($result->ok)->toBeFalse()
        ->and($result->failedStep)->toBe('owner')
        ->and($result->fix)->toContain('plex:update --service=seaweedfs');
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-s3-keys'));
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'storage-login'));
});

test('SeaweedFS with extra buckets is accepted when its identity builder reads bucket lists', function (): void {
    Process::fake([
        ...storageLoginWorksFakes(),
        '*get deploy seaweedfs*initContainers*' => Process::result(output: '-keys=/keys -buckets=.buckets'),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsMultiBucket(StorageDriver::SEAWEEDFS))->ok)->toBeTrue();
});

test('the reach check lists every bucket of the key in one pod', function (): void {
    Process::fake([
        '*get secret plex-s3-keys*buckets*' => Process::result(output: ''),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::result(),
        '*' => Process::result(),
    ]);

    expect(storageLoginsService()->ensure(storageLoginsMultiBucket(StorageDriver::GARAGE))->ok)->toBeTrue();

    Process::assertRanTimes(fn ($p): bool => str_contains((string) $p->command, 'run s3-check-'), 1);
    Process::assertRan(function ($p): bool {
        $command = (string) $p->command;

        return str_contains($command, 'run s3-check-')
            && str_contains($command, '/shop-public?list-type=2&max-keys=1')
            && str_contains($command, '/shop-private?list-type=2&max-keys=1')
            && str_contains($command, '/shop-files?list-type=2&max-keys=1');
    });
});
