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

test('a SeaweedFS that does not mount the keys asks for plex:init instead of handing out a dead key', function (): void {
    Process::fake([
        '*secret.secretName*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    $result = storageLoginsService()->ensure(storageLoginsSeaweed());

    expect($result->ok)->toBeFalse()
        ->and($result->failedStep)->toBe('owner')
        ->and($result->fix)->toContain('plex:init');
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'storage-login'));
});

test('a key that still fails after the restart is reported, not passed', function (): void {
    Process::fake([
        '*secret.secretName*' => Process::result(output: 'plex-s3-keys'),
        '*get secret plex-s3-keys*' => Process::result(output: base64_encode('GKexisting')),
        '*run s3-check-*' => Process::result(exitCode: 22),
        '*' => Process::result(),
    ]);

    $result = storageLoginsService()->ensure(storageLoginsSeaweed());

    expect($result->ok)->toBeFalse()->and($result->failedStep)->toBe('check');
});

test('revoking deletes the Garage key and forgets it in the owner Secret', function (): void {
    Process::fake([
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
        ->toContain('\"Read:${BUCKET}\", \"Write:${BUCKET}\", \"List:${BUCKET}\"');
});
