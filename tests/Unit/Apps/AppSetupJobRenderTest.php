<?php

use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

test('render emits setup ConfigMap and hardened http-step Job when setup steps are declared', function (): void {
    $temp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $temp->path();
    mkdir("{$dir}/manifests", 0755, true);

    file_put_contents("{$dir}/app.yaml", <<<'YAML'
schema: 1
name: Mailer
slug: mailer
version: 1.0.0
category: communication
description: Test API-configured app
secrets:
  - name: admin-password
    kind: password
hosts:
  - prefix: mail
    port: 8080
components:
  - name: mailer
    resources:
      requests:
        cpu: 100m
        memory: 128Mi
setup:
  - name: trust-reverse-proxy
    method: POST
    path: /jmap
    auth:
      scheme: basic
      username: admin
      secret_key: admin-password
    body:
      domain: ${host}
      methodCalls:
        - ["x:Http/set", { update: { singleton: { useXForwarded: true } } }, "c1"]
    skip_when:
      method: POST
      path: /jmap
      body:
        methodCalls:
          - ["x:Http/get", { ids: ["singleton"] }, "c0"]
      json_path: methodResponses.0.1.list.0.useXForwarded
      equals: true
manifests:
  - file: manifests/app.yaml
YAML);

    file_put_contents("{$dir}/manifests/app.yaml", <<<'YAML'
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
        - name: mailer
          image: ${image:app}
          ports:
            - containerPort: 8080
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML);

    // Note: add images block to make AppSpec valid when rendered cleanly
    $yaml = str_replace(
        "secrets:\n",
        "images:\n  app:\n    repository: example/mailer\n    tag: 1.0.0\nsecrets:\n",
        (string) file_get_contents("{$dir}/app.yaml"),
    );
    file_put_contents("{$dir}/app.yaml", $yaml);

    $spec = AppSpec::fromDirectory($dir);
    $rendered = app(ManifestRenderer::class)->render($spec, new RenderContext(
        host: 'mail.example.com',
        instance: 'mail-example-com',
        environment: 'production',
    ));

    $cm = collect($rendered->documents)->first(fn (array $doc): bool => ($doc['kind'] ?? '') === 'ConfigMap'
        && ($doc['metadata']['name'] ?? '') === 'mailer-setup-mail-example-com');
    $job = collect($rendered->documents)->first(fn (array $doc): bool => ($doc['kind'] ?? '') === 'Job'
        && ($doc['metadata']['name'] ?? '') === 'mailer-setup-mail-example-com');

    expect($cm)->not->toBeNull()
        ->and($job)->not->toBeNull();

    $steps = json_decode((string) ($cm['data']['steps.json'] ?? '[]'), true);
    expect($steps)->toHaveCount(1)
        ->and($steps[0]['name'])->toBe('trust-reverse-proxy')
        ->and($steps[0]['body']['domain'])->toBe('mail.example.com')
        ->and($steps[0]['auth'])->toBe([
            'scheme' => 'basic',
            'secret_env' => 'SETUP_SECRET_ADMIN_PASSWORD',
            'username' => 'admin',
        ])
        ->and($steps[0]['skip_when']['json_path'])->toBe('methodResponses.0.1.list.0.useXForwarded');

    $podSpec = $job['spec']['template']['spec'];
    $container = $podSpec['containers'][0];

    expect($podSpec['automountServiceAccountToken'])->toBeFalse()
        ->and($podSpec['securityContext']['runAsUser'])->toBe(65532)
        ->and($container['image'])->toBe(ManifestRenderer::HTTP_STEP_IMAGE)
        ->and($container['args'])->toBe([
            '--base-url=http://mailer-mail-example-com.larakube-mailer.svc.cluster.local:8080',
            '--steps=/steps/steps.json',
        ])
        ->and($container['env'])->toBe([[
            'name' => 'SETUP_SECRET_ADMIN_PASSWORD',
            'valueFrom' => [
                'secretKeyRef' => [
                    'name' => 'mailer-credentials-mail-example-com',
                    'key' => 'admin-password',
                ],
            ],
        ]]);
});
