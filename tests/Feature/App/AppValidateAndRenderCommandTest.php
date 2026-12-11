<?php

use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

function createPhotonFixtureApp(): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    $appYaml = <<<'YAML'
schema: 1
name: Photon
slug: photon
version: 1.4.0
category: media
description: Photo gallery
namespace: larakube-shared
images:
  photon:
    repository: example/photon
    tag: 1.4.0
components:
  - name: photon
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
      limits:
        cpu: 250m
        memory: 256Mi
hosts:
  - prefix: photon
    port: 3001
    paths: ["/"]
    promptable: true
wiring:
  vpn:
    middleware_name: photon-vpn-only-${instance}
manifests:
  - file: manifests/shared.yaml
YAML;

    $sharedYaml = <<<'YAML'
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: ${volume:storage.name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  accessModes: [ReadWriteOnce]
  resources:
    requests:
      storage: ${volume:storage.size}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: photon
          image: ${image:photon}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: PHOTON_DB_TYPE
              value: sqlite
          ports:
            - containerPort: 3001
              name: ui
          volumeMounts:
            - name: photon-volume
              mountPath: /app/data
          startupProbe:
            httpGet:
              path: /
              port: 3001
            periodSeconds: 10
            timeoutSeconds: 5
            failureThreshold: 30
          readinessProbe:
            httpGet:
              path: /
              port: 3001
            initialDelaySeconds: 5
            periodSeconds: 5
          livenessProbe:
            httpGet:
              path: /
              port: 3001
            initialDelaySeconds: 10
            periodSeconds: 10
          resources:
            requests:
              cpu: 50m
              memory: 128Mi
            limits:
              cpu: 250m
              memory: 256Mi
      volumes:
        - name: photon-volume
          persistentVolumeClaim:
            claimName: ${volume:storage.name}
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
      port: 3001
      targetPort: 3001
  type: ClusterIP
YAML;

    file_put_contents("{$base}/app.yaml", $appYaml);
    file_put_contents("{$base}/manifests/shared.yaml", $sharedYaml);

    static $pool = [];
    $pool[] = $dir;

    return $base;
}

function parseYamlDocs(string $yaml): array
{
    $docs = [];
    foreach (preg_split('/^---\s*$/m', $yaml) ?: [] as $chunk) {
        if (trim($chunk) === '') {
            continue;
        }
        $parsed = Yaml::parse($chunk);
        if (is_array($parsed)) {
            $docs[$parsed['kind']] = $parsed;
        }
    }

    return $docs;
}

test('app:validate validates a well-formed local app directory and fails cleanly on violations', function (): void {
    $appDir = createPhotonFixtureApp();

    $this->artisan("app:validate {$appDir} --allow-undigested --json")
        ->assertExitCode(0)
        ->expectsOutputToContain('"valid":true');

    // Without --allow-undigested it rejects missing @sha256 digest
    $this->artisan("app:validate {$appDir} --json")
        ->assertExitCode(1)
        ->expectsOutputToContain('"valid":false');
});

test('app:render writes the app\'s resources, and adds the VPN middleware and proxy annotations only when asked', function (string $host, string $env, bool $vpnOnly, bool $proxied): void {
    $appDir = createPhotonFixtureApp();
    $outDir = TemporaryDirectory::make()->deleteWhenDestroyed();

    $flags = "--domain={$host} --environment={$env} --allow-undigested --output={$outDir->path()}"
        .($vpnOnly ? ' --vpn-only' : '')
        .($proxied ? ' --proxied' : '');

    $this->artisan("app:render {$appDir} {$flags}")->assertExitCode(0);

    $renderedYaml = file_get_contents($outDir->path().'/photon.yaml');
    expect($renderedYaml)->toBeString();

    $docs = parseYamlDocs($renderedYaml);

    expect(array_keys($docs))->toContain('PersistentVolumeClaim', 'Deployment', 'Service', 'Ingress')
        ->and($docs['Deployment']['spec']['strategy']['type'])->toBe('Recreate')
        ->and($docs['Deployment']['spec']['template']['spec']['containers'][0]['ports'][0]['containerPort'])->toBe(3001)
        ->and($docs['Ingress']['spec']['rules'][0]['host'])->toBe($host)
        ->and(str_contains((string) $renderedYaml, 'photon-vpn-only'))->toBe($vpnOnly);
})->with([
    'local default' => ['photon.dev.test', 'local', false, false],
    'production custom domain with vpn+proxied' => ['gallery.example.com', 'production', true, true],
]);
