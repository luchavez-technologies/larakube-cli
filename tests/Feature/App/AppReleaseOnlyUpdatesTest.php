<?php

use App\Data\ResourceRef;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

function releaseOnlyApp(?string $appVersion = null): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    $appVersionLine = $appVersion !== null ? "app_version: {$appVersion}\n" : '';

    file_put_contents("{$base}/app.yaml", <<<YAML
schema: 1
name: Widget
slug: widget
version: 1.0.0
{$appVersionLine}category: utility
description: Release-only test app
images:
  app:
    repository: example/widget
    tag: 1.0.0
components:
  - name: widget
hosts:
  - prefix: widget
    port: 8080
    paths: ["/"]
manifests:
  - file: manifests/shared.yaml
YAML);

    file_put_contents("{$base}/manifests/shared.yaml", <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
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
        - name: widget
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${defaults_configmap}
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          ports:
            - containerPort: 8080
YAML);

    static $pool = [];
    $pool[] = $dir;

    return $base;
}

/** An in-memory cluster whose `kubectl config current-context` answers with the given name. */
function releaseOnlyCluster(string $currentContext = 'kiri'): FakeKubectl
{
    Process::fake(['*config current-context*' => Process::result(output: "{$currentContext}\n")]);

    return FakeKubectl::install();
}

function releaseOnlyApplyCount(FakeKubectl $fake): int
{
    return count(array_filter($fake->calls(), fn (array $args): bool => ($args[0] ?? '') === 'apply'));
}

/** Rewrite the saved spec ConfigMap's meta, as app:takeover leaves it. */
function releaseOnlyMarkDeploysFrom(FakeKubectl $fake, string $value): void
{
    $ref = new ResourceRef('ConfigMap', 'widget-app-spec-widget-example-com', 'larakube-widget');
    $configMap = $fake->object($ref);
    $meta = json_decode($configMap['data']['meta.json'], true);
    $meta['deploys_from'] = $value;
    $configMap['data']['meta.json'] = json_encode($meta);
    $fake->with($configMap);
}

function releaseOnlySavedMeta(FakeKubectl $fake): array
{
    $configMap = $fake->object(new ResourceRef('ConfigMap', 'widget-app-spec-widget-example-com', 'larakube-widget'));

    return json_decode($configMap['data']['meta.json'], true);
}

const RELEASE_ONLY_FLAGS = '--domain=widget.example.com --allow-undigested --no-interaction';

test('app:install --path against a remote context is refused and applies nothing', function (): void {
    $fake = releaseOnlyCluster();
    FakeToolRegistry::install();
    $appDir = releaseOnlyApp();

    $this->artisan('app:install production --path='.$appDir.' --context=larakube-203.0.113.5 '.RELEASE_ONLY_FLAGS)
        ->expectsOutputToContain('never released')
        ->assertExitCode(1);

    expect(releaseOnlyApplyCount($fake))->toBe(0);
});

function releaseOnlyRefuser(?string $path = '/tmp/pkg'): object
{
    return new class($path)
    {
        use App\Traits\RefusesUnreleasedPackages;

        public function __construct(private ?string $path) {}

        public function refusal(string $environment, ?string $context, ?array $meta = null): ?string
        {
            return $this->unreleasedPackageRefusal($environment, $context, $meta);
        }

        protected function option(string $key): mixed
        {
            return $this->path;
        }
    };
}

test('a non-local environment with no named context is refused when kubectl points at a remote cluster', function (): void {
    releaseOnlyCluster('larakube-203.0.113.5');

    expect(releaseOnlyRefuser()->refusal('production', null))->toContain('never released');
});

test('a non-local environment with no named context is not refused when kubectl points at a local cluster', function (): void {
    releaseOnlyCluster('kiri');

    expect(releaseOnlyRefuser()->refusal('production', null))->toBeNull();
});

test('without --path nothing is refused whatever the cluster', function (): void {
    releaseOnlyCluster('larakube-203.0.113.5');

    expect(releaseOnlyRefuser('')->refusal('production', 'larakube-203.0.113.5'))->toBeNull();
});

test('a release is refused for an install its own CI deploys, and allowed again once handed back', function (): void {
    releaseOnlyCluster('larakube-203.0.113.5');

    expect(releaseOnlyRefuser('')->refusal('production', 'larakube-203.0.113.5', ['deploys_from' => 'ci']))->toContain('deploys from its own CI')
        ->and(releaseOnlyRefuser('')->refusal('production', 'larakube-203.0.113.5', ['deploys_from' => 'cloud']))->toBeNull();
});

test('app:install local --path with no context is not refused by this rule', function (): void {
    $fake = releaseOnlyCluster('larakube-203.0.113.5');
    FakeToolRegistry::install();
    $appDir = releaseOnlyApp();

    $this->artisan('app:install local --path='.$appDir.' '.RELEASE_ONLY_FLAGS)
        ->doesntExpectOutputToContain('never released')
        ->assertExitCode(0);

    expect(releaseOnlyApplyCount($fake))->toBeGreaterThan(0);
});

test('app:update --path against a remote context is refused before anything is applied', function (): void {
    $fake = releaseOnlyCluster();
    FakeToolRegistry::install();
    $appDir = releaseOnlyApp();

    $this->artisan('app:install local --path='.$appDir.' '.RELEASE_ONLY_FLAGS)->assertExitCode(0);
    $applied = releaseOnlyApplyCount($fake);

    $this->artisan('app:update production --path='.$appDir.' --context=larakube-203.0.113.5 --force '.RELEASE_ONLY_FLAGS)
        ->expectsOutputToContain('never released')
        ->assertExitCode(1);

    expect(releaseOnlyApplyCount($fake))->toBe($applied);
});

test('app:update --path against a remote context is allowed for an install handed to its own CI', function (): void {
    $fake = releaseOnlyCluster();
    FakeToolRegistry::install();
    $appDir = releaseOnlyApp();

    $this->artisan('app:install local --path='.$appDir.' '.RELEASE_ONLY_FLAGS)->assertExitCode(0);
    releaseOnlyMarkDeploysFrom($fake, 'ci');

    $this->artisan('app:update production --path='.$appDir.' --context=larakube-203.0.113.5 --force '.RELEASE_ONLY_FLAGS)
        ->doesntExpectOutputToContain('never released');
});

test('app:update carries deploys_from forward in the saved spec ConfigMap', function (): void {
    $fake = releaseOnlyCluster();
    FakeToolRegistry::install();
    $appDir = releaseOnlyApp();

    $this->artisan('app:install local --path='.$appDir.' '.RELEASE_ONLY_FLAGS)->assertExitCode(0);
    releaseOnlyMarkDeploysFrom($fake, 'ci');

    $this->artisan('app:update local --path='.$appDir.' --force '.RELEASE_ONLY_FLAGS)->assertExitCode(0);

    expect(releaseOnlySavedMeta($fake)['deploys_from'] ?? null)->toBe('ci');
});

test('app:update does not add deploys_from to an install that never had it', function (): void {
    $fake = releaseOnlyCluster();
    FakeToolRegistry::install();
    $appDir = releaseOnlyApp();

    $this->artisan('app:install local --path='.$appDir.' '.RELEASE_ONLY_FLAGS)->assertExitCode(0);
    $this->artisan('app:update local --path='.$appDir.' --force '.RELEASE_ONLY_FLAGS)->assertExitCode(0);

    expect(releaseOnlySavedMeta($fake))->not->toHaveKey('deploys_from');
});

test('app:install of a package with an app version says both versions and records the app version', function (): void {
    releaseOnlyCluster();
    $registry = FakeToolRegistry::install();
    $appDir = releaseOnlyApp('2.47.7');

    $this->artisan('app:install local --path='.$appDir.' '.RELEASE_ONLY_FLAGS)
        ->expectsOutputToContain('2.47.7 (package 1.0.0)')
        ->assertExitCode(0);

    expect($registry->stored)->toHaveCount(1)
        ->and($registry->stored[0]['app_version'] ?? null)->toBe('2.47.7');
});
