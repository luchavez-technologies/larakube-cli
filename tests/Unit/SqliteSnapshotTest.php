<?php

use App\Support\BackupTools;
use App\Support\SqliteSnapshot;

function sqliteSnapshotTarget(array $overrides = []): array
{
    return array_merge([
        'namespace' => 'larakube-n8n',
        'claim' => 'n8n-storage-n8n-example-com',
        'mountPath' => '/home/node/.n8n',
    ], $overrides);
}

test('the helper pod name is stable and DNS-safe', function (): void {
    $name = SqliteSnapshot::podName('n8n-storage-n8n-example-com');

    expect($name)->toBe(SqliteSnapshot::podName('n8n-storage-n8n-example-com'))
        ->and($name)->toStartWith('larakube-backup-')
        ->and(strlen($name))->toBeLessThanOrEqual(63)
        ->and($name)->toMatch('/^[a-z0-9]([-a-z0-9]*[a-z0-9])?$/')
        ->and(SqliteSnapshot::podName(str_repeat('x', 300)))->toHaveLength(strlen($name))
        ->and(SqliteSnapshot::podName('other-claim'))->not->toBe($name);
});

test('the helper pod runs on the given node and mounts the claim at the same path', function (): void {
    $pod = SqliteSnapshot::helperPod(sqliteSnapshotTarget(), 'node-7');

    expect($pod['kind'])->toBe('Pod')
        ->and($pod['metadata']['name'])->toBe(SqliteSnapshot::podName('n8n-storage-n8n-example-com'))
        ->and($pod['metadata']['namespace'])->toBe('larakube-n8n')
        ->and($pod['metadata']['labels'])->toHaveKey(SqliteSnapshot::HELPER_LABEL, 'true')
        ->and($pod['spec']['nodeName'])->toBe('node-7')
        ->and($pod['spec']['restartPolicy'])->toBe('Never')
        ->and($pod['spec']['containers'][0]['image'])->toBe(BackupTools::IMAGE)
        ->and($pod['spec']['containers'][0]['volumeMounts'])->toBe([['name' => 'data', 'mountPath' => '/home/node/.n8n']])
        ->and($pod['spec']['volumes'][0]['persistentVolumeClaim']['claimName'])->toBe('n8n-storage-n8n-example-com');
});

test('the helper pod mount carries a subPath only when one is set', function (): void {
    $without = SqliteSnapshot::helperPod(sqliteSnapshotTarget(['subPath' => '']), 'n');
    $with = SqliteSnapshot::helperPod(sqliteSnapshotTarget(['subPath' => 'data']), 'n');

    expect($without['spec']['containers'][0]['volumeMounts'][0])->not->toHaveKey('subPath')
        ->and($with['spec']['containers'][0]['volumeMounts'][0]['subPath'])->toBe('data');
});

test('the archive script takes an online backup and swaps it in for the live files', function (): void {
    $script = SqliteSnapshot::archiveScript(['/home/node/.n8n'], ['/home/node/.n8n/n8n.db']);

    expect($script)->toContain("sqlite3 -cmd '.timeout 5000'")
        ->and($script)->toContain('.backup')
        ->and($script)->toContain("--exclude='.n8n/n8n.db'")
        ->and($script)->toContain("--exclude='.n8n/n8n.db-wal'")
        ->and($script)->toContain("--exclude='.n8n/n8n.db-shm'")
        ->and($script)->toContain("--exclude='.n8n/n8n.db-journal'")
        ->and($script)->toContain("--transform='s,^__larakube_sqlite_0\$,.n8n/n8n.db,'")
        ->and($script)->toContain("tar czf - -C '/home/node'")
        ->and($script)->toContain("'.n8n'")
        ->and($script)->toContain("if [ -f '/home/node/.n8n/n8n.db' ]; then");
});

test('the archive script handles several databases and nested paths', function (): void {
    $script = SqliteSnapshot::archiveScript(['/data/app'], ['/data/app/a.db', '/data/app/sub/b.sqlite']);

    expect($script)->toContain("--exclude='app/a.db'")
        ->and($script)->toContain("--exclude='app/sub/b.sqlite-wal'")
        ->and($script)->toContain('__larakube_sqlite_1')
        ->and(substr_count($script, "if [ -f '"))->toBe(2);
});

test('the archive script is balanced and skips a database that is not there', function (): void {
    $script = SqliteSnapshot::archiveScript(['/home/node/.n8n'], ['/home/node/.n8n/n8n.db', '/home/node/.n8n/other.db']);

    // Structure only: the shell is never run on the host.
    expect($script)->toStartWith("set -e\n")
        ->and(substr_count($script, "\nfi\n"))->toBe(2)
        ->and(substr_count($script, "if [ -f '"))->toBe(2)
        ->and($script)->toEndWith("\n");
});
