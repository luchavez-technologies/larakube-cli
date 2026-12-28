<?php

namespace App\Services;

use App\Apps\InstalledDataApps;
use App\Contracts\PlexProvisionable;
use App\Data\ConfigData;
use App\Data\KubectlResult;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\RenderDriver;
use App\Enums\SearchDriver;
use App\Enums\StorageDriver;
use App\Services\Redis\RedisLogins;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

/**
 * The Plex Commons domain: tenant and Commons lifecycle. `InteractsWithPlex`
 * delegates here and keeps the prompts, spinners and messages. The kube-context
 * is constructor state because a run targets exactly one context.
 */
final class PlexService
{
    /** The namespace that hosts the shared Commons services. */
    public const NAMESPACE = 'larakube-plex';

    /** Buckets whose objects anyone may read (see the s3-identities init container in the Commons). */
    public const PUBLIC_BUCKETS_CONFIGMAP = 'plex-public-buckets';

    public function __construct(
        /** Null means the current kube-context. */
        private readonly ?string $context = null,
    ) {}

    /** The kube-context this service targets; null means the current context. */
    public function context(): ?string
    {
        return $this->context;
    }

    /** A `kubectl` prefix scoped to this service's context (the current context when null). */
    public function kubectl(): string
    {
        return Kubectl::forContext($this->context)->prefix();
    }

    /** Whether this context's API server is reachable. */
    public function contextReachable(): bool
    {
        // `cluster-info` is the reliable connectivity probe (matches the proven
        // hasActiveCluster check). A short timeout keeps us from hanging on a
        // down/unreachable cluster. (/readyz proved unreliable as a gate.)
        return Process::run($this->kubectl().' cluster-info --request-timeout=8s')->successful();
    }

    // ── Commons spec ─────────────────────────────────────────────────────────

    /**
     * The default Commons spec: Postgres + Redis (the always-on $12/2GB pair).
     * Everything else (Meilisearch, object storage, …) is opt-in via plex:init's
     * picker or the spec — no per-service flags. Pure.
     *
     * @return array<string, mixed>
     */
    public function defaultCommonsSpec(): array
    {
        return $this->normalizeCommonsSpec([
            'services' => [
                'postgres' => ['enabled' => true],
                'redis' => ['enabled' => true],
            ],
        ]);
    }

    /**
     * Fill a (possibly partial or imported) spec with defaults and a stable
     * shape, so the manifest renderer and `plex:export` always see complete
     * values and a round-trip (export → init --from) is lossless. Pure.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    public function normalizeCommonsSpec(array $spec): array
    {
        // Images/ports are derived from the SAME driver enums the rest of LaraKube
        // uses, so the Commons never drifts from the project defaults (e.g. Meili's
        // version stays in lockstep with SearchDriver instead of a stale literal).
        $defaults = [
            'postgres' => ['image' => DatabaseDriver::PGVECTOR_IMAGE, 'port' => DatabaseDriver::POSTGRESQL->dbPort(), 'storage' => '10Gi', 'memory' => '1Gi', 'cpu' => '500m', 'max_connections' => 200, 'shared_buffers' => '128MB'],
            'mysql' => ['image' => DatabaseDriver::MYSQL->getDockerImage(),       'port' => DatabaseDriver::MYSQL->dbPort(),       'storage' => '10Gi', 'memory' => '1Gi', 'cpu' => '500m', 'max_connections' => 200],
            'mariadb' => ['image' => DatabaseDriver::MARIADB->getDockerImage(),     'port' => DatabaseDriver::MARIADB->dbPort(),     'storage' => '10Gi', 'memory' => '1Gi', 'cpu' => '500m', 'max_connections' => 200],
            'redis' => ['image' => CacheDriver::REDIS->getDockerImage(),          'port' => CacheDriver::REDIS->dbPort(),                               'memory' => '128Mi', 'cpu' => '250m', 'maxclients' => 10000, 'maxmemory_policy' => 'allkeys-lru', 'timeout' => 300],
            'meilisearch' => ['image' => SearchDriver::MEILISEARCH->getDockerImage(),    'port' => SearchDriver::MEILISEARCH->port(),      'storage' => '5Gi',  'memory' => '512Mi', 'cpu' => '500m'],
            'seaweedfs' => ['image' => StorageDriver::SEAWEEDFS->getDockerImage(),    'port' => StorageDriver::SEAWEEDFS->port(),      'storage' => '10Gi', 'memory' => '512Mi', 'cpu' => '500m'],
            'garage' => ['image' => StorageDriver::GARAGE->getDockerImage(),       'port' => StorageDriver::GARAGE->port(),         'storage' => '10Gi', 'memory' => '512Mi', 'cpu' => '500m'],
            // Stateless, like Redis: no storage key.
            'headless-shell' => ['image' => RenderDriver::HEADLESS_CHROME->getDockerImage(), 'port' => RenderDriver::HEADLESS_CHROME->port(), 'memory' => '1Gi', 'cpu' => '500m'],
        ];

        // See plans/active/commons-connection-pooling.md. Pooling is an
        // attribute of a database service, not a Commons service of its own —
        // it only exists as a sub-key on the engines DatabaseDriver says
        // support it, and defaults OFF: this normalizer runs on every
        // plex:init/plex:resources call, so an on-by-default here would be a
        // silent cutover, not the deliberate one the plan calls for.
        $poolerDefault = ['enabled' => false, 'mode' => 'transaction', 'poolSize' => 20, 'maxClients' => 400];

        $given = $spec['services'] ?? [];
        $resolved = [];

        foreach ($defaults as $name => $default) {
            $service = is_array($given[$name] ?? null) ? $given[$name] : [];
            $resolved[$name] = array_merge($default, $service);

            // Postgres + Redis default-on; Meili default-off — unless the spec
            // says otherwise explicitly.
            $resolved[$name]['enabled'] = (bool) ($service['enabled']
                ?? in_array($name, ['postgres', 'redis'], true));

            $driver = DatabaseDriver::tryFrom($name);
            if ($driver?->supportsPooling()) {
                $givenPooler = is_array($service['pooler'] ?? null) ? $service['pooler'] : [];
                $resolved[$name]['pooler'] = array_merge($poolerDefault, $givenPooler);
                $resolved[$name]['pooler']['enabled'] = (bool) ($givenPooler['enabled'] ?? false);
            }
        }

        // A saved image is LaraKube's own earlier pin, not a choice, when it is the same image
        // repository: it moves to this build's pin, so plex:update can roll a new version out.
        foreach ($resolved as $name => $service) {
            $resolved[$name]['image'] = self::followPin($name, (string) $service['image'], (string) $defaults[$name]['image']);
        }

        // The Commons Postgres runs the pgvector image so a Laravel AI tenant can
        // turn the extension on. One saved on the plain Postgres 17 image moves
        // to it: same major and Debian release, so the data folder carries over.
        // Alpine, another major or a custom image is left as it is.
        if (preg_match('/^(docker\.io\/(library\/)?)?postgres:17(\.\d+)?(-trixie)?$/', (string) $resolved['postgres']['image']) === 1) {
            $resolved['postgres']['image'] = DatabaseDriver::PGVECTOR_IMAGE;
        }

        return [
            'version' => $spec['version'] ?? 1,
            'services' => $resolved,
        ];
    }

    /**
     * The image a Commons service should run: this build's pin when the saved image is an earlier
     * pin of the same repository, otherwise the saved image. Services that keep data only move
     * within one major version, so their data folder stays readable. Meilisearch never moves on
     * its own: a newer release can't open an older release's data without a dump and restore.
     * A different repository is a custom image and is always kept. Pure.
     */
    public static function followPin(string $service, string $saved, string $pin): string
    {
        [$savedRepo, $savedTag] = self::splitImage($saved);
        [$pinRepo, $pinTag] = self::splitImage($pin);

        if ($saved === $pin || $savedRepo !== $pinRepo || $service === 'meilisearch') {
            return $saved;
        }

        if (in_array($service, ['redis', 'headless-shell'], true)) {
            return $pin;
        }

        // Same major and the same variant (-pg17-trixie, -alpine…): another Debian or libc release
        // can change how text sorts, which quietly breaks Postgres indexes.
        return self::majorOf($savedTag) !== null
            && self::majorOf($savedTag) === self::majorOf($pinTag)
            && self::variantOf($savedTag) === self::variantOf($pinTag) ? $pin : $saved;
    }

    /**
     * The names of the Commons services that are enabled. Pure.
     *
     * @param  array<string, mixed>  $spec
     * @return array<int, string>
     */
    public function enabledCommonsServices(array $spec): array
    {
        return array_keys(array_filter(
            $spec['services'] ?? [],
            fn ($service) => (bool) ($service['enabled'] ?? false),
        ));
    }

    /**
     * The full Commons service catalog, derived from the driver enums (the
     * PlexProvisionable contract): every service a project could share, keyed by
     * its driver value, each with a display label and whether it's plex-ready
     * TODAY. Pure — the single source of truth for "what can the Commons offer",
     * so plex:init/join never hardcode it.
     *
     * @return array<string, array{label: string, ready: bool, driver: PlexProvisionable}>
     */
    public function commonsServiceCatalog(): array
    {
        $drivers = array_merge(
            DatabaseDriver::cases(),
            CacheDriver::cases(),
            SearchDriver::cases(),
            StorageDriver::cases(),
            RenderDriver::cases(),
        );

        $catalog = [];
        foreach ($drivers as $driver) {
            $service = $driver->commonsServiceName();
            if ($service === null) {
                continue; // not a shareable service (SQLite, database cache/scout)
            }

            $catalog[$service] = [
                'label' => $driver->getLabel() ?? $service,
                'ready' => $driver->isPlexReady(),
                'driver' => $driver,
                'category' => match (true) {
                    $driver instanceof DatabaseDriver => 'database',
                    $driver instanceof CacheDriver => 'cache',
                    $driver instanceof StorageDriver => 'storage',
                    $driver instanceof SearchDriver => 'search',
                    $driver instanceof RenderDriver => 'render',
                },
            ];
        }

        return $catalog;
    }

    /**
     * Read the live Commons spec from the cluster, or null if the Commons has
     * not been initialized (no `plex-commons` ConfigMap).
     *
     * @return array<string, mixed>|null
     */
    public function commonsSpec(): ?array
    {
        $json = trim(Process::run(
            $this->kubectl().' get configmap plex-commons -n '.self::NAMESPACE.' -o jsonpath='.escapeshellarg('{.data.commons\\.json}'),
        )->output());

        if ($json === '') {
            return null;
        }

        $spec = json_decode($json, true);

        return is_array($spec) ? $spec : null;
    }

    // ── Shared credentials ───────────────────────────────────────────────────

    /**
     * A Commons service's ClusterIP. Only headless Chrome needs it: its
     * DevTools server rejects any Host header that isn't an IP address or
     * `localhost`, so the service's DNS name can't be used there.
     */
    public function serviceClusterIp(string $service): ?string
    {
        $ip = trim(Process::run(
            $this->kubectl()." get service {$service} -n ".self::NAMESPACE.' -o jsonpath='.escapeshellarg('{.spec.clusterIP}'),
        )->output());

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /**
     * Read the shared Commons S3 credentials from the plex-admin Secret.
     *
     * @return array{access: string, secret: string}|null null when the secret or either key is missing
     */
    public function s3Credentials(): ?array
    {
        $read = fn (string $key): string => trim(Process::run(
            $this->kubectl().' get secret plex-admin -n '.self::NAMESPACE.' -o jsonpath='.escapeshellarg('{.data.'.$key.'}'),
        )->output());

        $access = $read('S3_ACCESS_KEY');
        $secret = $read('S3_SECRET_KEY');

        if ($access === '' || $secret === '') {
            return null;
        }

        return ['access' => (string) base64_decode($access), 'secret' => (string) base64_decode($secret)];
    }

    /**
     * The Commons credentials every tenant shares, keyed by the env key a tenant reads each from, read
     * live from plex-admin. These have no per-tenant source, so whatever delivers a tenant's secrets must
     * take them from here, never from its .env copy. S3 isn't one of them: each project gets its own
     * storage login in the storage-login Secret (ADR 0052), never the Commons admin key.
     *
     * @return array<string, string>
     */
    public function sharedTenantSecrets(): array
    {
        $values = [];

        if (($meili = $this->meiliKey()) !== null) {
            $values['MEILISEARCH_KEY'] = $meili;
        }

        return $values;
    }

    /**
     * The Commons Meilisearch master key from the plex-admin Secret. Every tenant
     * shares it — isolation is by index name, so there's no per-tenant key to
     * allocate the way a database gets its own login.
     */
    public function meiliKey(): ?string
    {
        $value = trim(Process::run(
            $this->kubectl().' get secret plex-admin -n '.self::NAMESPACE.' -o jsonpath='.escapeshellarg('{.data.MEILI_MASTER_KEY}'),
        )->output());

        return $value === '' ? null : (string) base64_decode($value);
    }

    /**
     * Both S3 endpoints a tool may need for a Commons storage backend: `internal`
     * (cluster DNS, for server-to-S3 calls) and `public` (the browser-reachable
     * host set with `plex:init --s3-host=`). `public` falls back to `internal`
     * when no public host is configured, and `publicHost` says which happened.
     *
     * @return array{internal: string, public: string, publicHost: string|null}
     */
    public function s3Endpoints(StorageDriver $driver): array
    {
        $s3Service = $driver->value;
        $internal = "http://{$s3Service}.".self::NAMESPACE.".svc.cluster.local:{$driver->port()}";

        $spec = $this->commonsSpec() ?? [];
        $host = $spec['services'][$s3Service]['host'] ?? null;
        $publicHost = is_string($host) && $host !== '' ? $host : null;

        return [
            'internal' => $internal,
            'public' => $publicHost !== null ? 'https://'.$publicHost : $internal,
            'publicHost' => $publicHost,
        ];
    }

    // ── Tenant connection values ─────────────────────────────────────────────

    /**
     * The .env values a tenant needs to reach the Commons. Pure.
     *
     * @param  array<int, string>  $services
     * @param  array<string, mixed>|null  $s3
     * @param  array<string, mixed>|null  $search
     * @return array<string, int|string>
     */
    public function commonsEnvValues(string $tenant, string $password, ?int $redisIndex, array $services, ?array $s3 = null, ?array $search = null, bool $useRedisUrl = false): array
    {
        $ns = self::NAMESPACE;
        $values = [];

        // Database. A tenant declares exactly one relational engine; point its
        // DB_* at that engine's Commons service (host = service name, port from
        // the driver). DB_CONNECTION is already correct in the app's own .env.
        foreach (['postgres', 'mysql', 'mariadb'] as $dbService) {
            if (! in_array($dbService, $services, true)) {
                continue;
            }
            $driver = DatabaseDriver::tryFrom($dbService);
            $values['DB_HOST'] = "{$dbService}.{$ns}.svc.cluster.local";
            $values['DB_PORT'] = $driver?->dbPort() ?? 5432;
            $values['DB_DATABASE'] = $tenant;
            $values['DB_USERNAME'] = $tenant;
            $values['DB_PASSWORD'] = $password;
            break;
        }

        if (in_array('redis', $services, true)) {
            if ($useRedisUrl) {
                $values['REDIS_URL'] = "redis://redis.{$ns}.svc.cluster.local:6379";
            } else {
                $values['REDIS_HOST'] = "redis.{$ns}.svc.cluster.local";
                $values['REDIS_PORT'] = 6379;
            }
            // Cache on the same index: a tenant's login may use only its own (Laravel's cache
            // connection otherwise defaults to index 1, another tenant's).
            if ($redisIndex !== null) {
                $values['REDIS_DB'] = $redisIndex;
                $values['REDIS_CACHE_DB'] = $redisIndex;
            }
        }

        // Object storage. The caller passes the tenant's chosen backend in $s3
        // (service name + port + creds + optional public host), so this stays
        // generic across S3 backends — SeaweedFS, Garage — with no
        // hardcoded service. The AWS_* keys are the standard Laravel S3 contract.
        if ($s3 !== null) {
            // DNS-safe bucket name (S3 rejects the underscores a tenant id
            // can carry); SeaweedFS tolerates either, so one rule fits all backends.
            $bucket = $this->plexBucketName($tenant);
            $values['FILESYSTEM_DISK'] = 's3';
            // A project's own key is delivered in its storage-login Secret instead.
            if (isset($s3['access'], $s3['secret'])) {
                $values['AWS_ACCESS_KEY_ID'] = $s3['access'];
                $values['AWS_SECRET_ACCESS_KEY'] = $s3['secret'];
            }
            $values['AWS_DEFAULT_REGION'] = 'us-east-1';
            $values['AWS_BUCKET'] = $bucket;
            $values['AWS_ENDPOINT'] = 'http://'.$s3['service'].'.'.$ns.'.svc.cluster.local:'.$s3['port'];
            $values['AWS_USE_PATH_STYLE_ENDPOINT'] = 'true';

            // Public file URLs (Storage::url()) come from THIS backend's own public
            // host (path-style → host/bucket), if one is configured. In-cluster
            // access always works via AWS_ENDPOINT regardless.
            if (! empty($s3['host'])) {
                $values['AWS_URL'] = 'https://'.$s3['host'].'/'.$bucket;
                $values['AWS_TEMPORARY_URL'] = 'https://'.$s3['host'].'/'.$bucket;
            }
        }

        // Search. Wired explicitly rather than generically like S3 above: each
        // Scout engine has its own env contract (MEILISEARCH_* vs TYPESENSE_*),
        // and Meilisearch is the only Commons-provisionable one today
        // (SearchDriver::isPlexReady). Without this the overlay deletes the
        // self-hosted Deployment while MEILISEARCH_HOST still points at it.
        // The caller passes the shared Commons master key in $search — tenants
        // share it (isolation is by index name), and reading it is I/O, which
        // stays out of this method.
        if ($search !== null && in_array($search['service'], $services, true)) {
            $values['MEILISEARCH_HOST'] = 'http://'.$search['service'].'.'.$ns.'.svc.cluster.local:'.$search['port'];
            $values['MEILISEARCH_KEY'] = $search['key'];
        }

        return $values;
    }

    // ── Tenant registry ──────────────────────────────────────────────────────

    /**
     * Read the live tenant registry from the cluster (empty shape if absent).
     *
     * @return array<string, mixed>
     */
    public function registry(): array
    {
        $json = trim(Process::run(
            $this->kubectl().' get configmap plex-registry -n '.self::NAMESPACE.' -o jsonpath='.escapeshellarg('{.data.registry\\.json}'),
        )->output());

        $registry = $json === '' ? [] : json_decode($json, true);

        return is_array($registry) ? $registry : [];
    }

    /**
     * Persist the tenant registry back to the cluster (idempotent apply of the
     * single registry.json key).
     *
     * @param  array<string, mixed>  $registry
     */
    public function saveRegistry(array $registry): void
    {
        $temporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $tmp = $temporaryDirectory->path().'/registry.json';
        file_put_contents($tmp, (string) json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $kubectl = $this->kubectl();
        Process::run(
            "{$kubectl} create configmap plex-registry -n ".self::NAMESPACE.' '.
            '--from-file=registry.json='.escapeshellarg($tmp).
            " --dry-run=client -o yaml | {$kubectl} apply -f -",
        );

        $temporaryDirectory->delete();
    }

    /**
     * Pure registry transforms. The plex-registry shape is
     * {"tenants": {"<id>": {"db": "<id>", "redis_index": <int|null>}}}.
     *
     * @param  array<string, mixed>  $registry
     * @param  array<string, mixed>  $allocation
     * @return array<string, mixed>
     */
    public function registryAdd(array $registry, string $tenant, array $allocation): array
    {
        $registry['tenants'][$tenant] = $allocation;

        return $registry;
    }

    /**
     * @param  array<string, mixed>  $registry
     * @return array<string, mixed>
     */
    public function registryRemove(array $registry, string $tenant): array
    {
        unset($registry['tenants'][$tenant]);

        return $registry;
    }

    /**
     * @param  array<string, mixed>  $registry
     * @return array<int, int>
     */
    public function registryUsedRedisIndexes(array $registry): array
    {
        $indexes = [];
        foreach ($registry['tenants'] ?? [] as $alloc) {
            if (isset($alloc['redis_index']) && is_int($alloc['redis_index'])) {
                $indexes[] = $alloc['redis_index'];
            }
        }

        return $indexes;
    }

    /**
     * Tenants that still use a given Commons service — the guard for plex:remove.
     * Pure. Precise for redis (redis_index) and storage backends (s3_service);
     * conservative for postgres (any tenant with a db). Other services have no
     * per-tenant tracking yet, so they report no users.
     *
     * @param  array<string, mixed>  $registry
     * @return array<int, string>
     */
    public function commonsServiceTenants(array $registry, string $service): array
    {
        $users = [];
        foreach ($registry['tenants'] ?? [] as $name => $alloc) {
            $uses = match (true) {
                $service === 'redis' => ($alloc['redis_index'] ?? null) !== null,
                in_array($service, ['postgres', 'mysql', 'mariadb'], true) => ! empty($alloc['db'])
                    && ($alloc['db_service'] ?? 'postgres') === $service,
                ($alloc['s3_service'] ?? null) === $service => true,
                default => false,
            };

            if ($uses) {
                $users[] = $name;
            }
        }

        return $users;
    }

    /**
     * Pick the lowest free Redis logical-DB index (0..max-1), or null if the
     * Commons Redis is full. Pure.
     *
     * @param  array<int, int>  $used
     */
    public function allocateRedisDbIndex(array $used, int $max = 16): ?int
    {
        for ($i = 0; $i < $max; $i++) {
            if (! in_array($i, $used, true)) {
                return $i;
            }
        }

        return null;
    }

    /** Record a tenant's database allocation in the registry. */
    public function registerTenantDatabase(string $tenant, DatabaseDriver $driver): void
    {
        $registry = $this->registry();
        $registry['tenants'][$tenant]['db'] = $tenant;
        $registry['tenants'][$tenant]['db_service'] = $driver->value;
        $this->saveRegistry($registry);
    }

    /**
     * Buckets whose objects the Commons serves without a signature.
     *
     * @return list<string>
     */
    public function publicBuckets(): array
    {
        $raw = Process::run(
            $this->kubectl().' get configmap '.self::PUBLIC_BUCKETS_CONFIGMAP.' -n '.self::NAMESPACE.' -o jsonpath='.escapeshellarg('{.data.buckets}'),
        )->output();

        return array_values(array_filter(array_map('trim', explode("\n", $raw)), fn (string $bucket): bool => $bucket !== ''));
    }

    /**
     * Let anyone read the objects in $bucket, so an app's Storage::url() links load in a browser.
     * Listing and writing still need the Commons keys, and other buckets are untouched. SeaweedFS
     * reads its identities at start, so it restarts when the list changes: a few seconds without
     * S3 for every tenant. Nothing restarts when $bucket is already public.
     *
     * @return string|null why it failed, or null on success
     */
    /**
     * Whether the running SeaweedFS reads the public-buckets list. A Commons installed before public
     * file links existed doesn't, so listing a bucket there changes nothing until plex:init applies
     * the current Commons template.
     */
    public function servesPublicBuckets(): bool
    {
        $volumes = Process::run(
            $this->kubectl().' get deploy seaweedfs -n '.self::NAMESPACE.' -o jsonpath='.escapeshellarg('{.spec.template.spec.volumes[*].configMap.name}'),
        )->output();

        return in_array(self::PUBLIC_BUCKETS_CONFIGMAP, preg_split('/\s+/', trim($volumes)) ?: [], true);
    }

    public function makeBucketPublic(string $bucket): ?string
    {
        $buckets = $this->publicBuckets();

        if (in_array($bucket, $buckets, true)) {
            return null;
        }

        $buckets[] = $bucket;
        sort($buckets);

        $write = Kubectl::forContext($this->context)->putConfigMap(self::NAMESPACE, self::PUBLIC_BUCKETS_CONFIGMAP, ['buckets' => implode("\n", $buckets)]);

        if (! $write->ok) {
            return trim($write->error.' '.$write->output);
        }

        $kubectl = $this->kubectl();
        $restart = Process::run("{$kubectl} rollout restart deploy/seaweedfs -n ".self::NAMESPACE);

        if (! $restart->successful()) {
            return trim($restart->errorOutput().' '.$restart->output());
        }

        $ready = Process::timeout(300)->run("{$kubectl} rollout status deploy/seaweedfs -n ".self::NAMESPACE.' --timeout=240s');

        return $ready->successful() ? null : trim($ready->errorOutput().' '.$ready->output());
    }

    /** Record a bucket allocation in the registry, keyed by the bucket name. */
    public function registerTenantStorage(string $bucket, StorageDriver $driver): void
    {
        $registry = $this->registry();
        $registry['tenants'][$bucket]['s3_bucket'] = $bucket;
        $registry['tenants'][$bucket]['s3_service'] = $driver->value;
        $this->saveRegistry($registry);
    }

    /** Remove a tenant from the registry; a no-op when it isn't recorded. */
    public function unregisterTenant(string $tenant): void
    {
        $registry = $this->registry();
        if (isset($registry['tenants'][$tenant])) {
            unset($registry['tenants'][$tenant]);
            $this->saveRegistry($registry);
        }
    }

    /** Whether a bucket is already recorded, so creating it again is a reattach. */
    public function isBucketRegistered(string $bucket): bool
    {
        return isset($this->registry()['tenants'][$bucket]['s3_bucket']);
    }

    /**
     * Allocate (idempotently) a dedicated Commons Redis logical-DB index for a
     * shared-tool tenant and persist it to the registry. Re-runs return the same
     * index; returns null only when all 16 indexes are taken. The dedicated index
     * isolates the tool's keys and FLUSHDB from other tenants.
     */
    public function allocateRedisIndex(string $tenant): ?int
    {
        $registry = $this->registry();
        $existing = $registry['tenants'][$tenant]['redis_index'] ?? null;
        if (is_int($existing)) {
            return $existing;
        }

        $index = $this->allocateRedisDbIndex($this->registryUsedRedisIndexes($registry));
        if ($index === null) {
            return null;
        }

        $registry['tenants'][$tenant]['redis_index'] = $index;
        $this->saveRegistry($registry);

        // This tenant connects without a login of its own, so the default login must be open.
        (new RedisLogins($this))->syncDefault();

        return $index;
    }

    /**
     * The Commons Valkey admin login's password, added to plex-admin once and never rotated here:
     * a running Valkey and the exporter read it from there.
     */
    public function ensureRedisAdminPassword(): void
    {
        $kube = Kubectl::fromPrefix($this->kubectl());
        if (($kube->secretValue(self::NAMESPACE, 'plex-admin', RedisLogins::ADMIN_PASSWORD_KEY) ?? '') !== '') {
            return;
        }

        $value = [RedisLogins::ADMIN_PASSWORD_KEY => bin2hex(random_bytes(24))];
        if (! $kube->patchSecret(self::NAMESPACE, 'plex-admin', $value)->ok) {
            $kube->putSecret(self::NAMESPACE, 'plex-admin', $value);
        }
    }

    /**
     * Release a tenant's Redis index so it can be reused; a no-op when none is
     * recorded. Its keys are flushed first, or the next tenant allocated the
     * same index would inherit them.
     */
    public function releaseRedisIndex(string $tenant): void
    {
        $registry = $this->registry();
        $index = $registry['tenants'][$tenant]['redis_index'] ?? null;
        if (! is_int($index)) {
            return;
        }

        $logins = new RedisLogins($this);
        $logins->run("SELECT {$index}\nFLUSHDB\n");

        unset($registry['tenants'][$tenant]['redis_index']);
        if (($registry['tenants'][$tenant] ?? []) === []) {
            unset($registry['tenants'][$tenant]);
        }
        $this->saveRegistry($registry);
        $logins->syncDefault();
    }

    // ── Allocation ───────────────────────────────────────────────────────────

    /**
     * Create or refresh a tenant's database and login in the Commons via
     * `kubectl exec`. The engine-specific SQL and admin client come from the
     * DatabaseDriver enum, so this one path serves Postgres, MySQL and MariaDB.
     * Null when the engine has no tenant SQL, so there is nothing to run.
     */
    /**
     * Create a login's database and role in the Commons, for ADR 0052's DatabaseLogins. A null
     * password creates a missing role without one and never changes an existing role's password,
     * because OpenBao owns it.
     */
    public function runLoginSql(DatabaseDriver $driver, string $database, string $role, ?string $password, bool $withVector = false): ?ProcessResult
    {
        $sql = $driver->commonsTenantSql($database, $role, $password, $withVector);

        return $sql === null ? null : $this->runAdminSql($driver, $sql, 'login.sql');
    }

    /**
     * Try a real password login, over TCP so Postgres can't fall back to its trusted local socket.
     * The password goes in on stdin, so it never shows up in a process list.
     */
    public function canLogIn(DatabaseDriver $driver, string $database, string $role, string $password): KubectlResult
    {
        $script = match ($driver) {
            DatabaseDriver::POSTGRESQL => 'IFS= read -r PGPASSWORD; export PGPASSWORD; psql -h "$(hostname -i | cut -d" " -f1)" -U "$1" -d "$2" -tAc "select 1"',
            DatabaseDriver::MARIADB => 'IFS= read -r MYSQL_PWD; export MYSQL_PWD; mariadb -h 127.0.0.1 -u "$1" "$2" -e "select 1"',
            default => 'IFS= read -r MYSQL_PWD; export MYSQL_PWD; mysql -h 127.0.0.1 -u "$1" "$2" -e "select 1"',
        };

        return Kubectl::fromPrefix($this->kubectl())->exec(
            self::NAMESPACE,
            'deploy/'.$driver->value,
            ['sh', '-c', $script, 'sh', $role, $database],
            $password."\n",
            timeoutSeconds: 30,
        );
    }

    public function runTenantDatabaseSql(DatabaseDriver $driver, string $tenant, string $password, bool $withVector = false): ?ProcessResult
    {
        $sql = $driver->commonsTenantSql($tenant, $tenant, $password, $withVector);

        if ($sql === null) {
            return null;
        }

        return $this->runAdminSql($driver, $sql, 'plex.sql');
    }

    /**
     * Grant CREATEDB to a Commons Postgres role. Zitadel's init issues CREATE
     * DATABASE even into a pre-created database, so its role needs it. CREATEDB
     * lets the role create new databases, never read another tenant's, so
     * isolation is unchanged. Idempotent, and must re-run whenever the role is
     * recreated.
     */
    public function grantPostgresCreateDb(string $role): bool
    {
        return $this->runAdminSql(DatabaseDriver::POSTGRESQL, 'ALTER ROLE "'.$role.'" CREATEDB;', 'grant.sql')->successful();
    }

    /**
     * Create a bucket on its Commons S3 backend (idempotent). SeaweedFS runs via
     * `sh -c` (`weed shell`), while Garage runs direct-argv `/garage` commands
     * because the official Garage image has no `/bin/sh`.
     */
    public function createBucket(StorageDriver $driver, string $bucket): ProcessResult
    {
        if ($driver->requiresShell()) {
            return Process::run(
                $this->kubectl().' exec -n '.escapeshellarg(self::NAMESPACE).' deploy/'.$driver->value.' -- sh -c '.escapeshellarg($driver->commonsBucketCreateCommand($bucket)),
            );
        }

        $info = $this->execDirect('deploy/'.$driver->value, ['/garage', 'bucket', 'info', $bucket]);
        if (! $info->successful()) {
            $create = $this->execDirect('deploy/'.$driver->value, ['/garage', 'bucket', 'create', $bucket]);
            if (! $create->successful()) {
                return $create;
            }
        }

        $allow = $this->execDirect('deploy/'.$driver->value, ['/garage', 'bucket', 'allow', '--read', '--write', $bucket, '--key', 'commons-admin']);
        if (! $allow->successful()) {
            return $allow;
        }

        $keyList = $this->execDirect('deploy/'.$driver->value, ['/garage', 'key', 'list']);
        if ($keyList->successful() && str_contains($keyList->output(), 'backup-reader')) {
            $readerAllow = $this->execDirect('deploy/'.$driver->value, ['/garage', 'bucket', 'allow', '--read', $bucket, '--key', 'backup-reader']);
            if (! $readerAllow->successful()) {
                return $readerAllow;
            }
        }

        return $allow;
    }

    // ── Commons lifecycle ────────────────────────────────────────────────────

    /**
     * The Commons manifest for $spec. The only place it's rendered, so every
     * apply agrees on what the cluster should run.
     *
     * @param  array<string, mixed>  $spec
     */
    public function renderCommonsManifest(array $spec, bool $isLocal): string
    {
        $json = (string) json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return view('k8s.plex.commons', [
            'spec' => $spec,
            'specJsonIndented' => preg_replace('/^/m', '    ', $json),
            'isLocal' => $isLocal,
            // Rendering without the exporters while monitoring IS installed
            // removes them from the live Postgres/Redis, restarting both.
            'withMonitoring' => app(InstalledDataApps::class)->hasActiveMonitoringPrometheus($this->kubectl()),
            // A paused service stays paused (ADR 0030): rendering it with one
            // replica would start it again on every plex:init or plex:update.
            'paused' => $this->pausedServices(),
        ])->render();
    }

    /**
     * Commons services scaled to zero by plex:stop. Only an explicit
     * plex:start brings one back.
     *
     * @return list<string>
     */
    public function pausedServices(): array
    {
        $items = json_decode(Process::run($this->kubectl().' get deployments -n '.self::NAMESPACE.' -o json')->output(), true)['items'] ?? [];
        $paused = [];

        foreach (is_array($items) ? $items : [] as $item) {
            $name = $item['metadata']['name'] ?? null;

            if (is_string($name) && ($item['spec']['replicas'] ?? 1) === 0) {
                $paused[] = $name;
            }
        }

        return $paused;
    }

    /**
     * Re-apply one Commons service's Deployment from this build, as `plex:update --service` does,
     * keeping its saved size and settings and moving an earlier LaraKube pin to this build's. Used
     * when a Commons from an older build can't give an app what it asks for, such as per-app logins.
     * Restarts that service: callers decide whether that's acceptable for the apps already using it.
     *
     * @return string|null why it failed, or null when it's applied and ready
     */
    public function reapplyService(string $service): ?string
    {
        $saved = $this->commonsSpec();
        if ($saved === null) {
            return 'there is no Commons spec on this server.';
        }

        $spec = $this->normalizeCommonsSpec($saved);
        if (! ($spec['services'][$service]['enabled'] ?? false)) {
            return "{$service} is not a service on this Commons.";
        }

        if ($service === 'redis') {
            $this->ensureRedisAdminPassword();
        }

        $kube = Kubectl::forContext($this->context);
        $context = $this->context ?? trim($kube->raw(['config', 'current-context'])->output);
        $manifest = self::manifestForService($this->renderCommonsManifest($spec, Kubectl::isLocalContextName($context)), $service);
        if ($manifest === '') {
            return "this build has no {$service} Deployment to apply.";
        }

        $applied = $kube->apply($manifest, self::NAMESPACE);
        if (! $applied->ok) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $applied->error.$applied->output))));

            return (string) end($lines);
        }

        return $kube->rolloutStatus(self::NAMESPACE, $service, 240)->ok ? null : "{$service} did not come back within 4 minutes.";
    }

    /**
     * Only the Deployment of one Commons service from a rendered manifest, so
     * an update can change that service and leave the others as they run.
     */
    public static function manifestForService(string $manifest, string $service): string
    {
        $documents = preg_split('/^---\s*$/m', $manifest) ?: [];

        foreach ($documents as $document) {
            $parsed = Yaml::parse($document);

            if (is_array($parsed) && ($parsed['kind'] ?? null) === 'Deployment' && ($parsed['metadata']['name'] ?? null) === $service) {
                return trim($document)."\n";
            }
        }

        return '';
    }

    /**
     * Stateful Commons services whose running pod applying $manifestPath would
     * replace. Services not yet deployed never count: creating one restarts
     * nothing.
     *
     * @return list<string>
     */
    public function restartsCausedBy(string $manifestPath): array
    {
        return array_values(array_map(
            fn (array $change): string => $change['service'],
            array_filter($this->pendingChanges($manifestPath), fn (array $change): bool => $change['stateful'] && ! $change['paused']),
        ));
    }

    /**
     * Running Commons services that applying $manifestPath would change, found
     * by a server-side dry run compared against what is live. A change to the
     * pod template (image, probes, settings) replaces the pod; anything else
     * (the spec ConfigMap, a Service) does not, so it is not listed. Services
     * not yet deployed are not listed either.
     *
     * @return list<array{service: string, stateful: bool, from: string|null, to: string|null, paused: bool}>
     */
    public function pendingChanges(string $manifestPath): array
    {
        $kubectl = $this->kubectl();
        $dryRun = Process::run("{$kubectl} apply --dry-run=server -o json -n ".self::NAMESPACE.' -f '.escapeshellarg($manifestPath));
        $rendered = json_decode($dryRun->output(), true);
        if (! $dryRun->successful() || ! is_array($rendered)) {
            return [];
        }

        $catalog = $this->commonsServiceCatalog();
        $changes = [];

        foreach ($rendered['items'] ?? [$rendered] as $object) {
            $name = $object['metadata']['name'] ?? '';
            if (($object['kind'] ?? '') !== 'Deployment' || ! isset($catalog[$name])) {
                continue;
            }

            $live = json_decode(Process::run(
                "{$kubectl} get deployment {$name} -n ".self::NAMESPACE.' -o json --ignore-not-found',
            )->output(), true);

            if (! is_array($live) || ($live['spec']['template'] ?? null) == ($object['spec']['template'] ?? null)) {
                continue;
            }

            $from = $live['spec']['template']['spec']['containers'][0]['image'] ?? null;
            $to = $object['spec']['template']['spec']['containers'][0]['image'] ?? null;

            $changes[] = [
                'service' => $name,
                'stateful' => ! $catalog[$name]['driver'] instanceof RenderDriver,
                'from' => is_string($from) ? $from : null,
                'to' => is_string($to) ? $to : null,
                // Nothing restarts now: the change applies when it is resumed.
                'paused' => ($live['spec']['replicas'] ?? 1) === 0,
            ];
        }

        return $changes;
    }

    /**
     * The changes applying $spec would make to the running Commons: renders it
     * the way an apply would, then dry-runs it.
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{service: string, stateful: bool, from: string|null, to: string|null, paused: bool}>
     */
    public function pendingChangesFor(array $spec, bool $isLocal): array
    {
        $temporaryDirectory = TemporaryDirectory::make();
        $path = $temporaryDirectory->path('larakube-plex-commons.yaml');
        file_put_contents($path, $this->renderCommonsManifest($spec, $isLocal));

        try {
            return $this->pendingChanges($path);
        } finally {
            $temporaryDirectory->delete();
        }
    }

    // ── Pure naming and SQL ──────────────────────────────────────────────────

    /**
     * The Commons service names THIS project's drivers map to and that are
     * plex-ready today — enum-driven via PlexProvisionable. Used to default
     * plex:init's selection (project-aware) and to drive plex:join's demand-driven
     * bootstrap (provision only what the joining project needs). Pure.
     *
     * @return array<int, string>
     */
    public function projectCommonsServices(ConfigData $config): array
    {
        $drivers = array_filter([
            $config->getDatabase(),
            ...$config->getCacheDrivers(),
            $config->getScoutDriver(),
            $config->getObjectStorage(),
            $config->getBrowser(),
        ]);

        $services = [];
        foreach ($drivers as $driver) {
            if ($driver instanceof PlexProvisionable && $driver->isPlexReady()) {
                $name = $driver->commonsServiceName();
                if ($name !== null) {
                    $services[] = $name;
                }
            }
        }

        return array_values(array_unique($services));
    }

    /**
     * Turn an app name (+ optional env) into a safe SQL identifier reused for
     * the tenant's database AND login role (e.g. "app-one" → "app_one").
     * For non-production envs the env is appended so the same app can join the
     * Commons under two separate environments (e.g. "app_one_staging"). The
     * production env keeps the un-suffixed form for backwards compatibility with
     * existing single-env Plex setups. Pure.
     */
    public function plexTenantIdentifier(string $appName, string $env = 'production'): string
    {
        $id = strtolower(trim($appName));
        $id = (string) preg_replace('/[^a-z0-9]+/', '_', $id);
        $id = trim($id, '_');

        // SQL identifiers must start with a letter; prefix if not.
        if ($id === '' || ! preg_match('/^[a-z]/', $id)) {
            $id = 'app_'.$id;
        }

        // Non-production envs get an env suffix so staging/develop/etc. each
        // get their own isolated DB, Redis slot, and S3 bucket on the Commons.
        if ($env !== 'production') {
            $suffix = '_'.preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($env)));
            $id = substr($id, 0, 63 - strlen($suffix)).$suffix;
        }

        return substr($id, 0, 63); // Postgres identifier length cap.
    }

    /**
     * Turn a tenant identifier into a DNS-safe S3 bucket name (lowercase, hyphens,
     * 3–63 chars) — S3 rejects the underscores plexTenantIdentifier produces,
     * and SeaweedFS tolerates either, so this one rule serves every backend
     * (e.g. "app_five" → "app-five"). Pure.
     */
    public function plexBucketName(string $tenant): string
    {
        $name = strtolower($tenant);
        $name = (string) preg_replace('/[^a-z0-9-]+/', '-', $name);
        $name = (string) preg_replace('/-+/', '-', $name);
        $name = trim($name, '-');

        if (strlen($name) < 3) {
            $name = 'lk-'.$name; // S3 requires ≥3 chars.
        }

        return substr($name, 0, 63);
    }

    /**
     * Idempotent SQL that creates a tenant's database, login role, and grant in
     * the Commons Postgres. Piped to `psql` over stdin (so `\gexec` works). Pure.
     * $db/$role are pre-sanitized identifiers; the password is single-quote escaped.
     */
    public function buildPostgresTenantSql(string $db, string $role, string $password): string
    {
        // The per-engine tenant SQL lives on the DatabaseDriver enum now (so each
        // Commons backend owns its own provisioning); this stays as the Postgres
        // shorthand the unit tests pin.
        return (string) DatabaseDriver::POSTGRESQL->commonsTenantSql($db, $role, $password);
    }

    /**
     * Inverse of buildPostgresTenantSql: drop a tenant's database and role from
     * the Commons Postgres. Delegates to the enum (see commonsDropSql).
     */
    public function buildDropTenantSql(string $db, string $role): string
    {
        return (string) DatabaseDriver::POSTGRESQL->commonsDropSql($db, $role);
    }

    /** A tag without its leading version: "0.8.7-pg17-trixie" → "-pg17-trixie", "8.4" → "". */
    private static function variantOf(string $tag): string
    {
        return (string) preg_replace('/^v?\d+(\.\d+)*/', '', $tag);
    }

    /** @return array{0: string, 1: string} repository (without a docker.io/library prefix) and tag */
    private static function splitImage(string $image): array
    {
        $image = (string) preg_replace('#^docker\.io/(library/)?#', '', $image);
        $colon = strrpos($image, ':');

        return $colon === false || str_contains(substr($image, $colon), '/')
            ? [$image, 'latest']
            : [substr($image, 0, $colon), substr($image, $colon + 1)];
    }

    /** The first number in a tag. Postgres's own major sits in the variant (-pg17) for pgvector tags. */
    private static function majorOf(string $tag): ?string
    {
        return preg_match('/^v?(\d+)/', $tag, $m) === 1 ? $m[1] : null;
    }

    /**
     * Execute a direct-argv command inside a Commons pod (no shell wrapper).
     *
     * @param  list<string>  $args
     */
    private function execDirect(string $target, array $args): ProcessResult
    {
        $kubectl = Kubectl::fromPrefix($this->kubectl());
        $cmd = $kubectl->prefix().' '.implode(' ', array_map(
            Kubectl::arg(...),
            ['exec', '-n', self::NAMESPACE, $target, '--', ...$args],
        ));

        return Process::timeout(120)->run($cmd);
    }

    /** Pipe SQL to an engine's admin client inside its Commons pod. */
    private function runAdminSql(DatabaseDriver $driver, string $sql, string $filename): ProcessResult
    {
        $temporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $tmp = $temporaryDirectory->path().'/'.$filename;
        file_put_contents($tmp, $sql);

        $result = Process::run(
            $this->kubectl().' exec -i -n '.escapeshellarg(self::NAMESPACE).' deploy/'.$driver->value.' -- '.
            'sh -c '.escapeshellarg($driver->commonsAdminClient()).' < '.escapeshellarg($tmp),
        );

        $temporaryDirectory->delete();

        return $result;
    }
}
