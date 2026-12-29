<?php

namespace App\Services;

use App\Enums\DatabaseDriver;
use App\Support\BackupTools;
use App\Support\SqliteSnapshot;
use App\Traits\InteractsWithBackup;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

/**
 * A renter's own backup of their space (`larakube-guest-<token>`), into their own storage.
 *
 * The guest NetworkPolicy keeps the space away from the Kubernetes API, so unlike the
 * server-wide backup this one never uses `kubectl exec`. Its Job reaches everything directly:
 * each database with the app's own login, each bucket with the app's own storage key, each
 * volume by mounting it, and each app's keys by mounting its Secret. It encrypts with `age` to
 * the renter's public key, so the server can lock backups but never unlock them.
 */
class GuestBackup
{
    use InteractsWithBackup;

    public const string CRONJOB = 'larakube-backup';

    public const string CONFIG_SECRET = 'larakube-backup-config';

    /** Stamped on the Job's pods, so `backup:run --guest` can find the one it started. */
    public const string JOB_LABEL = 'larakube.app/guest-backup';

    /**
     * Backup pods in a rented space run under this class. The space's own quota leaves them
     * out and a small quota of their own (`guest-backup`) gives them room: the server owner
     * provides a renter's backup capacity, the renter provides the storage and the key.
     */
    public const string PRIORITY_CLASS = 'larakube-backup';

    private const string TOOLS = 'tools';

    /** @var array<string, string|null> Commons image per database engine, read once per render. */
    private array $images = [];

    /**
     * What a renter's backup covers: every app installed in their space, through what that
     * app's install recorded (bindings, its package's `backup:` list, its keys Secret).
     *
     * @return array{
     *     databases: list<array{name: string, engine: string, image: string, host: string, port: string, user: string, database: string, secret: string, key: string}>,
     *     buckets: list<array{name: string, endpoint: string, secret: string}>,
     *     volumes: list<array{name: string, deployment: string, kind: string, claim: string, mountPath: string, subPath: string, paths: list<string>, sqlite: list<string>}>,
     *     secrets: list<array{name: string, optional: bool}>,
     *     unreachable: list<string>,
     *     owners: array<string, array{app: string, instance: string, role: string}>
     * }
     */
    public function plan(string $kubectl, string $token): array
    {
        $namespace = GuestSpace::namespace($token);
        $plan = ['databases' => [], 'buckets' => [], 'volumes' => [], 'secrets' => [], 'unreachable' => [], 'owners' => []];

        foreach ($this->installedDataAppsForBackup($kubectl) as $app) {
            if ($app->namespace() !== $namespace) {
                continue;
            }

            foreach ($app->bindings() as $binding) {
                if (($binding['source'] ?? 'commons') !== 'commons') {
                    continue;
                }

                if (isset($binding['password_secret_name'], $binding['database'])) {
                    $engine = DatabaseDriver::tryFrom((string) ($binding['engine'] ?? ''));
                    $image = $engine !== null ? $this->commonsImage($kubectl, $engine) : null;

                    if ($engine === null || $image === null || $engine->tenantDumpCommand() === '') {
                        $plan['unreachable'][] = 'database '.$binding['database'];

                        continue;
                    }

                    $plan['databases'][] = [
                        'name' => (string) $binding['database'],
                        'engine' => $engine->value,
                        'image' => $image,
                        'host' => (string) ($binding['host'] ?? ''),
                        'port' => (string) ($binding['port'] ?? $engine->dbPort()),
                        'user' => (string) ($binding['user'] ?? $binding['database']),
                        'database' => (string) $binding['database'],
                        'secret' => (string) $binding['password_secret_name'],
                        'key' => (string) ($binding['password_secret_key'] ?? 'DB_PASSWORD'),
                    ];
                }

                if (isset($binding['credentials_secret'], $binding['internal_url']) && (isset($binding['buckets']) || isset($binding['bucket']))) {
                    $buckets = array_values(array_unique(array_filter(array_map('strval', (array) ($binding['buckets'] ?? [$binding['bucket']])))));
                    foreach ($buckets as $bucket) {
                        $plan['buckets'][] = [
                            'name' => $bucket,
                            'endpoint' => (string) $binding['internal_url'],
                            'secret' => (string) $binding['credentials_secret'],
                        ];
                    }
                }
            }
        }

        foreach ($this->dataAppVolumeTargets($kubectl, withMount: true) as $target) {
            if ($target['namespace'] !== $namespace) {
                continue;
            }

            // A claim not mounted by a running app can't be found, and mounting a claim that
            // doesn't exist would leave the whole Job waiting. Named instead.
            if (! isset($target['claim'], $target['mountPath'])) {
                $plan['unreachable'][] = 'volume '.$target['name'];

                continue;
            }

            $plan['volumes'][] = [
                'name' => $target['name'],
                'deployment' => $target['deployment'],
                'kind' => $target['kind'],
                'claim' => $target['claim'],
                'mountPath' => $target['mountPath'],
                'subPath' => (string) ($target['subPath'] ?? ''),
                'paths' => $target['paths'],
                'sqlite' => $target['sqlite'] ?? [],
            ];
        }

        foreach ($this->backupSecretTargets($kubectl) as $secret) {
            if ($secret['namespace'] === $namespace) {
                $plan['secrets'][] = ['name' => $secret['name'], 'optional' => $secret['optional']];
            }
        }

        foreach ($this->backupItemOwners($kubectl) as $item => $owner) {
            if ($owner['namespace'] === $namespace) {
                $plan['owners'][$item] = ['app' => $owner['app'], 'instance' => $owner['instance'], 'role' => $owner['role']];
            }
        }

        return $plan;
    }

    /**
     * The CronJob for a renter's space.
     *
     * @param  array<string, mixed>  $plan  from plan()
     * @return array<string, mixed>
     */
    public function cronJob(string $token, array $plan, string $schedule, string $timezone, int $pruneAfterDays): array
    {
        $namespace = GuestSpace::namespace($token);

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'CronJob',
            'metadata' => [
                'name' => self::CRONJOB,
                'namespace' => $namespace,
                'labels' => ['app' => self::CRONJOB, 'app.kubernetes.io/managed-by' => 'larakube', 'larakube.app/guest' => $token],
                'annotations' => [BackupSchedule::PRUNE_ANNOTATION => (string) $pruneAfterDays],
            ],
            'spec' => [
                'schedule' => $schedule,
                'timeZone' => $timezone,
                'concurrencyPolicy' => 'Forbid',
                'successfulJobsHistoryLimit' => 1,
                'failedJobsHistoryLimit' => 3,
                'jobTemplate' => ['spec' => $this->jobSpec($token, $plan, $pruneAfterDays)],
            ],
        ];
    }

    /**
     * A one-off run of the same backup, for `backup:run --guest`.
     *
     * @param  array<string, mixed>  $plan  from plan()
     * @return array<string, mixed>
     */
    public function job(string $token, array $plan, string $name, int $pruneAfterDays = 0): array
    {
        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => [
                'name' => $name,
                'namespace' => GuestSpace::namespace($token),
                'labels' => ['app' => self::CRONJOB, 'app.kubernetes.io/managed-by' => 'larakube', 'larakube.app/guest' => $token],
            ],
            'spec' => $this->jobSpec($token, $plan, $pruneAfterDays) + ['ttlSecondsAfterFinished' => 86400],
        ];
    }

    /**
     * Re-render a renter's scheduled backup with what their space holds today, keeping its
     * schedule, timezone and pruning. Null when they have no backup scheduled; false when the
     * refresh failed. Run after every app install and removal in their space.
     */
    public function refreshIfScheduled(string $kubectl, string $token): ?bool
    {
        $live = Process::timeout(60)->run(
            "{$kubectl} get cronjob ".self::CRONJOB.' -n '.escapeshellarg(GuestSpace::namespace($token)).' -o json --ignore-not-found',
        );
        $cronJob = $live->successful() ? json_decode(trim($live->output()), true) : null;

        if (! is_array($cronJob) || ! is_string($cronJob['spec']['schedule'] ?? null)) {
            return null;
        }

        $timezone = (string) ($cronJob['spec']['timeZone'] ?? 'UTC');
        $prune = (int) ($cronJob['metadata']['annotations'][BackupSchedule::PRUNE_ANNOTATION] ?? BackupSchedule::DEFAULT_PRUNE_AFTER_DAYS);

        return $this->apply($kubectl, $this->cronJob($token, $this->plan($kubectl, $token), $cronJob['spec']['schedule'], $timezone !== '' ? $timezone : 'UTC', max(0, $prune)));
    }

    /**
     * Take one backup of the space now and wait for it. When the space also has a schedule and
     * the backup landed, the space is marked as backed up by its renter, and the server-wide
     * backup leaves it alone from then on (marked only after a backup that worked, so the space
     * is never left with neither side covering it).
     *
     * @return array{job: string, plan: array<string, mixed>, state: string|null, stamp: string|null, logs: string, handedOver: bool}
     */
    public function runNow(string $kubectl, string $token): array
    {
        $namespace = GuestSpace::namespace($token);
        $job = 'larakube-backup-'.date('YmdHis');
        $plan = $this->plan($kubectl, $token);
        $result = ['job' => $job, 'plan' => $plan, 'state' => null, 'stamp' => null, 'logs' => '', 'handedOver' => false];

        if (! $this->apply($kubectl, $this->job($token, $plan, $job))) {
            return ['state' => 'not-started'] + $result;
        }

        $deadline = now()->addHours(3);
        while (now()->lessThan($deadline)) {
            $status = json_decode(Process::timeout(60)->run("{$kubectl} get job {$job} -n ".escapeshellarg($namespace).' -o jsonpath='.escapeshellarg('{.status}'))->output(), true);
            if ((int) ($status['succeeded'] ?? 0) > 0) {
                $result['state'] = 'succeeded';
                break;
            }
            if ((int) ($status['failed'] ?? 0) > 0) {
                $result['state'] = 'failed';
                break;
            }
            Sleep::for(5)->seconds();
        }

        $result['logs'] = trim(Process::timeout(60)->run("{$kubectl} logs job/{$job} -n ".escapeshellarg($namespace).' --all-containers --prefix=false --tail=200')->output());
        $result['stamp'] = preg_match('#s3://[^/\s]+/'.preg_quote($namespace, '#').'/([0-9-]+)/#', $result['logs'], $m) === 1 ? $m[1] : null;

        if ($result['state'] === 'succeeded' && $this->isScheduled($kubectl, $token)) {
            $result['handedOver'] = $this->markBackedUpByRenter($kubectl, $token, true);
        }

        return $result;
    }

    public function isScheduled(string $kubectl, string $token): bool
    {
        return trim(Process::timeout(60)->run(
            "{$kubectl} get cronjob ".self::CRONJOB.' -n '.escapeshellarg(GuestSpace::namespace($token)).' -o name --ignore-not-found',
        )->output()) !== '';
    }

    /**
     * Mark (or unmark) the space as backed up by its renter, then re-render the server-wide
     * backup so it leaves the space alone (or covers it again).
     */
    public function markBackedUpByRenter(string $kubectl, string $token, bool $renter): bool
    {
        $label = self::RENTER_BACKED_UP_LABEL.($renter ? '=renter' : '-');
        if (! Process::timeout(60)->run("{$kubectl} label namespace ".escapeshellarg(GuestSpace::namespace($token)).' '.escapeshellarg($label).' --overwrite')->successful()) {
            return false;
        }

        app(BackupSchedule::class)->refreshIfScheduled($kubectl);

        return true;
    }

    /** The priority class backup pods run under: no higher than any app's, and never preempting one. */
    public static function priorityClassYaml(): string
    {
        return implode("\n", [
            'apiVersion: scheduling.k8s.io/v1',
            'kind: PriorityClass',
            'metadata:',
            '  name: '.self::PRIORITY_CLASS,
            '  labels:',
            '    app.kubernetes.io/managed-by: larakube',
            'value: 0',
            'preemptionPolicy: Never',
            'globalDefault: false',
            'description: LaraKube backups of rented spaces, counted outside the renter quota.',
        ])."\n";
    }

    /** @param array<string, mixed> $manifest */
    public function apply(string $kubectl, array $manifest): bool
    {
        // A space set up before backups had a class has none yet, and a pod naming a missing class is refused.
        if (! Process::timeout(60)->input(self::priorityClassYaml())->run("{$kubectl} apply -f -")->successful()) {
            return false;
        }

        return Process::timeout(120)
            ->input((string) json_encode($manifest, JSON_UNESCAPED_SLASHES))
            ->run("{$kubectl} apply -f -")
            ->successful();
    }

    /**
     * The destination and public key, or null when `backup:init --guest` hasn't run.
     *
     * @return array{endpoint: string, bucket: string, access_key: string, secret_key: string, region: string, recipient: string, root: string}|null
     */
    public function readConfig(string $kubectl, string $token): ?array
    {
        $namespace = GuestSpace::namespace($token);
        $read = fn (string $key): ?string => $this->readClusterSecretKey($kubectl, $namespace, self::CONFIG_SECRET, $key);

        $bucket = $read('bucket');
        $recipient = $read('recipient');
        if ($bucket === null || $bucket === '' || $recipient === null || $recipient === '') {
            return null;
        }

        return [
            'endpoint' => $read('endpoint') ?? '',
            'bucket' => $bucket,
            'access_key' => $read('access-key') ?? '',
            'secret_key' => $read('secret-key') ?? '',
            'region' => $read('region') ?? 'auto',
            'recipient' => $recipient,
            'root' => $namespace,
        ];
    }

    /** @param array{endpoint: string, bucket: string, access_key: string, secret_key: string, region: string, recipient: string, root?: string} $config */
    public function writeConfig(string $kubectl, string $token, array $config): bool
    {
        return Kubectl::fromPrefix($kubectl)->putSecret(GuestSpace::namespace($token), self::CONFIG_SECRET, [
            'endpoint' => $config['endpoint'],
            'bucket' => $config['bucket'],
            'access-key' => $config['access_key'],
            'secret-key' => $config['secret_key'],
            'region' => $config['region'],
            'recipient' => $config['recipient'],
        ])->ok;
    }

    /**
     * The Job: one init step per volume, database, bucket and keys, then encrypt; the upload is
     * the only regular container. Init steps run one at a time, so the pod asks the guest's
     * quota for its largest step, not their sum. Each step names what it couldn't reach in
     * MISSING and lets the run go on; the upload then names those in the manifest and fails.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function jobSpec(string $token, array $plan, int $pruneAfterDays): array
    {
        $namespace = GuestSpace::namespace($token);
        $work = ['name' => 'work', 'mountPath' => '/work'];
        $volumes = [['name' => 'work', 'emptyDir' => (object) []]];
        $steps = [];

        $unreachable = array_map(fn (string $item): string => 'echo '.escapeshellarg($item).' >> MISSING', $plan['unreachable']);
        $steps[] = $this->step('start', BackupTools::IMAGE, implode("\n", [
            'set -eu',
            'cd /work',
            'date +%Y-%m-%d-%H%M%S > STAMP',
            ': > MISSING',
            ...$unreachable,
            'echo "› backup $(cat STAMP) of '.$namespace.'"',
        ]), [$work]);

        foreach (array_values($plan['volumes']) as $i => $volume) {
            $mount = ['name' => "vol-{$i}", 'mountPath' => $volume['mountPath']];
            if ($volume['subPath'] !== '') {
                $mount['subPath'] = $volume['subPath'];
            }
            // SQLite's online backup writes the database's shared-memory file, so those
            // volumes are mounted writable; everything else is only read.
            if ($volume['sqlite'] === []) {
                $mount['readOnly'] = true;
            }
            $volumes[] = ['name' => "vol-{$i}", 'persistentVolumeClaim' => ['claimName' => $volume['claim'], 'readOnly' => $volume['sqlite'] === []]];

            $archive = $volume['sqlite'] !== []
                ? SqliteSnapshot::archiveScript($volume['paths'], $volume['sqlite'])
                : 'tar czf - -C '.escapeshellarg(dirname($volume['paths'][0])).' '
                    .implode(' ', array_map(fn (string $p): string => escapeshellarg(basename($p)), $volume['paths']))."\n";

            $steps[] = $this->step("volume-{$i}", BackupTools::IMAGE, $this->guarded(
                $volume['name'],
                'bash -c '.escapeshellarg($archive).' > '.escapeshellarg("/work/vol-{$volume['name']}.tar.gz"),
                "/work/vol-{$volume['name']}.tar.gz",
                50,
            ), [$work, $mount]);
        }

        foreach (array_values($plan['databases']) as $i => $db) {
            $engine = DatabaseDriver::from($db['engine']);
            $steps[] = $this->step("database-{$i}", $db['image'], $this->guarded(
                $db['name'],
                $engine->tenantDumpCommand().' > '.escapeshellarg("/work/db-{$db['name']}.sql"),
                "/work/db-{$db['name']}.sql",
                100,
            ), [$work], [
                ['name' => 'DB_HOST', 'value' => $db['host']],
                ['name' => 'DB_PORT', 'value' => $db['port']],
                ['name' => 'DB_USER', 'value' => $db['user']],
                ['name' => 'DB_NAME', 'value' => $db['database']],
                ['name' => 'DB_PASSWORD', 'valueFrom' => ['secretKeyRef' => ['name' => $db['secret'], 'key' => $db['key']]]],
            ], ['memory' => '256Mi', 'cpu' => '500m']);
        }

        foreach (array_values($plan['buckets']) as $i => $bucket) {
            $dir = "/work/b-{$bucket['name']}";
            $steps[] = $this->step("bucket-{$i}", BackupTools::IMAGE, $this->guarded(
                $bucket['name'],
                'mkdir -p '.escapeshellarg($dir)
                .' && aws --endpoint-url '.escapeshellarg($bucket['endpoint']).' --no-progress s3 sync '.escapeshellarg("s3://{$bucket['name']}").' '.escapeshellarg($dir).' --only-show-errors'
                .' && tar czf '.escapeshellarg("/work/bkt-{$bucket['name']}.tar.gz").' -C '.escapeshellarg($dir).' .'
                .' && rm -rf '.escapeshellarg($dir),
                "/work/bkt-{$bucket['name']}.tar.gz",
                20,
            ), [$work], [
                ['name' => 'AWS_ACCESS_KEY_ID', 'valueFrom' => ['secretKeyRef' => ['name' => $bucket['secret'], 'key' => 'AWS_ACCESS_KEY_ID']]],
                ['name' => 'AWS_SECRET_ACCESS_KEY', 'valueFrom' => ['secretKeyRef' => ['name' => $bucket['secret'], 'key' => 'AWS_SECRET_ACCESS_KEY']]],
                ['name' => 'AWS_DEFAULT_REGION', 'value' => 'us-east-1'],
                ...$this->checksumEnv(),
            ], ['memory' => '256Mi', 'cpu' => '500m']);
        }

        if ($plan['secrets'] !== []) {
            $mounts = [$work];
            $lines = ['cd /work'];
            foreach (array_values($plan['secrets']) as $i => $secret) {
                $volumes[] = ['name' => "keys-{$i}", 'secret' => ['secretName' => $secret['name'], 'optional' => true]];
                $mounts[] = ['name' => "keys-{$i}", 'mountPath' => "/keys/{$secret['name']}", 'readOnly' => true];
                $lines[] = $this->keysScript($secret['name'], $namespace, $secret['optional'] ?? false);
            }
            $steps[] = $this->step('keys', BackupTools::IMAGE, implode("\n", $lines), $mounts);
        }

        $steps[] = $this->step('encrypt', BackupTools::IMAGE, implode("\n", [
            'set -eu',
            'cd /work',
            'for f in db-*.sql; do if [ -e "$f" ]; then gzip "$f"; fi; done',
            'for f in db-*.sql.gz vol-*.tar.gz bkt-*.tar.gz sec-*.json; do',
            '  [ -e "$f" ] || continue',
            '  age -r "$RECIPIENT" -o "$f.age" "$f" 2>/dev/null',
            '  rm -f "$f"',
            'done',
            'ls -lh ./*.age 2>/dev/null || true',
        ]), [$work], [
            ['name' => 'RECIPIENT', 'valueFrom' => ['secretKeyRef' => ['name' => self::CONFIG_SECRET, 'key' => 'recipient']]],
        ]);

        $upload = $this->step('upload', BackupTools::IMAGE, $this->uploadScript($token, $pruneAfterDays, (array) ($plan['owners'] ?? [])), [$work], [
            ...array_map(fn (array $pair): array => ['name' => $pair[0], 'valueFrom' => ['secretKeyRef' => ['name' => self::CONFIG_SECRET, 'key' => $pair[1]]]], [
                ['ENDPOINT', 'endpoint'], ['BUCKET', 'bucket'], ['AWS_ACCESS_KEY_ID', 'access-key'], ['AWS_SECRET_ACCESS_KEY', 'secret-key'], ['AWS_DEFAULT_REGION', 'region'],
            ]),
            ...$this->checksumEnv(),
        ], ['memory' => '256Mi', 'cpu' => '500m']);

        return [
            'backoffLimit' => 0,
            'activeDeadlineSeconds' => 3 * 3600,
            'template' => [
                'metadata' => ['labels' => [self::JOB_LABEL => $token]],
                'spec' => [
                    'restartPolicy' => 'Never',
                    'priorityClassName' => self::PRIORITY_CLASS,
                    'automountServiceAccountToken' => false,
                    'terminationGracePeriodSeconds' => 30,
                    'volumes' => $volumes,
                    'initContainers' => $steps,
                    'containers' => [$upload],
                ],
            ],
        ];
    }

    /**
     * One step: runs $command, keeps the output only if it's at least $minBytes, and otherwise
     * names $item in MISSING. Always exits 0, so one unreachable item doesn't stop the rest.
     */
    private function guarded(string $item, string $command, string $output, int $minBytes): string
    {
        $out = escapeshellarg($output);

        return implode("\n", [
            'cd /work',
            'echo '.escapeshellarg("  {$item}"),
            "if ( {$command} ) 2> /tmp/err && [ \"\$(stat -c%s {$out})\" -ge {$minBytes} ]; then",
            '  :',
            'else',
            '  echo "    ✗ '.str_replace('"', '', $item).': $(tail -c 300 /tmp/err 2>/dev/null | tr \'\n\' \' \')" >&2',
            "  rm -f {$out}",
            '  echo '.escapeshellarg($item).' >> /work/MISSING',
            'fi',
        ]);
    }

    /** Writes one app's keys Secret, mounted at /keys/<name>, in the shape the server-wide backup saves. */
    private function keysScript(string $name, string $namespace, bool $optional = false): string
    {
        $dir = escapeshellarg("/keys/{$name}");
        $file = escapeshellarg("sec-{$name}.json");

        return implode("\n", [
            'echo '.escapeshellarg("  keys {$name}"),
            "DATA=''",
            "for f in {$dir}/*; do",
            '  [ -f "$f" ] || continue',
            '  DATA="$DATA\"$(basename "$f")\":\"$(base64 -w0 < "$f")\","',
            'done',
            'if [ -n "$DATA" ]; then',
            '  printf \'{"name":"%s","namespace":"%s","type":"Opaque","data":{%s}}\' '.escapeshellarg($name).' '.escapeshellarg($namespace)." \"\${DATA%,}\" > {$file}",
            "  chmod 600 {$file}",
            // An app that was never connected has no such Secret: nothing to keep, nothing failed.
            ...($optional ? [] : [
                'else',
                '  echo '.escapeshellarg("    ✗ {$name}: could not read").' >&2',
                '  echo '.escapeshellarg($name).' >> MISSING',
            ]),
            'fi',
        ]);
    }

    /**
     * Shell that sets OWNER to the JSON fields naming the app an item belongs to, or to nothing.
     *
     * @param  array<string, array{app: string, instance: string, role: string}>  $owners  from plan()
     * @return list<string>
     */
    private function ownerLookup(array $owners): array
    {
        $safe = fn (string $value): bool => preg_match('/^[A-Za-z0-9._#-]+$/', $value) === 1;
        $lines = ['  OWNER=""', '  case "$KIND:$NAME" in'];

        foreach ($owners as $item => $owner) {
            if (! $safe(str_replace(':', '', (string) $item)) || ! $safe($owner['app']) || ! $safe($owner['instance']) || ! $safe($owner['role'])) {
                continue;
            }

            $lines[] = "    '{$item}') OWNER=',\"app\":\"{$owner['app']}\",\"instance\":\"{$owner['instance']}\",\"role\":\"{$owner['role']}\"' ;;";
        }

        $lines[] = '  esac';

        return count($lines) === 3 ? ['  OWNER=""'] : $lines;
    }

    /** @param  array<string, array{app: string, instance: string, role: string}>  $owners */
    private function uploadScript(string $token, int $pruneAfterDays, array $owners = []): string
    {
        $lines = [
            'set -eu',
            'cd /work',
            'PREFIX="'.GuestSpace::namespace($token).'/$(cat STAMP)"',
            'ITEMS=""',
            'for f in ./*.age; do',
            '  [ -e "$f" ] || continue',
            '  f="${f#./}"',
            '  base="${f%.age}"',
            '  case "$base" in',
            '    db-*)  KIND=database; NAME="${base#db-}";  NAME="${NAME%.sql.gz}" ;;',
            '    vol-*) KIND=volume;   NAME="${base#vol-}"; NAME="${NAME%.tar.gz}" ;;',
            '    bkt-*) KIND=bucket;   NAME="${base#bkt-}"; NAME="${NAME%.tar.gz}" ;;',
            '    sec-*) KIND=secret;   NAME="${base#sec-}"; NAME="${NAME%.json}" ;;',
            '    *) continue ;;',
            '  esac',
            '  aws --endpoint-url "$ENDPOINT" --no-progress s3 cp "$f" "s3://$BUCKET/$PREFIX/$f"',
            ...$this->ownerLookup($owners),
            '  ITEMS="$ITEMS{\"kind\":\"$KIND\",\"name\":\"$NAME\",\"object\":\"$f\",\"bytes\":$(stat -c%s "$f")$OWNER},"',
            'done',
            'MISSED=""',
            'while IFS= read -r m; do if [ -n "$m" ]; then MISSED="$MISSED\"$m\","; fi; done < MISSING',
            // The manifest goes last: without it this prefix isn't a backup to list or restore.
            'printf \'{"version":1,"taken_at":"%s","encryption":"age","scope":"guest:%s","items":[%s],"missing":[%s],"paused":[]}\' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" '.escapeshellarg($token).' "${ITEMS%,}" "${MISSED%,}" > manifest.json',
            'aws --endpoint-url "$ENDPOINT" --no-progress s3 cp manifest.json "s3://$BUCKET/$PREFIX/manifest.json"',
            'echo "stored s3://$BUCKET/$PREFIX/"',
        ];

        if ($pruneAfterDays > 0) {
            array_push($lines,
                // Only after this run's own manifest is uploaded, so a failed run never prunes.
                // Plain arithmetic: the image's date (BusyBox) reads no "N days ago".
                'CUTOFF=$(( $(date -u +%s) - '.$pruneAfterDays.' * 86400 ))',
                'PREFIXES=$(aws --endpoint-url "$ENDPOINT" --no-progress s3api list-objects-v2 --bucket "$BUCKET" --prefix "'.GuestSpace::namespace($token).'/" --delimiter "/" --query "CommonPrefixes[].Prefix" --output text 2>/dev/null || true)',
                '[ "$PREFIXES" = "None" ] && PREFIXES=""',
                'for p in $PREFIXES; do',
                '  S=$(basename "$p")',
                '  [ "$S" = "$(cat STAMP)" ] && continue',
                '  T=$(date -u -d "$(echo "$S" | sed -E \'s/^([0-9]{4}-[0-9]{2}-[0-9]{2})-([0-9]{2})([0-9]{2})([0-9]{2})$/\1 \2:\3:\4/\')" +%s 2>/dev/null || echo 0)',
                '  if [ "$T" -gt 0 ] && [ "$T" -lt "$CUTOFF" ]; then aws --endpoint-url "$ENDPOINT" --no-progress s3 rm "s3://$BUCKET/$p" --recursive >/dev/null || echo "  ✗ could not delete $p" >&2; fi',
                'done',
            );
        }

        $lines[] = 'if [ -s MISSING ]; then echo "INCOMPLETE — not in this backup: $(tr \'\n\' \' \' < MISSING)" >&2; exit 1; fi';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<array<string, mixed>>  $mounts
     * @param  list<array<string, mixed>>  $env
     * @param  array{memory: string, cpu: string}  $limits
     * @return array<string, mixed>
     */
    private function step(string $name, string $image, string $script, array $mounts, array $env = [], array $limits = ['memory' => '256Mi', 'cpu' => '500m']): array
    {
        $step = [
            'name' => $name,
            'image' => $image,
            'command' => ['sh', '-c', $script],
            'volumeMounts' => $mounts,
            'resources' => [
                'requests' => ['memory' => '64Mi', 'cpu' => '50m'],
                'limits' => $limits,
            ],
        ];

        if ($env !== []) {
            $step['env'] = $env;
        }

        return $step;
    }

    /**
     * From aws-cli 2.23 uploads carry a CRC32 checksum header R2 and B2 reject.
     *
     * @return list<array{name: string, value: string}>
     */
    private function checksumEnv(): array
    {
        return [
            ['name' => 'AWS_REQUEST_CHECKSUM_CALCULATION', 'value' => 'when_required'],
            ['name' => 'AWS_RESPONSE_CHECKSUM_VALIDATION', 'value' => 'when_required'],
        ];
    }

    /** The image the Commons runs for $engine, so the dump client always matches the server. */
    private function commonsImage(string $kubectl, DatabaseDriver $engine): ?string
    {
        if (array_key_exists($engine->value, $this->images)) {
            return $this->images[$engine->value];
        }

        $service = (string) $engine->commonsServiceName();
        $result = Process::timeout(60)->run(
            "{$kubectl} get deploy ".escapeshellarg($service).' -n '.PlexService::NAMESPACE
            .' -o '.escapeshellarg("jsonpath={.spec.template.spec.containers[?(@.name==\"{$service}\")].image}"),
        );
        $image = $result->successful() ? trim($result->output()) : '';

        return $this->images[$engine->value] = $image !== '' ? $image : null;
    }
}
