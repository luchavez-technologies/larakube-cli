<?php

use App\Apps\AppLifecycleManager;
use App\Apps\AppSpecStore;
use App\Apps\ManifestRenderer;
use App\Apps\OwnBrowser;
use App\Apps\RenderContext;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * An app that renders PDFs with headless Chrome, and a rented space with the given memory.
 *
 * @return array{0: FakeKubectl, 1: TemporaryDirectory, 2: AppSpec}
 */
function ownBrowserSetup(string $memory = '1Gi'): array
{
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $fake->with([
        'apiVersion' => 'v1', 'kind' => 'ResourceQuota',
        'metadata' => ['name' => 'guest-quota', 'namespace' => 'larakube-guest-abcd'],
        'spec' => ['hard' => ['requests.memory' => $memory, 'requests.cpu' => '1', 'pods' => '20']],
        'status' => ['used' => ['requests.memory' => '0', 'requests.cpu' => '0', 'pods' => '0'], 'hard' => ['requests.memory' => $memory, 'requests.cpu' => '1', 'pods' => '20']],
    ]);
    $directory = TemporaryDirectory::make();
    file_put_contents($directory->path('app/app.yaml'), <<<'YAML'
schema: 1
name: Signer
slug: signer
version: 1.0.0
category: productivity
description: Renders PDFs
images:
  app:
    repository: example/signer
    tag: 1.0.0
components:
  - name: signer
hosts:
  - prefix: sign
    port: 8080
    paths: ["/"]
requires:
  headless_chrome:
    source: commons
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
        - name: signer
          image: ${image:app}
          resources:
            requests:
              memory: 128Mi
              cpu: 50m
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: CHROME_URL
              value: ${requires.headless_chrome.url}
YAML);

    return [$fake, $directory, AppSpec::fromDirectory($directory->path('app'))];
}

/** @return array<string, mixed> */
function ownBrowserInstall(AppSpec $spec): array
{
    return (new AppLifecycleManager)->install(
        Kubectl::forContext('larakube-cloud-installer'),
        $spec,
        new RenderContext(host: 'sign.example.com', instance: 'sign-example-com', environment: 'production', guestToken: 'abcd'),
        requireDigests: false,
    );
}

test('in a rented space an app that needs a browser runs its own, and never asks the Commons', function (): void {
    [$fake, $directory, $spec] = ownBrowserSetup();

    $result = ownBrowserInstall($spec);

    $namespace = 'larakube-guest-abcd';
    $browser = $fake->object(new ResourceRef('Deployment', 'signer-browser-sign-example-com', $namespace));
    $service = $fake->object(new ResourceRef('Service', 'signer-browser-sign-example-com', $namespace));
    $ip = $service['spec']['clusterIP'];
    $app = $fake->object(new ResourceRef('Deployment', 'signer-sign-example-com', $namespace));
    $meta = (new AppSpecStore)->load(Kubectl::forContext('larakube-cloud-installer'), $namespace, $result['specConfigMap'])['meta'];

    expect($browser['spec']['template']['spec']['containers'][0]['resources'])->toBe([
        'requests' => ['cpu' => '50m', 'memory' => '256Mi'],
        'limits' => ['cpu' => '500m', 'memory' => '512Mi'],
    ])
        ->and($browser['spec']['template']['spec']['automountServiceAccountToken'])->toBeFalse()
        ->and(filter_var($ip, FILTER_VALIDATE_IP))->not->toBeFalse()
        ->and(collect($app['spec']['template']['spec']['containers'][0]['env'])->firstWhere('name', 'CHROME_URL')['value'])->toBe("http://{$ip}:9222")
        ->and($meta['bindings']['headless_chrome'])->toBe(['source' => 'own', 'host' => $ip, 'port' => '9222', 'url' => "http://{$ip}:9222"])
        ->and(collect($result['appliedResources'])->where('name', 'signer-browser-sign-example-com')->pluck('kind')->sort()->values()->all())->toBe(['Deployment', 'Service']);

    // Installing again keeps the same browser and the same address.
    ownBrowserInstall($spec);
    expect($fake->object(new ResourceRef('Service', 'signer-browser-sign-example-com', $namespace))['spec']['clusterIP'])->toBe($ip);
    $directory->delete();
});

test('an app whose browser does not fit in the rented space is refused', function (): void {
    [, $directory, $spec] = ownBrowserSetup(memory: '256Mi');

    expect(fn () => ownBrowserInstall($spec))->toThrow(RuntimeException::class, 'does not fit in the space');
    $directory->delete();
});

test('outside a rented space the app is given the shared browser and none of its own', function (): void {
    [, $directory, $spec] = ownBrowserSetup();

    $rendered = (new ManifestRenderer)->render($spec, new RenderContext(
        host: 'sign.example.com',
        instance: 'sign-example-com',
        environment: 'production',
        bindings: ['headless_chrome' => ['source' => 'commons', 'host' => '10.43.12.7', 'port' => '9222', 'url' => 'http://10.43.12.7:9222']],
    ));

    expect(collect($rendered->documents)->pluck('metadata.name')->all())->not->toContain(OwnBrowser::name($spec, 'sign-example-com'));
    $directory->delete();
});
