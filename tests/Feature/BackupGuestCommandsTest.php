<?php

use App\Exceptions\MissingFlagException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

/**
 * A rented space `larakube-guest-abc123` with its own backup destination. Secret reads are
 * faked per key; the '*' catch-all is appended last so it never swallows a specific pattern.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function backupGuestFakes(array $overrides = [], bool $configured = true): array
{
    $val = fn (string $v) => Process::result(output: base64_encode($v));
    $config = $configured ? [
        '*larakube-backup-config*larakube-guest-abc123*bucket*' => $val('renter-backups'),
        '*larakube-backup-config*larakube-guest-abc123*endpoint*' => $val('https://acct.r2.cloudflarestorage.com'),
        '*larakube-backup-config*larakube-guest-abc123*access-key*' => $val('AK'),
        '*larakube-backup-config*larakube-guest-abc123*secret-key*' => $val('SK'),
        '*larakube-backup-config*larakube-guest-abc123*region*' => $val('auto'),
        '*larakube-backup-config*larakube-guest-abc123*recipient*' => $val('age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7'),
    ] : [];

    return array_merge($config, [
        '*get namespace larakube-guest-abc123*' => Process::result(output: 'namespace/larakube-guest-abc123'),
        '*get namespace -o jsonpath*' => Process::result(output: 'larakube-shared larakube-plex larakube-guest-abc123'),
    ], $overrides, ['*' => Process::result(output: '')]);
}

function backupGuestApplied(): ?array
{
    $applied = null;
    Process::assertRan(function ($process) use (&$applied): bool {
        if (! str_contains((string) $process->command, 'apply -f -')) {
            return false;
        }
        $applied = json_decode((string) $process->input, true);

        return is_array($applied) && in_array($applied['kind'] ?? null, ['CronJob', 'Job'], true);
    });

    return $applied;
}

test('backup:init --guest stores the destination and only the public key in the renter space', function (): void {
    Process::fake(backupGuestFakes(configured: false));
    putenv('LARAKUBE_BACKUP_SECRET_KEY=SK');

    try {
        $this->artisan('backup:init local --no-interaction --guest=abc123 --context=kiri '
            .'--endpoint=https://acct.r2.cloudflarestorage.com --bucket=renter-backups --access-key=AK '
            .'--recipient=age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7')
            ->assertExitCode(0)
            ->expectsOutputToContain('larakube-guest-abc123')
            ->doesntExpectOutputToContain('AGE-SECRET-KEY');
    } finally {
        putenv('LARAKUBE_BACKUP_SECRET_KEY');
    }

    Process::assertRan(function ($process): bool {
        $secret = json_decode((string) $process->input, true);

        return str_contains((string) $process->command, 'apply')
            && ($secret['metadata']['namespace'] ?? null) === 'larakube-guest-abc123'
            && ($secret['metadata']['name'] ?? null) === 'larakube-backup-config'
            && isset($secret['data']['recipient'])
            && ! isset($secret['data']['passphrase']);
    });
});

test('backup:init --guest never makes a secret key in a run nobody watches', function (): void {
    Process::fake(backupGuestFakes(configured: false));
    putenv('LARAKUBE_BACKUP_SECRET_KEY=SK');

    try {
        expect(fn () => Artisan::call('backup:init', [
            'environment' => 'local',
            '--guest' => 'abc123',
            '--context' => 'kiri',
            '--endpoint' => 'https://acct.r2.cloudflarestorage.com',
            '--bucket' => 'renter-backups',
            '--access-key' => 'AK',
            '--no-interaction' => true,
        ]))->toThrow(MissingFlagException::class);
    } finally {
        putenv('LARAKUBE_BACKUP_SECRET_KEY');
    }
});

test('backup:init --guest refuses a public key that is not one', function (): void {
    Process::fake(backupGuestFakes(configured: false));
    putenv('LARAKUBE_BACKUP_SECRET_KEY=SK');

    try {
        $this->artisan('backup:init local --no-interaction --guest=abc123 --context=kiri '
            .'--endpoint=https://acct.r2.cloudflarestorage.com --bucket=renter-backups --access-key=AK --recipient=age1nope')
            ->assertExitCode(1)
            ->expectsOutputToContain('not an age public key');
    } finally {
        putenv('LARAKUBE_BACKUP_SECRET_KEY');
    }
});

test('backup:schedule --guest puts the CronJob in the renter space', function (): void {
    Process::fake(backupGuestFakes(['*apply -f -*' => Process::result(output: 'created')]));

    $this->artisan('backup:schedule local --no-interaction --guest=abc123 --context=kiri --cron="17 4 * * *" --timezone=Asia/Manila')
        ->assertExitCode(0)
        ->expectsOutputToContain('Backups scheduled for larakube-guest-abc123');

    $cron = backupGuestApplied();
    expect($cron['kind'])->toBe('CronJob')
        ->and($cron['metadata']['namespace'])->toBe('larakube-guest-abc123')
        ->and($cron['spec']['schedule'])->toBe('17 4 * * *')
        ->and($cron['spec']['jobTemplate']['spec']['template']['spec']['automountServiceAccountToken'])->toBeFalse();

    // Nothing is granted anywhere: the renter's job has no cluster access at all.
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->input, 'RoleBinding'));
});

test('backup:schedule --guest needs a destination first', function (): void {
    Process::fake(backupGuestFakes(configured: false));

    $this->artisan('backup:schedule local --no-interaction --guest=abc123 --context=kiri --timezone=UTC')
        ->assertExitCode(1)
        ->expectsOutputToContain('backup:init local --guest=abc123');
});

test('backup:run --guest starts the job in the renter space and reports the backup', function (): void {
    Process::fake(backupGuestFakes([
        '*apply -f -*' => Process::result(output: 'job created'),
        '*get job larakube-backup-*' => Process::result(output: '{"succeeded":1}'),
        '*logs job/larakube-backup-*' => Process::result(output: "stored s3://renter-backups/larakube-guest-abc123/2026-12-24-031700/\n"),
    ]));

    $this->artisan('backup:run local --guest=abc123 --context=kiri')
        ->assertExitCode(0)
        ->expectsOutputToContain('2026-12-24-031700');

    expect(backupGuestApplied()['kind'])->toBe('Job');
});

test('backup:run --guest fails when items could not be reached', function (): void {
    Process::fake(backupGuestFakes([
        '*apply -f -*' => Process::result(output: 'job created'),
        '*get job larakube-backup-*' => Process::result(output: '{"failed":1}'),
        '*logs job/larakube-backup-*' => Process::result(output: "stored s3://renter-backups/larakube-guest-abc123/2026-12-24-031700/\nINCOMPLETE — not in this backup: volume x\n"),
    ]));

    $this->artisan('backup:run local --guest=abc123 --context=kiri')
        ->assertExitCode(1)
        ->expectsOutputToContain('some items could not be reached');
});

test('backup:unschedule --guest removes only the renter CronJob', function (): void {
    Process::fake(backupGuestFakes(['*get cronjob larakube-backup -n *' => Process::result(output: 'larakube-backup   17 3 * * *')]));

    $this->artisan('backup:unschedule local --guest=abc123 --context=kiri --force')
        ->assertExitCode(0)
        ->expectsOutputToContain('larakube-guest-abc123 stopped');

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, "delete cronjob/larakube-backup -n 'larakube-guest-abc123'"));
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'clusterrole'));
});

test('a renter token that is not one is refused before anything runs', function (): void {
    Process::fake(backupGuestFakes());

    expect(fn () => Artisan::call('backup:run', ['environment' => 'local', '--guest' => '../evil', '--context' => 'kiri']))
        ->toThrow(InvalidArgumentException::class);
});

function backupGuestManifest(): string
{
    return (string) json_encode(['version' => 1, 'taken_at' => '2026-12-24T03:17:00Z', 'encryption' => 'age', 'scope' => 'guest:abc123', 'items' => [
        ['kind' => 'database', 'name' => 'n8n_flow_abc', 'object' => 'db-n8n_flow_abc.sql.gz.age', 'bytes' => 2048],
        ['kind' => 'bucket', 'name' => 'n8n-flow-abc-storage', 'object' => 'bkt-n8n-flow-abc-storage.tar.gz.age', 'bytes' => 512],
    ], 'missing' => [], 'paused' => []]);
}

test('backup:restore --guest says how to get age when it is missing', function (): void {
    Process::fake(backupGuestFakes([
        '*manifest.json*' => Process::result(output: backupGuestManifest()),
        'command -v age' => Process::result(exitCode: 1),
    ]));

    $this->artisan('backup:restore local --guest=abc123 --context=kiri --backup=2026-12-24-031700 --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain('brew install age');
});

test('backup:restore --guest needs the secret key when it cannot ask', function (): void {
    Process::fake(backupGuestFakes([
        '*manifest.json*' => Process::result(output: backupGuestManifest()),
        'command -v age' => Process::result(output: '/opt/homebrew/bin/age'),
    ]));

    $this->artisan('backup:restore local --guest=abc123 --context=kiri --backup=2026-12-24-031700 --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain('--identity=');

    $this->artisan('backup:restore local --guest=abc123 --context=kiri --backup=2026-12-24-031700 --no-interaction --identity=/nonexistent/key.txt')
        ->assertExitCode(1)
        ->expectsOutputToContain("Can't read the secret key file");
});

test('backup:restore --guest lists the renter buckets with the rest', function (): void {
    Process::fake(backupGuestFakes([
        '*manifest.json*' => Process::result(output: backupGuestManifest()),
        'command -v age' => Process::result(output: '/opt/homebrew/bin/age'),
    ]));
    $key = tempnam(sys_get_temp_dir(), 'agekey');

    try {
        $this->artisan('backup:restore local --guest=abc123 --context=kiri --backup=2026-12-24-031700 --no-interaction --dry-run --identity='.$key)
            ->assertExitCode(0)
            ->expectsOutputToContain('1 buckets');
    } finally {
        @unlink((string) $key);
    }
});

test('a scheduled renter backup that lands hands the space over from the server backup', function (): void {
    Process::fake(backupGuestFakes([
        '*apply -f -*' => Process::result(output: 'job created'),
        '*get job larakube-backup-*' => Process::result(output: '{"succeeded":1}'),
        '*logs job/larakube-backup-*' => Process::result(output: "stored s3://renter-backups/larakube-guest-abc123/2026-12-24-031700/\n"),
        "*get cronjob larakube-backup -n 'larakube-guest-abc123' -o name*" => Process::result(output: 'cronjob.batch/larakube-backup'),
    ]));

    $this->artisan('backup:run local --guest=abc123 --context=kiri')
        ->assertExitCode(0)
        ->expectsOutputToContain('now leaves this space to its renter');

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, "label namespace 'larakube-guest-abc123' 'larakube.app/backed-up-by=renter' --overwrite"));
});

test('a one-off renter backup without a schedule leaves the server backup covering the space', function (): void {
    Process::fake(backupGuestFakes([
        '*apply -f -*' => Process::result(output: 'job created'),
        '*get job larakube-backup-*' => Process::result(output: '{"succeeded":1}'),
        '*logs job/larakube-backup-*' => Process::result(output: "stored s3://renter-backups/larakube-guest-abc123/2026-12-24-031700/\n"),
    ]));

    $this->artisan('backup:run local --guest=abc123 --context=kiri')->assertExitCode(0);

    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'label namespace'));
});

test('a renter backup that fails never hands the space over', function (): void {
    Process::fake(backupGuestFakes([
        '*apply -f -*' => Process::result(output: 'job created'),
        '*get job larakube-backup-*' => Process::result(output: '{"failed":1}'),
        "*get cronjob larakube-backup -n 'larakube-guest-abc123' -o name*" => Process::result(output: 'cronjob.batch/larakube-backup'),
    ]));

    $this->artisan('backup:run local --guest=abc123 --context=kiri')->assertExitCode(1);

    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'label namespace'));
});

test('backup:schedule --guest takes the first backup at once', function (): void {
    Process::fake(backupGuestFakes([
        '*apply -f -*' => Process::result(output: 'created'),
        '*get job larakube-backup-*' => Process::result(output: '{"succeeded":1}'),
        '*logs job/larakube-backup-*' => Process::result(output: "stored s3://renter-backups/larakube-guest-abc123/2026-12-24-031700/\n"),
        "*get cronjob larakube-backup -n 'larakube-guest-abc123' -o name*" => Process::result(output: 'cronjob.batch/larakube-backup'),
    ]));

    $this->artisan('backup:schedule local --no-interaction --guest=abc123 --context=kiri --timezone=UTC')
        ->assertExitCode(0)
        ->expectsOutputToContain('First backup:');
});

test('backup:unschedule --guest gives the space back to the server backup', function (): void {
    Process::fake(backupGuestFakes(['*get cronjob larakube-backup -n *' => Process::result(output: 'larakube-backup   17 3 * * *')]));

    $this->artisan('backup:unschedule local --guest=abc123 --context=kiri --force')
        ->assertExitCode(0)
        ->expectsOutputToContain('covers it again');

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, "label namespace 'larakube-guest-abc123' 'larakube.app/backed-up-by-' --overwrite"));
});
