<?php

use App\Data\ConfigData;
use App\Enums\StorageDriver;
use App\Services\PlexService;
use App\Traits\InteractsWithPlex;
use Illuminate\Support\Facades\Process;

/** plex:join and up build an app's Valkey login and S3 key the same way (ADR 0052). */
function projectCommonsLoginsHost(): object
{
    return new class
    {
        use InteractsWithPlex;

        public function redis(ConfigData $config, ?array $services = null, ?int $index = null): mixed
        {
            return $this->projectRedisLogin($config, 'local', new PlexService, $services, $index);
        }

        public function storage(ConfigData $config, ?array $services = null): mixed
        {
            return $this->projectStorageLogin($config, 'local', new PlexService, $services);
        }
    };
}

function projectCommonsLoginsConfig(): ConfigData
{
    return ConfigData::from(['name' => 'shop', 'database' => 'postgres', 'objectStorage' => 'seaweedfs', 'environments' => ['local' => []]]);
}

test('the Valkey login uses the index the registry records, or the one plex:join just allocated', function (): void {
    Process::fake(['*get configmap plex-registry*' => Process::result(output: '{"tenants":{"shop_local":{"redis_index":3}}}'), '*' => Process::result()]);
    $host = projectCommonsLoginsHost();

    $login = $host->redis(projectCommonsLoginsConfig(), ['redis']);
    expect($login->username)->toBe('shop_local')->and($login->index)->toBe(3)->and($login->namespace)->toBe('shop-local')
        ->and($host->redis(projectCommonsLoginsConfig(), ['redis'], 5)->index)->toBe(5)
        ->and($host->redis(projectCommonsLoginsConfig(), ['postgres']))->toBeNull();
});

test('the S3 key is for the app\'s own bucket, only when its storage is on the Commons', function (): void {
    Process::fake(['*' => Process::result()]);
    $host = projectCommonsLoginsHost();

    $login = $host->storage(projectCommonsLoginsConfig(), ['seaweedfs']);
    expect($login->driver)->toBe(StorageDriver::SEAWEEDFS)->and($login->bucket)->toBe('shop-local')->and($login->namespace)->toBe('shop-local')
        ->and($host->storage(projectCommonsLoginsConfig(), ['postgres']))->toBeNull();
});

test('up re-delivers the Valkey login and S3 key before deploying, since down deletes the namespace', function (): void {
    // Found live: after `larakube down` + `up`, only database-login came back; the pods started
    // without redis-login and connected with no password.
    $src = (string) file_get_contents(base_path('app/Commands/UpCommand.php'));
    $deploy = strpos($src, 'orchestrateProjectScaffolding');

    expect(strpos($src, '$this->ensureRedisLogin($redisLogin)'))->toBeLessThan($deploy)
        ->and(strpos($src, '$this->ensureStorageLogin($storageLogin)'))->toBeLessThan($deploy);
});
