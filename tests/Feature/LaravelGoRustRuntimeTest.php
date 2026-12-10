<?php

use App\Commands\NewCommand;
use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use App\Services\PlexService;
use App\Traits\GeneratesProjectInfrastructure;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Yaml\Yaml;

test('Laravel Go and Rust database URLs are generated as secrets', function (AppFramework $framework, DatabaseDriver $database, string $scheme): void {
    $config = new ConfigData(
        name: 'runtime-demo',
        framework: $framework,
        database: $database,
    );
    $public = $database->getPublicEnvironmentVariables($config);
    $secrets = $database->getSecretEnvironmentVariables($config);
    $expected = sprintf(
        '%s://%s:%s@%s:%d/%s',
        $scheme,
        rawurlencode((string) $public['DB_USERNAME']),
        rawurlencode('larakubesecretpassword'),
        $public['DB_HOST'],
        $database->dbPort(),
        rawurlencode((string) $public['DB_DATABASE']),
    );

    expect($secrets['DATABASE_URL'])->toBe($expected)
        ->and((new App\Support\EnvKeyClassifier($config))->classify('DATABASE_URL', $expected)->secret)->toBeTrue();
})->with([
    'Go PostgreSQL' => [AppFramework::LARAVEL_GO, DatabaseDriver::POSTGRESQL, 'postgresql'],
    'Rust MySQL' => [AppFramework::LARAVEL_RUST, DatabaseDriver::MYSQL, 'mysql'],
]);

test('Laravel Go and Rust default to the database for cache, sessions and queues', function (AppFramework $framework): void {
    $config = new ConfigData(
        framework: $framework,
        database: DatabaseDriver::POSTGRESQL,
        features: [LaravelFeature::QUEUES],
    );
    $public = $config->getAllPublicEnvironmentVariables();

    expect($public)
        ->not->toHaveKeys(['REDIS_URL', 'REDIS_DB', 'SCHEDULE_CACHE_DRIVER'])
        ->and($public['CACHE_STORE'])->toBe('database')
        ->and($public['SESSION_DRIVER'])->toBe('database')
        ->and($public['QUEUE_CONNECTION'])->toBe('database')
        ->and((new PlexService)->projectCommonsServices($config))->toBe(['postgres']);
})->with([
    'Laravel Go' => [AppFramework::LARAVEL_GO],
    'Laravel Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Laravel Go and Rust environment defaults use their runtime configuration', function (AppFramework $framework): void {
    $config = new ConfigData(
        framework: $framework,
        cacheDriver: CacheDriver::REDIS,
        queueDriver: CacheDriver::REDIS,
        sessionDriver: CacheDriver::REDIS,
        database: DatabaseDriver::POSTGRESQL,
    );
    $public = $config->getAllPublicEnvironmentVariables();
    $secrets = $config->getAllSecretEnvironmentVariables();

    expect($public)
        ->toHaveKey('DB_CONNECTION', '')
        ->not->toHaveKeys(['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'REDIS_HOST', 'REDIS_PORT', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_ENCRYPTION', 'APP_MAINTENANCE_STORE'])
        ->and($public['CACHE_STORE'])->toBe('redis')
        ->and($public['SESSION_DRIVER'])->toBe('redis')
        ->and($public['QUEUE_CONNECTION'])->toBe('redis')
        ->and($public['REDIS_URL'])->toStartWith('redis://')
        ->and($public['REDIS_DB'])->toBe('0')
        ->and($public['REDIS_CACHE_DB'])->toBe('1')
        ->and($public['MAIL_MAILER'])->toBe('log')
        ->and($secrets)->toHaveKey('DATABASE_URL')
        ->not->toHaveKeys(['MAIL_PASSWORD', 'REDIS_URL']);
})->with([
    'Laravel Go' => [AppFramework::LARAVEL_GO],
    'Laravel Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Laravel Go and Rust SQLite URLs use the runtime storage directory', function (AppFramework $framework): void {
    $config = new ConfigData(
        name: 'runtime-demo',
        framework: $framework,
        database: DatabaseDriver::SQLITE,
    );

    expect(DatabaseDriver::SQLITE->getSecretEnvironmentVariables($config)['DATABASE_URL'])
        ->toBe('file:./storage/database.sqlite');
})->with([
    'Go' => [AppFramework::LARAVEL_GO],
    'Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Go and Rust Dockerfiles use published runtime image tags', function (AppFramework $framework, string $view, string $image): void {
    $dockerfile = view('docker.'.$view, [
        'config' => new ConfigData(name: 'runtime-demo', framework: $framework),
    ])->render();

    expect($dockerfile)->toContain("FROM ghcr.io/luchavez-technologies/larakube-runtime/{$image} AS deploy")
        ->not->toContain('-runtime AS deploy');
})->with([
    'Go' => [AppFramework::LARAVEL_GO, 'laravel-go', 'go:1.27'],
    'Rust' => [AppFramework::LARAVEL_RUST, 'laravel-rust', 'rust:1.100'],
]);

test('new Go and Rust scaffolds select PostgreSQL unless a supported driver was selected', function (): void {
    $command = new class extends NewCommand
    {
        public function configureDatabase(ConfigData $config): bool
        {
            return $this->configureDatabaseForFramework($config);
        }
    };

    foreach ([AppFramework::LARAVEL_GO, AppFramework::LARAVEL_RUST] as $framework) {
        $config = new ConfigData(framework: $framework);
        expect($command->configureDatabase($config))->toBeTrue()
            ->and($config->getDatabase())->toBe(DatabaseDriver::POSTGRESQL)
            ->and($config->getCacheDriver())->toBe(CacheDriver::DATABASE)
            ->and((new PlexService)->projectCommonsServices($config))->toBe(['postgres']);
    }

    expect(AppFramework::LARAVEL_GO->supportedDatabaseDrivers())
        ->toContain(DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL, DatabaseDriver::SQLITE)
        ->not->toContain(DatabaseDriver::MONGODB);
});

test('new Go and Rust scaffolds keep one database and no extras', function (): void {
    $command = new class extends NewCommand
    {
        public function configureDatabase(ConfigData $config): bool
        {
            return $this->configureDatabaseForFramework($config);
        }
    };

    $picked = (new ConfigData(framework: AppFramework::LARAVEL_GO))->addDatabase(DatabaseDriver::MYSQL);
    expect($command->configureDatabase($picked))->toBeTrue()
        ->and($picked->getDatabase())->toBe(DatabaseDriver::MYSQL)
        ->and($picked->databases)->toBeEmpty()
        ->and($picked->getDatabases())->toBe([DatabaseDriver::MYSQL]);

    $two = (new ConfigData(framework: AppFramework::LARAVEL_GO))->addDatabase(DatabaseDriver::MYSQL, DatabaseDriver::POSTGRESQL);
    expect($command->configureDatabase($two))->toBeFalse();
});

test('new --go --fast defaults the database to Postgres and writes no second connection', function (): void {
    $command = new class extends NewCommand
    {
        public function build(ConfigData $base): ConfigData
        {
            return $this->buildConfigFromFlags($base);
        }

        public function configureDatabase(ConfigData $config): bool
        {
            return $this->configureDatabaseForFramework($config);
        }
    };
    $command->setLaravel(app());
    $command->setInput(new ArrayInput(['name' => 'demo', '--go' => true, '--fast' => true], $command->getDefinition()));

    $config = $command->build(new ConfigData(framework: AppFramework::LARAVEL_GO));
    expect($command->configureDatabase($config))->toBeTrue()
        ->and($config->getDatabase())->toBe(DatabaseDriver::POSTGRESQL)
        ->and($config->getDatabases())->toBe([DatabaseDriver::POSTGRESQL]);
});

test('framework detection requires a Laravel dependency in Go and Rust manifests', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $directory->path();

    file_put_contents($dir.'/go.mod', "module example.com/ordinary-go\n\ngo 1.27\n");
    expect(AppFramework::detect($dir))->toBeNull();

    file_put_contents($dir.'/go.mod', "module example.com/demo\n\ngo 1.27\n\nrequire github.com/laravel/framework-go v0.1.0\n");
    expect(AppFramework::detect($dir))->toBe(AppFramework::LARAVEL_GO);

    file_put_contents($dir.'/go.mod', '');
    file_put_contents($dir.'/Cargo.toml', "[package]\nname = \"demo\"\nversion = \"0.1.0\"\n\n[dependencies]\nlaravel-rust = \"0.1\"\n");
    expect(AppFramework::detect($dir))->toBe(AppFramework::LARAVEL_RUST);

    $directory->delete();
});

test('Go and Rust Laravel console commands use the app binary', function (AppFramework $framework): void {
    expect($framework->consoleCommand('queue:work'))->toBe('./app queue:work')
        ->and($framework->consoleCommand('schedule:run'))->toBe('./app schedule:run')
        ->and($framework->migrateCommand(false))->toBe('./app migrate --force');
})->with([
    'Go' => [AppFramework::LARAVEL_GO],
    'Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Go and Rust runtime manifests include selected worker and scheduler workloads', function (AppFramework $framework): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $directory->path();
    file_put_contents($dir.'/package.json', '{"scripts":{"dev":"vite"}}');
    file_put_contents($dir.'/.env', "APP_KEY=base64:test\nDATABASE_URL=postgresql://user:pass@db:5432/app\n");

    $config = new ConfigData(
        name: 'runtime-demo',
        path: $dir,
        framework: $framework,
        cacheDriver: CacheDriver::REDIS,
        database: DatabaseDriver::SQLITE,
        features: [LaravelFeature::QUEUES, LaravelFeature::TASK_SCHEDULING],
        environments: [
            'local' => new App\Data\EnvironmentData,
            'production' => new App\Data\EnvironmentData(hosts: ['web' => 'runtime.example.com']),
        ],
    );
    $generator = new class
    {
        use GeneratesProjectInfrastructure;

        public function generate(ConfigData $config): void
        {
            $this->generateServerAppManifests($config);
        }
    };

    $generator->generate($config);

    $k8s = $dir.'/.infrastructure/k8s';
    $local = $k8s.'/overlays/local';
    $deployment = Yaml::parseFile($k8s.'/overlays/production/deployment.yaml');
    $localKustomization = Yaml::parseFile($local.'/kustomization.yaml');
    $localDeployment = Yaml::parseFile($local.'/deployment.yaml');
    $localDeploymentYaml = (string) file_get_contents($local.'/deployment.yaml');
    $localSecretYaml = (string) file_get_contents($local.'/secret.yaml');
    $localWorkerYaml = (string) file_get_contents($local.'/worker-deployment.yaml');
    $localSchedulerYaml = (string) file_get_contents($local.'/scheduler-cronjob.yaml');
    $localWorker = Yaml::parseFile($local.'/worker-deployment.yaml');
    $localScheduler = Yaml::parseFile($local.'/scheduler-cronjob.yaml');
    $localRedis = Yaml::parse((string) preg_split('/^---$/m', (string) file_get_contents($local.'/redis.yaml'), 2)[0]);
    $web = $deployment['spec']['template']['spec']['containers'][0];
    $localWeb = $localDeployment['spec']['template']['spec']['containers'][0];
    $worker = Yaml::parseFile($k8s.'/overlays/production/worker-deployment.yaml');
    $scheduler = Yaml::parseFile($k8s.'/overlays/production/scheduler-cronjob.yaml');
    $workerPod = $worker['spec']['template']['spec'];
    $schedulerPod = $scheduler['spec']['jobTemplate']['spec']['template']['spec'];
    $workerContainer = $worker['spec']['template']['spec']['containers'][0];
    $schedulerContainer = $scheduler['spec']['jobTemplate']['spec']['template']['spec']['containers'][0];
    $previewKustomization = Yaml::parseFile($k8s.'/overlays/local/preview/kustomization.yaml');
    $productionKustomization = Yaml::parseFile($k8s.'/overlays/production/kustomization.yaml');
    $migrate = array_values(array_filter(
        $deployment['spec']['template']['spec']['initContainers'],
        fn (array $container): bool => $container['name'] === 'migrate',
    ))[0];

    expect($deployment['metadata']['name'])->toBe('runtime-demo-'.$framework->value)
        ->and($localKustomization['namespace'])->toBe('runtime-demo-local')
        ->and($localKustomization['resources'])->toContain('deployment.yaml', 'service.yaml', 'ingress.yaml', 'secret.yaml', 'worker-deployment.yaml', 'scheduler-cronjob.yaml', 'sqlite-pvc.yaml', 'redis.yaml')
        ->and($localRedis['kind'])->toBe('Deployment')
        ->and($productionKustomization['resources'])->toContain('redis.yaml')
        ->and($localKustomization['images'][0]['newTag'])->toBe('local')
        ->and($localDeployment['metadata']['name'])->toBe($framework->workloadName('runtime-demo'))
        ->and($localWeb['image'])->toBe('runtime-demo:latest')
        ->and($deployment['spec']['template']['spec']['initContainers'][0]['name'])->toBe('wait-for-redis')
        ->and($deployment['spec']['template']['spec']['initContainers'][0]['command'][2])->toContain('nc -z -w 2 redis 6379')
        ->and($localWorker['metadata']['name'])->toBe('runtime-demo-'.$framework->value.'-worker')
        ->and($localWorker['spec']['template']['spec']['initContainers'][0]['command'][2])->toContain('http://runtime-demo-'.$framework->value.':8000/up')
        ->and($localScheduler['metadata']['name'])->toBe('runtime-demo-'.$framework->value.'-scheduler')
        ->and($localScheduler['spec']['jobTemplate']['spec']['template']['spec']['initContainers'][0]['command'][2])->toContain('http://runtime-demo-'.$framework->value.':8000/up')
        ->and($localDeploymentYaml)->toContain('"./app migrate --force"')
        ->and($localWorkerYaml)->toContain('"./app queue:work"')
        ->and($localSchedulerYaml)->toContain('"./app schedule:run"')
        ->and($localDeploymentYaml)->not->toContain('\\/')
        ->and($localSecretYaml)->not->toContain('\\/')
        ->and($localWorkerYaml)->not->toContain('\\/')
        ->and($localSchedulerYaml)->not->toContain('\\/')
        ->and(file_exists($local.'/worker-deployment.yaml'))->toBeTrue()
        ->and(file_exists($local.'/scheduler-cronjob.yaml'))->toBeTrue()
        ->and($web['ports'][0]['containerPort'])->toBe(8000)
        ->and($web['readinessProbe']['httpGet']['path'])->toBe('/up')
        ->and($migrate['command'])->toBe(['sh', '-c', './app migrate --force'])
        ->and($migrate['volumeMounts'][0]['mountPath'])->toBe('/app/storage')
        ->and($web['volumeMounts'][0]['mountPath'])->toBe('/app/storage')
        ->and($workerContainer['command'])->toBe(['sh', '-c', './app queue:work'])
        ->and($workerContainer['volumeMounts'][0]['mountPath'])->toBe('/app/storage')
        ->and($workerPod['initContainers'][0]['name'])->toBe('wait-for-web')
        ->and($workerPod['initContainers'][0]['command'][2])->toContain('http://runtime-demo-'.$framework->value.':8000/up')
        ->and($schedulerContainer['command'])->toBe(['sh', '-c', './app schedule:run'])
        ->and($schedulerContainer['volumeMounts'][0]['mountPath'])->toBe('/app/storage')
        ->and($schedulerPod['initContainers'][0]['name'])->toBe('wait-for-web')
        ->and($schedulerPod['initContainers'][0]['command'][2])->toContain('http://runtime-demo-'.$framework->value.':8000/up')
        ->and($previewKustomization['resources'])->toContain('worker-deployment.yaml', 'scheduler-cronjob.yaml', 'redis.yaml');

    $directory->delete();
})->with([
    'Laravel Go' => [AppFramework::LARAVEL_GO],
    'Laravel Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Go and Rust server manifests do not deploy Redis when it is externally hosted', function (AppFramework $framework): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $directory->path();

    $config = new ConfigData(
        name: 'runtime-demo',
        path: $dir,
        framework: $framework,
        cacheDriver: CacheDriver::REDIS,
        database: DatabaseDriver::POSTGRESQL,
        environments: [
            'local' => new App\Data\EnvironmentData(plex: ['redis']),
            'production' => new App\Data\EnvironmentData(managed: ['redis']),
        ],
    );
    $generator = new class
    {
        use GeneratesProjectInfrastructure;

        public function generate(ConfigData $config): void
        {
            $this->generateServerAppManifests($config);
        }
    };

    $generator->generate($config);

    expect(file_exists($dir.'/.infrastructure/k8s/overlays/local/redis.yaml'))->toBeFalse()
        ->and(file_exists($dir.'/.infrastructure/k8s/overlays/local/preview/redis.yaml'))->toBeFalse()
        ->and(file_exists($dir.'/.infrastructure/k8s/overlays/production/redis.yaml'))->toBeFalse();
})->with([
    'Laravel Go' => [AppFramework::LARAVEL_GO],
    'Laravel Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Go and Rust runtime manifests omit worker and scheduler unless selected', function (AppFramework $framework): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $directory->path();
    file_put_contents($dir.'/package.json', '{"scripts":{"dev":"vite"}}');

    $config = new ConfigData(
        name: 'runtime-demo',
        path: $dir,
        framework: $framework,
        database: DatabaseDriver::POSTGRESQL,
        environments: [
            'local' => new App\Data\EnvironmentData,
            'production' => new App\Data\EnvironmentData(hosts: ['web' => 'runtime.example.com']),
        ],
    );
    $generator = new class
    {
        use GeneratesProjectInfrastructure;

        public function generate(ConfigData $config): void
        {
            $this->generateServerAppManifests($config);
        }
    };

    $generator->generate($config);

    $k8s = $dir.'/.infrastructure/k8s/overlays/production';
    expect(file_exists($k8s.'/worker-deployment.yaml'))->toBeFalse()
        ->and(file_exists($k8s.'/scheduler-cronjob.yaml'))->toBeFalse();

    $directory->delete();
})->with([
    'Laravel Go' => [AppFramework::LARAVEL_GO],
    'Laravel Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Go and Rust runtime manifests deploy self-hosted databases with environment-specific credentials', function (AppFramework $framework, DatabaseDriver $database): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $directory->path();
    file_put_contents($dir.'/.env', "APP_KEY=base64:test\n");

    $config = new ConfigData(
        name: 'runtime-demo',
        path: $dir,
        framework: $framework,
        database: $database,
        environments: [
            'local' => new App\Data\EnvironmentData,
            'production' => new App\Data\EnvironmentData(hosts: ['web' => 'runtime.example.com']),
        ],
    );
    $generator = new class
    {
        use GeneratesProjectInfrastructure;

        public function generate(ConfigData $config): void
        {
            $this->generateServerAppManifests($config);
        }
    };

    $generator->generate($config);

    $k8s = $dir.'/.infrastructure/k8s';
    $preview = $k8s.'/overlays/local/preview';
    $cloud = $k8s.'/overlays/production';
    $previewKustomization = Yaml::parseFile($preview.'/kustomization.yaml');
    $cloudKustomization = Yaml::parseFile($cloud.'/kustomization.yaml');
    $previewDatabaseYaml = (string) file_get_contents($preview.'/database.yaml');
    $cloudDatabaseYaml = (string) file_get_contents($cloud.'/database.yaml');
    $previewDatabase = Yaml::parse((string) preg_split('/^---$/m', $previewDatabaseYaml, 2)[0]);
    $cloudDatabase = Yaml::parse((string) preg_split('/^---$/m', $cloudDatabaseYaml, 2)[0]);
    $cloudWeb = Yaml::parseFile($cloud.'/deployment.yaml');
    $cloudInitContainers = $cloudWeb['spec']['template']['spec']['initContainers'];
    $previewEnv = $previewDatabase['spec']['template']['spec']['containers'][0]['env'];
    $cloudEnv = $cloudDatabase['spec']['template']['spec']['containers'][0]['env'];
    $previewSecret = Yaml::parseFile($preview.'/secret.yaml');

    expect($previewKustomization['resources'])->toContain('database.yaml', 'database-volumes.yaml')
        ->and($cloudKustomization['resources'])->toContain('database.yaml', 'database-volumes.yaml')
        ->and($previewEnv[0]['valueFrom']['secretKeyRef'])->toMatchArray([
            'name' => 'runtime-demo-'.$framework->value.'-secrets',
            'key' => 'DB_DATABASE',
        ])
        ->and($previewEnv[2]['valueFrom']['secretKeyRef']['key'])->toBe('DB_PASSWORD')
        ->and($previewSecret['stringData'])->toMatchArray([
            'DB_DATABASE' => 'laravel',
            'DB_USERNAME' => $database->dbUsername(),
            'DB_PASSWORD' => 'larakubesecretpassword',
        ])
        ->and($previewSecret['stringData'])->not->toHaveKey('DB_CONNECTION')
        ->and(Yaml::parseFile($k8s.'/overlays/local/secret.yaml')['stringData'])->not->toHaveKey('DB_CONNECTION')
        ->and($cloudEnv[0]['valueFrom']['configMapKeyRef']['key'])->toBe('DB_DATABASE')
        ->and($cloudEnv[2]['valueFrom']['secretKeyRef'])->toMatchArray([
            'name' => 'laravel-secrets',
            'key' => 'DB_PASSWORD',
        ])
        ->and($cloudInitContainers[0]['name'])->toBe('wait-for-database')
        ->and($cloudInitContainers[0]['command'][2])->toContain('nc -z -w 2 '.$database->getPodName().' '.$database->dbPort())
        ->and(array_column($cloudInitContainers, 'name'))->toBe(['wait-for-database', 'migrate']);

    $directory->delete();
})->with([
    'Go PostgreSQL' => [AppFramework::LARAVEL_GO, DatabaseDriver::POSTGRESQL],
    'Rust MySQL' => [AppFramework::LARAVEL_RUST, DatabaseDriver::MYSQL],
]);

test('Go and Rust runtime manifests skip managed cloud databases', function (AppFramework $framework): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $directory->path();

    $config = new ConfigData(
        name: 'runtime-demo',
        path: $dir,
        framework: $framework,
        database: DatabaseDriver::POSTGRESQL,
        environments: [
            'local' => new App\Data\EnvironmentData,
            'production' => new App\Data\EnvironmentData(
                managed: [DatabaseDriver::POSTGRESQL->value],
                hosts: ['web' => 'runtime.example.com'],
            ),
        ],
    );
    $generator = new class
    {
        use GeneratesProjectInfrastructure;

        public function generate(ConfigData $config): void
        {
            $this->generateServerAppManifests($config);
        }
    };

    $generator->generate($config);

    $cloud = $dir.'/.infrastructure/k8s/overlays/production';
    $cloudKustomization = Yaml::parseFile($cloud.'/kustomization.yaml');
    expect($cloudKustomization['resources'])->not->toContain('database.yaml', 'database-volumes.yaml')
        ->and(file_exists($cloud.'/database.yaml'))->toBeFalse()
        ->and(file_exists($cloud.'/database-volumes.yaml'))->toBeFalse();

    $directory->delete();
})->with([
    'Laravel Go' => [AppFramework::LARAVEL_GO],
    'Laravel Rust' => [AppFramework::LARAVEL_RUST],
]);

test('Go and Rust scaffolding generates APP_KEY once and preserves an existing value', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $directory->path();
    file_put_contents($dir.'/.env.example', "APP_KEY=\n");
    $command = new NewCommand;
    $method = new ReflectionMethod($command, 'ensureLaravelCliAppKey');
    $method->invoke($command, $dir);

    preg_match('/^APP_KEY=(.*)$/m', (string) file_get_contents($dir.'/.env'), $firstMatch);
    $key = $firstMatch[1] ?? '';
    $method->invoke($command, $dir);
    $second = file_get_contents($dir.'/.env');

    expect($key)->toStartWith('base64:')
        ->and(bin2hex((string) base64_decode(substr($key, strlen('base64:')), true)))->toHaveLength(64)
        ->and($second)->toContain("APP_KEY={$key}");

    $directory->delete();
});
