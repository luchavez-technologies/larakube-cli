<?php

namespace App\Apps;

use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Support\Labels;
use App\Support\VpnPeerRanges;
use ArrayObject;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use LaraKube\AppSchema\ExpressionEvaluator;
use Symfony\Component\Yaml\Yaml;

/**
 * Deterministically renders an AppSpec's manifests, strategic-merge
 * patches, defaults ConfigMap, and engine-generated Ingress into YAML.
 */
final class ManifestRenderer
{
    /** Kubernetes fields that are always objects, never lists. */
    /** On pod templates that mount the defaults ConfigMap: a checksum of its data. */
    public const string DEFAULTS_CHECKSUM_ANNOTATION = 'larakube.app/defaults-checksum';

    /** On pod templates that read a Commons login Secret: a checksum of the logins they read. */
    public const string SECRETS_CHECKSUM_ANNOTATION = 'larakube.app/logins-checksum';

    /** Tiny static Go runner for idempotent in-cluster `setup:` HTTP requests. */
    public const string HTTP_STEP_IMAGE = 'ghcr.io/luchavez-technologies/larakube-http-step:v0.1.0@sha256:b40b3520f57b1d47ee5a91bd1b1a468d12b07bb3419b80de4c63ebb4b4ccff0b';

    private const array OBJECT_KEYS = [
        'emptyDir', 'podSelector', 'namespaceSelector', 'selector', 'matchLabels', 'nodeSelector',
        'securityContext', 'labels', 'annotations', 'data', 'stringData', 'requests', 'limits',
    ];

    /** Stands in for a `$${` (a literal `${` in the output) while placeholders are replaced. */
    private const string LITERAL_MARK = "\0larakube-literal-dollar-brace\0";

    public function __construct(
        private readonly ExpressionEvaluator $evaluator = new ExpressionEvaluator,
    ) {}

    public function render(AppSpec $spec, RenderContext $context): RenderedManifests
    {
        if ($spec->directory === null) {
            throw new InvalidArgumentException("AppSpec '{$spec->slug}' requires a directory path to render manifests.");
        }

        if ($spec->requiresVps() && $context->clusterType === 'managed') {
            throw new InvalidArgumentException("{$spec->name} requires a VPS server (port ranges cannot be exposed on managed Kubernetes clusters).");
        }

        $namespace = AppNamespace::for($spec, $context->guestToken);
        $stem = $spec->resourceStem($context->instance);
        $effectiveInputs = array_merge($spec->defaultInputs(), $context->inputs);
        $labels = $this->defaultLabels($spec, $context->instance);
        $annotations = $this->ingressAnnotations($spec, $context);
        $placeholders = $this->buildPlaceholderMap($spec, $context, $namespace, $stem, $effectiveInputs);
        [$requires, $cluster] = $this->requiresFacts($spec, $context, $placeholders);

        $documents = [];
        $baseReal = realpath($spec->directory) ?: $spec->directory;

        foreach ($spec->manifestFiles() as $entry) {
            if ($entry['when'] !== null && ! $this->evaluator->evaluate($entry['when'], $effectiveInputs, $cluster, $requires)) {
                continue;
            }

            $filePath = $baseReal.'/'.$entry['file'];
            $raw = file_get_contents($filePath);
            if ($raw === false) {
                throw new InvalidArgumentException("Unable to read manifest '{$entry['file']}'.");
            }

            $rendered = $this->interpolate($raw, $placeholders, $labels, $annotations);
            $parsedDocs = $this->parseYamlDocuments($rendered, $entry['file']);

            if ($entry['patch']) {
                foreach ($parsedDocs as $patchDoc) {
                    $documents = $this->applyStrategicMergePatch($documents, $patchDoc);
                }

                continue;
            }

            foreach ($parsedDocs as $doc) {
                $documents[] = $doc;
            }
        }

        $documents = $this->ensureDefaultsConfigMap($documents, $spec, $context->instance, $namespace, $labels);
        $documents = $this->stampDefaultsChecksum($documents, $spec->tokenName('defaults', $context->instance));
        $documents = $this->stampSecretChecksums($documents, $context->secretChecksums);
        $documents = $this->ensureIngresses($documents, $spec, $context, $stem, $namespace, $labels, $annotations, $effectiveInputs, $cluster, $requires, $placeholders);
        $documents = $this->ensureVpnMiddleware($documents, $spec, $context, $namespace, $labels);
        $documents = $this->ensureDeclaredPorts($documents, $spec, $context, $namespace, $labels);
        $documents = $this->ensureSetupJob($documents, $spec, $context, $namespace, $labels, $placeholders);

        if (OwnBrowser::isBound($context->bindings)) {
            array_push($documents, ...OwnBrowser::documents(OwnBrowser::name($spec, $context->instance), $namespace, $labels));
        }

        $documents = PartLimits::apply(array_values($documents), $context->instance, $context->partLimits);
        $documents = array_map(fn (array $doc): array => $this->fitLabelValues($doc), $documents);

        $yamlParts = array_map(
            fn (array $doc): string => trim(Yaml::dump($this->keepEmptyMaps($doc), 10, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP)),
            $documents,
        );

        return new RenderedManifests($documents, implode("\n---\n", $yamlParts).($yamlParts !== [] ? "\n" : ''));
    }

    /** A label value cut to 63 characters, ending in a short hash of the whole, so two long values stay apart. */
    public static function fitLabelValue(string $value): string
    {
        if (strlen($value) <= 63) {
            return $value;
        }

        return rtrim(substr($value, 0, 56), '-_.').'-'.substr(hash('sha256', $value), 0, 6);
    }

    /**
     * The Job that runs an app's setup steps, read from the steps the install saved beside it.
     * It is the same Job every time, so a move can run the steps again once the new copy holds
     * the old one's data.
     *
     * @return array<string, mixed>
     */
    public function setupJob(AppSpec $spec, string $instance, string $namespace): array
    {
        $labels = $this->defaultLabels($spec, $instance);
        $resourceName = $spec->tokenName('setup', $instance);
        $credentialsSecret = $spec->credentialsSecretName($instance);
        $defaultPort = (int) ($spec->hosts[0]['port'] ?? 80);
        $defaultBaseUrl = "http://{$spec->resourceStem($instance)}.{$namespace}.svc.cluster.local:{$defaultPort}";

        $secretEnvByName = [];
        foreach ($spec->setupSteps() as $step) {
            if ($step['auth'] !== null) {
                $secretEnvByName[self::setupSecretEnv($step['auth']['secret_key'])] = $step['auth']['secret_key'];
            }
        }

        $containerEnv = [];
        ksort($secretEnvByName);
        foreach ($secretEnvByName as $envName => $secretKey) {
            $containerEnv[] = [
                'name' => $envName,
                'valueFrom' => [
                    'secretKeyRef' => [
                        'name' => $credentialsSecret,
                        'key' => $secretKey,
                    ],
                ],
            ];
        }

        $container = [
            'name' => 'setup',
            'image' => self::HTTP_STEP_IMAGE,
            'args' => [
                "--base-url={$defaultBaseUrl}",
                '--steps=/steps/steps.json',
            ],
            'resources' => [
                'requests' => ['cpu' => '10m', 'memory' => '16Mi'],
                'limits' => ['memory' => '64Mi'],
            ],
            'securityContext' => [
                'allowPrivilegeEscalation' => false,
                'readOnlyRootFilesystem' => true,
                'capabilities' => ['drop' => ['ALL']],
            ],
            'volumeMounts' => [[
                'name' => 'steps',
                'mountPath' => '/steps',
                'readOnly' => true,
            ]],
        ];
        if ($containerEnv !== []) {
            $container['env'] = $containerEnv;
        }

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => [
                'name' => $resourceName,
                'namespace' => $namespace,
                'labels' => $labels,
            ],
            'spec' => [
                'backoffLimit' => 1,
                'activeDeadlineSeconds' => 180,
                'ttlSecondsAfterFinished' => 600,
                'template' => [
                    'metadata' => [
                        'labels' => $labels,
                    ],
                    'spec' => [
                        'restartPolicy' => 'Never',
                        'automountServiceAccountToken' => false,
                        'securityContext' => [
                            'runAsNonRoot' => true,
                            'runAsUser' => 65532,
                            'runAsGroup' => 65532,
                            'seccompProfile' => ['type' => 'RuntimeDefault'],
                        ],
                        'containers' => [$container],
                        'volumes' => [[
                            'name' => 'steps',
                            'configMap' => ['name' => $resourceName],
                        ]],
                    ],
                ],
            ],
        ];
    }

    /**
     * What the Commons (or an external provider) gave the app, for `when:` guards:
     * `requires.<key>.enabled`, `.engine` and `.source`. An optional service the Commons doesn't
     * offer has no binding, so it isn't enabled. `cluster.has_<key>` says the same for packages
     * written before `requires.*` guards existed.
     *
     * @return array{0: array<string, array{enabled: bool, engine: string, source: string}>, 1: array<string, mixed>}
     */
    /**
     * Kubernetes caps a label value at 63 characters, and a package's names (`<slug>-worker-<instance>`)
     * can pass that on a long host while still being valid resource names. Every label and selector
     * value over the cap gets the same short form, so selectors still match their pods. Resource
     * names are left alone: they may be longer, and other code finds them by name.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    private function fitLabelValues(array $node, bool $labelMap = false): array
    {
        foreach ($node as $key => $value) {
            if ($labelMap && is_string($value)) {
                $node[$key] = self::fitLabelValue($value);
            } elseif (is_array($value)) {
                // A Service's spec.selector is a label map without the matchLabels wrapper.
                $isMap = in_array($key, ['labels', 'matchLabels'], true)
                    || ($key === 'selector' && $value !== [] && array_filter($value, 'is_string') === $value);
                $node[$key] = $this->fitLabelValues($value, $isMap);
            }
        }

        return $node;
    }

    /**
     * YAML parses `{}` and `[]` into the same empty PHP array, and the dump writes every empty array
     * as `[]`. Kubernetes rejects `[]` where it wants an object: `emptyDir: {}` is the common case,
     * and `podSelector: {}` means "every pod". These keys are always objects, so an empty one is
     * written back as `{}`.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    private function keepEmptyMaps(array $node): array
    {
        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            $node[$key] = $value === [] && is_string($key) && in_array($key, self::OBJECT_KEYS, true)
                ? new ArrayObject
                : $this->keepEmptyMaps($value);
        }

        return $node;
    }

    private function requiresFacts(AppSpec $spec, RenderContext $context, array $placeholders): array
    {
        $requires = [];
        $cluster = $context->cluster;
        $cluster['type'] ??= $context->clusterType;
        $cluster['provider'] ??= (string) ($context->cloudProvider ?? '');

        foreach (array_keys($spec->requires) as $key) {
            $binding = $context->bindings[$key] ?? null;
            $enabled = is_array($binding);

            $requires[$key] = [
                'enabled' => $enabled,
                'engine' => $enabled ? ($placeholders["requires.{$key}.engine"] ?? '') : '',
                'source' => $enabled ? (string) ($binding['source'] ?? 'commons') : '',
            ];
            $cluster['has_'.$key] ??= $enabled;
        }

        return [$requires, $cluster];
    }

    /**
     * @return array<string, string>
     */
    private function defaultLabels(AppSpec $spec, string $instance): array
    {
        return array_filter([
            Labels::MANAGED_BY => 'larakube',
            Labels::TOOL => $spec->slug,
            Labels::COMPONENT => $spec->primaryComponentName(),
            Labels::INSTANCE => $instance,
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * @return array<string, string>
     */
    private function ingressAnnotations(AppSpec $spec, RenderContext $context): array
    {
        $annotations = [
            'traefik.ingress.kubernetes.io/router.entrypoints' => 'websecure',
            'traefik.ingress.kubernetes.io/router.tls' => 'true',
        ];

        if (! $context->isLocal()) {
            $annotations['traefik.ingress.kubernetes.io/router.tls.certresolver'] = $context->certResolver;
            if ($context->proxied) {
                $annotations['external-dns.alpha.kubernetes.io/cloudflare-proxied'] = 'true';
            }
        }

        $middlewares = [];
        if ($context->vpnOnly) {
            $vpnMiddleware = $context->vpnMiddleware ?? $this->defaultVpnMiddleware($spec, $context->instance, AppNamespace::for($spec, $context->guestToken));
            if ($vpnMiddleware !== '') {
                $middlewares[] = $vpnMiddleware;
            }
        }

        if ($context->forwardAuthMiddleware !== null && $context->forwardAuthMiddleware !== '') {
            $middlewares[] = $context->forwardAuthMiddleware;
        }

        if ($middlewares !== []) {
            $annotations['traefik.ingress.kubernetes.io/router.middlewares'] = implode(',', $middlewares);
        }

        return $annotations;
    }

    private function defaultVpnMiddleware(AppSpec $spec, string $instance, string $namespace): string
    {
        return "{$namespace}-{$spec->vpnMiddlewareName($instance)}@kubernetescrd";
    }

    /**
     * A VPN-only app ships its own Middleware, so the Ingress never points at one that doesn't
     * exist (Traefik refuses such a route) and removing the app removes it too.
     *
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, string>  $labels
     * @return list<array<string, mixed>>
     */
    private function ensureVpnMiddleware(array $documents, AppSpec $spec, RenderContext $context, string $namespace, array $labels): array
    {
        if (! $context->vpnOnly || $context->vpnMiddleware !== null) {
            return $documents;
        }

        $name = $spec->vpnMiddlewareName($context->instance);
        foreach ($documents as $doc) {
            if (($doc['kind'] ?? null) === 'Middleware' && ($doc['metadata']['name'] ?? null) === $name) {
                return $documents;
            }
        }

        $documents[] = VpnPeerRanges::middleware($name, $namespace, $labels);

        return $documents;
    }

    /**
     * @param  array<string, mixed>  $effectiveInputs
     * @return array<string, string>
     */
    private function buildPlaceholderMap(
        AppSpec $spec,
        RenderContext $context,
        string $namespace,
        string $stem,
        array $effectiveInputs,
    ): array {
        $map = [
            'app.slug' => $spec->slug,
            'app.version' => $spec->version,
            'namespace' => $namespace,
            'name' => $stem,
            'instance' => $context->instance,
            'host' => $context->host,
            'plex.namespace' => $context->plexNamespace,
            'defaults_configmap' => $spec->tokenName('defaults', $context->instance),
            'custom_env_configmap' => $spec->tokenName('custom', $context->instance),
            'custom_env_secret' => $spec->tokenName('custom', $context->instance),
            'credentials_secret' => $spec->credentialsSecretName($context->instance),
            'smtp_secret' => $spec->tokenName('smtp', $context->instance),
            'oidc_secret' => $spec->tokenName('oidc', $context->instance),
            'wiring.vpn.middleware' => $context->vpnMiddleware ?? $this->defaultVpnMiddleware($spec, $context->instance, $namespace),
            'wiring.forward_auth.middleware' => $context->forwardAuthMiddleware ?? '',
            'white_label.app_name' => (string) ($effectiveInputs['app_name'] ?? $spec->whiteLabel['default_app_name'] ?? "LaraKube {$spec->name}"),
            'white_label.logo_url' => (string) ($effectiveInputs['logo_url'] ?? $spec->whiteLabel['default_logo_url'] ?? ''),
        ];

        foreach ($spec->images as $key => $_) {
            $map["image:{$key}"] = $spec->imageRef($key, $context->includeDigests);
        }

        foreach ($effectiveInputs as $key => $value) {
            $map["input:{$key}"] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        foreach ($context->hosts as $prefix => $hostValue) {
            $map["hosts.{$prefix}"] = $hostValue;
        }

        foreach ($spec->hostNames($context->host, $context->hosts) as $prefix => $hostValue) {
            $map["hosts.{$prefix}"] = $hostValue;
        }

        foreach ($spec->components as $component) {
            $compName = (string) ($component['name'] ?? '');
            if ($compName === '') {
                continue;
            }
            $requests = (array) ($component['resources']['requests'] ?? []);
            $map["components.{$compName}.memory"] = (string) ($requests['memory'] ?? '256Mi');
            $map["components.{$compName}.cpu"] = (string) ($requests['cpu'] ?? '100m');
        }

        foreach ($spec->secrets as $secret) {
            $secName = (string) ($secret['name'] ?? $secret['key'] ?? '');
            if ($secName !== '') {
                $map["secret:{$secName}.name"] = $spec->credentialsSecretName($context->instance);
            }
        }

        // Standard volume placeholders (from backup/common names plus any volumeSizes provided).
        $defaultVolumeSizes = [];
        $knownVolumeKeys = array_keys($context->volumeSizes);
        $knownVolumeKeys[] = 'storage';
        foreach ((array) ($spec->backup['volumes'] ?? []) as $vol) {
            if (is_array($vol) && isset($vol['claim'])) {
                $claim = (string) $vol['claim'];
                $knownVolumeKeys[] = $claim;
                if (isset($vol['size']) && is_string($vol['size'])) {
                    $defaultVolumeSizes[$claim] = $vol['size'];
                }
            }
        }
        foreach (array_unique($knownVolumeKeys) as $volKey) {
            $map["volume:{$volKey}.name"] = $spec->tokenName($volKey, $context->instance);
            $map["volume:{$volKey}.size"] = $context->volumeSizes[$volKey] ?? $defaultVolumeSizes[$volKey] ?? '2Gi';
        }

        foreach (array_unique([...array_keys($spec->requires), ...array_keys($context->bindings)]) as $service) {
            $resolved = $this->resolveServicePlaceholders($spec, $context, $service);
            foreach ($resolved as $field => $val) {
                $map["requires.{$service}.{$field}"] = $val;
            }

            if ($service === 'database') {
                $named = (array) ($context->bindings[$service]['extra'] ?? []);
                foreach ($spec->extraDatabases() as $extra) {
                    $map["requires.{$service}.extra.{$extra}"] = (string) ($named[$extra] ?? $spec->commonsExtraDatabase($context->instance, $extra));
                }
            }

            // Each bucket `requires.s3.buckets` declares, by name. An external binding names its
            // own buckets under `buckets`; otherwise they are the Commons names.
            if ((CommonsAllocator::KINDS[$service] ?? $service) === 's3') {
                $named = (array) ($context->bindings[$service]['buckets'] ?? []);
                foreach (array_keys($spec->s3Buckets()) as $bucket) {
                    $map["requires.{$service}.buckets.{$bucket}"] = (string) ($named[$bucket] ?? $spec->commonsBucket($context->instance, $bucket));
                }
            }
        }

        return $map;
    }

    /**
     * Resolves Commons vs external backing service properties (enabling zero-manifest-change RDS/managed upgrades).
     *
     * @return array<string, string>
     */
    private function resolveServicePlaceholders(AppSpec $spec, RenderContext $context, string $service): array
    {
        $binding = $context->bindings[$service] ?? [];
        $source = (string) ($binding['source'] ?? $spec->requires[$service]['source'] ?? 'commons');
        $safeDb = $spec->commonsTenant($context->instance);

        if ($source === 'external') {
            $defaultPort = match ($service) {
                'postgres' => '5432',
                'mysql' => '3306',
                'redis' => '6379',
                's3' => '443',
                default => '',
            };
            $host = (string) ($binding['host'] ?? '');
            $port = (string) ($binding['port'] ?? $defaultPort);
            $database = (string) ($binding['database'] ?? $safeDb);
            $user = (string) ($binding['user'] ?? $spec->slug);
            $sslMode = (string) ($binding['ssl_mode'] ?? 'require');
            $sslEnabled = array_key_exists('ssl_enabled', $binding)
                ? ((bool) $binding['ssl_enabled'] ? 'true' : 'false')
                : ($sslMode === 'disable' ? 'false' : 'true');
            $secretName = (string) ($binding['password_secret_name'] ?? $spec->tokenName("external-{$service}", $context->instance));
            $secretKey = (string) ($binding['password_secret_key'] ?? 'password');
            $defaultUrl = match ($service) {
                'postgres' => "postgresql://{$user}@{$host}:{$port}/{$database}?sslmode={$sslMode}",
                'mysql' => "mysql://{$user}@{$host}:{$port}/{$database}",
                'redis' => ($sslEnabled === 'true' ? 'rediss' : 'redis')."://{$host}:{$port}/0",
                's3' => (string) ($binding['internal_url'] ?? $binding['public_url'] ?? "https://{$host}"),
                default => '',
            };

            return [
                'host' => $host,
                'port' => $port,
                'database' => $database,
                'user' => $user,
                'password_secret_name' => $secretName,
                'password_secret_key' => $secretKey,
                'ssl_mode' => $sslMode,
                'ssl_enabled' => $sslEnabled,
                'url' => (string) ($binding['url'] ?? $defaultUrl),
                'internal_url' => (string) ($binding['internal_url'] ?? ($host !== '' ? "https://{$host}" : '')),
                'public_url' => (string) ($binding['public_url'] ?? ($host !== '' ? "https://{$host}" : '')),
                'bucket' => (string) ($binding['bucket'] ?? $spec->commonsBucket($context->instance)),
                'db_index' => (string) ($binding['db_index'] ?? '0'),
                'region' => (string) ($binding['region'] ?? 'us-east-1'),
                'engine' => (string) ($binding['engine'] ?? $service),
                'index_prefix' => (string) ($binding['index_prefix'] ?? $safeDb.'_'),
                'credentials_secret' => (string) ($binding['credentials_secret'] ?? $spec->tokenName("external-{$service}", $context->instance)),
                'access_key_key' => (string) ($binding['access_key_key'] ?? 'AWS_ACCESS_KEY_ID'),
                'secret_key_key' => (string) ($binding['secret_key_key'] ?? 'AWS_SECRET_ACCESS_KEY'),
            ];
        }

        $kind = CommonsAllocator::KINDS[$service] ?? $service;
        $requirement = $spec->requires[$service] ?? [];
        $firstEngine = (array) ($requirement['engines'] ?? ['postgres']);
        $engine = (string) ($binding['engine'] ?? match ($kind) {
            'database' => $service === 'database' ? (string) ($firstEngine[0] ?? 'postgres') : $service,
            's3' => StorageDriver::SEAWEEDFS->value,
            'search' => 'meilisearch',
            default => $service,
        });
        $ns = $context->plexNamespace;

        $commonsHost = match (true) {
            $engine === 'sqlite' => '',
            // Published packages that say `requires.mysql` were written against the Commons MariaDB.
            $service === 'mysql' => "mariadb.{$ns}.svc.cluster.local",
            $kind === 'database', $kind === 's3' => "{$engine}.{$ns}.svc.cluster.local",
            $kind === 'redis' => "redis.{$ns}.svc.cluster.local",
            $kind === 'search' => "meilisearch.{$ns}.svc.cluster.local",
            default => '',
        };
        $commonsPort = match (true) {
            $engine === 'sqlite' => '',
            $kind === 'database' => (string) (DatabaseDriver::tryFrom($engine)?->dbPort() ?? ''),
            $kind === 'redis' => '6379',
            $kind === 's3' => (string) (StorageDriver::tryFrom($engine)?->port() ?? ''),
            $kind === 'search' => '7700',
            default => '',
        };
        $ownSecret = match ($kind) {
            'database' => $service === 'database' ? 'database' : 'credentials',
            'redis' => 'redis',
            's3' => 'storage',
            'search' => 'search',
            default => 'credentials',
        };

        $host = (string) ($binding['host'] ?? $commonsHost);
        $port = (string) ($binding['port'] ?? $commonsPort);
        $database = (string) ($binding['database'] ?? $safeDb);
        $user = (string) ($binding['user'] ?? $database);
        $credentialsSecret = (string) ($binding['credentials_secret'] ?? ($ownSecret === 'credentials' ? $spec->credentialsSecretName($context->instance) : $spec->tokenName($ownSecret, $context->instance)));
        $secretName = (string) ($binding['password_secret_name'] ?? ($service === 'database' ? $credentialsSecret : $spec->credentialsSecretName($context->instance)));
        $secretKey = (string) ($binding['password_secret_key'] ?? ($service === 'database' ? 'DB_PASSWORD' : 'db-password'));
        $sslMode = (string) ($binding['ssl_mode'] ?? 'disable');
        $sslEnabled = array_key_exists('ssl_enabled', $binding) ? ((bool) $binding['ssl_enabled'] ? 'true' : 'false') : 'false';
        $internalUrl = (string) ($binding['internal_url'] ?? ($kind === 's3' ? "http://{$host}:{$port}" : ''));
        $publicUrl = (string) ($binding['public_url'] ?? $internalUrl);
        $bucket = (string) ($binding['bucket'] ?? $spec->commonsBucket($context->instance));
        $dbIndex = (string) ($binding['db_index'] ?? '0');
        $region = (string) ($binding['region'] ?? 'us-east-1');
        $defaultUrl = match (true) {
            $engine === 'sqlite' => '',
            $kind === 'database' && $engine === 'postgres' => "postgres://{$user}@{$host}:{$port}/{$database}?sslmode={$sslMode}",
            $kind === 'database' => "mysql://{$user}@{$host}:{$port}/{$database}",
            $kind === 'redis' => "redis://{$host}:{$port}/{$dbIndex}",
            $kind === 's3' => $internalUrl,
            $kind === 'search', $kind === 'browser' => "http://{$host}:{$port}",
            default => '',
        };

        return [
            'host' => $host,
            'port' => $port,
            'engine' => $engine,
            'database' => $database,
            'user' => $user,
            'password_secret_name' => $secretName,
            'password_secret_key' => $secretKey,
            'ssl_mode' => $sslMode,
            'ssl_enabled' => $sslEnabled,
            // Never holds a password: the app's own login is in credentials_secret.
            'url' => (string) ($binding['url'] ?? $defaultUrl),
            'internal_url' => $internalUrl,
            'public_url' => $publicUrl,
            'bucket' => $bucket,
            'db_index' => $dbIndex,
            'region' => $region,
            'index_prefix' => (string) ($binding['index_prefix'] ?? $safeDb.'_'),
            'credentials_secret' => $credentialsSecret,
            'access_key_key' => 'AWS_ACCESS_KEY_ID',
            'secret_key_key' => 'AWS_SECRET_ACCESS_KEY',
        ];
    }

    /**
     * `$${...}` is written out as a literal `${...}`, for files shipped inside a ConfigMap that use
     * the same syntax themselves (shell, envsubst, JavaScript template strings).
     *
     * @param  array<string, string>  $placeholders
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $annotations
     */
    private function interpolate(string $raw, array $placeholders, array $labels, array $annotations): string
    {
        $marked = str_replace('$${', self::LITERAL_MARK, $raw);

        return str_replace(self::LITERAL_MARK, '${', $this->interpolatePlaceholders($marked, $placeholders, $labels, $annotations));
    }

    /**
     * @param  array<string, string>  $placeholders
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $annotations
     */
    private function interpolatePlaceholders(string $raw, array $placeholders, array $labels, array $annotations): string
    {
        $withMaps = preg_replace_callback(
            '/^([ \t]*)\$\{(labels_yaml|ingress\.annotations_yaml)\}[ \t]*$/m',
            function (array $matches) use ($labels, $annotations): string {
                $indent = $matches[1];
                $map = $matches[2] === 'labels_yaml' ? $labels : $annotations;

                if ($map === []) {
                    return '';
                }

                $lines = [];
                foreach ($map as $key => $value) {
                    $escaped = trim(Yaml::dump($value, 1, 2));
                    $lines[] = "{$indent}{$key}: {$escaped}";
                }

                return implode("\n", $lines);
            },
            $raw,
        ) ?? $raw;

        return preg_replace_callback(
            '/\$\{([^}]+)\}/',
            function (array $matches) use ($placeholders): string {
                $key = $matches[1];
                if (! array_key_exists($key, $placeholders)) {
                    throw new InvalidArgumentException("Unknown or unresolved placeholder '\${{$key}}'.");
                }

                return $this->escapeScalarForYaml($placeholders[$key]);
            },
            $withMaps,
        ) ?? $withMaps;
    }

    private function escapeScalarForYaml(string $value): string
    {
        if ($value === '') {
            return '';
        }

        // Prevent YAML control chars / injection when an interpolated scalar sits in an unquoted line.
        if (strpbrk($value, "\r\n") !== false) {
            return str_replace(["\r", "\n"], ' ', $value);
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseYamlDocuments(string $yaml, string $file): array
    {
        $docs = [];
        foreach (preg_split('/^---\s*$/m', $yaml) ?: [] as $docYaml) {
            if (trim($docYaml) === '') {
                continue;
            }

            $parsed = Yaml::parse($docYaml);
            if (! is_array($parsed)) {
                throw new InvalidArgumentException("Rendered manifest '{$file}' produced a non-mapping YAML document.");
            }
            $docs[] = $parsed;
        }

        return $docs;
    }

    /**
     * Strategic merge patch targeting an existing resource matching kind + metadata.name.
     *
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, mixed>  $patch
     * @return list<array<string, mixed>>
     */
    private function applyStrategicMergePatch(array $documents, array $patch): array
    {
        $kind = (string) ($patch['kind'] ?? '');
        $name = (string) ($patch['metadata']['name'] ?? '');

        foreach ($documents as $i => $doc) {
            if (($doc['kind'] ?? '') === $kind && ($doc['metadata']['name'] ?? '') === $name) {
                $documents[$i] = $this->mergeResource($doc, $patch);

                return $documents;
            }
        }

        throw new InvalidArgumentException("Strategic-merge patch target '{$kind}/{$name}' was not declared in an earlier manifest.");
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function mergeResource(array $base, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if ($key === 'containers' || $key === 'initContainers') {
                $base[$key] = $this->mergeNamedList((array) ($base[$key] ?? []), (array) $value, 'name', fn (array $a, array $b) => $this->mergeResource($a, $b));
            } elseif ($key === 'env') {
                $base[$key] = $this->mergeNamedList((array) ($base[$key] ?? []), (array) $value, 'name', static fn (array $a, array $b): array => array_merge($a, $b));
            } elseif ($key === 'volumeMounts') {
                $base[$key] = $this->mergeNamedList((array) ($base[$key] ?? []), (array) $value, 'mountPath', static fn (array $a, array $b): array => array_merge($a, $b));
            } elseif ($key === 'volumes') {
                $base[$key] = $this->mergeNamedList((array) ($base[$key] ?? []), (array) $value, 'name', static fn (array $a, array $b): array => array_replace_recursive($a, $b));
            } elseif ($key === 'envFrom') {
                $existing = (array) ($base[$key] ?? []);
                foreach ((array) $value as $item) {
                    if (! in_array($item, $existing, true)) {
                        $existing[] = $item;
                    }
                }
                $base[$key] = $existing;
            } elseif (is_array($value) && isset($base[$key]) && is_array($base[$key]) && ! array_is_list($value) && ! array_is_list($base[$key])) {
                $base[$key] = $this->mergeResource($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * @param  array<int, mixed>  $baseList
     * @param  array<int, mixed>  $patchList
     * @param  callable(array<string, mixed>, array<string, mixed>): array<string, mixed>  $mergeFn
     * @return list<array<string, mixed>>
     */
    private function mergeNamedList(array $baseList, array $patchList, string $mergeKey, callable $mergeFn): array
    {
        $result = [];
        $indexByKey = [];

        foreach ($baseList as $item) {
            if (! is_array($item)) {
                continue;
            }
            $k = (string) ($item[$mergeKey] ?? '');
            $indexByKey[$k] = count($result);
            $result[] = $item;
        }

        foreach ($patchList as $patchItem) {
            if (! is_array($patchItem)) {
                continue;
            }
            $k = (string) ($patchItem[$mergeKey] ?? '');
            if ($k !== '' && isset($indexByKey[$k])) {
                $idx = $indexByKey[$k];
                $result[$idx] = $mergeFn($result[$idx], $patchItem);
            } else {
                $indexByKey[$k] = count($result);
                $result[] = $patchItem;
            }
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, string>  $labels
     * @return list<array<string, mixed>>
     */
    private function ensureDefaultsConfigMap(
        array $documents,
        AppSpec $spec,
        string $instance,
        string $namespace,
        array $labels,
    ): array {
        $defaults = $spec->defaultEnvMap();
        if ($defaults === []) {
            return $documents;
        }

        $cmName = $spec->tokenName('defaults', $instance);
        foreach ($documents as $doc) {
            if (($doc['kind'] ?? '') === 'ConfigMap' && ($doc['metadata']['name'] ?? '') === $cmName) {
                return $documents;
            }
        }

        $defaultsDoc = [
            'apiVersion' => 'v1',
            'kind' => 'ConfigMap',
            'metadata' => [
                'name' => $cmName,
                'namespace' => $namespace,
                'labels' => $labels,
            ],
            'data' => $defaults,
        ];

        array_unshift($documents, $defaultsDoc);

        return $documents;
    }

    /**
     * Pods read their environment only when they start, so a pod that mounts the defaults
     * ConfigMap carries a checksum of it: when a new package version changes a default, the
     * checksum changes and the rollout restarts the pods, as for any other manifest change.
     *
     * @param  list<array<string, mixed>>  $documents
     * @return list<array<string, mixed>>
     */
    private function stampDefaultsChecksum(array $documents, string $cmName): array
    {
        $data = null;
        foreach ($documents as $doc) {
            if (($doc['kind'] ?? '') === 'ConfigMap' && ($doc['metadata']['name'] ?? '') === $cmName) {
                $data = (array) ($doc['data'] ?? []);
            }
        }
        if ($data === null) {
            return $documents;
        }

        ksort($data);
        $checksum = hash('sha256', (string) json_encode($data));

        foreach ($documents as $i => $doc) {
            if (! in_array($doc['kind'] ?? '', ['Deployment', 'StatefulSet', 'DaemonSet'], true)) {
                continue;
            }

            $mounts = false;
            foreach ([...(array) ($doc['spec']['template']['spec']['containers'] ?? []), ...(array) ($doc['spec']['template']['spec']['initContainers'] ?? [])] as $container) {
                foreach ((array) ($container['envFrom'] ?? []) as $source) {
                    if (($source['configMapRef']['name'] ?? null) === $cmName) {
                        $mounts = true;
                    }
                }
            }

            if ($mounts) {
                $documents[$i]['spec']['template']['metadata']['annotations'][self::DEFAULTS_CHECKSUM_ANNOTATION] = $checksum;
            }
        }

        return $documents;
    }

    /**
     * Stamp a hash of the Commons login Secrets each workload reads on its pod template, so a
     * changed login rolls the pods that read it. Pods that read none are left alone.
     *
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, string>  $checksums
     * @return list<array<string, mixed>>
     */
    private function stampSecretChecksums(array $documents, array $checksums): array
    {
        if ($checksums === []) {
            return $documents;
        }

        foreach ($documents as $i => $doc) {
            if (! in_array($doc['kind'] ?? '', ['Deployment', 'StatefulSet', 'DaemonSet'], true)) {
                continue;
            }

            $read = [];
            foreach ([...(array) ($doc['spec']['template']['spec']['containers'] ?? []), ...(array) ($doc['spec']['template']['spec']['initContainers'] ?? [])] as $container) {
                foreach ((array) ($container['envFrom'] ?? []) as $source) {
                    $read[] = $source['secretRef']['name'] ?? null;
                }
                foreach ((array) ($container['env'] ?? []) as $env) {
                    $read[] = $env['valueFrom']['secretKeyRef']['name'] ?? null;
                }
            }

            $hashes = array_intersect_key($checksums, array_flip(array_filter($read, 'is_string')));
            if ($hashes !== []) {
                ksort($hashes);
                $documents[$i]['spec']['template']['metadata']['annotations'][self::SECRETS_CHECKSUM_ANNOTATION] = hash('sha256', implode(',', $hashes));
            }
        }

        return $documents;
    }

    /**
     * Add a host's own Middlewares (`hosts[].middlewares`) to its Ingress, after the VPN-only and
     * SSO ones, so a header change never runs before the visitor is let in. Each name is a
     * Middleware the app ships in its own namespace, so Traefik knows it as
     * `<namespace>-<name>@kubernetescrd`.
     *
     * @param  array<string, string>  $annotations
     * @param  list<string>  $names
     * @param  array<string, string>  $placeholders
     * @return array<string, string>
     */
    private function withHostMiddlewares(array $annotations, array $names, string $namespace, array $placeholders): array
    {
        if ($names === []) {
            return $annotations;
        }

        $key = 'traefik.ingress.kubernetes.io/router.middlewares';
        $existing = array_filter(explode(',', $annotations[$key] ?? ''), static fn (string $m): bool => $m !== '');
        $own = array_map(
            fn (string $name): string => $namespace.'-'.$this->interpolatePlaceholdersOnly($name, $placeholders).'@kubernetescrd',
            $names,
        );

        $annotations[$key] = implode(',', array_values(array_unique([...$existing, ...$own])));

        return $annotations;
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $annotations
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $cluster
     * @param  array<string, array{enabled: bool, engine: string, source: string}>  $requires
     * @param  array<string, string>  $placeholders
     * @return list<array<string, mixed>>
     */
    private function ensureIngresses(
        array $documents,
        AppSpec $spec,
        RenderContext $context,
        string $stem,
        string $namespace,
        array $labels,
        array $annotations,
        array $inputs = [],
        array $cluster = [],
        array $requires = [],
        array $placeholders = [],
    ): array {
        if ($spec->hosts === []) {
            return $documents;
        }

        // A package may route an address itself, to split its paths over several Services. Only the
        // addresses it leaves out get a route here.
        $routed = [];
        foreach ($documents as $doc) {
            if (($doc['kind'] ?? '') === 'Ingress') {
                $routed = [...$routed, ...array_column($doc['spec']['rules'] ?? [], 'host')];
            }
        }

        $hostNames = $spec->hostNames($context->host, $context->hosts);

        foreach ($spec->hosts as $idx => $hostDef) {
            $when = $hostDef['when'] ?? null;
            if (is_string($when) && $when !== '' && ! $this->evaluator->evaluate($when, $inputs, $cluster, $requires)) {
                continue;
            }

            $prefix = (string) ($hostDef['prefix'] ?? $spec->slug);
            $hostName = $hostNames[$prefix] ?? $context->host;
            if (in_array($hostName, $routed, true)) {
                continue;
            }

            $port = (int) ($hostDef['port'] ?? 80);
            $paths = (array) ($hostDef['paths'] ?? ['/']);
            $ingressName = $idx === 0 ? $stem : "{$stem}-{$prefix}";
            $service = is_string($hostDef['service'] ?? null) && $hostDef['service'] !== ''
                ? $spec->resourceStem($context->instance, $hostDef['service'])
                : $stem;

            $allHosts = array_values(array_unique([$hostName, ...($idx === 0 ? $context->aliasHosts : [])]));
            $rules = [];
            foreach ($allHosts as $h) {
                $httpPaths = [];
                foreach ($paths as $path) {
                    // A path is "/x", or {path: /x, port: 3001} to send it to another Service port.
                    $httpPaths[] = [
                        'path' => (string) (is_array($path) ? ($path['path'] ?? '/') : $path),
                        'pathType' => 'Prefix',
                        'backend' => [
                            'service' => [
                                'name' => $service,
                                'port' => [
                                    'number' => is_array($path) && isset($path['port']) ? (int) $path['port'] : $port,
                                ],
                            ],
                        ],
                    ];
                }
                $rules[] = [
                    'host' => $h,
                    'http' => [
                        'paths' => $httpPaths,
                    ],
                ];
            }

            $documents[] = [
                'apiVersion' => 'networking.k8s.io/v1',
                'kind' => 'Ingress',
                'metadata' => [
                    'name' => $ingressName,
                    'namespace' => $namespace,
                    'labels' => $labels,
                    'annotations' => $this->withHostMiddlewares($annotations, $spec->hostMiddlewares($idx), $namespace, $placeholders),
                ],
                'spec' => [
                    'rules' => $rules,
                    'tls' => [
                        ['hosts' => $allHosts],
                    ],
                ],
            ];
        }

        return $documents;
    }

    /**
     * Expands top-level `ports:` declarations into container ports (with `hostPort` on VPS)
     * and one L4 Service per component (`ClusterIP` on VPS, provider-tuned `LoadBalancer` on managed).
     *
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, string>  $labels
     * @return list<array<string, mixed>>
     */
    private function ensureDeclaredPorts(
        array $documents,
        AppSpec $spec,
        RenderContext $context,
        string $namespace,
        array $labels,
    ): array {
        $declared = $spec->declaredPorts();
        if ($declared === []) {
            return $documents;
        }

        $grouped = [];
        foreach ($declared as $entry) {
            $grouped[$entry['component']][] = $entry;
        }

        $isVps = $context->clusterType !== 'managed';
        $primaryStem = $spec->resourceStem($context->instance);
        $singleComponent = count($spec->components) === 1;

        foreach ($grouped as $componentName => $entries) {
            $expanded = $this->expandComponentPorts($entries);
            if ($expanded === []) {
                continue;
            }

            $componentStem = $spec->resourceStem($context->instance, $componentName);
            $selector = ['app' => $componentStem];

            foreach ($documents as $i => $doc) {
                $kind = (string) ($doc['kind'] ?? '');
                $docName = (string) ($doc['metadata']['name'] ?? '');
                if (! in_array($kind, ['Deployment', 'StatefulSet'], true)) {
                    continue;
                }
                if ($docName !== $componentStem && ! ($singleComponent && $docName === $primaryStem)) {
                    continue;
                }

                if (is_array($doc['spec']['selector']['matchLabels'] ?? null) && $doc['spec']['selector']['matchLabels'] !== []) {
                    /** @var array<string, string> $selector */
                    $selector = $doc['spec']['selector']['matchLabels'];
                }

                $containers = (array) ($doc['spec']['template']['spec']['containers'] ?? []);
                if ($containers === []) {
                    break;
                }

                $targetIdx = 0;
                foreach ($containers as $idx => $container) {
                    if (is_array($container) && ($container['name'] ?? null) === $componentName) {
                        $targetIdx = $idx;
                        break;
                    }
                }

                if (is_array($containers[$targetIdx] ?? null)) {
                    $existingPorts = is_array($containers[$targetIdx]['ports'] ?? null) ? $containers[$targetIdx]['ports'] : [];
                    $containers[$targetIdx]['ports'] = $this->mergeContainerPorts($existingPorts, $expanded, $isVps);
                    $documents[$i]['spec']['template']['spec']['containers'] = $containers;
                }
                break;
            }

            $serviceName = $spec->tokenName('ports', $context->instance, $componentName);
            $alreadyExists = false;
            foreach ($documents as $doc) {
                if (($doc['kind'] ?? '') === 'Service' && ($doc['metadata']['name'] ?? '') === $serviceName) {
                    $alreadyExists = true;
                    break;
                }
            }
            if ($alreadyExists) {
                continue;
            }

            $servicePorts = array_map(static fn (array $p): array => [
                'name' => $p['name'],
                'protocol' => $p['protocol'],
                'port' => $p['port'],
                'targetPort' => $p['targetPort'],
            ], $expanded);

            $serviceLabels = [...$labels, Labels::COMPONENT => $componentName];
            $metadata = [
                'name' => $serviceName,
                'namespace' => $namespace,
                'labels' => $serviceLabels,
            ];
            $serviceSpec = [
                'type' => $isVps ? 'ClusterIP' : 'LoadBalancer',
                'selector' => $selector,
                'ports' => $servicePorts,
            ];

            if (! $isVps) {
                if (array_any($expanded, static fn (array $p): bool => $p['preserveClientIp'])) {
                    $serviceSpec['externalTrafficPolicy'] = 'Local';
                }

                $provider = strtolower((string) ($context->cloudProvider ?? ''));
                [$serviceAnnotations, $loadBalancerClass] = $this->managedServiceProviderConfig($provider, $expanded);
                if ($serviceAnnotations !== []) {
                    $metadata['annotations'] = $serviceAnnotations;
                }
                if ($loadBalancerClass !== null) {
                    $serviceSpec['loadBalancerClass'] = $loadBalancerClass;
                }
            }

            $documents[] = [
                'apiVersion' => 'v1',
                'kind' => 'Service',
                'metadata' => $metadata,
                'spec' => $serviceSpec,
            ];
        }

        return $documents;
    }

    /**
     * @param  list<array{name: string, protocol: string, port: ?int, target_port: ?int, range: ?string, component: string, preserve_client_ip: bool}>  $entries
     * @return list<array{name: string, protocol: 'TCP'|'UDP', port: int, targetPort: int, preserveClientIp: bool}>
     */
    private function expandComponentPorts(array $entries): array
    {
        $expanded = [];
        foreach ($entries as $entry) {
            $protocol = $entry['protocol'] === 'udp' ? 'UDP' : 'TCP';
            if ($entry['range'] !== null && preg_match('/^(\d+)-(\d+)$/', $entry['range'], $m) === 1) {
                $start = (int) $m[1];
                $end = (int) $m[2];
                for ($p = $start; $p <= $end; $p++) {
                    $suffix = "-{$p}";
                    $base = substr($entry['name'], 0, max(1, 15 - strlen($suffix)));
                    $expanded[] = [
                        'name' => rtrim($base, '-').$suffix,
                        'protocol' => $protocol,
                        'port' => $p,
                        'targetPort' => $p,
                        'preserveClientIp' => $entry['preserve_client_ip'],
                    ];
                }

                continue;
            }

            if ($entry['port'] !== null) {
                $expanded[] = [
                    'name' => $entry['name'],
                    'protocol' => $protocol,
                    'port' => $entry['port'],
                    'targetPort' => $entry['target_port'] ?? $entry['port'],
                    'preserveClientIp' => $entry['preserve_client_ip'],
                ];
            }
        }

        return $expanded;
    }

    /**
     * @param  array<int, mixed>  $existingPorts
     * @param  list<array{name: string, protocol: 'TCP'|'UDP', port: int, targetPort: int, preserveClientIp: bool}>  $expanded
     * @return list<array<string, mixed>>
     */
    private function mergeContainerPorts(array $existingPorts, array $expanded, bool $setHostPort): array
    {
        $result = [];
        foreach ($existingPorts as $item) {
            if (is_array($item)) {
                $result[] = $item;
            }
        }

        foreach ($expanded as $port) {
            $matchedIdx = null;
            foreach ($result as $idx => $existing) {
                $existingContainerPort = $existing['containerPort'] ?? null;
                $existingProto = strtoupper((string) ($existing['protocol'] ?? 'TCP'));
                if ($existingContainerPort === $port['targetPort'] && $existingProto === $port['protocol']) {
                    $matchedIdx = $idx;
                    break;
                }
            }

            $entry = [
                'name' => $port['name'],
                'containerPort' => $port['targetPort'],
                'protocol' => $port['protocol'],
            ];
            if ($setHostPort) {
                $entry['hostPort'] = $port['port'];
            }

            if ($matchedIdx !== null) {
                $result[$matchedIdx] = $entry;
            } else {
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param  list<array{name: string, protocol: 'TCP'|'UDP', port: int, targetPort: int, preserveClientIp: bool}>  $expanded
     * @return array{0: array<string, string>, 1: ?string}
     */
    private function managedServiceProviderConfig(string $provider, array $expanded): array
    {
        $hasUdp = false;
        $hasTcp = false;
        $tcpPorts = [];
        $udpPorts = [];

        foreach ($expanded as $port) {
            if ($port['protocol'] === 'UDP') {
                $hasUdp = true;
                $udpPorts[$port['port']] = true;
            } else {
                $hasTcp = true;
                $tcpPorts[$port['port']] = true;
            }
        }

        $hasSamePortTcpUdp = array_intersect_key($tcpPorts, $udpPorts) !== [];
        $annotations = [];
        $loadBalancerClass = null;

        if (in_array($provider, ['eks', 'aws'], true)) {
            if ($hasUdp) {
                $annotations['service.beta.kubernetes.io/aws-load-balancer-type'] = 'nlb';
            }
            if ($hasSamePortTcpUdp) {
                $annotations['service.beta.kubernetes.io/aws-load-balancer-enable-tcp-udp-listener'] = 'true';
            }
        } elseif (in_array($provider, ['gke', 'gcp'], true)) {
            if ($hasUdp && $hasTcp) {
                $loadBalancerClass = 'networking.gke.io/l4-regional-external';
            }
        } elseif (in_array($provider, ['doks', 'do'], true)) {
            if ($hasUdp) {
                $annotations['service.beta.kubernetes.io/do-loadbalancer-healthcheck-protocol'] = 'tcp';
            }
        }

        return [$annotations, $loadBalancerClass];
    }

    /**
     * Renders one ConfigMap (`steps.json`) and one hardened `batch/v1` Job per install/update
     * when the package declares `setup:` HTTP steps.
     *
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $placeholders
     * @return list<array<string, mixed>>
     */
    private function ensureSetupJob(
        array $documents,
        AppSpec $spec,
        RenderContext $context,
        string $namespace,
        array $labels,
        array $placeholders,
    ): array {
        $steps = $spec->setupSteps();
        if ($steps === []) {
            return $documents;
        }

        $primaryStem = $spec->resourceStem($context->instance);
        $defaultPort = (int) ($spec->hosts[0]['port'] ?? 80);
        $defaultBaseUrl = "http://{$primaryStem}.{$namespace}.svc.cluster.local:{$defaultPort}";
        $renderedSteps = [];

        foreach ($steps as $step) {
            $component = $step['component'];
            $port = $step['port'];
            $serviceName = $component !== null ? $spec->resourceStem($context->instance, $component) : $primaryStem;
            $targetPort = $port ?? $defaultPort;
            $stepBaseUrl = "http://{$serviceName}.{$namespace}.svc.cluster.local:{$targetPort}";

            $payload = [
                'name' => $step['name'],
                'method' => $step['method'],
                'path' => $this->interpolatePlaceholdersOnly($step['path'], $placeholders),
            ];
            if ($stepBaseUrl !== $defaultBaseUrl) {
                $payload['base_url'] = $stepBaseUrl;
            }
            if ($step['headers'] !== []) {
                $payload['headers'] = $this->interpolateValue($step['headers'], $placeholders);
            }
            if ($step['has_body']) {
                $payload['body'] = $this->interpolateValue($step['body'], $placeholders);
            }
            if ($step['auth'] !== null) {
                $secretKey = $step['auth']['secret_key'];
                $envName = self::setupSecretEnv($secretKey);
                $authPayload = [
                    'scheme' => $step['auth']['scheme'],
                    'secret_env' => $envName,
                ];
                if ($step['auth']['username'] !== null) {
                    $authPayload['username'] = $step['auth']['username'];
                }
                if ($step['auth']['header'] !== null) {
                    $authPayload['header'] = $step['auth']['header'];
                }
                $payload['auth'] = $authPayload;
            }
            if ($step['skip_when'] !== null) {
                $sw = $step['skip_when'];
                $skipPayload = [
                    'method' => $sw['method'],
                    'path' => $this->interpolatePlaceholdersOnly($sw['path'], $placeholders),
                ];
                if ($sw['has_body']) {
                    $skipPayload['body'] = $this->interpolateValue($sw['body'], $placeholders);
                }
                if ($sw['status'] !== null) {
                    $skipPayload['status'] = $sw['status'];
                }
                if ($sw['json_path'] !== null) {
                    $skipPayload['json_path'] = $sw['json_path'];
                }
                if ($sw['has_equals']) {
                    $skipPayload['equals'] = $this->interpolateValue($sw['equals'], $placeholders);
                }
                if ($sw['contains'] !== null) {
                    $skipPayload['contains'] = $this->interpolatePlaceholdersOnly($sw['contains'], $placeholders);
                }
                $payload['skip_when'] = $skipPayload;
            }

            $renderedSteps[] = $payload;
        }

        $resourceName = $spec->tokenName('setup', $context->instance);
        $stepsJson = json_encode($renderedSteps, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $documents[] = [
            'apiVersion' => 'v1',
            'kind' => 'ConfigMap',
            'metadata' => [
                'name' => $resourceName,
                'namespace' => $namespace,
                'labels' => $labels,
            ],
            'data' => [
                'steps.json' => ($stepsJson !== false ? $stepsJson : '[]')."\n",
            ],
        ];

        $documents[] = $this->setupJob($spec, $context->instance, $namespace);

        return $documents;
    }

    private static function setupSecretEnv(string $secretKey): string
    {
        return 'SETUP_SECRET_'.strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $secretKey));
    }

    /** @param  array<string, string>  $placeholders */
    private function interpolateValue(mixed $value, array $placeholders): mixed
    {
        if (is_string($value)) {
            return $this->interpolatePlaceholdersOnly($value, $placeholders);
        }

        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = $this->interpolateValue($v, $placeholders);
            }

            return $result;
        }

        return $value;
    }

    /** @param  array<string, string>  $placeholders */
    private function interpolatePlaceholdersOnly(string $raw, array $placeholders): string
    {
        $marked = str_replace('$${', self::LITERAL_MARK, $raw);
        $replaced = preg_replace_callback(
            '/\$\{([^}]+)\}/',
            function (array $matches) use ($placeholders): string {
                $key = $matches[1];
                if (! array_key_exists($key, $placeholders)) {
                    throw new InvalidArgumentException("Unknown or unresolved placeholder '\${{$key}}'.");
                }

                return $placeholders[$key];
            },
            $marked,
        ) ?? $marked;

        return str_replace(self::LITERAL_MARK, '${', $replaced);
    }
}
