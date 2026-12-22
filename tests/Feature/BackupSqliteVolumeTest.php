<?php

use App\Services\BackupSchedule;
use App\Support\SqliteSnapshot;
use App\Traits\InteractsWithBackup;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeToolRegistry;

/**
 * A volume holding live SQLite databases is archived through a helper pod that takes SQLite's
 * online backup, instead of a plain `tar` inside the running app.
 */
const BACKUP_SQLITE_NS = 'larakube-n8n';
const BACKUP_SQLITE_INSTANCE = 'n8n-example-com';
const BACKUP_SQLITE_PVC = 'n8n-storage-n8n-example-com';

/** @param list<string> $sqlite */
function backupSqliteSpecYaml(array $sqlite): string
{
    $list = $sqlite === [] ? '' : "\n      sqlite: ".json_encode($sqlite);

    return <<<YAML
schema: 1
name: n8n
slug: n8n
version: 2.0.0
category: automation
components:
  - name: n8n
backup:
  volumes:
    - component: n8n
      claim: storage
      size: 5Gi
      paths: ["/home/node/.n8n"]{$list}
YAML;
}

/** @return array<string, mixed> */
function backupSqliteWorkload(string $kind = 'Deployment'): array
{
    return [
        'kind' => $kind,
        'spec' => [
            'replicas' => 1,
            'selector' => ['matchLabels' => ['app' => 'n8n', 'instance' => BACKUP_SQLITE_INSTANCE]],
            'template' => ['spec' => [
                'containers' => [[
                    'name' => 'n8n',
                    'volumeMounts' => [['name' => 'storage', 'mountPath' => '/home/node/.n8n']],
                ]],
                'volumes' => [['name' => 'storage', 'persistentVolumeClaim' => ['claimName' => BACKUP_SQLITE_PVC]]],
            ]],
        ],
    ];
}

/** @param list<string> $sqlite */
function backupSqliteFakes(array $sqlite = ['/home/node/.n8n/n8n.db'], string $kind = 'Deployment', array $overrides = []): array
{
    FakeToolRegistry::install([[
        'tool' => 'n8n',
        'instance' => BACKUP_SQLITE_INSTANCE,
        'host' => 'n8n.example.com',
        'namespace' => BACKUP_SQLITE_NS,
        'source' => 'data',
        'spec_configmap' => 'n8n-app-spec-'.BACKUP_SQLITE_INSTANCE,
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
        '*n8n-app-spec-*' => Process::result(output: json_encode(['data' => ['spec.yaml' => backupSqliteSpecYaml($sqlite)]])),
        '*get namespace -o jsonpath*' => Process::result(output: 'larakube-shared larakube-plex '.BACKUP_SQLITE_NS),
        '*get deployment -n larakube-shared -o jsonpath*' => Process::result(output: ''),
        '*get deployment -n larakube-plex -o jsonpath*' => Process::result(output: 'seaweedfs postgres'),
        '*get deployment -n '.BACKUP_SQLITE_NS.' -o jsonpath*' => Process::result(output: 'n8n-'.BACKUP_SQLITE_INSTANCE),
        '*get deploy n8n-'.BACKUP_SQLITE_INSTANCE.' -n '.BACKUP_SQLITE_NS.' -o json' => Process::result(output: json_encode(backupSqliteWorkload($kind))),
        '*pg_database*' => Process::result(output: 'n8n'),
        '*get pods -n '.BACKUP_SQLITE_NS.'*' => Process::result(output: 'node-1'),
    ], $overrides, ['*' => Process::result(output: '')]);
}

function backupSqliteTarget(): ?array
{
    $inventory = new class
    {
        use InteractsWithBackup;

        public function volumes(): array
        {
            return $this->backupVolumeTargets('kubectl');
        }
    };

    return collect($inventory->volumes())->firstWhere('name', BACKUP_SQLITE_PVC);
}

/** @return list<array<string, mixed>> */
function backupSqliteDocs(string $manifest): array
{
    return array_map(
        fn (string $d) => Yaml::parse($d),
        array_values(array_filter(array_map('trim', preg_split('/^---$/m', $manifest)), fn (string $d) => $d !== '')),
    );
}

test('a package volume listing SQLite databases carries what the helper pod needs', function (): void {
    Process::fake(backupSqliteFakes());

    expect(backupSqliteTarget())->toMatchArray([
        'sqlite' => ['/home/node/.n8n/n8n.db'],
        'claim' => BACKUP_SQLITE_PVC,
        'mountPath' => '/home/node/.n8n',
        'subPath' => '',
        'selector' => 'app=n8n,instance='.BACKUP_SQLITE_INSTANCE,
        'kind' => 'deploy',
    ]);
});

test('a SQLite path outside the volume or with .. in it is dropped', function (): void {
    Process::fake(backupSqliteFakes(['/etc/other.db', '/home/node/.n8n/../escape.db', '/home/node/.n8n/keep.db']));

    expect(backupSqliteTarget()['sqlite'])->toBe(['/home/node/.n8n/keep.db']);
});

test('a volume whose SQLite paths are all invalid is archived with plain tar', function (): void {
    Process::fake(backupSqliteFakes(['/etc/other.db', '/home/node/.n8n/../x.db']));

    expect(backupSqliteTarget())->not->toHaveKey('sqlite');
});

test('a volume without SQLite databases is untouched', function (): void {
    Process::fake(backupSqliteFakes([]));

    expect(backupSqliteTarget())->not->toHaveKeys(['sqlite', 'claim', 'selector']);
});

test('a StatefulSet volume gets no SQLite helper', function (): void {
    Process::fake(backupSqliteFakes(kind: 'StatefulSet'));

    $target = backupSqliteTarget();

    expect($target['kind'])->toBe('statefulset')
        ->and($target)->not->toHaveKey('sqlite');
});

test('backup:run archives a SQLite volume through a helper pod and removes it', function (): void {
    Process::fake(backupSqliteFakes());
    $pod = SqliteSnapshot::podName(BACKUP_SQLITE_PVC);

    $this->artisan('backup:run local --no-interaction');

    Process::assertRan(fn ($job) => str_contains($job->command, 'get pods -n '.BACKUP_SQLITE_NS.' -l')
        && str_contains($job->command, 'app=n8n,instance='.BACKUP_SQLITE_INSTANCE));
    Process::assertRan(fn ($job) => str_contains($job->command, 'apply -f -')
        && str_contains((string) $job->input, '"nodeName":"node-1"'));
    Process::assertRan(fn ($job) => str_contains($job->command, 'wait --for=condition=Ready pod/'.$pod));
    Process::assertRan(fn ($job) => str_contains($job->command, 'exec pod/'.$pod)
        && str_contains($job->command, '.backup'));
    Process::assertRan(fn ($job) => str_contains($job->command, 'delete pod '.$pod.' -n '.BACKUP_SQLITE_NS)
        && str_contains($job->command, '--wait=false'));
    Process::assertNotRan(fn ($job) => str_contains($job->command, 'exec deploy/n8n-'.BACKUP_SQLITE_INSTANCE));
});

test('backup:run still deletes the helper pod when the archive fails', function (): void {
    $pod = SqliteSnapshot::podName(BACKUP_SQLITE_PVC);
    Process::fake(backupSqliteFakes(overrides: [
        '*exec pod/'.$pod.'*' => Process::result(output: '', exitCode: 1),
    ]));

    $this->artisan('backup:run local --no-interaction')->assertExitCode(1);

    Process::assertRan(fn ($job) => str_contains($job->command, 'exec pod/'.$pod));
    Process::assertRan(fn ($job) => str_contains($job->command, 'delete pod '.$pod.' -n '.BACKUP_SQLITE_NS)
        && str_contains($job->command, '--wait=false'));
});

test('the nightly job grants pod access only in the namespace holding a SQLite volume', function (): void {
    Process::fake(backupSqliteFakes());

    $rendered = app(BackupSchedule::class)->render('kubectl', '17 3 * * *', 'UTC', 7);
    $docs = backupSqliteDocs($rendered['manifest']);
    $role = collect($docs)->first(fn (array $d) => ($d['kind'] ?? null) === 'ClusterRole' && $d['metadata']['name'] === 'larakube-backup-helper');
    $bindings = collect($docs)->filter(fn (array $d) => ($d['kind'] ?? null) === 'RoleBinding' && $d['metadata']['name'] === 'larakube-backup-helper');

    expect($role['rules'][0]['resources'])->toBe(['pods'])
        ->and($bindings->pluck('metadata.namespace')->all())->toBe([BACKUP_SQLITE_NS])
        ->and($rendered['manifest'])->toContain('sqlite_helper_archive '.BACKUP_SQLITE_NS.' '.SqliteSnapshot::podName(BACKUP_SQLITE_PVC));
});

test('the nightly job grants no pod access when no volume holds SQLite', function (): void {
    Process::fake(backupSqliteFakes([]));

    $rendered = app(BackupSchedule::class)->render('kubectl', '17 3 * * *', 'UTC', 7);

    expect($rendered['manifest'])->not->toContain('larakube-backup-helper')
        ->and($rendered['manifest'])->not->toContain('sqlite_helper_archive '.BACKUP_SQLITE_NS);
});
