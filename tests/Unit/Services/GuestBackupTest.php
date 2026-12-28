<?php

use App\Services\GuestBackup;
use App\Support\BackupTools;
use Illuminate\Support\Facades\Process;

/** @return array<string, mixed> */
function guestBackupPlan(): array
{
    return [
        'databases' => [[
            'name' => 'n8n_flow_abc', 'engine' => 'postgres', 'image' => 'postgres:17.12',
            'host' => 'postgres.larakube-plex.svc.cluster.local', 'port' => '5432',
            'user' => 'n8n_flow_abc', 'database' => 'n8n_flow_abc', 'secret' => 'n8n-flow-abc-database', 'key' => 'DB_PASSWORD',
        ]],
        'buckets' => [[
            'name' => 'n8n-flow-abc-storage', 'endpoint' => 'http://seaweedfs.larakube-plex.svc.cluster.local:8333', 'secret' => 'n8n-flow-abc-storage',
        ]],
        'volumes' => [
            ['name' => 'n8n-data-flow-abc', 'deployment' => 'n8n-flow-abc', 'kind' => 'deploy', 'claim' => 'n8n-data-flow-abc', 'mountPath' => '/home/node/.n8n', 'subPath' => '', 'paths' => ['/home/node/.n8n'], 'sqlite' => ['/home/node/.n8n/database.sqlite']],
            ['name' => 'files-flow-abc', 'deployment' => 'files-flow-abc', 'kind' => 'deploy', 'claim' => 'files-flow-abc', 'mountPath' => '/srv', 'subPath' => 'data', 'paths' => ['/srv/files'], 'sqlite' => []],
        ],
        'secrets' => [['name' => 'n8n-flow-abc-credentials']],
        'unreachable' => ['volume stopped-app-data'],
        'owners' => [
            'database:n8n_flow_abc' => ['app' => 'n8n', 'instance' => 'flow-abc', 'role' => 'postgres'],
            'volume:n8n-data-flow-abc' => ['app' => 'n8n', 'instance' => 'flow-abc', 'role' => 'n8n-data'],
            'secret:bad\'name' => ['app' => 'n8n', 'instance' => 'flow-abc', 'role' => 'keys'],
        ],
    ];
}

test('the renter job never touches the Kubernetes API and reads with each app own logins', function (): void {
    $job = (new GuestBackup)->job('abc123', guestBackupPlan(), 'larakube-backup-now');
    $pod = $job['spec']['template']['spec'];

    expect($job['metadata']['namespace'])->toBe('larakube-guest-abc123')
        ->and($pod['automountServiceAccountToken'])->toBeFalse()
        ->and($pod)->not->toHaveKey('serviceAccountName')
        ->and($job['spec']['backoffLimit'])->toBe(0);

    $steps = collect($pod['initContainers'])->keyBy('name');
    expect($steps->keys()->all())->toBe(['start', 'volume-0', 'volume-1', 'database-0', 'bucket-0', 'keys', 'encrypt']);

    // The dump runs the Commons' own image, as the app's own login.
    $db = $steps['database-0'];
    expect($db['image'])->toBe('postgres:17.12')
        ->and(collect($db['env'])->firstWhere('name', 'DB_PASSWORD')['valueFrom']['secretKeyRef'])->toBe(['name' => 'n8n-flow-abc-database', 'key' => 'DB_PASSWORD'])
        ->and($db['command'][2])->toContain('pg_dump')->toContain('--no-owner');

    // Buckets with the app's own storage key.
    expect(collect($steps['bucket-0']['env'])->firstWhere('name', 'AWS_ACCESS_KEY_ID')['valueFrom']['secretKeyRef']['name'])->toBe('n8n-flow-abc-storage');

    // Volumes mounted at the app's own path; only a SQLite volume is writable.
    $sqliteMount = collect($steps['volume-0']['volumeMounts'])->firstWhere('name', 'vol-0');
    $filesMount = collect($steps['volume-1']['volumeMounts'])->firstWhere('name', 'vol-1');
    expect($sqliteMount)->toBe(['name' => 'vol-0', 'mountPath' => '/home/node/.n8n'])
        ->and($filesMount)->toBe(['name' => 'vol-1', 'mountPath' => '/srv', 'subPath' => 'data', 'readOnly' => true])
        ->and($steps['volume-0']['command'][2])->toContain('sqlite3');

    // Something not running is named as missing from the start.
    expect($steps['start']['command'][2])->toContain("echo 'volume stopped-app-data' >> MISSING");

    // Encrypted to the renter's public key only.
    expect($steps['encrypt']['command'][2])->toContain('age -r "$RECIPIENT"')
        ->and(collect($steps['encrypt']['env'])->firstWhere('name', 'RECIPIENT')['valueFrom']['secretKeyRef'])->toBe(['name' => 'larakube-backup-config', 'key' => 'recipient']);

    $upload = $pod['containers'][0];
    expect($upload['image'])->toBe(BackupTools::IMAGE)
        ->and($upload['command'][2])->toContain('"encryption":"age"')->toContain('"scope":"guest:%s"')->toContain('bkt-*) KIND=bucket');
});

test('the renter job asks the quota for one step at a time', function (): void {
    $pod = (new GuestBackup)->job('abc123', guestBackupPlan(), 'x')['spec']['template']['spec'];

    foreach ([...$pod['initContainers'], ...$pod['containers']] as $container) {
        expect($container['resources']['requests'])->toBe(['memory' => '64Mi', 'cpu' => '50m'])
            ->and($container['resources']['limits']['memory'])->toBe('256Mi');
    }
});

test('the renter schedule keeps its pruning on the CronJob', function (): void {
    $cron = (new GuestBackup)->cronJob('abc123', guestBackupPlan(), '17 3 * * *', 'Asia/Manila', 14);

    expect($cron['metadata']['namespace'])->toBe('larakube-guest-abc123')
        ->and($cron['metadata']['annotations']['larakube.app/prune-after-days'])->toBe('14')
        ->and($cron['spec']['timeZone'])->toBe('Asia/Manila')
        ->and($cron['spec']['concurrencyPolicy'])->toBe('Forbid')
        ->and($cron['spec']['jobTemplate']['spec']['template']['spec']['containers'][0]['command'][2])->toContain('- 14 * 86400 ))');
});

test('nothing is refreshed for a renter with no schedule', function (): void {
    Process::fake(['*get cronjob larakube-backup*' => Process::result(output: '')]);

    expect((new GuestBackup)->refreshIfScheduled('kubectl --context kiri', 'abc123'))->toBeNull();
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'apply'));
});

test('a renter backup lives in its own folder, never the server-wide one', function (): void {
    $upload = (new GuestBackup)->cronJob('abc123', guestBackupPlan(), '17 3 * * *', 'UTC', 7)['spec']['jobTemplate']['spec']['template']['spec']['containers'][0]['command'][2];

    expect($upload)->toContain('PREFIX="larakube-guest-abc123/$(cat STAMP)"')
        ->toContain('--prefix "larakube-guest-abc123/"')
        ->not->toContain('larakube/');
});

test('renter backup pods run under the backup class, which is made before any pod needs it', function (): void {
    $applied = [];
    Process::fake(['*' => function ($process) use (&$applied) {
        $applied[] = str_contains((string) $process->input, 'kind: PriorityClass') ? 'class' : 'job';

        return Process::result(output: 'configured');
    }]);
    $job = (new GuestBackup)->job('abc123', guestBackupPlan(), 'x');

    expect($job['spec']['template']['spec']['priorityClassName'])->toBe('larakube-backup');

    (new GuestBackup)->apply('kubectl --context kiri', $job);

    expect($applied)->toBe(['class', 'job']);
});

test('a renter backup records which app each item belongs to', function (): void {
    $upload = (new GuestBackup)->job('abc123', guestBackupPlan(), 'backup-now')['spec']['template']['spec']['containers'][0]['command'][2];

    expect($upload)->toContain(<<<'SH'
    'database:n8n_flow_abc') OWNER=',"app":"n8n","instance":"flow-abc","role":"postgres"' ;;
SH)
        ->toContain("'volume:n8n-data-flow-abc') OWNER=")
        ->toContain('$(stat -c%s "$f")$OWNER},')
        ->not->toContain("bad'name");
});

test('pruning works out its cutoff without asking date for "N days ago", which the tools image cannot read', function (): void {
    $upload = (new GuestBackup)->cronJob('abc123', guestBackupPlan(), '17 3 * * *', 'UTC', 7)['spec']['jobTemplate']['spec']['template']['spec']['containers'][0]['command'][2];

    expect($upload)->toContain('CUTOFF=$(( $(date -u +%s) - 7 * 86400 ))')
        ->not->toContain(' days"');
});
