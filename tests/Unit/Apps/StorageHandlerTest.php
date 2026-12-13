<?php

use App\Apps\Commons\CommonsRequest;
use App\Apps\Commons\StorageHandler;
use App\Enums\StorageDriver;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\PlexService;
use App\Services\Storage\StorageLogin;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/** An app that declares a public bucket and a private one, on the Commons object storage. */
function storageHandlerTwoBucketSpec(): AppSpec
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($dir->path('manifests/shared.yaml'), "apiVersion: v1\nkind: Service\nmetadata:\n  name: \${name}\n");
    file_put_contents($dir->path('app.yaml'), <<<'YAML'
schema: 1
name: Photon
slug: photon
version: 1.0.0
category: utility
description: Two buckets
namespace: larakube-shared
images:
  app:
    repository: example/photon
    tag: 1.0.0
requires:
  s3:
    source: commons
    buckets:
      - name: public
        public: true
      - private
manifests:
  - file: manifests/shared.yaml
YAML);

    static $keep = [];
    $keep[] = $dir;

    return AppSpec::fromDirectory($dir->path());
}

/** A Commons request for the two-bucket app, with the Commons answering every kubectl call. */
function storageHandlerRequest(string $service): CommonsRequest
{
    Process::fake([
        '*get configmap plex-registry*' => Process::result(output: ''),
        '*get configmap plex-public-buckets*' => Process::result(output: ''),
        '*get configmap plex-commons*' => Process::result(output: ''),
        '*get deploy seaweedfs*' => Process::result(output: 'plex-public-buckets'),
        '*' => Process::result(),
    ]);

    return new CommonsRequest(
        plex: new PlexService,
        spec: storageHandlerTwoBucketSpec(),
        key: 's3',
        service: $service,
        namespace: 'larakube-shared',
        instance: 'x',
        localCluster: false,
    );
}

/** A StorageHandler whose key step records each StorageLogin it is given, and reports success. */
function storageHandlerRecording(array &$logins): StorageHandler
{
    return new StorageHandler(function (PlexService $plex, StorageLogin $login) use (&$logins): LoginResult {
        $logins[] = $login;

        return LoginResult::ok(LoginOwner::CLUSTER);
    });
}

test('two declared buckets are both created, and the binding names the first as bucket and maps every name', function (): void {
    $logins = [];
    $request = storageHandlerRequest('seaweedfs');

    $binding = storageHandlerRecording($logins)->allocate($request);

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'photon-public-x'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'photon-private-x'));

    expect($logins)->toHaveCount(1)
        ->and($logins[0]->driver)->toBe(StorageDriver::SEAWEEDFS)
        ->and($logins[0]->bucket)->toBe('photon-public-x')
        ->and($logins[0]->extraBuckets)->toBe(['photon-private-x'])
        ->and($binding)->toMatchArray([
            'source' => 'commons',
            'engine' => 'seaweedfs',
            'bucket' => 'photon-public-x',
            'buckets' => [
                'public' => 'photon-public-x',
                'private' => 'photon-private-x',
            ],
            'credentials_secret' => 'photon-storage-x',
        ]);
});

test('a public bucket on SeaweedFS is made publicly readable, and the private one is not', function (): void {
    $logins = [];

    storageHandlerRecording($logins)->allocate(storageHandlerRequest('seaweedfs'));

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'rollout restart deploy/seaweedfs'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, 'plex-public-buckets')
        && str_contains((string) $p->input, 'photon-public-x')
        && ! str_contains((string) $p->input, 'photon-private-x'));
});

test('a public bucket on Garage stops the install, since Garage cannot serve public reads', function (): void {
    $logins = [];

    expect(fn () => storageHandlerRecording($logins)->allocate(storageHandlerRequest('garage')))
        ->toThrow(RuntimeException::class, "needs 'photon-public-x' to be publicly readable");
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'plex-public-buckets'));
});
