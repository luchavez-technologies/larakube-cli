<?php

use App\Commands\Plex\PlexJoinCommand;
use App\Data\ConfigData;
use App\Facades\State;
use App\Services\PlexService;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/** An app's Commons bucket serves unsigned reads, so Storage::url() links load in a browser. */

/** Run plex:join for real against faked kubectl, with `heal` stubbed. */
function plexJoinPublicStorageRun(array $arguments, array $fakes): int
{
    Process::fake($fakes);

    $dir = TemporaryDirectory::make();
    ConfigData::from([
        'name' => 'shop',
        'database' => 'postgres',
        'objectStorage' => 'seaweedfs',
        'environments' => ['local' => []],
    ])->saveToFile($dir->path());
    file_put_contents($dir->path().'/.env', "APP_NAME=Shop\n");

    $command = new class extends PlexJoinCommand
    {
        public function callSilent($command, array $arguments = []): int
        {
            return 0;
        }
    };
    $command->addOption('no-interaction', 'n', InputOption::VALUE_NONE);
    $input = new ArrayInput(['environment' => 'local', '--no-interaction' => true, ...$arguments]);
    $input->bind($command->getDefinition());
    $input->setInteractive(false);
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, new BufferedOutput));

    $previous = getcwd();
    chdir($dir->path());

    try {
        return $command->handle();
    } finally {
        chdir($previous !== false ? $previous : sys_get_temp_dir());
        $dir->delete();
    }
}

/** @return array<string, mixed> */
function plexJoinPublicStorageFakes(string $publicBuckets = '', bool $commonsServesPublicBuckets = true): array
{
    return [
        ...databaseLoginWorksFakes(),
        ...storageLoginWorksFakes(),
        '*get deploy seaweedfs*' => Process::result(output: $commonsServesPublicBuckets ? 'plex-public-buckets' : ''),
        '*cluster-info*' => Process::result(output: 'Kubernetes control plane is running'),
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['version' => 1, 'services' => [
            'postgres' => ['enabled' => true],
            'seaweedfs' => ['enabled' => true, 'host' => 's3.test'],
        ]])),
        '*get configmap plex-registry*' => Process::result(output: (string) json_encode(['tenants' => []])),
        '*get configmap '.PlexService::PUBLIC_BUCKETS_CONFIGMAP.'*' => Process::result(output: $publicBuckets),
        '*plex-admin*' => Process::result(output: base64_encode('larakube')),
        '*openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*exec *' => Process::result(output: 'CREATE DATABASE'),
        '*' => Process::result(output: ''),
    ];
}

test('plex:join makes the app bucket public-read and restarts SeaweedFS to load it', function (): void {
    expect(plexJoinPublicStorageRun([], plexJoinPublicStorageFakes("other-app\n")))->toBe(0);

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'apply')
        && str_contains((string) $process->input, PlexService::PUBLIC_BUCKETS_CONFIGMAP)
        && str_contains((string) $process->input, 'other-app\\nshop-local'));
    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'rollout restart deploy/seaweedfs'));
});

test('plex:join leaves SeaweedFS alone when the app bucket is already public', function (): void {
    expect(plexJoinPublicStorageRun([], plexJoinPublicStorageFakes("shop-local\n")))->toBe(0);

    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->command, 'rollout restart deploy/seaweedfs'));
});

test('plex:join --private-storage keeps the app bucket private', function (): void {
    expect(plexJoinPublicStorageRun(['--private-storage' => true], plexJoinPublicStorageFakes()))->toBe(0);

    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->input, PlexService::PUBLIC_BUCKETS_CONFIGMAP));
    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->command, 'rollout restart deploy/seaweedfs'));
});

test('plex:join says to run plex:init when the Commons is too old to serve public buckets, instead of claiming success', function (): void {
    expect(plexJoinPublicStorageRun([], plexJoinPublicStorageFakes("shop-local\n", commonsServesPublicBuckets: false)))->toBe(1)
        ->and(State::lastError())->toContain('predates public file links');
    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->command, 'rollout restart deploy/seaweedfs'));
});

test('plex:join starts a paused Commons service before setting the app up on it', function (): void {
    expect(plexJoinPublicStorageRun([], [
        // "0\n", not "0": a fake's falsy output reads as no output.
        '*deployment/seaweedfs*spec.replicas*' => Process::result(output: "0\n"),
        ...plexJoinPublicStorageFakes(),
    ]))->toBe(0);

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'scale')
        && str_contains((string) $process->command, 'deployment/seaweedfs') && str_contains((string) $process->command, '--replicas=1'));
    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'rollout')
        && str_contains((string) $process->command, 'deployment/seaweedfs'));
});

test('a bucket step that times out fails the join plainly instead of crashing', function (): void {
    expect(plexJoinPublicStorageRun([], [
        '*s3.bucket.create*' => fn () => throw new RuntimeException('The process exceeded the timeout of 60 seconds.'),
        ...plexJoinPublicStorageFakes(),
    ]))->toBe(1);
});

