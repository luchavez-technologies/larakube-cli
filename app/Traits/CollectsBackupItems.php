<?php

namespace App\Traits;

use App\Enums\DatabaseDriver;
use App\Support\SqliteSnapshot;
use Illuminate\Support\Facades\Process;

/**
 * Reads what a backup keeps (database dumps, volume archives, app Secrets) into a working folder.
 *
 * A backup uploads what these collect; moving an app to another server hands the same files
 * straight to the restore. One way to read an app's data, whatever happens to it next.
 */
trait CollectsBackupItems
{
    /**
     * Dumps each database individually, so one app can be restored without rolling every other
     * app back to the same moment.
     *
     * @param  list<string>  $databases
     * @param  list<string>  $failures
     */
    protected function collectDatabases(string $kubectl, DatabaseDriver $driver, array $databases, string $work, array &$failures): void
    {
        $service = $driver->commonsServiceName();

        foreach ($databases as $db) {
            $this->withSpin("Dumping database {$db}...", function () use ($kubectl, $db, $work, $driver, $service, &$failures): void {
                $result = Process::timeout(600)->run(
                    "{$kubectl} exec deploy/{$service} -n larakube-plex -c {$service} -- "
                    .'sh -c '.escapeshellarg($driver->commonsBackupCommand($db))
                    .' | gzip > '.escapeshellarg("{$work}/db-{$db}.sql.gz"),
                );

                if (! $result->successful() || $this->sizeOf("{$work}/db-{$db}.sql.gz") < 100) {
                    $failures[] = "database {$db}";
                }
            });
        }
    }

    /**
     * Archives volumes whose contents cannot be rebuilt from anything else.
     *
     * @param  list<array<string, mixed>>  $volumeTargets
     * @param  list<string>  $failures
     * @return list<string> the volumes of paused apps, which have no pod to archive from
     */
    protected function collectVolumes(string $kubectl, array $volumeTargets, string $work, array &$failures): array
    {
        $paused = [];

        foreach ($volumeTargets as $target) {
            $kind = (string) ($target['kind'] ?? 'deploy');

            // A paused app has no pod to archive from. Its data hasn't changed since it was
            // paused, so the run goes on and names it, instead of failing every backup.
            if ($this->workloadPaused($kubectl, $target['namespace'], $target['deployment'], $kind)) {
                $paused[] = $target['name'];

                continue;
            }

            $this->withSpin("Archiving {$target['name']}...", function () use ($kubectl, $target, $kind, $work, &$failures): void {
                // All paths share a directory (enforced by
                // ClusterToolComponentData), so one -C covers them and members
                // are stored as bare basenames — byte-identical to the layout
                // every archive taken before backupPaths became a list, which
                // is what keeps those archives restorable.
                $dir = dirname($target['paths'][0]);
                $bases = implode(' ', array_map(
                    fn (string $path): string => escapeshellarg(basename($path)),
                    $target['paths'],
                ));

                $archive = "{$work}/vol-{$target['name']}.tar.gz";

                if (isset($target['sqlite'], $target['claim'], $target['mountPath'], $target['selector'])) {
                    $ok = $this->archiveThroughSqliteHelper($kubectl, $target, $archive);
                } else {
                    $ok = Process::timeout(900)->run(
                        "{$kubectl} exec {$kind}/{$target['deployment']} -n {$target['namespace']} -c {$target['container']} -- "
                        .'tar czf - -C '.escapeshellarg($dir).' '.$bases
                        .' > '.escapeshellarg($archive),
                    )->successful();
                }

                if (! $ok || $this->sizeOf($archive) < 50) {
                    $failures[] = "volume {$target['name']}";
                }
            });
        }

        return $paused;
    }

    /**
     * Saves app Secrets: values generated at install time that data depends on, and an app's
     * connections. Only each Secret's own data is kept, never printed.
     *
     * @param  list<array{name: string, namespace: string, optional: bool}>  $secrets
     * @param  list<string>  $failures
     */
    protected function collectSecrets(string $kubectl, array $secrets, string $work, array &$failures): void
    {
        foreach ($secrets as $secret) {
            $this->withSpin("Saving keys {$secret['name']}...", function () use ($kubectl, $secret, $work, &$failures): void {
                $result = Process::timeout(120)->run(
                    "{$kubectl} get secret ".escapeshellarg($secret['name']).' -n '.escapeshellarg($secret['namespace']).' -o json',
                );
                $decoded = $result->successful() ? json_decode($result->output(), true) : null;

                if (! is_array($decoded) || ! is_array($decoded['data'] ?? null) || $decoded['data'] === []) {
                    // An app that was never connected has no such Secret, or an empty one.
                    if (! $secret['optional']) {
                        $failures[] = "keys {$secret['name']}";
                    }

                    return;
                }

                $path = "{$work}/sec-{$secret['name']}.json";
                file_put_contents($path, json_encode([
                    'name' => $secret['name'],
                    'namespace' => $secret['namespace'],
                    'type' => (string) ($decoded['type'] ?? 'Opaque'),
                    'data' => $decoded['data'],
                ], JSON_THROW_ON_ERROR));
                chmod($path, 0600);
            });
        }
    }

    /**
     * Archives a volume holding live SQLite databases through a helper pod on the app's node,
     * so each database is copied with SQLite's online backup (see SqliteSnapshot). The pod is
     * deleted afterwards, whether or not the archive succeeded.
     *
     * @param  array{namespace: string, paths: list<string>, sqlite: list<string>, claim: string, mountPath: string, subPath?: string, selector: string}  $target
     */
    private function archiveThroughSqliteHelper(string $kubectl, array $target, string $archive): bool
    {
        $ns = $target['namespace'];
        $node = trim(Process::timeout(60)->run(
            "{$kubectl} get pods -n {$ns} -l ".escapeshellarg($target['selector'])
            .' --field-selector=status.phase=Running -o jsonpath='.escapeshellarg('{.items[0].spec.nodeName}'),
        )->output());
        if ($node === '') {
            return false;
        }

        $pod = SqliteSnapshot::podName($target['claim']);
        Process::timeout(120)->run("{$kubectl} delete pod {$pod} -n {$ns} --ignore-not-found --wait=true");

        try {
            $applied = Process::timeout(60)
                ->input((string) json_encode(SqliteSnapshot::helperPod($target, $node)))
                ->run("{$kubectl} apply -f -");
            if (! $applied->successful()
                || ! Process::timeout(240)->run("{$kubectl} wait --for=condition=Ready pod/{$pod} -n {$ns} --timeout=180s")->successful()) {
                return false;
            }

            return Process::timeout(900)->run(
                "{$kubectl} exec pod/{$pod} -n {$ns} -- bash -c "
                .escapeshellarg(SqliteSnapshot::archiveScript($target['paths'], $target['sqlite']))
                .' > '.escapeshellarg($archive),
            )->successful();
        } finally {
            Process::timeout(60)->run("{$kubectl} delete pod {$pod} -n {$ns} --ignore-not-found --wait=false");
        }
    }
}
