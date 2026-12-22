<?php

namespace App\Support;

/**
 * A consistent archive of a volume holding live SQLite databases.
 *
 * `tar` inside the running app can copy a database and its write-ahead log out of step. Instead
 * a helper pod on the app's node mounts the same claim at the same path, takes SQLite's online
 * backup of each listed database, and streams a `tar` of the volume with those copies in place
 * of the live files. The archive has the layout a plain `tar` of the same paths gives, so a
 * restore needs nothing different. Used by `backup:run` and the nightly CronJob alike.
 */
final class SqliteSnapshot
{
    public const HELPER_LABEL = 'larakube.app/backup-helper';

    /** The helper pod's name for a volume: stable, so a leftover from a failed run is replaced. */
    public static function podName(string $claim): string
    {
        return 'larakube-backup-'.substr(hash('sha256', $claim), 0, 12);
    }

    /**
     * The helper pod. `$node` is the node the app's pod runs on: a ReadWriteOnce claim can be
     * mounted by several pods, but only on one node.
     *
     * @param  array{namespace: string, claim: string, mountPath: string, subPath?: string|null}  $target
     * @return array<string, mixed>
     */
    public static function helperPod(array $target, string $node): array
    {
        $mount = ['name' => 'data', 'mountPath' => $target['mountPath']];
        if (($target['subPath'] ?? '') !== '') {
            $mount['subPath'] = $target['subPath'];
        }

        return [
            'apiVersion' => 'v1',
            'kind' => 'Pod',
            'metadata' => [
                'name' => self::podName($target['claim']),
                'namespace' => $target['namespace'],
                'labels' => [self::HELPER_LABEL => 'true', 'app.kubernetes.io/managed-by' => 'larakube'],
            ],
            'spec' => [
                'nodeName' => $node,
                'restartPolicy' => 'Never',
                'activeDeadlineSeconds' => 3600,
                'terminationGracePeriodSeconds' => 0,
                'automountServiceAccountToken' => false,
                'containers' => [[
                    'name' => 'tools',
                    'image' => BackupTools::IMAGE,
                    'command' => ['sleep', '3600'],
                    'volumeMounts' => [$mount],
                    'resources' => [
                        'requests' => ['cpu' => '50m', 'memory' => '64Mi'],
                        'limits' => ['cpu' => '1', 'memory' => '512Mi'],
                    ],
                ]],
                'volumes' => [['name' => 'data', 'persistentVolumeClaim' => ['claimName' => $target['claim']]]],
            ],
        ];
    }

    /**
     * The script the helper runs: it writes the gzipped archive to stdout. `$paths` share one
     * directory (as for every volume archive); each of `$databases` lies under one of them. A
     * listed database that doesn't exist (the app runs on another database) is left out.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $databases
     */
    public static function archiveScript(array $paths, array $databases): string
    {
        $dir = dirname($paths[0]);
        $bases = implode(' ', array_map(fn (string $p): string => escapeshellarg(basename($p)), $paths));

        $lines = ['set -e', 'SNAP=$(mktemp -d)', 'EXCLUDES=""', 'SNAPS=""', 'TRANSFORMS=""'];

        foreach (array_values($databases) as $i => $db) {
            $relative = ltrim(substr($db, strlen(rtrim($dir, '/'))), '/');
            $snap = "__larakube_sqlite_{$i}";
            $quotedDb = escapeshellarg($db);

            $lines[] = "if [ -f {$quotedDb} ]; then";
            // SQLite's online backup: a consistent copy while the app keeps writing.
            // Waits up to 5s for the app's write lock instead of failing.
            $lines[] = "  sqlite3 -cmd '.timeout 5000' {$quotedDb} \".backup '\$SNAP/{$snap}'\"";
            // Opening the database as root may have created its -wal/-shm: give them back to
            // the database's owner, or the app could no longer open them.
            $lines[] = "  for f in {$quotedDb}-wal {$quotedDb}-shm; do if [ -e \"\$f\" ]; then chown \"\$(stat -c %u:%g {$quotedDb})\" \"\$f\"; fi; done";
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                $lines[] = '  EXCLUDES="$EXCLUDES --exclude='.escapeshellarg($relative.$suffix).'"';
            }
            $lines[] = "  SNAPS=\"\$SNAPS {$snap}\"";
            $lines[] = '  TRANSFORMS="$TRANSFORMS --transform='.escapeshellarg("s,^{$snap}\$,{$relative},").'"';
            $lines[] = 'fi';
        }

        $lines[] = 'eval "tar czf - -C '.escapeshellarg($dir).' $EXCLUDES '.$bases.' ${SNAPS:+-C \"$SNAP\" $TRANSFORMS $SNAPS}"';

        return implode("\n", $lines)."\n";
    }
}
