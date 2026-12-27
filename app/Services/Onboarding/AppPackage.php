<?php

namespace App\Services\Onboarding;

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use App\Enums\ServerVariation;
use InvalidArgumentException;
use LaraKube\AppSchema\Env\StoreEnv;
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
    public const array FRAMEWORKS = [AppFramework::LARAVEL, AppFramework::LARAVEL_GO, AppFramework::LARAVEL_RUST, AppFramework::NESTJS, AppFramework::DOCUSAURUS, AppFramework::ASTRO, AppFramework::VITE];

    /** Where a Laravel PHP app writes its files inside the image; a volume there keeps them across restarts. */
    private const string PHP_STORAGE = '/var/www/html/storage/app';

    /** Laravel PHP's names for the database engines. */
    private const array PHP_CONNECTIONS = ['postgres' => 'pgsql', 'mysql' => 'mysql', 'mariadb' => 'mariadb'];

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

    /**
     * @param  array<string, string>  $envExample  the repo's .env.example at this version
     * @param  bool  $hasPrisma  the repo has a prisma/schema.prisma, so its database is migrated with Prisma
     */
    public function __construct(
        private ConfigData $config,
        private ReleaseListing $listing,
        array $envExample = [],
        private bool $hasPrisma = false,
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
            $can = implode(', ', array_map(fn (AppFramework $one): string => $one->getLabel(), self::FRAMEWORKS));
            $problems[] = ($framework?->getLabel() ?? 'This kind of').' apps can\'t be added to the store yet. These can: '.$can.'.';
        }
        if ($this->isStatic()) {
            // A site of plain files has no database, cache or storage to refuse.
            return $problems;
        }
        if ($this->isPhp() && $this->config->getDatabase() === DatabaseDriver::SQLITE) {
            $problems[] = 'SQLite can\'t be used by Laravel store apps yet. Postgres, MySQL and MariaDB can.';
        }
        if ($this->isNode() && $this->config->getDatabase() === DatabaseDriver::SQLITE) {
            $problems[] = "SQLite can't be used by {$this->framework()->getLabel()} store apps yet: its file is lost when the app restarts. Postgres and MySQL can.";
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
        $secrets = [...($this->hasAppKey() ? [['name' => 'app-key', 'kind' => 'random_string', 'length' => 32]] : []), ...$this->env->secretEntries()];
        if ($secrets !== []) {
            $app['secrets'] = $secrets;
        }
        $app['env'] = $this->defaults() + $this->env->fixed + $this->env->unlistedSuggestions;
        $app['components'] = array_map(fn (string $component): array => [
            'name' => $this->componentName($component),
            'resources' => $this->resources($component),
        ], $this->components());
        $app['hosts'] = [['prefix' => $this->listing->prefix, 'port' => 80, 'paths' => ['/'], 'promptable' => true]];
        if (! $this->isStatic()) {
            $app['wiring'] = [
                'smtp' => [
                    'mode' => 'env',
                    'vars' => [...self::SMTP_VARS, 'static' => ['MAIL_MAILER' => 'smtp']],
                ],
            ];
        }
        if ($this->isPhp()) {
            $app['backup'] = ['volumes' => [['component' => $this->componentName('web'), 'claim' => 'storage', 'size' => '2Gi', 'paths' => [self::PHP_STORAGE]]]];
        }
        $app['health'] = ['workloads' => array_map(fn (string $component): string => $this->deploymentName($component), $this->components())];
        $app['access'] = ['url' => 'https://${host}'];
        $app['manifests'] = [['file' => 'manifests/app.yaml']];

        return Yaml::dump($app, 6, 2, self::YAML);
    }

    private function manifests(): string
    {
        $framework = $this->framework();
        $port = $this->port();
        $probe = $framework->healthProbePath();
        $migrate = $framework->migrateCommand($this->hasPrisma) ?? ($this->isPhp() ? $framework->consoleCommand('migrate --force') : null);
        $documents = [$this->deployment('web', null, $this->webProbes($probe, $port), $port, $migrate)];
        if ($this->isPhp()) {
            array_unshift($documents, <<<'YAML'
                apiVersion: v1
                kind: PersistentVolumeClaim
                metadata:
                  name: ${volume:storage.name}
                  namespace: ${namespace}
                  labels:
                    ${labels_yaml}
                spec:
                  accessModes: [ReadWriteOnce]
                  resources:
                    requests:
                      storage: ${volume:storage.size}
                YAML);
        }

        if ($this->runsWorker()) {
            $documents[] = $this->deployment('worker', $framework->consoleCommand($this->runsHorizon() ? 'horizon' : 'queue:work'));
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
        // A Laravel PHP image sets PHP up in its entrypoint, so its command goes in as arguments to it.
        $run = $this->isPhp() ? 'args' : 'command';
        $commandLines = $command === null ? '' : "\n          {$run}: [\"sh\", \"-c\", ".json_encode('exec '.$command, JSON_UNESCAPED_SLASHES).']';
        $portLines = $port === null ? '' : "\n          ports:\n            - containerPort: {$port}\n              name: http";
        $environment = $this->environment($port);
        $init = '';
        if ($migrate !== null && $this->engine() !== null) {
            $init = "\n      initContainers:\n        - name: migrate\n          image: \${image:app}\n          {$run}: [\"sh\", \"-c\", ".json_encode($migrate, JSON_UNESCAPED_SLASHES).']'
                ."\n".$environment;
        }

        // Two schedulers at once run a task twice, so the old one stops first. On a stop signal it
        // starts nothing new and lets the running tasks finish, for up to two minutes.
        // A queue worker serves no visitors, so it also stops first: jobs wait a few seconds, and the
        // app never needs room for two workers. Only the web part starts its new copy beside the old.
        $strategy = in_array($component, ['scheduler', 'worker'], true) ? "\n  strategy:\n    type: Recreate" : '';
        $grace = $component === 'scheduler' ? "\n      terminationGracePeriodSeconds: ".self::SCHEDULER_GRACE_SECONDS : '';

        // The app runs as www-data (33); the group lets it write to its volume on any kind of disk.
        $pod = $this->isPhp() ? "\n      securityContext:\n        fsGroup: 33\n      enableServiceLinks: false" : '';
        $mounts = $this->isPhp() ? "\n          volumeMounts:\n            - name: storage\n              mountPath: ".self::PHP_STORAGE : '';
        $volumes = $this->isPhp() ? "\n      volumes:\n        - name: storage\n          persistentVolumeClaim:\n            claimName: \${volume:storage.name}" : '';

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
                spec:{$grace}{$pod}{$init}
                  containers:
                    - name: {$component}
                      image: \${image:app}{$commandLines}{$portLines}
            {$environment}
                      resources:
            {$resources}{$probes}{$mounts}{$volumes}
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
        if ($this->isStatic()) {
            return [];
        }

        $env = [['name' => 'APP_URL', 'value' => 'https://${host}']];
        if ($this->hasAppKey()) {
            $env[] = ['name' => 'APP_KEY', 'valueFrom' => ['secretKeyRef' => ['name' => '${credentials_secret}', 'key' => 'app-key']]];
        }
        if ($this->isNode()) {
            // A Node server listens only on its own machine unless told otherwise.
            $env[] = ['name' => 'HOST', 'value' => '0.0.0.0'];
        }
        if ($port !== null) {
            $env[] = ['name' => $this->isNode() ? 'PORT' : 'SERVER_PORT', 'value' => (string) $port];
        }
        // Laravel PHP reads its database address from DB_URL and needs the driver named.
        if ($this->isPhp() && ($engine = $this->engine()) !== null) {
            $env[] = ['name' => 'DB_CONNECTION', 'value' => self::PHP_CONNECTIONS[$engine]];
            $env[] = ['name' => 'DB_URL', 'valueFrom' => ['secretKeyRef' => ['name' => '${requires.database.credentials_secret}', 'key' => 'DATABASE_URL']]];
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

        if ($this->isStatic()) {
            return [];
        }

        return array_values(array_unique([
            ...array_keys($this->defaults()),
            ...$redis,
            ...array_column($this->inlineEnv($this->port()), 'name'),
            ...array_values(self::SMTP_VARS),
            'MAIL_MAILER',
            ...($this->isNode() ? [] : ['SERVER_HOST']),
            ...$this->phpKeys(),
            ...$this->nodeKeys(),
        ]));
    }

    /**
     * Keys a Laravel PHP app's install gets from the server under the store's names, which a value
     * from .env.example must not replace.
     *
     * @return list<string>
     */
    private function phpKeys(): array
    {
        if (! $this->isPhp()) {
            return [];
        }

        return [
            'DB_CONNECTION',
            ...($this->config->getDatabases() === [] ? [] : ['DATABASE_URL']),
            ...($this->usesRedis() ? StoreEnv::REDIS : []),
        ];
    }

    /**
     * A Node server reads one address for its database and one for Redis, which its install gets from
     * the server. A value from .env.example must not replace either.
     *
     * @return list<string>
     */
    private function nodeKeys(): array
    {
        if (! $this->isNode()) {
            return [];
        }

        $keys = [];
        foreach ($this->config->getDatabases() as $database) {
            $keys = [...$keys, ...(StoreEnv::DATABASE[$database->value] ?? [])];
        }

        return [...$keys, ...($this->usesRedis() ? StoreEnv::REDIS : [])];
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

    private function isPhp(): bool
    {
        return $this->framework() === AppFramework::LARAVEL;
    }

    /** A site of plain files behind a web server: nothing of its own runs, and it reads no settings. */
    private function isStatic(): bool
    {
        return $this->framework()->isStaticSpa();
    }

    /** A Node server, which reads its address from HOST and PORT. */
    private function isNode(): bool
    {
        return $this->framework() === AppFramework::NESTJS;
    }

    /** Laravel apps sign and encrypt with an app key; the others have no such key. */
    private function hasAppKey(): bool
    {
        return ! $this->isStatic() && ! $this->isNode();
    }

    /** A Laravel PHP image listens where its web server does; the others say so themselves. */
    private function port(): int
    {
        return match (true) {
            $this->isPhp() => ($this->config->getServerVariation() ?? ServerVariation::FPM_NGINX)->containerPort(),
            $this->isStatic() => AppFramework::STATIC_SERVER_PORT,
            default => $this->framework()->containerPort(),
        };
    }

    /** @return array<string, string> what every install gets for the keys the package sets itself */
    private function defaults(): array
    {
        if ($this->isStatic()) {
            return [];
        }

        $defaults = ['APP_NAME' => $this->listing->name, ...$this->framework()->storeEnv()['forced']];
        if ($this->usesRedis() && ! $this->isNode()) {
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
        // A project's own files call the queue worker `queues`.
        $configured = $this->config->getEnvironment(ConfigData::PUBLISH_ENVIRONMENT)?->resources ?? [];
        $key = $component === 'worker' && ! isset($configured['worker']) ? 'queues' : $component;
        $resources = $this->config->getResources(ConfigData::PUBLISH_ENVIRONMENT, $key, $this->framework()->packagedResources());

        return ['requests' => (array) ($resources['requests'] ?? []), 'limits' => (array) ($resources['limits'] ?? [])];
    }

    private function engine(): ?string
    {
        $database = $this->isStatic() ? null : $this->config->getDatabase();

        return $database === null || $database === DatabaseDriver::SQLITE ? null : (self::ENGINES[$database->value] ?? null);
    }

    private function usesRedis(): bool
    {
        return ! $this->isStatic() && (in_array(CacheDriver::REDIS, $this->config->getCacheDrivers(), true)
            || $this->config->getQueueDriver() === CacheDriver::REDIS);
    }

    private function usesStorage(): bool
    {
        return ! $this->isStatic() && $this->config->getObjectStorages() !== [];
    }

    private function runsWorker(): bool
    {
        // Only a framework with a console can be told to work a queue.
        return $this->framework()->consoleCommand('queue:work') !== null
            && ($this->config->hasFeature(LaravelFeature::QUEUES, ConfigData::PUBLISH_ENVIRONMENT) || $this->runsHorizon());
    }

    private function runsHorizon(): bool
    {
        return $this->isPhp() && $this->config->hasFeature(LaravelFeature::HORIZON, ConfigData::PUBLISH_ENVIRONMENT);
    }

    private function runsScheduler(): bool
    {
        return $this->framework()->consoleCommand('schedule:work') !== null
            && $this->config->hasFeature(LaravelFeature::TASK_SCHEDULING, ConfigData::PUBLISH_ENVIRONMENT);
    }

    private function indent(string $yaml, int $spaces): string
    {
        $pad = str_repeat(' ', $spaces);

        return implode("\n", array_map(fn (string $line): string => $line === '' ? '' : $pad.$line, explode("\n", rtrim($yaml))));
    }
}
