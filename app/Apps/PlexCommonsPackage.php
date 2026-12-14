<?php

namespace App\Apps;

use App\Data\ResourceRef;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Support\Labels;
use Closure;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use RuntimeException;
use stdClass;

/**
 * Bridges the declarative `plex` platform package with the cluster-owned Plex Commons
 * state (`plex-commons`, `plex-admin`, `plex-registry`, and Garage bootstrap).
 */
final class PlexCommonsPackage
{
    /** @var list<string> */
    public const array SERVICES = [
        'postgres',
        'mysql',
        'mariadb',
        'redis',
        'meilisearch',
        'seaweedfs',
        'garage',
        'headless-shell',
    ];

    /** @var array<string, string> */
    private const array INPUT_KEYS = [
        'postgres' => 'postgres',
        'mysql' => 'mysql',
        'mariadb' => 'mariadb',
        'redis' => 'redis',
        'meilisearch' => 'meilisearch',
        'seaweedfs' => 'seaweedfs',
        'garage' => 'garage',
        'headless-shell' => 'headless_shell',
    ];

    public function __construct(
        private readonly ?InstalledDataApps $installedDataApps = null,
    ) {}

    public function isPlexPackage(AppSpec $spec, string $namespace): bool
    {
        return $spec->slug === 'plex'
            && array_key_exists('database', $spec->provides)
            && $namespace === PlexService::NAMESPACE;
    }

    /**
     * @return array{context: RenderContext, spec: array<string, mixed>, enabled: list<string>}
     */
    public function prepare(Kubectl $kubectl, AppSpec $spec, RenderContext $context, Closure $progress): array
    {
        $plex = new PlexService($kubectl->context);
        $existing = $plex->commonsSpec();
        $current = $existing !== null ? $plex->enabledCommonsServices($existing) : [];
        $inputs = $context->inputs;

        $requested = $this->parseRequestedServices($inputs);
        $enabled = array_values(array_unique([...$current, ...$requested]));

        if ($enabled === []) {
            throw new InvalidArgumentException('Choose Commons services from: '.implode(', ', self::SERVICES).'.');
        }

        $servicesSpec = is_array($existing['services'] ?? null) ? $existing['services'] : [];
        foreach (self::SERVICES as $service) {
            $entry = is_array($servicesSpec[$service] ?? null) ? $servicesSpec[$service] : [];
            $entry['enabled'] = in_array($service, $enabled, true);

            if (array_key_exists($service, $spec->images)) {
                $entry['image'] = $spec->imageRef($service, $context->includeDigests);
            }

            $servicesSpec[$service] = $entry;
        }

        $servicesSpec = $this->applyInputOverrides($servicesSpec, $inputs);
        $commonsSpec = $plex->normalizeCommonsSpec([
            'version' => $existing['version'] ?? 1,
            'services' => $servicesSpec,
        ]);

        // Re-apply pinned image refs after normalizeCommonsSpec() so digest-pinned package images are preserved.
        foreach (self::SERVICES as $service) {
            if (array_key_exists($service, $spec->images)) {
                $commonsSpec['services'][$service]['image'] = $spec->imageRef($service, $context->includeDigests);
            }
        }

        $withMonitoring = array_key_exists('with_monitoring', $inputs)
            ? filter_var($inputs['with_monitoring'], FILTER_VALIDATE_BOOLEAN)
            : ($this->installedDataApps ?? new InstalledDataApps(new AppSpecStore))->hasActiveMonitoringPrometheus($kubectl->prefix());

        $progress('Ensuring Plex Commons admin credentials and tenant registry...');
        $this->ensureCommonsSecret($kubectl, $enabled);
        $this->ensureRegistryConfigMap($kubectl);

        $normalizedInputs = $this->buildNormalizedInputs($inputs, $commonsSpec, $enabled, $withMonitoring);

        $effectiveContext = new RenderContext(
            host: $context->host,
            instance: $context->instance,
            environment: $context->environment,
            inputs: $normalizedInputs,
            cluster: $context->cluster,
            bindings: $context->bindings,
            volumeSizes: $context->volumeSizes,
            hosts: $context->hosts,
            aliasHosts: $context->aliasHosts,
            vpnOnly: $context->vpnOnly,
            proxied: $context->proxied,
            guestToken: $context->guestToken,
            plexNamespace: $context->plexNamespace,
            vpnMiddleware: $context->vpnMiddleware,
            forwardAuthMiddleware: $context->forwardAuthMiddleware,
            includeDigests: $context->includeDigests,
            clusterType: $context->clusterType,
            cloudProvider: $context->cloudProvider,
        );

        return [
            'context' => $effectiveContext,
            'spec' => $commonsSpec,
            'enabled' => $enabled,
        ];
    }

    /**
     * @param  array<string, mixed>  $commonsSpec
     * @param  list<string>  $enabled
     */
    public function finalize(Kubectl $kubectl, array $commonsSpec, array $enabled, Closure $progress): void
    {
        $json = json_encode($commonsSpec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            $result = $kubectl->putConfigMap(
                PlexService::NAMESPACE,
                'plex-commons',
                ['commons.json' => $json],
                [
                    Labels::MANAGED_BY => 'larakube',
                    Labels::COMPONENT => 'plex',
                ],
            );
            if (! $result->ok) {
                throw new RuntimeException("Failed saving Plex Commons spec ConfigMap: {$result->error}");
            }
        }

        if (in_array('garage', $enabled, true)) {
            $progress('Bootstrapping Garage layout and admin S3 key...');
            $this->ensureGarageBootstrap($kubectl);
        }
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @return list<string>
     */
    private function parseRequestedServices(array $inputs): array
    {
        $requested = [];

        if (isset($inputs['plex_services'])) {
            $raw = $inputs['plex_services'];
            $items = is_array($raw)
                ? array_map('strval', $raw)
                : explode(',', (string) $raw);

            foreach ($items as $item) {
                $trimmed = trim($item);
                if ($trimmed === '') {
                    continue;
                }
                if (! in_array($trimmed, self::SERVICES, true)) {
                    throw new InvalidArgumentException("Unknown Plex Commons service '{$trimmed}'. Choose from: ".implode(', ', self::SERVICES).'.');
                }
                $requested[] = $trimmed;
            }
        }

        foreach (self::INPUT_KEYS as $service => $inputKey) {
            if (($inputs[$inputKey] ?? false) === true || ($inputs[$service] ?? false) === true) {
                $requested[] = $service;
            }
        }

        return array_values(array_unique($requested));
    }

    /**
     * @param  array<string, array<string, mixed>>  $servicesSpec
     * @param  array<string, mixed>  $inputs
     * @return array<string, array<string, mixed>>
     */
    private function applyInputOverrides(array $servicesSpec, array $inputs): array
    {
        $scalarFields = [
            'postgres' => ['memory' => 'postgres_memory', 'cpu' => 'postgres_cpu', 'storage' => 'postgres_storage', 'max_connections' => 'postgres_max_connections', 'shared_buffers' => 'postgres_shared_buffers'],
            'mysql' => ['memory' => 'mysql_memory', 'cpu' => 'mysql_cpu', 'storage' => 'mysql_storage'],
            'mariadb' => ['memory' => 'mariadb_memory', 'cpu' => 'mariadb_cpu', 'storage' => 'mariadb_storage'],
            'redis' => ['memory' => 'redis_memory', 'cpu' => 'redis_cpu', 'maxclients' => 'redis_maxclients', 'maxmemory_policy' => 'redis_maxmemory_policy', 'timeout' => 'redis_timeout'],
            'meilisearch' => ['memory' => 'meilisearch_memory', 'cpu' => 'meilisearch_cpu', 'storage' => 'meilisearch_storage'],
            'seaweedfs' => ['memory' => 'seaweedfs_memory', 'cpu' => 'seaweedfs_cpu', 'storage' => 'seaweedfs_storage', 'host' => 'seaweedfs_host'],
            'garage' => ['memory' => 'garage_memory', 'cpu' => 'garage_cpu', 'storage' => 'garage_storage', 'host' => 'garage_host'],
            'headless-shell' => ['memory' => 'headless_shell_memory', 'cpu' => 'headless_shell_cpu'],
        ];

        foreach ($scalarFields as $service => $mapping) {
            foreach ($mapping as $field => $inputKey) {
                if (array_key_exists($inputKey, $inputs) && $inputs[$inputKey] !== null && $inputs[$inputKey] !== '') {
                    $value = $inputs[$inputKey];
                    $servicesSpec[$service][$field] = in_array($field, ['max_connections', 'maxclients', 'timeout'], true)
                        ? (int) $value
                        : (string) $value;
                }
            }
        }

        if (array_key_exists('postgres_pooler', $inputs)) {
            $servicesSpec['postgres']['pooler']['enabled'] = filter_var($inputs['postgres_pooler'], FILTER_VALIDATE_BOOLEAN);
        }
        foreach (['mode' => 'postgres_pooler_mode', 'poolSize' => 'postgres_pooler_pool_size', 'maxClients' => 'postgres_pooler_max_clients'] as $field => $inputKey) {
            if (array_key_exists($inputKey, $inputs) && $inputs[$inputKey] !== null && $inputs[$inputKey] !== '') {
                $servicesSpec['postgres']['pooler'][$field] = in_array($field, ['poolSize', 'maxClients'], true)
                    ? (int) $inputs[$inputKey]
                    : (string) $inputs[$inputKey];
            }
        }

        return $servicesSpec;
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $commonsSpec
     * @param  list<string>  $enabled
     * @return array<string, mixed>
     */
    private function buildNormalizedInputs(array $inputs, array $commonsSpec, array $enabled, bool $withMonitoring): array
    {
        $services = (array) ($commonsSpec['services'] ?? []);
        $pg = (array) ($services['postgres'] ?? []);
        $mysql = (array) ($services['mysql'] ?? []);
        $mariadb = (array) ($services['mariadb'] ?? []);
        $redis = (array) ($services['redis'] ?? []);
        $meili = (array) ($services['meilisearch'] ?? []);
        $seaweed = (array) ($services['seaweedfs'] ?? []);
        $garage = (array) ($services['garage'] ?? []);
        $headless = (array) ($services['headless-shell'] ?? []);
        $pooler = (array) ($pg['pooler'] ?? []);

        $normalized = $inputs;
        unset($normalized['plex_services'], $normalized['headless-shell']);

        foreach (self::INPUT_KEYS as $service => $inputKey) {
            $normalized[$inputKey] = in_array($service, $enabled, true);
        }

        return array_merge($normalized, [
            'with_monitoring' => $withMonitoring,
            'postgres_pooler' => (bool) ($pooler['enabled'] ?? false),
            'postgres_pooler_mode' => (string) ($pooler['mode'] ?? 'transaction'),
            'postgres_pooler_pool_size' => (string) ($pooler['poolSize'] ?? '20'),
            'postgres_pooler_max_clients' => (string) ($pooler['maxClients'] ?? '400'),
            'seaweedfs_host' => (string) ($seaweed['host'] ?? ''),
            'garage_host' => (string) ($garage['host'] ?? ''),
            'postgres_memory' => (string) ($pg['memory'] ?? '1Gi'),
            'postgres_cpu' => (string) ($pg['cpu'] ?? '500m'),
            'postgres_storage' => (string) ($pg['storage'] ?? '10Gi'),
            'postgres_max_connections' => (string) ($pg['max_connections'] ?? '200'),
            'postgres_shared_buffers' => (string) ($pg['shared_buffers'] ?? '128MB'),
            'mysql_memory' => (string) ($mysql['memory'] ?? '1Gi'),
            'mysql_cpu' => (string) ($mysql['cpu'] ?? '500m'),
            'mysql_storage' => (string) ($mysql['storage'] ?? '10Gi'),
            'mariadb_memory' => (string) ($mariadb['memory'] ?? '1Gi'),
            'mariadb_cpu' => (string) ($mariadb['cpu'] ?? '500m'),
            'mariadb_storage' => (string) ($mariadb['storage'] ?? '10Gi'),
            'redis_memory' => (string) ($redis['memory'] ?? '128Mi'),
            'redis_cpu' => (string) ($redis['cpu'] ?? '250m'),
            'redis_maxclients' => (string) ($redis['maxclients'] ?? '10000'),
            'redis_maxmemory_policy' => (string) ($redis['maxmemory_policy'] ?? 'allkeys-lru'),
            'redis_timeout' => (string) ($redis['timeout'] ?? '300'),
            'meilisearch_memory' => (string) ($meili['memory'] ?? '512Mi'),
            'meilisearch_cpu' => (string) ($meili['cpu'] ?? '500m'),
            'meilisearch_storage' => (string) ($meili['storage'] ?? '5Gi'),
            'seaweedfs_memory' => (string) ($seaweed['memory'] ?? '512Mi'),
            'seaweedfs_cpu' => (string) ($seaweed['cpu'] ?? '500m'),
            'seaweedfs_storage' => (string) ($seaweed['storage'] ?? '10Gi'),
            'garage_memory' => (string) ($garage['memory'] ?? '512Mi'),
            'garage_cpu' => (string) ($garage['cpu'] ?? '500m'),
            'garage_storage' => (string) ($garage['storage'] ?? '10Gi'),
            'headless_shell_memory' => (string) ($headless['memory'] ?? '1Gi'),
            'headless_shell_cpu' => (string) ($headless['cpu'] ?? '500m'),
        ]);
    }

    /**
     * @param  list<string>  $enabled
     */
    private function ensureCommonsSecret(Kubectl $kubectl, array $enabled): void
    {
        $generators = [
            'POSTGRES_PASSWORD' => static fn (): string => bin2hex(random_bytes(16)),
            'MYSQL_ROOT_PASSWORD' => static fn (): string => bin2hex(random_bytes(16)),
            'MEILI_MASTER_KEY' => static fn (): string => bin2hex(random_bytes(16)),
            'GARAGE_RPC_SECRET' => static fn (): string => bin2hex(random_bytes(32)),
        ];

        if (in_array('seaweedfs', $enabled, true)) {
            $generators['S3_ACCESS_KEY'] = static fn (): string => 'larakube';
            $generators['S3_SECRET_KEY'] = static fn (): string => bin2hex(random_bytes(16));
        }

        $existing = $kubectl->get(new ResourceRef('Secret', 'plex-admin', PlexService::NAMESPACE));
        if ($existing === null) {
            $kubectl->putSecret(
                PlexService::NAMESPACE,
                'plex-admin',
                array_map(static fn (callable $generate): string => $generate(), $generators),
                [
                    Labels::MANAGED_BY => 'larakube',
                    Labels::COMPONENT => 'plex',
                ],
            );

            return;
        }

        $existingData = is_array($existing['data'] ?? null) ? $existing['data'] : [];
        $patch = [];
        foreach ($generators as $key => $generate) {
            if (! array_key_exists($key, $existingData) || (string) $existingData[$key] === '') {
                $patch[$key] = $generate();
            }
        }

        if ($patch !== []) {
            $kubectl->patchSecret(PlexService::NAMESPACE, 'plex-admin', $patch);
        }
    }

    private function ensureRegistryConfigMap(Kubectl $kubectl): void
    {
        $existing = $kubectl->get(new ResourceRef('ConfigMap', 'plex-registry', PlexService::NAMESPACE));
        if ($existing !== null) {
            return;
        }

        $emptyRegistry = json_encode(['version' => 1, 'tenants' => new stdClass], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{"version":1,"tenants":{}}';

        $kubectl->putConfigMap(
            PlexService::NAMESPACE,
            'plex-registry',
            ['registry.json' => $emptyRegistry],
            [
                Labels::MANAGED_BY => 'larakube',
                Labels::COMPONENT => 'plex',
            ],
        );
    }

    private function ensureGarageBootstrap(Kubectl $kubectl): void
    {
        $ns = PlexService::NAMESPACE;
        $lastOk = true;
        $exec = function (array $args) use ($kubectl, $ns, &$lastOk): string {
            $result = $kubectl->exec($ns, 'deploy/garage', $args);
            $lastOk = $result->ok;

            return trim($result->output.$result->error);
        };

        $exec(['/garage', 'bucket', 'list']);
        if (! $lastOk) {
            $status = $exec(['/garage', 'status']);
            preg_match('/^([0-9a-f]{16,})\s/m', $status, $matches);
            $nodeId = $matches[1] ?? null;
            if ($nodeId === null) {
                return;
            }

            $exec(['/garage', 'layout', 'assign', $nodeId, '--capacity', '1GB', '--zone', 'commons', '--tag', 'commons']);
            if (! $lastOk) {
                return;
            }
            $exec(['/garage', 'layout', 'apply', '--version', '1']);
            if (! $lastOk) {
                return;
            }
        }

        $keyList = $exec(['/garage', 'key', 'list']);
        if (str_contains($keyList, 'commons-admin')) {
            $existingAccess = trim((string) ($kubectl->secretValue($ns, 'plex-admin', 'S3_ACCESS_KEY') ?? ''));
            $existingSecret = trim((string) ($kubectl->secretValue($ns, 'plex-admin', 'S3_SECRET_KEY') ?? ''));
            if ($existingAccess !== '' && $existingSecret !== '') {
                return;
            }

            $infoOutput = $exec(['/garage', 'key', 'info', 'commons-admin', '--show-secret']);
            if (! $lastOk) {
                return;
            }
            preg_match('/Key ID:\s*(\S+)/i', $infoOutput, $accessMatch);
            preg_match('/Secret key:\s*(\S+)/i', $infoOutput, $secretMatch);
            $access = $accessMatch[1] ?? null;
            $secret = $secretMatch[1] ?? null;
            if ($access === null || $secret === null || ($existingAccess !== '' && $existingAccess !== $access)) {
                return;
            }

            $kubectl->patchSecret($ns, 'plex-admin', ['S3_ACCESS_KEY' => $access, 'S3_SECRET_KEY' => $secret]);

            return;
        }

        $keyOutput = $exec(['/garage', 'key', 'create', 'commons-admin']);
        if (! $lastOk) {
            return;
        }
        preg_match('/Key ID:\s*(\S+)/i', $keyOutput, $accessMatch);
        preg_match('/Secret key:\s*(\S+)/i', $keyOutput, $secretMatch);
        $access = $accessMatch[1] ?? null;
        $secret = $secretMatch[1] ?? null;
        if ($access === null || $secret === null) {
            return;
        }

        $existing = trim((string) ($kubectl->secretValue($ns, 'plex-admin', 'S3_ACCESS_KEY') ?? ''));
        if ($existing !== '') {
            return;
        }

        $kubectl->patchSecret($ns, 'plex-admin', ['S3_ACCESS_KEY' => $access, 'S3_SECRET_KEY' => $secret]);
    }
}
