<?php

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use App\Services\PlexService;
use App\Traits\InteractsWithDynamicOptions;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Builds a config from flags the way `new`/`init` do, without scaffolding.
 *
 * @param  array<string, mixed>  $flags
 */
function queueSchedulerConfigFromFlags(array $flags, AppFramework $framework = AppFramework::LARAVEL): ConfigData
{
    $command = new class extends Command
    {
        use InteractsWithDynamicOptions, LaraKubeOutput;

        public ?ConfigData $base = null;

        public ?ConfigData $built = null;

        protected $signature = 'test:backend-flags {--fast}';

        public function handle(): int
        {
            $this->built = $this->buildConfigFromFlags($this->base);

            return 0;
        }

        protected function configure(): void
        {
            $this->addArchitecturalOptions();
        }
    };

    $command->setLaravel(app());
    $command->base = new ConfigData(framework: $framework, database: DatabaseDriver::POSTGRESQL);
    $command->run(new ArrayInput($flags), new BufferedOutput);

    return $command->built;
}

test('queues and the scheduler default to the database', function (): void {
    $config = queueSchedulerConfigFromFlags(['--queues' => null, '--scheduler' => null]);
    $env = $config->getAllPublicEnvironmentVariables();

    expect($config->hasFeature(LaravelFeature::QUEUES))->toBeTrue()
        ->and($config->hasFeature(LaravelFeature::TASK_SCHEDULING))->toBeTrue()
        ->and($config->queueDriver)->toBeNull()
        ->and($env['QUEUE_CONNECTION'])->toBe('database')
        ->and($env['CACHE_STORE'])->toBe('database')
        ->and($env)->not->toHaveKeys(['SCHEDULE_CACHE_DRIVER', 'REDIS_HOST']);
});

test('--queues=redis adds Redis without moving the cache', function (): void {
    $config = queueSchedulerConfigFromFlags(['--queues' => 'redis']);
    $env = $config->getAllPublicEnvironmentVariables();

    expect($config->hasFeature(LaravelFeature::QUEUES))->toBeTrue()
        ->and($config->queueDriver)->toBe(CacheDriver::REDIS)
        ->and($config->getCacheDrivers())->toContain(CacheDriver::REDIS)
        ->and($env['QUEUE_CONNECTION'])->toBe('redis')
        ->and($env['CACHE_STORE'])->toBe('database')
        ->and($env['SESSION_DRIVER'])->toBe('database')
        ->and($env)->toHaveKey('REDIS_HOST')
        ->and((new PlexService)->projectCommonsServices($config))->toContain('redis');
});

test('--scheduler=redis sets the Laravel scheduler lock store', function (): void {
    $config = queueSchedulerConfigFromFlags(['--scheduler' => 'redis']);
    $env = $config->getAllPublicEnvironmentVariables();

    expect($config->schedulerDriver)->toBe(CacheDriver::REDIS)
        ->and($env['SCHEDULE_CACHE_DRIVER'])->toBe('redis')
        ->and($env['CACHE_STORE'])->toBe('database');
});

test('Laravel Go and Rust put scheduler locks in the app cache', function (AppFramework $framework): void {
    $config = queueSchedulerConfigFromFlags(['--scheduler' => 'redis'], $framework);
    $env = $config->getAllPublicEnvironmentVariables();

    expect($config->getCacheDriver())->toBe(CacheDriver::REDIS)
        ->and($config->cacheDrivers)->not->toContain(CacheDriver::REDIS)
        ->and($env['CACHE_STORE'])->toBe('redis')
        ->and($env['SESSION_DRIVER'])->toBe('database')
        ->and($env)->not->toHaveKey('SCHEDULE_CACHE_DRIVER');
})->with([
    'Laravel Go' => [AppFramework::LARAVEL_GO],
    'Laravel Rust' => [AppFramework::LARAVEL_RUST],
]);

test('--redis moves cache, sessions, queues and scheduler locks to Redis', function (): void {
    $config = queueSchedulerConfigFromFlags(['--redis' => true, '--queues' => null]);
    $env = $config->getAllPublicEnvironmentVariables();

    expect($env['CACHE_STORE'])->toBe('redis')
        ->and($env['SESSION_DRIVER'])->toBe('redis')
        ->and($env['QUEUE_CONNECTION'])->toBe('redis')
        ->and($env['SCHEDULE_CACHE_DRIVER'])->toBe('redis');
});

test('queues and the scheduler refuse backends other than database and redis', function (): void {
    queueSchedulerConfigFromFlags(['--queues' => 'memcached']);
})->throws(InvalidArgumentException::class, '--queues takes database or redis');

test('Horizon always runs queues on Redis', function (): void {
    $config = new ConfigData(framework: AppFramework::LARAVEL, features: [LaravelFeature::HORIZON]);

    expect($config->getDriverSelectionVariables()['QUEUE_CONNECTION'])->toBe('redis');
});

test('a second Redis service does not change the cache store', function (): void {
    $config = new ConfigData(
        framework: AppFramework::LARAVEL,
        cacheDriver: CacheDriver::DATABASE,
        cacheDrivers: [CacheDriver::REDIS],
    );

    expect($config->getAllPublicEnvironmentVariables()['CACHE_STORE'])->toBe('database');
});

test('the queue and scheduler choices survive a save and reload', function (): void {
    $config = new ConfigData(framework: AppFramework::LARAVEL);
    $config->chooseBackend('queues', CacheDriver::REDIS);
    $config->chooseBackend('scheduler', CacheDriver::DATABASE);
    $config->chooseBackend('sessions', CacheDriver::REDIS);

    $reloaded = ConfigData::from(json_decode(json_encode($config->toArray()), true));

    expect($reloaded->queueDriver)->toBe(CacheDriver::REDIS)
        ->and($reloaded->schedulerDriver)->toBe(CacheDriver::DATABASE)
        ->and($reloaded->sessionDriver)->toBe(CacheDriver::REDIS);
});

test('--cache=redis moves only the cache, and --sessions=redis only sessions', function (): void {
    $cacheOnly = queueSchedulerConfigFromFlags(['--cache' => 'redis'])->getAllPublicEnvironmentVariables();
    $sessionsOnly = queueSchedulerConfigFromFlags(['--sessions' => 'redis']);
    $sessionsEnv = $sessionsOnly->getAllPublicEnvironmentVariables();

    expect($cacheOnly['CACHE_STORE'])->toBe('redis')
        ->and($cacheOnly['SESSION_DRIVER'])->toBe('database')
        ->and($sessionsEnv['SESSION_DRIVER'])->toBe('redis')
        ->and($sessionsEnv['CACHE_STORE'])->toBe('database')
        ->and($sessionsEnv)->toHaveKey('REDIS_HOST')
        ->and($sessionsOnly->getCacheDrivers())->toContain(CacheDriver::REDIS);
});

test('a backend flag overrides the --redis shortcut for its own use', function (): void {
    $env = queueSchedulerConfigFromFlags(['--redis' => true, '--sessions' => 'database'])->getAllPublicEnvironmentVariables();

    expect($env['CACHE_STORE'])->toBe('redis')
        ->and($env['SESSION_DRIVER'])->toBe('database');
});

test('--memcached covers cache and sessions but leaves queues on the database', function (): void {
    $config = queueSchedulerConfigFromFlags(['--memcached' => true, '--queues' => null]);
    $env = $config->getAllPublicEnvironmentVariables();

    expect($env['CACHE_STORE'])->toBe('memcached')
        ->and($env['SESSION_DRIVER'])->toBe('memcached')
        ->and($env['QUEUE_CONNECTION'])->toBe('database');
});

test('moving the cache off Redis keeps the Redis service while sessions still use it', function (): void {
    $config = new ConfigData(framework: AppFramework::LARAVEL);
    $config->useBackendEverywhere(CacheDriver::REDIS);
    $config->chooseBackend('cache', CacheDriver::DATABASE);

    expect($config->getCacheDriver())->toBe(CacheDriver::DATABASE)
        ->and($config->getCacheDrivers())->toContain(CacheDriver::REDIS)
        ->and($config->getAllPublicEnvironmentVariables()['SESSION_DRIVER'])->toBe('redis');
});
