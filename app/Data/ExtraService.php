<?php

namespace App\Data;

use InvalidArgumentException;

/**
 * A small always-on service a project runs beside its app, from an image that is already built:
 * a Deployment and a Service in every environment, and an address of its own when it is public
 * (ADR 0066). The app's own parts (web, workers, the scheduler) are not declared this way.
 */
final readonly class ExtraService
{
    /** Names the app's own workloads and bundled services already use. */
    public const RESERVED = ['web', 'app', 'horizon', 'queues', 'worker', 'reverb', 'scheduler', 'node', 'node-ssr', 'vite', 'postgres', 'mysql', 'mariadb', 'redis', 'valkey', 'seaweedfs', 'minio', 'meilisearch', 'typesense', 'build'];

    /**
     * @param  array<string, string>  $env  settings, written into the manifest; `{host}`, `{namespace}` and `{service_host}` are filled in for each environment
     * @param  array<string, string>  $secrets  variable name => key in the app's own Secret
     */
    public function __construct(
        public string $name,
        public string $image,
        public int $port,
        public bool $public = false,
        public ?string $healthPath = null,
        public array $env = [],
        public array $secrets = [],
        public ?string $serviceAccount = null,
        public int $replicas = 1,
        public string $memory = '128Mi',
    ) {
        self::check(preg_match('/^[a-z]([-a-z0-9]{0,30}[a-z0-9])?$/', $name) === 1, "The name '{$name}' must be lowercase letters, digits and dashes, start with a letter, and be 32 characters or fewer.");
        self::check(! in_array($name, self::RESERVED, true), "The name '{$name}' is already used by a part of the app. Pick another.");
        self::check(preg_match('/^[a-z0-9][a-z0-9._\/:@-]*$/i', $image) === 1 && ! str_contains($image, ' '), "The image '{$image}' is not an image name.");
        self::check($port >= 1 && $port <= 65535, 'The port must be between 1 and 65535.');
        self::check($healthPath === null || str_starts_with($healthPath, '/'), 'The health path must start with a slash, like /healthz.');
        self::check($replicas >= 1 && $replicas <= 20, 'The number of copies must be between 1 and 20.');
        self::check(preg_match('/^[1-9][0-9]*(Mi|Gi)$/', $memory) === 1, "The memory '{$memory}' must look like 128Mi or 1Gi.");
        self::check($serviceAccount === null || preg_match('/^[a-z0-9]([-a-z0-9.]{0,61}[a-z0-9])?$/', $serviceAccount) === 1, "The account '{$serviceAccount}' is not a name Kubernetes accepts.");
        foreach ([...array_keys($env), ...array_keys($secrets), ...array_values($secrets)] as $key) {
            self::check(is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1, "'{$key}' is not a variable name.");
        }
        self::check(array_intersect_key($env, $secrets) === [], 'A variable is either a setting or a secret, not both.');
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) ($data['name'] ?? ''),
            image: (string) ($data['image'] ?? ''),
            port: (int) ($data['port'] ?? 0),
            public: (bool) ($data['public'] ?? false),
            healthPath: isset($data['healthPath']) && $data['healthPath'] !== '' ? (string) $data['healthPath'] : null,
            env: array_map(strval(...), (array) ($data['env'] ?? [])),
            secrets: array_map(strval(...), (array) ($data['secrets'] ?? [])),
            serviceAccount: isset($data['serviceAccount']) && $data['serviceAccount'] !== '' ? (string) $data['serviceAccount'] : null,
            replicas: (int) ($data['replicas'] ?? 1),
            memory: (string) ($data['memory'] ?? '128Mi'),
        );
    }

    /** @return array<string, mixed> what the project file holds: defaults are left out */
    public function toArray(): array
    {
        $env = $this->env;
        $secrets = $this->secrets;
        ksort($env);
        ksort($secrets);

        return array_filter([
            'name' => $this->name,
            'image' => $this->image,
            'port' => $this->port,
            'public' => $this->public ?: null,
            'healthPath' => $this->healthPath,
            'env' => $env ?: null,
            'secrets' => $secrets ?: null,
            'serviceAccount' => $this->serviceAccount,
            'replicas' => $this->replicas === 1 ? null : $this->replicas,
            'memory' => $this->memory === '128Mi' ? null : $this->memory,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The settings for one environment, with the placeholders filled in.
     *
     * @return array<string, string>
     */
    public function envFor(ConfigData $config, string $environment): array
    {
        $fill = [
            '{host}' => (string) parse_url($config->getAppUrl($environment), PHP_URL_HOST),
            '{namespace}' => $config->getNamespace($environment),
            '{service_host}' => $this->host($config, $environment) ?? '',
        ];

        return array_map(fn (string $value): string => strtr($value, $fill), $this->env);
    }

    /**
     * The address the service answers at in an environment, or null when it has none there: it is
     * not public, or a cloud environment has no address of its own yet to derive one from.
     */
    public function host(ConfigData $config, string $environment): ?string
    {
        if (! $this->public) {
            return null;
        }
        if ($environment !== 'local' && $config->getHost($environment, $this->name) === null && $config->getHost($environment, 'web') === null) {
            return null;
        }

        return $config->getServiceHost($this->name, $environment);
    }

    private static function check(bool $holds, string $message): void
    {
        if (! $holds) {
            throw new InvalidArgumentException($message);
        }
    }
}
