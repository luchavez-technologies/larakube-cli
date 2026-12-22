<?php

use App\Data\ResourceRef;
use App\Services\ToolRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

function makePhase1cDataApp(bool $withDigest = false): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    $digestLine = $withDigest
        ? "\n    digest: sha256:".str_repeat('a', 64)
        : '';

    file_put_contents("{$base}/app.yaml", <<<YAML
schema: 1
name: Widget
slug: widget
version: 1.2.3
category: utility
description: Declarative widget app
images:
  app:
    repository: example/widget
    tag: 1.2.3{$digestLine}
settings:
  - key: WIDGET_MODE
    label: Mode
    help: Runtime mode
    type: string
    default: standard
components:
  - name: widget
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
hosts:
  - prefix: widget
    port: 8080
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
---
apiVersion: v1
kind: Service
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  selector:
    app: ${name}
  ports:
    - protocol: TCP
      port: 8080
      targetPort: 8080
  type: ClusterIP
YAML);

    static $pool = [];
    $pool[] = $dir;

    return $base;
}

test('tool:show renders JSON and human details for an installed data app', function (): void {
    FakeKubectl::install();
    FakeToolRegistry::install();

    $appDir = makePhase1cDataApp();
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --allow-undigested --no-interaction")
        ->assertExitCode(0);

    Artisan::call('tool:show', ['environment' => 'local', '--tool' => 'widget', '--json' => true]);
    $payload = json_decode(Artisan::output(), true);

    expect($payload)->toBeArray()
        ->and($payload['tool'])->toBe('widget')
        ->and($payload['name'])->toBe('Widget')
        ->and($payload['instance'])->toBe('widget-example-com')
        ->and($payload['namespace'])->toBe('larakube-widget')
        ->and($payload['host'])->toBe('widget.example.com')
        ->and($payload['url'])->toBe('https://widget.example.com')
        ->and($payload['version'])->toBe('1.2.3')
        ->and($payload['source'])->toBe('data')
        ->and($payload['deployment'])->toBe('widget-widget-example-com');

    $this->artisan('tool:show local --tool=widget')
        ->assertExitCode(0)
        ->expectsOutputToContain('Widget (widget)')
        ->expectsOutputToContain('https://widget.example.com');
});

test('tool:rebind moves a data app to a new host without changing its instance stem and blocks host collisions', function (): void {
    $fake = FakeKubectl::install();
    FakeToolRegistry::install([
        ['tool' => 'outline', 'instance' => 'outline-example-com', 'host' => 'taken.example.com'],
    ]);

    $appDir = makePhase1cDataApp();
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --allow-undigested --no-interaction")
        ->assertExitCode(0);

    // Reject colliding target host before mutating manifests
    $this->artisan('tool:rebind local --tool=widget --to=taken.example.com --force --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain('already registered');

    // Rebind to new host keeps fixed instance stem widget-example-com
    $this->artisan('tool:rebind local --tool=widget --to=widget-v2.example.com --force --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('https://widget-v2.example.com');

    $ingress = $fake->object(new ResourceRef('Ingress', 'widget-widget-example-com', 'larakube-widget'));
    $row = collect(ToolRegistry::on('kubectl')->entriesBySlug('widget'))->firstWhere('instance', 'widget-example-com');

    expect($ingress)->not->toBeNull()
        ->and($ingress['spec']['rules'][0]['host'] ?? null)->toBe('widget-v2.example.com')
        ->and($row)->not->toBeNull()
        ->and($row['host'])->toBe('widget-v2.example.com');
});

test('tool:catalog includes cached data-app releases alongside built-in tools', function (): void {
    $appDir = makePhase1cDataApp();
    $cacheDir = home_path('.larakube/apps/widget/latest');
    File::ensureDirectoryExists($cacheDir);
    File::copyDirectory($appDir, $cacheDir);

    Artisan::call('tool:catalog', ['--q' => 'widget', '--json' => true]);
    $payload = json_decode(Artisan::output(), true);
    $entry = collect($payload['data'] ?? [])->firstWhere('tool', 'widget');

    expect($entry)->toBeArray()
        ->and($entry['name'])->toBe('Widget')
        ->and($entry['source'])->toBe('official')
        ->and($entry['categories'])->toBe(['utility'])
        ->and($entry['initFields'])->toBeArray();
});

test('cloud:apps:install delegates declarative releases to app:install while keeping unknown slugs blocked', function (): void {
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = $dir->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '* get configmap larakube-tools-registry*' => Process::result(output: (string) json_encode([
            'apiVersion' => 'v1',
            'kind' => 'ConfigMap',
            'metadata' => ['name' => 'larakube-tools-registry', 'namespace' => 'larakube-plex'],
            'data' => [],
        ])),
        '* get *' => Process::result(exitCode: 1, errorOutput: 'not found'),
        '*' => Process::result(output: 'configured'),
    ]);

    // As LaraKube Cloud's runner does: the release is fetched by version, never read from a folder.
    File::copyDirectory(makePhase1cDataApp(withDigest: true), home_path('.larakube/apps/widget/1.2.3'));
    $outerOutput = new BufferedOutput;

    $exit = Artisan::call('cloud:apps:install', [
        'app' => 'widget',
        '--kubeconfig' => $kubeconfig,
        '--release' => '1.2.3',
        '--domain' => 'widget.cloud.example.com',
        '--json' => true,
    ], $outerOutput);

    $rawOutput = $outerOutput->fetch();
    $lines = array_values(array_filter(preg_split('/\R/', trim($rawOutput)) ?: [], static fn (string $l): bool => trim($l) !== ''));
    $result = json_decode((string) end($lines), true);

    expect($exit)->toBe(0)
        ->and($result)->toBeArray("Unexpected output:\n{$rawOutput}")
        ->and($result['success'])->toBeTrue((string) ($result['error'] ?? ''))
        ->and($result['app'])->toBe('widget')
        ->and($result['host'])->toBe('widget.cloud.example.com');

    Process::assertRan(fn ($process): bool => str_contains(
        is_array($process->command) ? implode(' ', $process->command) : (string) $process->command,
        'apply',
    ) && str_contains((string) $process->input, 'widget-widget-cloud-example-com'));
});

test('cloud:apps:install refuses an unreleased package from a folder on a cluster that is not local', function (): void {
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = $dir->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '* get *' => Process::result(exitCode: 1, errorOutput: 'not found'),
        '*' => Process::result(output: 'configured'),
    ]);

    $outerOutput = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:install', [
        'app' => 'widget',
        '--kubeconfig' => $kubeconfig,
        '--path' => makePhase1cDataApp(withDigest: true),
        '--domain' => 'widget.cloud.example.com',
        '--json' => true,
    ], $outerOutput);

    expect($exit)->not->toBe(0)
        ->and($outerOutput->fetch())->toContain('never released');
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->input, 'widget-widget-cloud-example-com'));
});
