<?php

use App\Apps\RegistryLogin;
use App\Data\ResourceRef;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

function registryLoginApp(?string $appVersion = null): string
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

function registryLoginCluster(): FakeKubectl
{
    Process::fake(['*config current-context*' => Process::result(output: "docker-desktop\n")]);

    return FakeKubectl::install();
}

const REGISTRY_LOGIN_FLAGS = '--domain=widget.example.com --allow-undigested --no-interaction';

function registryLoginFile(array $login): string
{
    $path = TemporaryDirectory::make()->path('registry.json');
    file_put_contents($path, json_encode($login));

    return $path;
}

function registryLoginAuths(FakeKubectl $fake, string $namespace = 'larakube-widget'): array
{
    return json_decode((string) $fake->secretValue($namespace, RegistryLogin::SECRET, '.dockerconfigjson'), true)['auths'];
}

test('app:install saves the registry sign-in in the namespace and its default ServiceAccount pulls with it', function (): void {
    $fake = registryLoginCluster();
    FakeToolRegistry::install();
    $file = registryLoginFile(['registry' => 'ghcr.io/example', 'username' => 'someone', 'password' => 'a-token']);

    $this->artisan('app:install local --path='.registryLoginApp()." --registry-login-file={$file} ".REGISTRY_LOGIN_FLAGS)->assertExitCode(0);

    expect(registryLoginAuths($fake)['ghcr.io/example'])->toMatchArray(['username' => 'someone', 'password' => 'a-token', 'auth' => base64_encode('someone:a-token')])
        ->and($fake->object(new ResourceRef('Secret', RegistryLogin::SECRET, 'larakube-widget'))['type'])->toBe('kubernetes.io/dockerconfigjson')
        ->and($fake->object(new ResourceRef('ServiceAccount', 'default', 'larakube-widget'))['imagePullSecrets'])->toBe([['name' => RegistryLogin::SECRET]]);
});

test('a second sign-in is saved beside the first, and the ServiceAccount is not listed twice', function (): void {
    $fake = registryLoginCluster();
    FakeToolRegistry::install();
    $install = fn (array $login) => $this->artisan('app:install local --path='.registryLoginApp().' --registry-login-file='.registryLoginFile($login).' '.REGISTRY_LOGIN_FLAGS)->assertExitCode(0);

    $install(['registry' => 'ghcr.io/example', 'username' => 'someone', 'password' => 'old']);
    $install(['registry' => 'ghcr.io/other', 'username' => 'other', 'password' => 'theirs']);
    $install(['registry' => 'ghcr.io/example', 'username' => 'someone', 'password' => 'new']);

    expect(registryLoginAuths($fake))->toHaveKeys(['ghcr.io/example', 'ghcr.io/other'])
        ->and(registryLoginAuths($fake)['ghcr.io/example']['password'])->toBe('new')
        ->and($fake->object(new ResourceRef('ServiceAccount', 'default', 'larakube-widget'))['imagePullSecrets'])->toHaveCount(1);
});

test('a sign-in file with a missing field stops the install before anything is applied', function (): void {
    $fake = registryLoginCluster();
    FakeToolRegistry::install();
    $file = registryLoginFile(['registry' => 'ghcr.io/example', 'username' => 'someone']);

    $this->artisan('app:install local --path='.registryLoginApp()." --registry-login-file={$file} ".REGISTRY_LOGIN_FLAGS)
        ->expectsOutputToContain('has no password')
        ->assertExitCode(1);

    expect(array_filter($fake->calls(), fn (array $args): bool => ($args[0] ?? '') === 'apply'))->toBeEmpty();
});
