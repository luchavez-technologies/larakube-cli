<?php

use App\Data\ConfigData;
use App\Data\ResourceRef;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;

function vpnPathsConfig(array $paths = []): ConfigData
{
    return ConfigData::from([
        'name' => 'shop',
        'serverVariation' => 'fpm-nginx',
        'phpVersion' => '8.5',
        'database' => 'sqlite',
        'environments' => [
            'local' => [],
            'production' => ['hosts' => ['web' => 'shop.example.com'], 'vpnOnlyPaths' => $paths],
        ],
    ]);
}

test('a VPN-only path renders a second Ingress for just that path, behind the VPN Middleware', function (): void {
    $manifests = generateManifestsAsArray(vpnPathsConfig(['/admin']));

    expect($manifests)->toHaveKey('overlays/production/vpn-paths-ingress.yaml');
    [$middleware, $ingress] = $manifests['overlays/production/vpn-paths-ingress.yaml'];

    expect($middleware['kind'])->toBe('Middleware')
        ->and($middleware['metadata']['name'])->toBe('vpn-only-paths')
        ->and($middleware['spec']['ipAllowList']['sourceRange'])->toContain('100.64.0.0/10')
        ->and($ingress['kind'])->toBe('Ingress')
        ->and($ingress['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'])
        ->toEndWith('-vpn-only-paths@kubernetescrd')
        ->and($ingress['metadata']['annotations'])->toHaveKey('traefik.ingress.kubernetes.io/router.entrypoints', 'websecure')
        ->and($ingress['spec']['rules'][0]['host'])->toBe('shop.example.com')
        ->and(array_column($ingress['spec']['rules'][0]['http']['paths'], 'path'))->toBe(['/admin', '/index.php/admin'])
        // Same certificate as the main Ingress: one host, one Secret.
        ->and($ingress['spec']['tls'][0]['secretName'])->toBe('shop-tls')
        ->and($manifests['overlays/production/kustomization.yaml']['resources'])->toContain('vpn-paths-ingress.yaml');
});

test('no VPN-only paths, no second Ingress', function (): void {
    expect(generateManifestsAsArray(vpnPathsConfig()))->not->toHaveKey('overlays/production/vpn-paths-ingress.yaml');
});

test('vpn:wire --path saves the path on the environment, and vpn:unwire removes it and the live Ingress', function (): void {
    $fake = FakeKubectl::install()->with([
        'kind' => 'Role',
        'metadata' => ['name' => 'deployer', 'namespace' => 'shop-production'],
        'rules' => [['apiGroups' => ['networking.k8s.io'], 'resources' => ['ingresses'], 'verbs' => ['create']]],
    ]);
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed()->path();
    vpnPathsConfig()->saveToFile($dir);
    $overlay = "{$dir}/.infrastructure/k8s/overlays/production";
    mkdir($overlay, 0755, true);
    file_put_contents("{$overlay}/kustomization.yaml", "resources:\n  - namespace.yaml\n");
    $cwd = (string) getcwd();
    chdir($dir);

    try {
        $this->artisan('vpn:wire production --path=admin --context=shop-cluster --force --no-interaction')
            ->assertExitCode(0)
            ->expectsOutputToContain('/admin on production is now for NetBird VPN peers only');
        expect(ConfigData::loadFromFile($dir)->environments['production']->vpnOnlyPaths)->toBe(['/admin'])
            // CI applies the project's files as they are, so the rule is in them already.
            ->and(file_get_contents("{$overlay}/vpn-paths-ingress.yaml"))->toContain('path: /admin')
            ->and(file_get_contents("{$overlay}/kustomization.yaml"))->toBe("resources:\n  - vpn-paths-ingress.yaml\n  - namespace.yaml\n")
            // An older deploy login couldn't create the rule, and would have failed the whole deploy.
            ->and(collect($fake->object(new ResourceRef('Role', 'deployer', 'shop-production'))['rules'])->firstWhere('apiGroups', ['traefik.io'])['resources'] ?? null)
            ->toBe(['middlewares']);

        // Idempotent: a second run changes nothing.
        $this->artisan('vpn:wire production --path=/admin --force --no-interaction')
            ->assertExitCode(0)
            ->expectsOutputToContain('already VPN-only');

        $this->artisan('vpn:unwire production --path=/admin --context=shop-cluster --force --no-interaction')
            ->assertExitCode(0)
            ->expectsOutputToContain('/admin on production is public again');
        expect(ConfigData::loadFromFile($dir)->environments['production']->vpnOnlyPaths)->toBeEmpty()
            ->and(file_exists("{$overlay}/vpn-paths-ingress.yaml"))->toBeFalse()
            ->and(file_get_contents("{$overlay}/kustomization.yaml"))->toBe("resources:\n  - namespace.yaml\n")
            ->and(collect($fake->deleted())->map(fn ($ref) => (string) (is_object($ref) ? $ref->ref() : $ref))->implode(' '))
            ->toContain('vpn-paths');
    } finally {
        chdir($cwd);
    }
});

test('vpn:wire --path changes nothing when the cluster does not answer', function (): void {
    Process::fake(['*' => Process::result(errorOutput: 'connection refused', exitCode: 1)]);
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed()->path();
    vpnPathsConfig()->saveToFile($dir);
    $cwd = (string) getcwd();
    chdir($dir);

    try {
        $this->artisan('vpn:wire production --path=/admin --context=shop-cluster --force --no-interaction')
            ->assertExitCode(1)
            ->expectsOutputToContain('nothing was changed');
        expect(ConfigData::loadFromFile($dir)->environments['production']->vpnOnlyPaths)->toBeEmpty();
    } finally {
        chdir($cwd);
    }
});

test('vpn:wire refuses --path together with --tool, outside a project, or for local', function (string $args, string $message): void {
    FakeKubectl::install();
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed()->path();
    vpnPathsConfig()->saveToFile($dir);
    $cwd = (string) getcwd();
    chdir($dir);

    try {
        $this->artisan("vpn:wire {$args} --force --no-interaction")
            ->assertExitCode(1)
            ->expectsOutputToContain($message);
    } finally {
        chdir($cwd);
    }
})->with([
    'both' => ['production --path=/admin --tool=grafana', 'either --tool'],
    'local' => ['local --path=/admin', "isn't a cloud environment"],
    'root' => ['production --path=/', "isn't a path this can restrict"],
]);
