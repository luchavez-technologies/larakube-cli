<?php

use App\Commands\Backup\BackupRestoreCommand;
use App\Services\BackupSchedule;
use App\Traits\InteractsWithBackup;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeToolRegistry;

/**
 * Installed app packages are backed up by what they declare under `backup:`: their volumes
 * (found on the live workload) and the Secret holding values generated at install time.
 */
const BACKUP_PKG_NS = 'larakube-n8n';
const BACKUP_PKG_INSTANCE = 'n8n-example-com';
const BACKUP_PKG_PVC = 'n8n-storage-n8n-example-com';
const BACKUP_PKG_KEYS = 'n8n-credentials-n8n-example-com';
const BACKUP_PKG_CUSTOM = 'n8n-custom-n8n-example-com';

function backupPkgSpecYaml(): string
{
    return <<<'YAML'
schema: 1
name: n8n
slug: n8n
version: 2.0.0
category: automation
components:
  - name: n8n
  - name: runners
secrets:
  - name: encryption-key
    generate: random_string
    length: 32
backup:
  volumes:
    - component: n8n
      claim: storage
      size: 5Gi
      paths: ["/home/node/.n8n"]
    - component: runners
      claim: cache
      size: 1Gi
      rebuildable: true
YAML;
}

/** @return array<string, mixed> */
function backupPkgDeployment(string $kind = 'Deployment', int $replicas = 1): array
{
    return [
        'kind' => $kind,
        'spec' => [
            'replicas' => $replicas,
            'template' => ['spec' => [
                'containers' => [[
                    'name' => 'n8n',
                    'volumeMounts' => [['name' => 'storage', 'mountPath' => '/home/node/.n8n']],
                ]],
                'volumes' => [['name' => 'storage', 'persistentVolumeClaim' => ['claimName' => BACKUP_PKG_PVC]]],
            ]],
        ],
    ];
}

/**
 * A cluster with one built-in tool and n8n installed from its package. The '*' catch-all is
 * last: Laravel matches fake patterns in insertion order.
 */
function backupPkgFakes(array $overrides = [], ?array $deployment = null): array
{
    FakeToolRegistry::install([[
        'tool' => 'n8n',
        'instance' => BACKUP_PKG_INSTANCE,
        'host' => 'n8n.example.com',
        'namespace' => BACKUP_PKG_NS,
        'source' => 'data',
        'spec_configmap' => 'n8n-app-spec-'.BACKUP_PKG_INSTANCE,
    ]]);

    $val = fn (string $v) => Process::result(output: base64_encode($v));

    return array_merge([
        '*configmap plex-commons*' => Process::result(output: json_encode(['version' => 1, 'services' => [
            'postgres' => ['enabled' => true],
        ]])),
        '*larakube-backup-config*bucket*' => $val('off-site-bucket'),
        '*larakube-backup-config*endpoint*' => $val('https://example.r2.cloudflarestorage.com'),
        '*larakube-backup-config*access-key*' => $val('AK'),
        '*larakube-backup-config*secret-key*' => $val('SK'),
        '*larakube-backup-config*passphrase*' => $val('test-passphrase'),
        '*larakube-backup-config*region*' => $val('auto'),
        '*n8n-app-spec-*' => Process::result(output: json_encode(['data' => ['spec.yaml' => backupPkgSpecYaml()]])),
        '*get namespace -o jsonpath*' => Process::result(output: 'larakube-shared larakube-plex '.BACKUP_PKG_NS),
        '*get deployment -n larakube-shared -o jsonpath*' => Process::result(output: ''),
        '*get deployment -n larakube-plex -o jsonpath*' => Process::result(output: 'seaweedfs postgres'),
        '*get deployment -n '.BACKUP_PKG_NS.' -o jsonpath*' => Process::result(output: 'n8n-'.BACKUP_PKG_INSTANCE),
        // No trailing *: the replica check asks for `-o jsonpath=…` and must not match this.
        '*get deploy n8n-'.BACKUP_PKG_INSTANCE.' -n '.BACKUP_PKG_NS.' -o json' => Process::result(output: json_encode($deployment ?? backupPkgDeployment())),
    ], $overrides, ['*' => Process::result(output: '')]);
}

function backupPkgInventory(): object
{
    return new class
    {
        use InteractsWithBackup;

        public function volumes(): array
        {
            return $this->backupVolumeTargets('kubectl');
        }

        public function secrets(): array
        {
            return $this->backupSecretTargets('kubectl');
        }
    };
}

test('a package volume is archived from the container that really mounts it', function (): void {
    Process::fake(backupPkgFakes());

    $target = collect(backupPkgInventory()->volumes())->firstWhere('name', BACKUP_PKG_PVC);

    expect($target)->toBe([
        'name' => BACKUP_PKG_PVC,
        'namespace' => BACKUP_PKG_NS,
        'deployment' => 'n8n-'.BACKUP_PKG_INSTANCE,
        'container' => 'n8n',
        'paths' => ['/home/node/.n8n'],
        'kind' => 'deploy',
    ]);
});

test('a volume marked rebuildable is sized by the package but never backed up', function (): void {
    Process::fake(backupPkgFakes());

    $names = array_column(backupPkgInventory()->volumes(), 'name');

    expect($names)->not->toContain('n8n-cache-'.BACKUP_PKG_INSTANCE)
        ->and($names)->toContain('seaweedfs');
});

test('a StatefulSet volume is archived through the StatefulSet', function (): void {
    Process::fake(backupPkgFakes(deployment: backupPkgDeployment('StatefulSet')));

    $target = collect(backupPkgInventory()->volumes())->firstWhere('name', BACKUP_PKG_PVC);

    expect($target['kind'])->toBe('statefulset');
});

test('a package volume whose workload is gone is still listed, so the run names it missing', function (): void {
    Process::fake(backupPkgFakes([
        '*get deploy n8n-'.BACKUP_PKG_INSTANCE.' -n '.BACKUP_PKG_NS.' -o json' => Process::result(output: '', exitCode: 1),
    ]));

    expect(array_column(backupPkgInventory()->volumes(), 'name'))->toContain(BACKUP_PKG_PVC);
});

test('a package with generated secrets has its keys backed up with its data, and its owner\'s settings when there are any', function (): void {
    Process::fake(backupPkgFakes());

    expect(backupPkgInventory()->secrets())->toBe([
        ['name' => BACKUP_PKG_KEYS, 'namespace' => BACKUP_PKG_NS, 'optional' => false],
        ['name' => BACKUP_PKG_CUSTOM, 'namespace' => BACKUP_PKG_NS, 'optional' => true],
    ]);
});

test('backup:run skips a paused app and says so instead of failing on it', function (): void {
    Process::fake(backupPkgFakes([
        '*pg_database*' => Process::result(output: 'n8n'),
        // "0\n", not '0': the fake treats an output of '0' as empty.
        '*get deploy n8n-'.BACKUP_PKG_INSTANCE.' -n '.BACKUP_PKG_NS.' -o jsonpath*' => Process::result(output: "0\n"),
        '*get secret*'.BACKUP_PKG_KEYS.'*' => Process::result(output: json_encode([
            'type' => 'Opaque', 'data' => ['encryption-key' => base64_encode('not-a-real-key')],
        ])),
    ]));

    $this->artisan('backup:run local --no-interaction')
        ->expectsOutputToContain('Paused, so not archived this time: '.BACKUP_PKG_PVC);

    Process::assertNotRan(fn ($job) => str_contains($job->command, 'exec deploy/n8n-'.BACKUP_PKG_INSTANCE));
    Process::assertRan(fn ($job) => str_contains($job->command, 'get secret '.escapeshellarg(BACKUP_PKG_KEYS)));
});

test('the nightly job reads exactly the app keys it backs up, by name', function (): void {
    Process::fake(backupPkgFakes());

    $rendered = app(BackupSchedule::class)->render('kubectl', '17 3 * * *', 'UTC', 7);
    $docs = array_map(
        fn (string $d) => Yaml::parse($d),
        array_values(array_filter(array_map('trim', preg_split('/^---$/m', $rendered['manifest'])), fn ($d) => $d !== '')),
    );
    $secretsRole = collect($docs)->first(fn (array $d) => ($d['kind'] ?? null) === 'ClusterRole' && $d['metadata']['name'] === 'larakube-backup-secrets');
    $binding = collect($docs)->first(fn (array $d) => ($d['kind'] ?? null) === 'RoleBinding' && $d['metadata']['name'] === 'larakube-backup-secrets');

    expect($secretsRole['rules'])->toBe([[
        'apiGroups' => [''], 'resources' => ['secrets'], 'resourceNames' => [BACKUP_PKG_KEYS, BACKUP_PKG_CUSTOM], 'verbs' => ['get'],
    ]])
        ->and($binding['metadata']['namespace'])->toBe(BACKUP_PKG_NS)
        ->and($rendered['manifest'])->toContain('sec-'.BACKUP_PKG_KEYS.'.json')
        ->and($rendered['manifest'])->toContain('vol-'.BACKUP_PKG_PVC.'.tar.gz')
        // Keys that can't be read fail the backup; settings an app never had do not.
        ->and($rendered['manifest'])->toContain('echo "'.BACKUP_PKG_KEYS.'" >> MISSING')
        ->and($rendered['manifest'])->not->toContain('echo "'.BACKUP_PKG_CUSTOM.'" >> MISSING')
        ->and($rendered['secrets'])->toBe(2);
});

test('installing an app refreshes a scheduled backup and keeps its schedule', function (): void {
    Process::fake(backupPkgFakes([
        '*get cronjob larakube-backup*' => Process::result(output: json_encode([
            'metadata' => ['annotations' => [BackupSchedule::PRUNE_ANNOTATION => '14']],
            'spec' => ['schedule' => '5 2 * * *', 'timeZone' => 'Asia/Manila'],
        ])),
        '*apply -f*' => Process::result(output: 'configured'),
    ]));

    expect(app(BackupSchedule::class)->refreshIfScheduled('kubectl'))->toBeTrue();

    Process::assertRan(fn ($job) => str_contains($job->command, 'apply -f'));
});

test('no refresh happens when no backup is scheduled', function (): void {
    Process::fake(backupPkgFakes());

    expect(app(BackupSchedule::class)->refreshIfScheduled('kubectl'))->toBeNull();

    Process::assertNotRan(fn ($job) => str_contains($job->command, 'apply -f'));
});

test('a refresh of a CronJob from before the annotation keeps pruning on', function (): void {
    Process::fake(backupPkgFakes([
        '*get cronjob larakube-backup*' => Process::result(output: json_encode([
            'spec' => ['schedule' => '17 3 * * *', 'timeZone' => 'UTC'],
        ])),
    ]));

    $schedule = new class extends BackupSchedule
    {
        public ?string $applied = null;

        public function apply(string $kubectl, string $manifest): bool
        {
            $this->applied = $manifest;

            return true;
        }
    };

    $schedule->refreshIfScheduled('kubectl');

    expect($schedule->applied)->toContain(BackupSchedule::PRUNE_ANNOTATION.': "'.BackupSchedule::DEFAULT_PRUNE_AFTER_DAYS.'"');
});

test('restoring app keys puts them back into the app\'s Secret without printing them', function (): void {
    Process::fake(backupPkgFakes(['*apply -f*' => Process::result(output: 'configured')]));

    $work = TemporaryDirectory::make();
    file_put_contents($work->path('sec-'.BACKUP_PKG_KEYS.'.json'), json_encode([
        'name' => BACKUP_PKG_KEYS,
        'namespace' => BACKUP_PKG_NS,
        'type' => 'Opaque',
        'data' => ['encryption-key' => base64_encode('restored-key')],
    ]));

    $applied = null;
    Process::fake(backupPkgFakes(['*apply -f*' => function ($process) use (&$applied) {
        preg_match("/apply -f '([^']+)'/", $process->command, $m);
        $applied = json_decode((string) file_get_contents($m[1]), true);

        return Process::result(output: 'configured');
    }]));

    $command = new class extends BackupRestoreCommand
    {
        public function restoreKeys(string $work, string $name): bool
        {
            return $this->restoreSecret('kubectl', $work, $name);
        }
    };
    $command->setLaravel(app());
    $output = new BufferedOutput;
    $command->setInput(new ArrayInput([]));
    $command->setOutput(new Illuminate\Console\OutputStyle(new ArrayInput([]), $output));

    expect($command->restoreKeys($work->path(), BACKUP_PKG_KEYS))->toBeTrue()
        ->and($applied['metadata'])->toBe(['name' => BACKUP_PKG_KEYS, 'namespace' => BACKUP_PKG_NS])
        ->and($applied['data'])->toBe(['encryption-key' => base64_encode('restored-key')])
        ->and($output->fetch())->not->toContain(base64_encode('restored-key'))
        ->and(glob($work->path().'/apply-sec-*'))->toBe([]);

    $work->delete();
});

test('the scheduled backup says which app each item belongs to', function (): void {
    Process::fake(backupPkgFakes());

    $rendered = app(BackupSchedule::class)->render('kubectl', '17 3 * * *', 'UTC', 7);
    $upload = '';
    foreach (preg_split('/^---$/m', (string) $rendered['manifest']) ?: [] as $document) {
        $parsed = Yaml::parse($document);
        if (($parsed['kind'] ?? '') === 'CronJob') {
            $upload = $parsed['spec']['jobTemplate']['spec']['template']['spec']['containers'][0]['command'][2];
        }
    }

    expect($upload)
        ->toContain("'volume:".BACKUP_PKG_PVC."') OWNER=',\"app\":\"n8n\",\"instance\":\"".BACKUP_PKG_INSTANCE.'","role":"storage"')
        ->toContain("'secret:".BACKUP_PKG_KEYS."') OWNER=")
        ->toContain('$(stat -c%s "$f")$OWNER}');

    // The script is read by the image's sh, so it has to parse there.
    $check = proc_open(['sh', '-n'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $upload);
    fclose($pipes[0]);
    expect(stream_get_contents($pipes[2]))->toBe('')->and(proc_close($check))->toBe(0);
});

test('backup:run starts the scheduled job on the server instead of reading the data itself', function (): void {
    Process::fake(backupPkgFakes([
        '*larakube-backup-config*' => Process::result(output: base64_encode('value')),
        '*get cronjob larakube-backup*' => Process::result(output: (string) json_encode([
            'metadata' => ['annotations' => ['larakube.app/prune-after-days' => '14']],
            'spec' => ['schedule' => '17 3 * * *', 'timeZone' => 'UTC', 'jobTemplate' => ['spec' => ['backoffLimit' => 2, 'template' => ['spec' => ['securityContext' => (object) [], 'volumes' => [['name' => 'work', 'emptyDir' => (object) []]]]]]]],
        ])),
        '*get job larakube-backup-*' => Process::result(output: '{"succeeded":1}'),
        '*logs job/larakube-backup-*' => Process::result(output: 'stored s3://bucket/larakube/2026-12-31-031700/ (4 objects)'),
    ]));

    $this->artisan('backup:run local --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('2026-12-31-031700');

    Process::assertRan(fn ($job): bool => is_string($job->input) && ($sent = json_decode($job->input, true)) !== null
        && ($sent['kind'] ?? '') === 'Job' && $sent['spec']['ttlSecondsAfterFinished'] === 86400 && $sent['spec']['backoffLimit'] === 2
        // Kubernetes refuses an empty object that comes back as a list.
        && str_contains($job->input, '"securityContext":{}') && str_contains($job->input, '"emptyDir":{}'));
    Process::assertNotRan(fn ($job): bool => str_contains($job->command, 'pg_dump') || str_contains($job->command, 's3 cp'));
});

test('backup:run says why the server refused the job', function (): void {
    Process::fake(backupPkgFakes([
        '*larakube-backup-config*' => Process::result(output: base64_encode('value')),
        '*get cronjob larakube-backup*' => Process::result(output: '{"spec":{"jobTemplate":{"spec":{"backoffLimit":2}}}}'),
        '*apply -f -*' => Process::result(errorOutput: 'the server is out of room', exitCode: 1),
    ]));

    $this->artisan('backup:run local --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain('the server is out of room');
});

test('backup:run follows a backup that is already going instead of starting a second one', function (): void {
    $job = fn (string $name, array $status): array => ['metadata' => ['name' => $name, 'creationTimestamp' => '2027-01-01T10:48:30Z'], 'status' => $status];
    Process::fake(backupPkgFakes([
        '*larakube-backup-config*' => Process::result(output: base64_encode('value')),
        '*get cronjob larakube-backup*' => Process::result(output: '{"spec":{"jobTemplate":{"spec":{"backoffLimit":2}}}}'),
        '*get jobs -n *' => Process::result(output: (string) json_encode(['items' => [
            $job('larakube-backup-20261231104830', ['succeeded' => 1]), $job('some-other-job', ['active' => 1]), $job('larakube-backup-20270101104830', ['active' => 1]),
        ]])),
        '*get job larakube-backup-20270101104830*' => Process::result(output: '{"succeeded":1}'),
        '*logs job/larakube-backup-20270101104830*' => Process::result(output: 'stored s3://bucket/larakube/2027-01-01-104830/ (4 objects)'),
    ]));

    $this->artisan('backup:run local --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('2027-01-01-104830');

    Process::assertNotRan(fn ($ran): bool => str_contains($ran->command, 'apply -f'));
});
