<?php

use App\Apps\AppLifecycleManager;
use App\Apps\RenderContext;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use Illuminate\Support\Facades\Artisan;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * A package app installed in a rented space at api.example.com, and the kubeconfig LaraKube Cloud
 * hands over.
 *
 * @return array{0: FakeKubectl, 1: TemporaryDirectory, 2: string, 3: AppSpec}
 */
function cloudAppsAddressInstall(): array
{
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $fake->with([
        'apiVersion' => 'v1', 'kind' => 'ResourceQuota',
        'metadata' => ['name' => 'guest-quota', 'namespace' => 'larakube-guest-abcd'],
        'spec' => ['hard' => ['requests.memory' => '1Gi', 'requests.cpu' => '1', 'pods' => '20']],
        'status' => ['used' => ['requests.memory' => '0', 'requests.cpu' => '0', 'pods' => '0'], 'hard' => ['requests.memory' => '1Gi', 'requests.cpu' => '1', 'pods' => '20']],
    ]);
    $directory = TemporaryDirectory::make();
    file_put_contents($directory->path('app/app.yaml'), <<<'YAML'
schema: 1
name: Ledger
slug: ledger
version: 1.0.0
category: devops
description: Address test app
images:
  app:
    repository: example/ledger
    tag: 1.0.0
components:
  - name: ledger
hosts:
  - prefix: ledger
    port: 8080
    paths: ["/"]
manifests:
  - file: manifests/app.yaml
YAML);
    file_put_contents($directory->path('app/manifests/app.yaml'), <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: ledger
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: APP_URL
              value: https://${host}
YAML);
    $spec = AppSpec::fromDirectory($directory->path('app'));
    (new AppLifecycleManager)->install(
        Kubectl::forContext('larakube-cloud-installer'),
        $spec,
        new RenderContext(host: 'api.example.com', instance: 'api-example-com', environment: 'production', guestToken: 'abcd'),
        requireDigests: false,
    );

    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return [$fake, $directory, $kubeconfig, $spec];
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function cloudAppsAddress(string $command, string $kubeconfig, array $options = []): array
{
    $exit = Artisan::call($command, ['--kubeconfig' => $kubeconfig, '--domain' => 'api.example.com', '--guest' => 'abcd', '--json' => true, ...$options]);
    $lines = preg_split('/\R/', trim(Artisan::output())) ?: [];

    return ['exit' => $exit, ...(array) json_decode((string) end($lines), true)];
}

/** @return list<string> the hosts the install's Ingress routes */
function cloudAppsAddressHosts(FakeKubectl $fake): array
{
    $ingress = $fake->object(new ResourceRef('Ingress', 'ledger-api-example-com', 'larakube-guest-abcd'));

    return array_column((array) ($ingress['spec']['rules'] ?? []), 'host');
}

/** @return array<string, mixed> */
function cloudAppsAddressRow(): array
{
    return ToolRegistry::on(Kubectl::forContext('larakube-cloud-installer'))->entriesBySlug('ledger')[0];
}

test('an extra address is added to the same install, kept on its record, and no part is applied again', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();
    // A Deployment applied again would lose this mark.
    $deployment = new ResourceRef('Deployment', 'ledger-api-example-com', 'larakube-guest-abcd');
    $fake->with(array_replace_recursive((array) $fake->object($deployment), ['metadata' => ['annotations' => ['test/untouched' => 'yes']]]));

    $added = cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => 'Account.Example.com']);

    expect($added)->toMatchArray(['exit' => 0, 'success' => true, 'host' => 'api.example.com', 'addresses' => ['account.example.com'], 'error' => null])
        ->and(cloudAppsAddressHosts($fake))->toBe(['api.example.com', 'account.example.com'])
        ->and(cloudAppsAddressRow())->toMatchArray(['host' => 'api.example.com', 'instance' => 'api-example-com', 'aliases' => ['account.example.com']])
        ->and($fake->object($deployment)['metadata']['annotations']['test/untouched'] ?? null)->toBe('yes');

    // Adding it again changes nothing.
    $again = cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => 'account.example.com']);
    expect($again['addresses'])->toBe(['account.example.com']);
    $directory->delete();
});

test('an update keeps the extra addresses', function (): void {
    [$fake, $directory, $kubeconfig, $spec] = cloudAppsAddressInstall();
    cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => 'account.example.com']);

    (new AppLifecycleManager)->install(
        Kubectl::forContext('larakube-cloud-installer'),
        $spec,
        new RenderContext(host: 'api.example.com', instance: 'api-example-com', environment: 'production', guestToken: 'abcd'),
        requireDigests: false,
    );

    expect(cloudAppsAddressHosts($fake))->toBe(['api.example.com', 'account.example.com'])
        ->and(cloudAppsAddressRow()['aliases'])->toBe(['account.example.com']);
    $directory->delete();
});

test('an extra address is removed, and the main one can not be', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();
    cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => 'account.example.com']);

    $removed = cloudAppsAddress('cloud:apps:address:remove', $kubeconfig, ['--address' => 'account.example.com']);
    expect($removed)->toMatchArray(['exit' => 0, 'success' => true, 'addresses' => []])
        ->and(cloudAppsAddressHosts($fake))->toBe(['api.example.com']);

    cloudAppsAddress('cloud:apps:address:remove', $kubeconfig, ['--address' => 'api.example.com']);
    expect(cloudAppsAddressHosts($fake))->toBe(['api.example.com']);
    $directory->delete();
});

test('a sixth extra address is refused', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();
    foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
        expect(cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => "{$name}.example.com"])['success'])->toBeTrue();
    }

    $sixth = cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => 'f.example.com']);

    expect($sixth)->toMatchArray(['exit' => 1, 'success' => false])
        ->and($sixth['error'])->toContain('5 extra addresses')
        ->and(cloudAppsAddressHosts($fake))->toHaveCount(6);
    $directory->delete();
});

test('an address another app serves is refused', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();
    $fake->with([
        'apiVersion' => 'networking.k8s.io/v1', 'kind' => 'Ingress',
        'metadata' => ['name' => 'other', 'namespace' => 'larakube-guest-wxyz', 'labels' => ['larakube.dev/tool' => 'other']],
        'spec' => ['rules' => [['host' => 'taken.example.com']]],
    ]);

    $added = cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => 'taken.example.com']);

    expect($added['success'])->toBeFalse()
        ->and($added['error'])->toContain('taken.example.com is already used')
        ->and(cloudAppsAddressHosts($fake))->toBe(['api.example.com']);
    $directory->delete();
});

test('a renter can not change the addresses of an app outside their space', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();

    $added = cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--guest' => 'wxyz', '--address' => 'account.example.com']);

    expect($added['success'])->toBeFalse()
        ->and(cloudAppsAddressHosts($fake))->toBe(['api.example.com']);
    $directory->delete();
});

test('a move keeps the install and its names, and the old address stays as an extra one when asked', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();

    $moved = cloudAppsAddress('cloud:apps:move', $kubeconfig, ['--to' => 'account.example.com', '--keep-old' => true]);

    expect($moved)->toMatchArray(['exit' => 0, 'success' => true, 'from' => 'api.example.com', 'host' => 'account.example.com', 'addresses' => ['api.example.com'], 'applied' => true])
        ->and(cloudAppsAddressHosts($fake))->toBe(['account.example.com', 'api.example.com'])
        ->and(ToolRegistry::on(Kubectl::forContext('larakube-cloud-installer'))->entriesBySlug('ledger'))->toHaveCount(1)
        ->and(cloudAppsAddressRow())->toMatchArray(['host' => 'account.example.com', 'instance' => 'api-example-com', 'namespace' => 'larakube-guest-abcd', 'aliases' => ['api.example.com']]);
    $directory->delete();
});

test('an extra address becomes the main one, and without --keep-old the old one is let go', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();
    cloudAppsAddress('cloud:apps:address:add', $kubeconfig, ['--address' => 'account.example.com']);

    $moved = cloudAppsAddress('cloud:apps:move', $kubeconfig, ['--to' => 'account.example.com']);

    expect($moved)->toMatchArray(['success' => true, 'host' => 'account.example.com', 'addresses' => []])
        ->and(cloudAppsAddressHosts($fake))->toBe(['account.example.com'])
        ->and(cloudAppsAddressRow())->toMatchArray(['host' => 'account.example.com', 'instance' => 'api-example-com', 'aliases' => []]);
    $directory->delete();
});

test('a move to the address the app already has changes nothing', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsAddressInstall();

    $moved = cloudAppsAddress('cloud:apps:move', $kubeconfig, ['--to' => 'api.example.com']);

    expect($moved)->toMatchArray(['exit' => 0, 'success' => true, 'host' => 'api.example.com', 'applied' => false]);
    $directory->delete();
});

test('tool:alias adds an address to an app installed from a package', function (): void {
    [$fake, $directory] = cloudAppsAddressInstall();

    $exit = Artisan::call('tool:alias', ['tool' => 'ledger', '--alias' => 'account.example.com', '--context' => 'larakube-cloud-installer']);

    expect($exit)->toBe(0)
        ->and(cloudAppsAddressHosts($fake))->toBe(['api.example.com', 'account.example.com']);
    $directory->delete();
});
