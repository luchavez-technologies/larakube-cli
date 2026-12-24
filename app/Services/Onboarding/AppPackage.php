<?php

namespace App\Services\Onboarding;

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Turns a LaraKube app's .larakube.json into the package the app store installs (app.yaml and its
 * manifests, CLI ADR 0048), for one version of the image the repo's own workflow built. The `publish`
 * environment gives the resources and replicas; every install gets its own host, database, Valkey
 * login and bucket from the Plex Commons.
 */
final readonly class AppPackage
{
    /** Frameworks the store can run from a repo today. */
    public const array FRAMEWORKS = [AppFramework::LARAVEL_GO, AppFramework::LARAVEL_RUST];

    /** How long a stopping scheduler may finish the tasks it is running before it is killed. */
    private const int SCHEDULER_GRACE_SECONDS = 120;

    private const int YAML = Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_COMPACT_NESTED_MAPPING;

    private const array ENGINES = [
        'postgres' => 'postgres',
        'mysql' => 'mysql',
        'mariadb' => 'mariadb',
    ];

    private const array SMTP_VARS = [
        'host' => 'MAIL_HOST',
        'port' => 'MAIL_PORT',
        'user' => 'MAIL_USERNAME',
        'password' => 'MAIL_PASSWORD',
        'from' => 'MAIL_FROM_ADDRESS',
    ];

    private EnvExamplePlan $env;

    /** @param  array<string, string>  $envExample  the repo's .env.example at this version */
    public function __construct(
        private ConfigData $config,
        private ReleaseListing $listing,
        array $envExample = [],
    ) {
        $this->env = new EnvExamplePlan($config, $envExample, $listing->env, $this->packageKeys(), $this->framework()->storeEnv()['suggested']);
    }

    /**
     * What each .env.example key gets before the publisher chooses anything: the keys the package sets
     * itself go to `managed`, and the rest to what an untouched key becomes. Only the keys matter here,
     * so the listing is a stand-in.
     *
     * @param  array<string, string>  $envExample
     * @return list<array{key: string, went_to: string, reason: string}>
     */
    public static function envDefaults(ConfigData $config, array $envExample): array
    {
        $listing = new ReleaseListing('app', 'App', 'App', 'other', 'app', 'ghcr.io/example/app', 'v0.0.0');

        return (new self($config, $listing, $envExample))->envReport();
    }

    /** @return list<array{key: string, went_to: string, reason: string}> what happened to each .env.example key */
    public function envReport(): array
    {
        return $this->env->report;
    }

    /**
     * Whatever keeps this app out of the store for now, in words for the publisher.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $framework = $this->config->framework;
        $problems = [];

        if (! in_array($framework, self::FRAMEWORKS, true)) {
            $problems[] = ($framework?->getLabel() ?? 'This kind of').' apps can\'t be added to the store yet. Laravel Go and Laravel Rust apps can.';
        }

        $databases = $this->config->getDatabases();
        if (count($databases) > 1) {
            $problems[] = 'The app uses more than one database. Store apps get one.';
        }
        foreach ($databases as $database) {
            if (! isset(self::ENGINES[$database->value])) {
                $problems[] = "{$database->getLabel()} databases can't be used by store apps yet. Postgres, MySQL and MariaDB can.";
            }
        }

        if ($this->config->getScoutDrivers() !== []) {
            $problems[] = 'Search engines can\'t be used by store apps yet.';
        }

        foreach ([LaravelFeature::REVERB, LaravelFeature::SSR] as $feature) {
            if ($this->config->hasFeature($feature, ConfigData::PUBLISH_ENVIRONMENT)) {
                $problems[] = "{$feature->getLabel()} can't be used by store apps yet. Leave it out of the store version in the publish environment.";
            }
        }

        if (count($this->config->getObjectStorages()) > 1) {
            $problems[] = 'The app uses more than one storage. Store apps get one bucket.';
        }

        return $problems;
    }

    /** @return array<string, string> the package's files by path: app.yaml, then its manifests */
    public function files(): array
    {
        $problems = [...$this->problems(), ...$this->env->problems];
        if ($problems !== []) {
            throw new InvalidArgumentException(implode(' ', $problems));
        }

        return [
            'app.yaml' => $this->appYaml(),
            'manifests/app.yaml' => $this->manifests(),
        ];
    }

    private function appYaml(): string
    {
        $app = [
            'schema' => 1,
            'name' => $this->listing->name,
            'slug' => $this->listing->slug,
            'version' => $this->listing->version(),
            'category' => $this->listing->category,
            'description' => $this->listing->description,
            'images' => [
                'app' => ['repository' => $this->listing->repository, 'tag' => $this->listing->tag, ...($this->listing->digest === null ? [] : ['digest' => $this->listing->digest])],
            ],
        ];

        $requires = [];
        if (($engine = $this->engine()) !== null) {
            $requires['database'] = ['engines' => [$engine]];
        }
        if ($this->usesRedis()) {
            $requires['redis'] = ['source' => 'commons'];
        }
        if ($this->usesStorage()) {
            $requires['s3'] = ['source' => 'commons'];
        }
        if ($requires !== []) {
            $app['requires'] = $requires;
        }

        if (($inputs = $this->env->inputEntries()) !== []) {
            $app['inputs'] = $inputs;
        }
        if (($settings = $this->env->settingEntries()) !== []) {
            $app['settings'] = $settings;
        }
        $app['secrets'] = [['name' => 'app-key', 'kind' => 'random_string', 'length' => 32], ...$this->env->secretEntries()];
        $app['env'] = $this->defaults() + $this->env->fixed + $this->env->unlistedSuggestions;
        $app['components'] = array_map(fn (string $component): array => [
            'name' => $this->componentName($component),
            'resources' => $this->resources($component),
        ], $this->components());
        $app['hosts'] = [['prefix' => $this->listing->prefix, 'port' => 80, 'paths' => ['/'], 'promptable' => true]];
        $app['wiring'] = [
            'smtp' => [
                'mode' => 'env',
                'vars' => [...self::SMTP_VARS, 'static' => ['MAIL_MAILER' => 'smtp']],
            ],
        ];
        $app['health'] = ['workloads' => array_map(fn (string $component): string => $this->deploymentName($component), $this->components())];
        $app['access'] = ['url' => 'https://${host}'];
        $app['manifests'] = [['file' => 'manifests/app.yaml']];

        return Yaml::dump($app, 6, 2, self::YAML);
    }

    private function manifests(): string
    {
        $framework = $this->framework();
        $port = $framework->containerPort();
        $probe = $framework->healthProbePath();
        $documents = [$this->deployment('web', null, $this->webProbes($probe, $port), $port, $framework->migrateCommand(false))];

        if ($this->runsWorker()) {
            $documents[] = $this->deployment('worker', $framework->consoleCommand('queue:work'));
        }
        if ($this->runsScheduler()) {
            $documents[] = $this->deployment('scheduler', $framework->consoleCommand('schedule:work'));
        }

        $documents[] = <<<YAML
            apiVersion: v1
            kind: Service
            metadata:
              name: \${name}
              namespace: \${namespace}
              labels:
                app: \${name}
                \${labels_yaml}
            spec:
              selector:
                app: \${name}
              ports:
                - protocol: TCP
                  port: 80
                  targetPort: {$port}
              type: ClusterIP
            YAML;

        return implode("\n---\n", $documents)."\n";
    }

    private function deployment(string $component, ?string $command, string $probes = '', ?int $port = null, ?string $migrate = null): string
    {
        $name = $this->deploymentName($component);
        $replicas = $component === 'scheduler' ? 1 : $this->config->getReplicas(ConfigData::PUBLISH_ENVIRONMENT, $component);
        $resources = $this->indent(Yaml::dump($this->resources($component), 4, 2, self::YAML), 12);
        // exec hands the process over to the app, so a stop signal reaches it rather than the shell.
        $commandLines = $command === null ? '' : "\n          command: [\"sh\", \"-c\", ".json_encode('exec '.$command, JSON_UNESCAPED_SLASHES).']';
        $portLines = $port === null ? '' : "\n          ports:\n            - containerPort: {$port}\n              name: http";
        $environment = $this->environment($port);
        $init = '';
        if ($migrate !== null && $this->engine() !== null) {
            $init = "\n      initContainers:\n        - name: migrate\n          image: \${image:app}\n          command: [\"sh\", \"-c\", ".json_encode($migrate, JSON_UNESCAPED_SLASHES).']'
                ."\n".$environment;
        }

        // Two schedulers at once run a task twice, so the old one stops first. On a stop signal it
        // starts nothing new and lets the running tasks finish, for up to two minutes.
        $strategy = $component === 'scheduler' ? "\n  strategy:\n    type: Recreate" : '';
        $grace = $component === 'scheduler' ? "\n      terminationGracePeriodSeconds: ".self::SCHEDULER_GRACE_SECONDS : '';

        return <<<YAML
            apiVersion: apps/v1
            kind: Deployment
            metadata:
              name: {$name}
              namespace: \${namespace}
              labels:
                app: {$name}
                \${labels_yaml}
            spec:
              replicas: {$replicas}{$strategy}
              selector:
                matchLabels:
                  app: {$name}
              template:
                metadata:
                  labels:
                    app: {$name}
                    \${labels_yaml}
                spec:{$grace}{$init}
                  containers:
                    - name: {$component}
                      image: \${image:app}{$commandLines}{$portLines}
            {$environment}
                      resources:
            {$resources}{$probes}
            YAML;
    }

    /** The container's envFrom and env, the same for the web, the migration, the worker and the scheduler. */
    private function environment(?int $port): string
    {
        $from = [];
        if ($this->engine() !== null) {
            $from[] = ['secretRef' => ['name' => '${requires.database.credentials_secret}']];
        }
        if ($this->usesRedis()) {
            $from[] = ['secretRef' => ['name' => '${requires.redis.credentials_secret}']];
        }
        if ($this->usesStorage()) {
            $from[] = ['secretRef' => ['name' => '${requires.s3.credentials_secret}']];
        }
        $from[] = ['secretRef' => ['name' => '${smtp_secret}', 'optional' => true]];
        $from[] = ['configMapRef' => ['name' => '${defaults_configmap}']];
        $from[] = ['configMapRef' => ['name' => '${custom_env_configmap}']];
        $from[] = ['secretRef' => ['name' => '${custom_env_secret}']];

        $env = $this->inlineEnv($port);
        foreach (array_keys($this->env->generated) as $key) {
            $env[] = ['name' => $key, 'valueFrom' => ['secretKeyRef' => ['name' => '${credentials_secret}', 'key' => EnvExamplePlan::secretName($key)]]];
        }

        return $this->indent(Yaml::dump(['envFrom' => $from, 'env' => $env], 5, 2, self::YAML), 10);
    }

    /** @return list<array<string, mixed>> what LaraKube Cloud sets on the container itself; people can't change these */
    private function inlineEnv(?int $port): array
    {
        $env = [
            ['name' => 'APP_URL', 'value' => 'https://${host}'],
            ['name' => 'APP_KEY', 'valueFrom' => ['secretKeyRef' => ['name' => '${credentials_secret}', 'key' => 'app-key']]],
        ];
        if ($port !== null) {
            $env[] = ['name' => 'SERVER_PORT', 'value' => (string) $port];
        }
        if ($this->usesStorage()) {
            $env[] = ['name' => 'AWS_BUCKET', 'value' => '${requires.s3.bucket}'];
            $env[] = ['name' => 'AWS_DEFAULT_REGION', 'value' => '${requires.s3.region}'];
            $env[] = ['name' => 'AWS_ENDPOINT', 'value' => '${requires.s3.internal_url}'];
            $env[] = ['name' => 'AWS_URL', 'value' => '${requires.s3.public_url}'];
        }

        return $env;
    }

    /**
     * Every key the package sets itself, so a value from .env.example never replaces it.
     *
     * @return list<string>
     */
    private function packageKeys(): array
    {
        // Redis is wired for a queue too, where no cache component declares its keys.
        $redis = $this->usesRedis() ? [
            ...array_keys(CacheDriver::REDIS->getPublicEnvironmentVariables($this->config, ConfigData::PUBLISH_ENVIRONMENT)),
            ...array_keys(CacheDriver::REDIS->getSecretEnvironmentVariables($this->config, ConfigData::PUBLISH_ENVIRONMENT)),
        ] : [];

        return array_values(array_unique([
            ...array_keys($this->defaults()),
            ...$redis,
            ...array_column($this->inlineEnv($this->framework()->containerPort()), 'name'),
            ...array_values(self::SMTP_VARS),
            'MAIL_MAILER',
            'SERVER_HOST',
        ]));
    }

    private function webProbes(string $path, int $port): string
    {
        $probe = fn (int $initialDelay, int $period, ?int $failures = null): array => array_filter([
            'httpGet' => ['path' => $path, 'port' => $port],
            'initialDelaySeconds' => $initialDelay ?: null,
            'periodSeconds' => $period,
            'timeoutSeconds' => 10,
            'failureThreshold' => $failures,
        ], fn ($value): bool => $value !== null);

        return "\n".$this->indent(Yaml::dump([
            'startupProbe' => $probe(0, 10, 30),
            'readinessProbe' => $probe(5, 10),
            'livenessProbe' => $probe(30, 30),
        ], 4, 2, self::YAML), 10);
    }

    private function framework(): AppFramework
    {
        return $this->config->framework ?? AppFramework::LARAVEL_RUST;
    }

    /** @return array<string, string> what every install gets for the keys the package sets itself */
    private function defaults(): array
    {
        $defaults = ['APP_NAME' => $this->listing->name, ...$this->framework()->storeEnv()['forced']];
        if ($this->usesRedis()) {
            $defaults += ['CACHE_STORE' => 'redis', 'QUEUE_CONNECTION' => 'redis', 'SESSION_DRIVER' => 'redis'];
        }
        if ($this->usesStorage()) {
            $defaults += ['FILESYSTEM_DISK' => 's3', 'AWS_USE_PATH_STYLE_ENDPOINT' => 'true'];
        }

        return $defaults;
    }

    /** @return list<string> */
    private function components(): array
    {
        return array_values(array_filter([
            'web',
            $this->runsWorker() ? 'worker' : null,
            $this->runsScheduler() ? 'scheduler' : null,
        ]));
    }

    /** The primary component takes the app's slug, so its Deployment is ${name}; the others add their role. */
    private function componentName(string $component): string
    {
        return $component === 'web' ? $this->listing->slug : "{$this->listing->slug}-{$component}";
    }

    private function deploymentName(string $component): string
    {
        return $component === 'web' ? '${name}' : $this->componentName($component).'-${instance}';
    }

    /** @return array{requests: array<string, string>, limits: array<string, string>} */
    private function resources(string $component): array
    {
        $resources = $this->config->getResources(ConfigData::PUBLISH_ENVIRONMENT, $component);

        return ['requests' => (array) ($resources['requests'] ?? []), 'limits' => (array) ($resources['limits'] ?? [])];
    }

    private function engine(): ?string
    {
        $database = $this->config->getDatabase();

        return $database === null || $database === DatabaseDriver::SQLITE ? null : (self::ENGINES[$database->value] ?? null);
    }

    private function usesRedis(): bool
    {
        return in_array(CacheDriver::REDIS, $this->config->getCacheDrivers(), true)
            || $this->config->getQueueDriver() === CacheDriver::REDIS;
    }

    private function usesStorage(): bool
    {
        return $this->config->getObjectStorages() !== [];
    }

    private function runsWorker(): bool
    {
        return $this->config->hasFeature(LaravelFeature::QUEUES, ConfigData::PUBLISH_ENVIRONMENT);
    }

    private function runsScheduler(): bool
    {
        return $this->config->hasFeature(LaravelFeature::TASK_SCHEDULING, ConfigData::PUBLISH_ENVIRONMENT);
    }

    private function indent(string $yaml, int $spaces): string
    {
        $pad = str_repeat(' ', $spaces);

        return implode("\n", array_map(fn (string $line): string => $line === '' ? '' : $pad.$line, explode("\n", rtrim($yaml))));
    }
}
