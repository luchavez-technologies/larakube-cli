<?php

use App\Data\ConfigData;
use App\Exceptions\MissingFlagException;
use Illuminate\Support\Facades\Artisan;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/** Runs the callback inside a throwaway project with local and staging environments. */
function inServiceProject(callable $fn): void
{
    $temporaryDirectory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $temporaryDirectory->path();
    file_put_contents($dir.'/.larakube.json', json_encode([
        'name' => 'shop',
        'environments' => ['local' => [], 'staging' => ['hosts' => ['web' => 'stg.shop.example.com']]],
    ]));

    $original = getcwd();
    chdir($dir);

    try {
        $fn($dir);
    } finally {
        chdir($original);
        $temporaryDirectory->delete();
    }
}

/** @return array<string, mixed> the one JSON line a --json run prints */
function serviceJson(string $command, array $arguments): array
{
    Artisan::call($command, $arguments + ['--json' => true]);
    $lines = array_filter(explode("\n", trim(Artisan::output())));

    return json_decode((string) end($lines), true);
}

test('service:add writes the service to the project file and reports its addresses', function (): void {
    inServiceProject(function (string $dir): void {
        $result = serviceJson('service:add', [
            'name' => 'bridge', '--image' => 'ghcr.io/example/bridge:1.2.0', '--port' => '8080', '--public' => true,
            '--health' => '/healthz', '--set' => ['ALLOWED_ORIGINS={host}'], '--secret' => ['SERVICE_TOKEN=BRIDGE_TOKEN'],
        ]);

        expect($result['success'])->toBeTrue()
            ->and($result['created'])->toBeTrue()
            ->and($result['hosts']['staging'])->toBe('bridge-stg.shop.example.com')
            ->and(ConfigData::loadFromFile($dir)->services)->toBe([[
                'name' => 'bridge', 'image' => 'ghcr.io/example/bridge:1.2.0', 'port' => 8080, 'public' => true,
                'healthPath' => '/healthz', 'env' => ['ALLOWED_ORIGINS' => '{host}'], 'secrets' => ['SERVICE_TOKEN' => 'BRIDGE_TOKEN'],
            ]]);
    });
});

test('service:add run again changes only what its flags name, and the same run twice changes nothing', function (): void {
    inServiceProject(function (string $dir): void {
        $add = ['name' => 'bridge', '--image' => 'example/bridge:1', '--port' => '8080', '--public' => true, '--set' => ['A=1', 'B=2']];
        serviceJson('service:add', $add);

        expect(serviceJson('service:add', $add)['changed'])->toBeFalse();

        $result = serviceJson('service:add', ['name' => 'bridge', '--image' => 'example/bridge:2', '--private' => true, '--unset' => ['A'], '--secret' => ['B=APP_B']]);

        expect($result['changed'])->toBeTrue()
            ->and($result['created'])->toBeFalse()
            ->and(ConfigData::loadFromFile($dir)->services)->toBe([['name' => 'bridge', 'image' => 'example/bridge:2', 'port' => 8080, 'secrets' => ['B' => 'APP_B']]]);
    });
});

test('service:add stops when it cannot ask for the image, and refuses a name the app already uses', function (): void {
    inServiceProject(function (string $dir): void {
        expect(fn () => Artisan::call('service:add', ['name' => 'bridge', '--port' => '8080']))->toThrow(MissingFlagException::class);

        $result = serviceJson('service:add', ['name' => 'web', '--image' => 'example/web:1', '--port' => '80']);

        expect($result['success'])->toBeFalse()
            ->and($result['error'])->toContain('already used by a part of the app')
            ->and(ConfigData::loadFromFile($dir)->services)->toBeEmpty();
    });
});

test('service:remove takes the service and its generated files away, and a second run changes nothing', function (): void {
    inServiceProject(function (string $dir): void {
        serviceJson('service:add', ['name' => 'bridge', '--image' => 'example/bridge:1', '--port' => '8080']);
        $overlay = $dir.'/.infrastructure/k8s/overlays/staging';
        mkdir($overlay, 0777, true);
        file_put_contents($overlay.'/service-bridge.yaml', "kind: Deployment\n");
        file_put_contents($overlay.'/kustomization.yaml', "resources:\n  - service-bridge.yaml\n  - ../../base\n");

        $first = serviceJson('service:remove', ['name' => 'bridge']);
        $second = serviceJson('service:remove', ['name' => 'bridge']);

        expect($first['changed'])->toBeTrue()
            ->and($first['removedFiles'])->toBe(['.infrastructure/k8s/overlays/staging/service-bridge.yaml'])
            ->and($second['changed'])->toBeFalse()
            ->and(file_exists($overlay.'/service-bridge.yaml'))->toBeFalse()
            ->and(file_get_contents($overlay.'/kustomization.yaml'))->not->toContain('service-bridge.yaml')->toContain('../../base')
            ->and(ConfigData::loadFromFile($dir)->services)->toBeEmpty();
    });
});

test('service:list shows each service with its addresses', function (): void {
    inServiceProject(function (): void {
        expect(serviceJson('service:list', [])['services'])->toBe([]);

        serviceJson('service:add', ['name' => 'bridge', '--image' => 'example/bridge:1', '--port' => '8080', '--public' => true]);
        $services = serviceJson('service:list', [])['services'];

        expect($services)->toHaveCount(1)
            ->and($services[0]['name'])->toBe('bridge')
            ->and($services[0]['hosts'])->toHaveKeys(['local', 'staging']);
    });
});
