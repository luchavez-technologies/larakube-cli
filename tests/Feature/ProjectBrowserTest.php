<?php

use App\Data\ConfigData;
use App\Enums\RenderDriver;
use App\Services\Kubectl;
use App\Services\Project\BackingServices;
use App\Services\Project\ProjectBrowser;
use App\Support\EnvKeyClassifier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;

/**
 * Runs $fn inside a Laravel project folder with this blueprint.
 *
 * @param  array<string, mixed>  $blueprint
 */
function projectBrowserIn(array $blueprint, callable $fn): void
{
    Process::fake(['*' => Process::result()]);

    $directory = TemporaryDirectory::make();
    $path = $directory->path();
    file_put_contents("{$path}/.larakube.json", json_encode($blueprint + [
        'id' => 'demo-project-id',
        'name' => 'demo',
        'framework' => 'laravel',
        'phpVersion' => '8.5',
        'serverVariation' => 'frankenphp',
        'os' => 'debian',
        'database' => 'sqlite',
        'cacheDriver' => 'database',
        'environments' => ['local' => ['managed' => [], 'hosts' => ['web' => 'demo.dev.test']]],
    ]));
    file_put_contents("{$path}/.env", "APP_NAME=Demo\n");
    $original = getcwd();
    chdir($path);

    try {
        $fn($path);
    } finally {
        chdir((string) $original);
        $directory->delete();
    }
}

test('feature:add browser gives the project its own browser, and feature:remove takes it away', function (): void {
    projectBrowserIn([], function (string $path): void {
        Artisan::call('feature:add', ['items' => ['browser'], '--no-interaction' => true]);

        $manifest = (string) file_get_contents("{$path}/.infrastructure/k8s/base/browser-deployment.yaml");
        $env = BackingServices::readEnv("{$path}/.env");

        expect(json_decode((string) file_get_contents("{$path}/.larakube.json"), true)['browser'])->toBe('headless-shell')
            ->and($manifest)->toContain('image: '.RenderDriver::HEADLESS_CHROME->getDockerImage())
            ->and($manifest)->toContain('memory: "512Mi"')
            ->and($manifest)->toContain('kind: NetworkPolicy')
            ->and((string) file_get_contents("{$path}/.infrastructure/k8s/base/kustomization.yaml"))->toContain('browser-deployment.yaml')
            ->and($env['BROWSER_PORT'])->toBe('9222')
            ->and($env['BROWSER_URL'])->toBe('http://'.$env['BROWSER_HOST'].':9222');

        Artisan::call('feature:remove', ['items' => ['browser'], '--no-interaction' => true]);

        expect(json_decode((string) file_get_contents("{$path}/.larakube.json"), true)['browser'] ?? null)->toBeNull()
            ->and(file_exists("{$path}/.infrastructure/k8s/base/browser-deployment.yaml"))->toBeFalse()
            ->and((string) file_get_contents("{$path}/.infrastructure/k8s/base/kustomization.yaml"))->not->toContain('browser-deployment.yaml');
    });
});

test('at deploy time the app is given the cluster IP of its own browser, since Chrome refuses a host name', function (): void {
    $fake = FakeKubectl::install();
    $config = new ConfigData(name: 'demo', browser: RenderDriver::HEADLESS_CHROME);

    $public = ProjectBrowser::withAddress(Kubectl::forContext('kiri'), $config, 'demo-local', 'local', ['APP_NAME' => 'Demo', 'BROWSER_URL' => 'http://browser.demo-local.svc.cluster.local:9222']);

    $ip = $fake->object(new App\Data\ResourceRef('Service', 'browser', 'demo-local'))['spec']['clusterIP'];
    expect(filter_var($ip, FILTER_VALIDATE_IP))->not->toBeFalse()
        ->and($public)->toMatchArray(['APP_NAME' => 'Demo', 'BROWSER_HOST' => $ip, 'BROWSER_PORT' => '9222', 'BROWSER_URL' => "http://{$ip}:9222"]);
});

test('a project with no browser, or one on the Plex Commons, keeps its settings as they are', function (): void {
    $fake = FakeKubectl::install();
    $given = ['BROWSER_URL' => 'http://10.43.12.7:9222'];

    $shared = ConfigData::from([
        'name' => 'demo',
        'browser' => 'headless-shell',
        'environments' => ['production' => ['managed' => ['headless-shell'], 'plex' => ['headless-shell']]],
    ]);

    expect(ProjectBrowser::withAddress(Kubectl::forContext('kiri'), new ConfigData(name: 'demo'), 'demo-local', 'local', $given))->toBe($given)
        ->and(ProjectBrowser::withAddress(Kubectl::forContext('kiri'), $shared, 'demo-production', 'production', $given))->toBe($given)
        ->and($fake->object(new App\Data\ResourceRef('Service', 'browser', 'demo-production')))->toBeNull();
});

test('the browser settings are plain settings of the project, or the Commons\' own when it is shared', function (): void {
    $own = new ConfigData(name: 'demo', browser: RenderDriver::HEADLESS_CHROME);
    $shared = ConfigData::from([
        'name' => 'demo',
        'browser' => 'headless-shell',
        'environments' => ['production' => ['managed' => ['headless-shell'], 'plex' => ['headless-shell']]],
    ]);

    expect((new EnvKeyClassifier($own, 'production'))->classify('BROWSER_URL', 'http://x:9222')->secret)->toBeFalse()
        ->and($own->getPlexManagedKeys('production'))->not->toContain('BROWSER_URL')
        ->and($shared->getPlexManagedKeys('production'))->toContain('BROWSER_URL', 'BROWSER_HOST', 'BROWSER_PORT')
        ->and($shared->isPlexBacked(RenderDriver::HEADLESS_CHROME, 'production'))->toBeTrue();
});

test('services:show lists the browser as its own pod or as shared', function (): void {
    $own = new ConfigData(name: 'demo', browser: RenderDriver::HEADLESS_CHROME);
    $row = collect((new BackingServices)->describe($own, 'local', ['BROWSER_URL' => 'http://10.43.0.9:9222']))->firstWhere('kind', 'browser');

    expect($row)->toMatchArray(['label' => 'Headless browser', 'driver' => 'headless-shell', 'mode' => 'pod'])
        ->and($row['details'])->toBe([['label' => 'Address', 'value' => 'http://10.43.0.9:9222', 'secret' => false]])
        ->and(collect((new BackingServices)->describe(new ConfigData(name: 'demo'), 'local', []))->firstWhere('kind', 'browser')['mode'])->toBe('none');
});

test('an environment that shares the Commons browser drops the project\'s own from its overlay', function (): void {
    projectBrowserIn([
        'environments' => ['local' => ['managed' => ['headless-shell'], 'plex' => ['headless-shell'], 'hosts' => ['web' => 'demo.dev.test']]],
    ], function (string $path): void {
        Artisan::call('feature:add', ['items' => ['browser'], '--no-interaction' => true]);

        $overlay = "{$path}/.infrastructure/k8s/overlays/local";

        expect((string) file_get_contents("{$overlay}/headless-shell-managed-delete-deployment.yaml"))->toContain('name: browser', '$patch: delete')
            ->and((string) file_get_contents("{$overlay}/headless-shell-managed-delete-networkpolicy.yaml"))->toContain('apiVersion: networking.k8s.io/v1')
            ->and((string) file_get_contents("{$overlay}/kustomization.yaml"))->toContain('headless-shell-managed-delete-service.yaml');
    });
});

test('a project with a browser asks the Plex Commons for one when it joins', function (): void {
    $plex = new App\Services\PlexService;

    expect($plex->projectCommonsServices(new ConfigData(name: 'demo', browser: RenderDriver::HEADLESS_CHROME)))->toContain('headless-shell')
        ->and($plex->projectCommonsServices(new ConfigData(name: 'demo')))->not->toContain('headless-shell');
});
