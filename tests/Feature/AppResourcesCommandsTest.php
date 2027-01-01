<?php

use App\Apps\AppLifecycleManager;
use App\Apps\AppSpecStore;
use App\Apps\RenderContext;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use Illuminate\Support\Facades\Artisan;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/** A package with a website and its builder: the builder has a limit, the website has none. */
function forgePackage(TemporaryDirectory $directory, string $version = '1.0.0'): AppSpec
{
    file_put_contents($directory->path("{$version}/app.yaml"), <<<YAML
schema: 1
name: Forge
slug: forge
version: {$version}
category: devops
description: Limits test app
images:
  app:
    repository: example/forge
    tag: {$version}
components:
  - name: forge
hosts:
  - prefix: forge
    port: 8080
    paths: ["/"]
manifests:
  - file: manifests/app.yaml
YAML);
    file_put_contents($directory->path("{$version}/manifests/app.yaml"), <<<'YAML'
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
        - name: web
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: forge-builder-${instance}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: forge-builder-${instance}
  template:
    metadata:
      labels:
        app: forge-builder-${instance}
    spec:
      containers:
        - name: agent
          image: ${image:app}
        - name: engine
          image: ${image:app}
          resources:
            requests:
              memory: 512Mi
              cpu: 100m
            limits:
              memory: 16Gi
              cpu: "8"
YAML);

    return AppSpec::fromDirectory($directory->path($version));
}

/** @return array{0: FakeKubectl, 1: TemporaryDirectory, 2: string} the last is the kubeconfig LaraKube Cloud hands over */
function forgeInstall(?string $guest = null): array
{
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $fake->with(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => 'box'], 'status' => ['capacity' => ['memory' => '8388608Ki', 'cpu' => '2']]]);
    if ($guest !== null) {
        $fake->with([
            'apiVersion' => 'v1', 'kind' => 'ResourceQuota',
            'metadata' => ['name' => 'guest-quota', 'namespace' => "larakube-guest-{$guest}", 'annotations' => ['larakube.app/plan-memory' => '1Gi', 'larakube.app/plan-cpu' => '1']],
            'spec' => ['hard' => ['requests.memory' => '2Gi', 'requests.cpu' => '2', 'pods' => '20']],
        ]);
    }
    $directory = TemporaryDirectory::make();
    forgeApply(forgePackage($directory), $guest);
    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return [$fake, $directory, $kubeconfig];
}

function forgeApply(AppSpec $spec, ?string $guest = null): void
{
    (new AppLifecycleManager)->install(
        Kubectl::forContext('larakube-cloud-installer'),
        $spec,
        new RenderContext(host: 'git.example.com', instance: 'git-example-com', environment: 'production', guestToken: $guest),
        requireDigests: false,
    );
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function forgeRun(string $command, array $options): array
{
    $exit = Artisan::call($command, [...$options, '--json' => true]);
    $lines = preg_split('/\R/', trim(Artisan::output())) ?: [];

    return ['exit' => $exit, ...(array) json_decode((string) end($lines), true)];
}

/** @return array<string, mixed> the sizes of one container as the cluster has them */
function forgeSizes(FakeKubectl $fake, string $workload, int $container = 0, string $namespace = 'larakube-forge'): array
{
    return $fake->object(new ResourceRef('Deployment', $workload, $namespace))['spec']['template']['spec']['containers'][$container]['resources'] ?? [];
}

/** @return array<string, mixed> */
function forgeRecord(string $namespace = 'larakube-forge'): array
{
    return (new AppSpecStore)->load(Kubectl::forContext('larakube-cloud-installer'), $namespace, 'forge-app-spec-git-example-com')['meta'];
}

test('each part is listed with its package\'s limits and the owner\'s own', function (): void {
    [, $directory, $kubeconfig] = forgeInstall();
    forgeRun('cloud:apps:resources:set', ['--kubeconfig' => $kubeconfig, '--domain' => 'git.example.com', '--limits' => '{"forge-builder/engine":{"memory_mb":3072,"cpu_m":1500}}']);

    $read = forgeRun('app:resources', ['environment' => 'production', '--app' => 'forge', '--domain' => 'git.example.com', '--context' => 'larakube-cloud-installer']);

    expect($read)->toMatchArray(['exit' => 0, 'success' => true])
        ->and(array_column($read['parts'], 'id'))->toBe(['forge/web', 'forge-builder/agent', 'forge-builder/engine'])
        ->and($read['parts'][0])->toMatchArray(['default' => ['memory_mb' => null, 'cpu_m' => null], 'chosen' => ['memory_mb' => null, 'cpu_m' => null]])
        ->and($read['parts'][2])->toMatchArray(['default' => ['memory_mb' => 16384, 'cpu_m' => 8000], 'chosen' => ['memory_mb' => 3072, 'cpu_m' => 1500]])
        ->and($read['most'])->toBe(['memory_mb' => 8192, 'cpu_m' => 2000]);
    $directory->delete();
});

test('a limit changes only its own part, and an update keeps it', function (): void {
    [$fake, $directory, $kubeconfig] = forgeInstall();

    $set = forgeRun('cloud:apps:resources:set', ['--kubeconfig' => $kubeconfig, '--domain' => 'git.example.com', '--limits' => '{"forge-builder/engine":{"memory_mb":256,"cpu_m":1500},"forge/web":{"memory_mb":1024}}']);

    expect($set)->toMatchArray(['exit' => 0, 'success' => true, 'restarted' => ['forge-git-example-com', 'forge-builder-git-example-com']])
        // What it reserves is never more than what it may use.
        ->and(forgeSizes($fake, 'forge-builder-git-example-com', 1))->toBe(['requests' => ['memory' => '256Mi', 'cpu' => '100m'], 'limits' => ['memory' => '256Mi', 'cpu' => '1500m']])
        ->and(forgeSizes($fake, 'forge-builder-git-example-com', 0))->toBe(['requests' => [], 'limits' => []])
        // A part that reserved nothing reserves a little, not its whole new limit.
        ->and(forgeSizes($fake, 'forge-git-example-com'))->toBe(['requests' => ['memory' => '64Mi'], 'limits' => ['memory' => '1024Mi']]);

    forgeApply(forgePackage($directory, '1.1.0'));

    expect(forgeSizes($fake, 'forge-builder-git-example-com', 1)['limits'])->toBe(['memory' => '256Mi', 'cpu' => '1500m'])
        ->and(forgeSizes($fake, 'forge-git-example-com')['limits'])->toBe(['memory' => '1024Mi'])
        ->and(forgeRecord())->toMatchArray(['version' => '1.1.0', 'limits' => ['forge-builder/engine' => ['memory' => '256Mi', 'cpu' => '1500m'], 'forge/web' => ['memory' => '1024Mi']], 'package_limits' => ['forge-builder/engine' => ['memory' => '16Gi', 'cpu' => '8']]]);
    $directory->delete();
});

test('going back to the default brings back the package\'s own sizes', function (): void {
    [$fake, $directory, $kubeconfig] = forgeInstall();
    $app = ['--app' => 'forge', '--context' => 'larakube-cloud-installer'];
    forgeRun('app:resources:set', ['environment' => 'production', ...$app, '--part' => 'forge-builder/engine', '--memory' => '3Gi', '--cpu' => '1.5']);
    expect(forgeSizes($fake, 'forge-builder-git-example-com', 1)['limits'])->toBe(['memory' => '3072Mi', 'cpu' => '1500m']);

    $reset = forgeRun('app:resources:set', ['environment' => 'production', ...$app, '--part' => 'forge-builder/engine', '--memory' => 'default', '--cpu' => 'default']);

    expect($reset)->toMatchArray(['exit' => 0, 'success' => true])
        ->and(forgeSizes($fake, 'forge-builder-git-example-com', 1))->toBe(['requests' => ['memory' => '512Mi', 'cpu' => '100m'], 'limits' => ['memory' => '16Gi', 'cpu' => '8']])
        ->and(forgeRecord())->not->toHaveKey('limits')->not->toHaveKey('package_limits');
    $directory->delete();
});

test('a part that does not come back gets its earlier limits again and nothing is saved', function (): void {
    [$fake, $directory, $kubeconfig] = forgeInstall();
    $fake->failRollout('larakube-forge', 'deployment', 'forge-builder-git-example-com', 'timed out');

    $set = forgeRun('cloud:apps:resources:set', ['--kubeconfig' => $kubeconfig, '--domain' => 'git.example.com', '--limits' => '{"forge/web":{"memory_mb":512},"forge-builder/engine":{"memory_mb":64}}']);

    expect($set['success'])->toBeFalse()
        ->and($set['error'])->toContain('earlier ones were put back')
        ->and(forgeSizes($fake, 'forge-builder-git-example-com', 1)['limits'])->toBe(['memory' => '16Gi', 'cpu' => '8'])
        ->and(forgeSizes($fake, 'forge-git-example-com')['limits'])->toBe([])
        ->and(forgeRecord())->not->toHaveKey('limits')->not->toHaveKey('package_limits');
    $directory->delete();
});

test('a new copy that runs out of memory is given up on at once, whatever the earlier copy did', function (): void {
    [$fake, $directory, $kubeconfig] = forgeInstall();
    $crashed = fn (string $name): array => ['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => $name, 'namespace' => 'larakube-forge', 'labels' => ['app' => 'forge-git-example-com']],
        'status' => ['containerStatuses' => [['name' => 'web', 'restartCount' => 1, 'lastState' => ['terminated' => ['reason' => 'OOMKilled']]]]]];
    $fake->with($crashed('earlier'))->failRollout('larakube-forge', 'deployment', 'forge-git-example-com', 'timed out');
    $set = fn (): array => forgeRun('cloud:apps:resources:set', ['--kubeconfig' => $kubeconfig, '--domain' => 'git.example.com', '--limits' => '{"forge/web":{"memory_mb":64}}']);

    expect($set()['error'])->toContain('timed out');

    $fake->failRollout('larakube-forge', 'deployment', 'forge-git-example-com', 'timed out', pod: $crashed('newer'));
    expect($set()['error'])->toContain('it ran out of memory');
    $directory->delete();
});

test('a limit that makes no sense is refused before anything changes', function (string $limits, string $says, ?string $guest = null): void {
    [$fake, $directory, $kubeconfig] = forgeInstall($guest);
    $namespace = $guest === null ? 'larakube-forge' : "larakube-guest-{$guest}";

    $set = forgeRun('cloud:apps:resources:set', ['--kubeconfig' => $kubeconfig, '--domain' => 'git.example.com', '--limits' => $limits, ...($guest !== null ? ['--guest' => $guest] : [])]);

    expect($set)->toMatchArray(['exit' => 1, 'success' => false])
        ->and($set['error'])->toContain($says)
        ->and(forgeSizes($fake, 'forge-builder-git-example-com', 1, $namespace)['limits'])->toBe(['memory' => '16Gi', 'cpu' => '8']);
    $directory->delete();
})->with([
    'an unknown part' => ['{"forge/nothing":{"memory_mb":512}}', 'no part \'forge/nothing\''],
    'more than the server has' => ['{"forge/web":{"memory_mb":9000}}', 'up to 8192Mi'],
    'too little to start' => ['{"forge/web":{"memory_mb":4}}', 'at least 32 MB'],
    'nothing at all' => ['{}', 'Pass --limits'],
    'more than the rented space' => ['{"forge/web":{"memory_mb":2048}}', 'up to 1Gi', 'abcd'],
]);
