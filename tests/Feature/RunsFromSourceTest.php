<?php

use App\Data\ConfigData;
use App\Data\EnvironmentData;
use App\Enums\AppFramework;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use App\Services\Development\SourceBuild;
use App\Traits\GeneratesProjectInfrastructure;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

const REBUILD_SCRIPTS = '{"scripts":{"dev:server":"x","dev:queue":"x","dev:vite":"x"}}';

/** Generates a project's manifests and returns its config. */
function sourceProject(AppFramework $framework, string $package = REBUILD_SCRIPTS, DatabaseDriver $database = DatabaseDriver::POSTGRESQL, bool $workers = true): ConfigData
{
    static $keep = [];
    $keep[] = $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($directory->path('package.json'), $package);
    file_put_contents($directory->path('.env'), "APP_KEY=base64:test\n");

    $config = new ConfigData(
        name: 'demo',
        path: $directory->path(),
        framework: $framework,
        cacheDriver: CacheDriver::REDIS,
        database: $database,
        features: $workers ? [LaravelFeature::QUEUES, LaravelFeature::TASK_SCHEDULING] : [],
        environments: ['local' => new EnvironmentData, 'production' => new EnvironmentData(hosts: ['web' => 'demo.example.com'])],
    );
    (new class
    {
        use GeneratesProjectInfrastructure;

        public function generate(ConfigData $config): void
        {
            $this->generateServerAppManifests($config);
        }
    })->generate($config);

    return $config;
}

/** @return list<array<string, mixed>> every document in a generated local manifest */
function sourceManifest(ConfigData $config, string $file): array
{
    $yaml = (string) file_get_contents($config->getK8sPath()."/overlays/local/{$file}");

    return array_map(Yaml::parse(...), (array) preg_split('/^---$/m', $yaml));
}

test('local runs the project folder with the toolchain image and rebuilds on save', function (AppFramework $framework, string $image, string $server, string $cache): void {
    $config = sourceProject($framework);
    $pod = sourceManifest($config, 'deployment.yaml')[0]['spec']['template']['spec'];
    [$app, $vite] = $pod['containers'];
    $builder = sourceManifest($config, 'build-deployment.yaml')[0];
    $build = $builder['spec']['template']['spec']['containers'][0];

    expect($config->runsFromSource())->toBeTrue()
        ->and(array_column($pod['initContainers'], 'name'))->toBe(['wait-for-database', 'wait-for-redis', 'install'])
        ->and($app['name'])->toBe($framework->value)
        ->and($app['image'])->toEndWith($image)
        ->and($app['command'][2])->toContain('/dev-cache/bin/app migrate --force')->toContain('/dev-cache/bin/app &')->not->toContain('npm run dev:server')
        ->and($build['name'])->toBe('build')
        ->and($builder['metadata']['name'])->toBe("demo-{$framework->value}-build")
        ->and(array_column($builder['spec']['template']['spec']['initContainers'] ?? [], 'name'))->not->toContain('install')
        ->and($build['command'][2])->toContain("if {$server}; then")->toContain('mv -f /dev-cache/bin/app.next /dev-cache/bin/app')
        ->and($build)->not->toHaveKey('ports')
        ->and($app)->not->toHaveKey('livenessProbe')
        ->and($app['readinessProbe']['httpGet']['path'])->toBe('/up')
        ->and(array_column($app['env'], 'value', 'name'))->toMatchArray(['SERVER_HOST' => '0.0.0.0', 'CHOKIDAR_USEPOLLING' => 'true'])->toHaveKey($cache)
        ->and($vite['command'][2])->toBe('exec npm run dev:vite -- --host 0.0.0.0')
        ->and($pod['volumes'][0]['hostPath']['path'])->toBe($config->getPath())
        ->and(array_column($app['volumeMounts'], 'mountPath'))->toContain('/app', '/app/node_modules', '/dev-cache');
})->with([
    'Go' => [AppFramework::LARAVEL_GO, '/go:1.27', 'go build -o /dev-cache/out/app .', 'GOCACHE'],
    'Rust' => [AppFramework::LARAVEL_RUST, '/rust:1.100', 'cargo build', 'CARGO_TARGET_DIR'],
]);

test('Rust links with lld, which the install step puts where the compiler looks', function (): void {
    $pod = sourceManifest(sourceProject(AppFramework::LARAVEL_RUST), 'deployment.yaml')[0]['spec']['template']['spec'];
    $env = array_column($pod['containers'][0]['env'], 'value', 'name');
    $install = array_column($pod['initContainers'], null, 'name')['install'];

    expect($env['RUSTFLAGS'])->toBe('-Clink-arg=-fuse-ld=lld')
        ->and($install['command'][2])->toContain($env['COMPILER_PATH'].'/ld.lld')->toEndWith(' && npm install');
});

test('the worker and scheduler run from the project folder too', function (): void {
    $config = sourceProject(AppFramework::LARAVEL_RUST);
    $worker = sourceManifest($config, 'worker-deployment.yaml')[0]['spec']['template']['spec'];
    $scheduler = sourceManifest($config, 'scheduler-cronjob.yaml')[0]['spec']['jobTemplate']['spec']['template']['spec'];

    expect($worker['containers'][0]['command'][2])->toContain('/dev-cache/bin/app queue:work &')->not->toContain('cargo')
        ->and($worker['initContainers'][0]['name'])->toBe('wait-for-web')
        ->and($scheduler['containers'][0]['command'][2])->toBe("if [ -x /dev-cache/bin/app ]; then exec /dev-cache/bin/app schedule:run; else echo 'Not built yet.'; fi")
        ->and($scheduler['volumes'][0]['name'])->toBe('source');
});

test('Vite gets its own host beside the app', function (): void {
    $config = sourceProject(AppFramework::LARAVEL_RUST, workers: false);
    $ingress = sourceManifest($config, 'ingress.yaml')[0]['spec'];
    $vite = $config->getServiceHost('vite', 'local');

    expect(array_column($ingress['rules'], 'host'))->toBe([$config->getWebHost('local'), $vite])
        ->and($ingress['rules'][1]['http']['paths'][0]['backend']['service']['port']['number'])->toBe(5173)
        ->and($ingress['tls'][0]['hosts'])->toContain($vite)
        ->and($config->getAllHosts('local'))->toHaveKey($vite)
        ->and($config->getAllHosts('production'))->toHaveCount(1)
        ->and(file_exists($config->getK8sPath().'/overlays/local/worker-deployment.yaml'))->toBeFalse();
});

test('every local manifest it lists exists, and SQLite stays in the project folder', function (DatabaseDriver $database): void {
    $config = sourceProject(AppFramework::LARAVEL_RUST, database: $database);
    $resources = sourceManifest($config, 'kustomization.yaml')[0]['resources'];

    foreach ($resources as $file) {
        expect(sourceManifest($config, $file)[0])->toHaveKey('kind');
    }
    expect($resources)->not->toContain('sqlite-pvc.yaml');
})->with([DatabaseDriver::POSTGRESQL, DatabaseDriver::SQLITE]);

test('a project without the rebuild scripts, and every cloud environment, uses the built image', function (): void {
    $plain = sourceProject(AppFramework::LARAVEL_RUST, '{"scripts":{"dev":"vite"}}');
    $cloud = sourceProject(AppFramework::LARAVEL_RUST);

    expect($plain->runsFromSource())->toBeFalse()
        ->and(sourceManifest($plain, 'deployment.yaml')[0]['spec']['template']['spec']['containers'][0]['image'])->toBe('demo:latest')
        ->and((string) file_get_contents($cloud->getK8sPath().'/overlays/production/deployment.yaml'))
        ->toContain('image: demo:latest')->not->toContain('hostPath');
});

test('the Vite marker never ships in an image', function (AppFramework $framework): void {
    expect(view('docker.ignore', ['config' => new ConfigData(name: 'demo', framework: $framework)])->render())->toContain("\npublic/hot\n");
})->with([AppFramework::LARAVEL, AppFramework::LARAVEL_GO, AppFramework::LARAVEL_RUST]);

test('only one container compiles: the server, the worker and the scheduler never run the compiler', function (AppFramework $framework, string $compiler): void {
    $config = sourceProject($framework);
    $containers = array_column(sourceManifest($config, 'deployment.yaml')[0]['spec']['template']['spec']['containers'], null, 'name');
    $build = sourceManifest($config, 'build-deployment.yaml')[0]['spec']['template']['spec']['containers'][0];
    $worker = sourceManifest($config, 'worker-deployment.yaml')[0]['spec']['template']['spec']['containers'][0];
    $scheduler = sourceManifest($config, 'scheduler-cronjob.yaml')[0]['spec']['jobTemplate']['spec']['template']['spec']['containers'][0];

    expect($build['command'][2])->toContain($compiler)
        ->and($containers)->not->toHaveKey('build')
        ->and($containers[$framework->value]['command'][2])->not->toContain($compiler)
        ->and($worker['command'][2])->not->toContain($compiler)
        ->and($scheduler['command'][2])->not->toContain($compiler);
})->with([
    'Go' => [AppFramework::LARAVEL_GO, 'go build'],
    'Rust' => [AppFramework::LARAVEL_RUST, 'cargo '],
]);

test('the builder watches only the files the framework names, and skips the folders it excludes', function (): void {
    $go = sourceManifest(sourceProject(AppFramework::LARAVEL_GO), 'build-deployment.yaml')[0]['spec']['template']['spec']['containers'][0]['command'][2];
    $rust = sourceManifest(sourceProject(AppFramework::LARAVEL_RUST), 'build-deployment.yaml')[0]['spec']['template']['spec']['containers'][0]['command'][2];

    expect($go)->toContain("-path './node_modules'")->toContain("-name '*.go'")->toContain('-prune')
        ->and($rust)->toContain("find 'src' 'database/migrations' 'database/schema' 'Cargo.toml' 'Cargo.lock'")->toContain("-name '*.rs'")->not->toContain('-prune');
});

test('a restart runs the step before it while the old program still serves', function (): void {
    $script = (new ReflectionClass(SourceBuild::class))->newInstanceWithoutConstructor()->runner(before: 'migrate --force');
    $restart = substr($script, (int) strpos($script, '[run] starting again'));

    expect(strpos($restart, 'migrate --force'))->toBeLessThan(strpos($restart, 'kill -TERM'))
        ->and($script)->toContain("  /dev-cache/bin/app &\n");
});
