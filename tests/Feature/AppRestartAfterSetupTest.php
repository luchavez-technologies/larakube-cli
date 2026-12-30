<?php

use App\Apps\AppLifecycleManager;
use App\Apps\RenderContext;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/** Installs an app with one setup step, and returns the `rollout` calls the install made. */
function installWithSetupStep(string $restart): array
{
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $directory = TemporaryDirectory::make();
    file_put_contents($directory->path('app/app.yaml'), <<<YAML
schema: 1
name: Mailer
slug: mailer
version: 1.0.0
category: communication
description: Mail
namespace: larakube-shared
images:
  mailer:
    repository: example/mailer
    tag: 1.0.0
components:
  - name: mailer
    resources:
      requests: { cpu: 10m, memory: 64Mi }
hosts:
  - prefix: mail
    port: 8080
    paths: ["/"]
secrets:
  - name: admin-password
    kind: password
setup:
  - name: point-at-storage
    method: POST
    path: /settings
    auth:
      scheme: basic
      username: admin
      secret_key: admin-password
    {$restart}
    skip_when:
      method: GET
      path: /settings
      status: 204
manifests:
  - file: manifests/shared.yaml
YAML);
    file_put_contents($directory->path('app/manifests/shared.yaml'), <<<'YAML'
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
        ${labels_yaml}
    spec:
      containers:
        - name: mailer
          image: ${image:mailer}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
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
    - port: 8080
YAML);

    (new AppLifecycleManager)->install(
        Kubectl::forContext('larakube-cloud-installer'),
        AppSpec::fromDirectory($directory->path('app')),
        new RenderContext(host: 'mail.example.com', instance: 'mail-example-com', environment: 'production'),
        requireDigests: false,
    );
    $directory->delete();

    return array_values(array_filter(
        array_map(fn (mixed $call): string => is_array($call) ? implode(' ', array_map(strval(...), $call)) : (string) $call, $fake->calls()),
        fn (string $call): bool => str_contains($call, 'rollout restart'),
    ));
}

test('an app is restarted after its setup steps when one of them sets something read only at start', function (): void {
    expect(installWithSetupStep('restart: true'))->toHaveCount(1)
        ->and(installWithSetupStep('restart: true')[0])->toContain('deployment/mailer-mail-example-com');
});

test('an app whose setup steps take effect live is not restarted', function (): void {
    expect(installWithSetupStep('port: 8080'))->toBeEmpty();
});
