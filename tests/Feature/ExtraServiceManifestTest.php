<?php

use App\Data\ConfigData;
use App\Data\ExtraService;

/** A project with one extra service, on local and staging. */
function projectWithService(array $service = [], array $project = []): ConfigData
{
    return ConfigData::from($project + [
        'name' => 'shop',
        'serverVariation' => 'fpm-nginx',
        'phpVersion' => '8.5',
        'database' => 'sqlite',
        'environments' => ['local' => [], 'staging' => ['hosts' => ['web' => 'stg.shop.example.com']]],
        'services' => [$service + ['name' => 'bridge', 'image' => 'ghcr.io/example/bridge:1.2.0', 'port' => 8080]],
    ]);
}

test('an extra service gets a Deployment and a Service in every environment, and no address unless it is public', function (): void {
    $manifests = generateManifestsAsArray(projectWithService(['replicas' => 2, 'healthPath' => '/healthz']));

    foreach (['local' => 1, 'staging' => 2] as $env => $copies) {
        [$deployment, $service] = $manifests["overlays/$env/service-bridge.yaml"];
        $container = $deployment['spec']['template']['spec']['containers'][0];

        expect($manifests["overlays/$env/service-bridge.yaml"])->toHaveCount(2)
            ->and($manifests["overlays/$env/kustomization.yaml"]['resources'])->toContain('service-bridge.yaml')
            ->and($deployment['kind'])->toBe('Deployment')
            ->and($deployment['metadata']['name'])->toBe('bridge')
            ->and($deployment['spec']['replicas'])->toBe($copies)
            ->and($deployment['spec']['template']['spec']['automountServiceAccountToken'])->toBeFalse()
            ->and($container['image'])->toBe('ghcr.io/example/bridge:1.2.0')
            ->and($container['readinessProbe']['httpGet']['path'])->toBe('/healthz')
            ->and($container['resources']['limits']['memory'])->toBe('128Mi')
            ->and($container)->not->toHaveKey('env')
            ->and($service['kind'])->toBe('Service')
            ->and($service['spec']['selector'])->toBe(['app' => 'bridge'])
            ->and($service['spec']['ports'][0]['port'])->toBe(8080);
    }
});

test('a public service gets its own address, with its own certificate on a cloud environment', function (): void {
    $config = projectWithService(['public' => true]);
    $manifests = generateManifestsAsArray($config);
    $local = $manifests['overlays/local/service-bridge.yaml'][2];
    $staging = $manifests['overlays/staging/service-bridge.yaml'][2];

    expect($local['kind'])->toBe('Ingress')
        ->and($local['spec']['rules'][0]['host'])->toBe('bridge.shop.'.$config->getLocalTld())
        ->and($local['spec']['tls'][0])->not->toHaveKey('secretName')
        ->and($staging['spec']['rules'][0]['host'])->toBe('bridge-stg.shop.example.com')
        ->and($staging['spec']['rules'][0]['http']['paths'][0]['backend']['service'])->toBe(['name' => 'bridge', 'port' => ['number' => 8080]])
        ->and($staging['metadata']['annotations'])->toHaveKey('traefik.ingress.kubernetes.io/router.tls.certresolver', 'letsencrypt')
        ->and($staging['spec']['tls'][0]['secretName'])->toBe('shop-bridge-tls')
        ->and($config->getAllHosts('local'))->toHaveKey('bridge.shop.'.$config->getLocalTld());
});

test('an address set for the service wins, and a cloud environment with no address of its own gets none', function (): void {
    $named = generateManifestsAsArray(projectWithService(['public' => true], ['environments' => ['local' => [], 'staging' => ['hosts' => ['web' => 'stg.shop.example.com', 'bridge' => 'terminal.shop.example.com']]]]));
    $bare = generateManifestsAsArray(projectWithService(['public' => true], ['environments' => ['local' => [], 'staging' => []]]));

    expect($named['overlays/staging/service-bridge.yaml'][2]['spec']['rules'][0]['host'])->toBe('terminal.shop.example.com')
        // An Ingress without a host would take every request on the server.
        ->and($bare['overlays/staging/service-bridge.yaml'])->toHaveCount(2);
});

test('settings are written with their placeholders filled in, and secrets only ever by reference to the app\'s Secret', function (): void {
    $manifests = generateManifestsAsArray(projectWithService([
        'public' => true,
        'serviceAccount' => 'bridge',
        'env' => ['ALLOWED_ORIGINS' => '{host}', 'JOBS_NAMESPACE' => '{namespace}-jobs', 'SELF' => 'wss://{service_host}/terminal'],
        'secrets' => ['SERVICE_TOKEN' => 'BRIDGE_TOKEN'],
    ]));
    $pod = $manifests['overlays/staging/service-bridge.yaml'][0]['spec']['template']['spec'];
    $env = array_column($pod['containers'][0]['env'], null, 'name');

    expect($env['ALLOWED_ORIGINS']['value'])->toBe('stg.shop.example.com')
        ->and($env['JOBS_NAMESPACE']['value'])->toBe('shop-staging-jobs')
        ->and($env['SELF']['value'])->toBe('wss://bridge-stg.shop.example.com/terminal')
        ->and($env['SERVICE_TOKEN'])->toBe(['name' => 'SERVICE_TOKEN', 'valueFrom' => ['secretKeyRef' => ['name' => 'laravel-secrets', 'key' => 'BRIDGE_TOKEN']]])
        ->and($pod['serviceAccountName'])->toBe('bridge')
        ->and($pod)->not->toHaveKey('automountServiceAccountToken');
});

test('a service taken out of the project loses its files, and a project without services gets none', function (): void {
    $config = projectWithService();
    $with = generateManifestsAsArray($config);
    $without = generateManifestsAsArray(ConfigData::from(['name' => 'shop', 'serverVariation' => 'fpm-nginx', 'phpVersion' => '8.5', 'database' => 'sqlite', 'environments' => ['local' => [], 'staging' => []]]));

    expect($with)->toHaveKey('overlays/local/service-bridge.yaml')
        ->and(array_filter(array_keys($without), fn (string $file): bool => str_contains($file, 'service-')))->toBeEmpty()
        ->and($config->removeService('bridge')->getServices())->toBeEmpty();
});

test('a non-PHP project gets its extra services too', function (): void {
    $manifests = generateManifestsAsArray(ConfigData::from([
        'name' => 'shop',
        'framework' => 'laravel-go',
        'environments' => ['local' => [], 'staging' => ['hosts' => ['web' => 'stg.shop.example.com']]],
        'services' => [['name' => 'bridge', 'image' => 'ghcr.io/example/bridge:1.2.0', 'port' => 8080]],
    ]));

    expect($manifests)->toHaveKey('overlays/staging/service-bridge.yaml')
        ->and($manifests['overlays/staging/kustomization.yaml']['resources'])->toContain('service-bridge.yaml')
        ->and($manifests['overlays/staging/service-bridge.yaml'][0]['spec']['template']['spec']['containers'][0]['env'] ?? [])->toBe([]);
});

test('the project file keeps one entry a name, in name order, without the defaults', function (): void {
    $config = ConfigData::from(['name' => 'shop', 'services' => [
        ['name' => 'zeta', 'image' => 'example/zeta:1', 'port' => 9000, 'replicas' => 1, 'memory' => '128Mi', 'public' => false],
        ['name' => 'alpha', 'image' => 'example/alpha:1', 'port' => 80],
        ['name' => 'zeta', 'image' => 'example/zeta:2', 'port' => 9000],
    ]]);

    expect($config->services)->toBe([
        ['name' => 'alpha', 'image' => 'example/alpha:1', 'port' => 80],
        ['name' => 'zeta', 'image' => 'example/zeta:2', 'port' => 9000],
    ]);
});

test('a service is refused when its name, image, port or variables are not usable', function (array $service, string $message): void {
    expect(fn () => ExtraService::fromArray($service + ['name' => 'bridge', 'image' => 'example/bridge:1', 'port' => 8080]))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a part of the app' => [['name' => 'web'], 'already used by a part of the app'],
    'capitals' => [['name' => 'Bridge'], 'lowercase letters'],
    'no port' => [['port' => 0], 'between 1 and 65535'],
    'a path as image' => [['image' => 'not an image'], 'is not an image name'],
    'a variable twice' => [['env' => ['TOKEN' => 'x'], 'secrets' => ['TOKEN' => 'APP_TOKEN']], 'not both'],
    'a bad variable' => [['env' => ['1BAD' => 'x']], 'is not a variable name'],
    'an odd memory' => [['memory' => 'lots'], 'must look like'],
]);
