<?php

use App\Data\ResourceRef;
use App\Services\ToolRegistry;
use Illuminate\Support\Facades\Artisan;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

function makeContractDataApp(): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    file_put_contents("{$base}/app.yaml", <<<'YAML'
schema: 1
name: Widget
slug: widget
version: 1.0.0
category: utility
description: Data app for contract tests
images:
  app:
    repository: example/widget
    tag: 1.0.0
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
YAML);

    static $pool = [];
    $pool[] = $dir;

    return $base;
}

test('tool:list --registry-only --json and live mode include data apps alongside built-in tools with frozen JSON contract', function (): void {
    FakeKubectl::install();
    FakeToolRegistry::install([
        ['tool' => 'outline', 'instance' => 'outline-example-com', 'host' => 'docs.example.com'],
    ]);

    $appDir = makeContractDataApp();
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --allow-undigested --no-interaction")
        ->assertExitCode(0);

    // Registry-only frozen JSON contract
    Artisan::call('tool:list', ['environment' => 'local', '--registry-only' => true, '--installed' => true, '--json' => true]);
    $rows = json_decode(Artisan::output(), true);
    $widget = collect($rows)->firstWhere('tool', 'widget');
    $outline = collect($rows)->firstWhere('tool', 'outline');

    expect($outline)->toBeArray()
        ->and($widget)->toBeArray()
        ->and($widget)->toHaveKeys([
            'tool', 'label', 'category', 'instance', 'brand', 'installed',
            'removeCommand', 'namespace', 'host', 'aliases', 'url',
            'commons', 'components', 'mail', 'sso', 'rotation', 'sync', 'vpn', 'meet', 'paused',
        ])
        ->and($widget['source'])->toBe('data')
        ->and($widget['version'])->toBe('1.0.0')
        ->and($widget['host'])->toBe('widget.example.com');

    // Live verify preserves data-app row in registry (pruneBogusRegistryEntries must not drop source=data)
    Artisan::call('tool:list', ['environment' => 'local', '--installed' => true, '--json' => true]);
    expect(ToolRegistry::on('kubectl')->hasSlug('widget', 'widget-example-com'))->toBeTrue();
});

test('tool:env, tool:env:set, tool:pause, tool:resume, and tool:remove operate uniformly on data apps', function (): void {
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();

    $appDir = makeContractDataApp();
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --allow-undigested --no-interaction")
        ->assertExitCode(0);

    // tool:env:set & tool:env --json (frozen settings contract)
    $this->artisan('tool:env:set local --tool=widget --set=WIDGET_MODE=turbo --set-secret=API_KEY=secret123 --json --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('"success":true');

    Artisan::call('tool:env', ['environment' => 'local', '--tool' => 'widget', '--reveal' => true, '--json' => true]);
    $envPayload = json_decode(Artisan::output(), true);

    expect($envPayload)->toHaveKeys(['success', 'exists', 'instance', 'namespace', 'vaulted', 'items', 'settings'])
        ->and($envPayload['settings'][0]['value'])->toBe('turbo')
        ->and($envPayload['settings'][0]['overridden'])->toBeTrue();

    // tool:pause & tool:resume scale data-app Deployment cleanly
    $this->artisan('tool:pause local --domain=widget.example.com')
        ->assertExitCode(0);

    $this->artisan('tool:resume local --domain=widget.example.com')
        ->assertExitCode(0);

    // tool:remove forwards data-app slug cleanly to app:remove
    $this->artisan('tool:remove local --tool=widget --force --no-interaction')
        ->assertExitCode(0);

    expect($fake->has(new ResourceRef('Deployment', 'widget-widget-example-com', 'larakube-widget')))->toBeFalse()
        ->and(ToolRegistry::on('kubectl')->hasSlug('widget', 'widget-example-com'))->toBeFalse();
});
