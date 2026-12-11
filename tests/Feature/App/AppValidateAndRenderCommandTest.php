<?php

use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

function createKumaFixtureApp(): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    $appYaml = <<<'YAML'
schema: 1
name: Uptime Kuma
slug: kuma
version: 2.5.12
category: uptime
description: Status Pages & Uptime Monitoring
namespace: larakube-shared
images:
  kuma:
    repository: louislam/uptime-kuma
    tag: 2.5.12
components:
  - name: kuma
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
      limits:
        cpu: 250m
        memory: 256Mi
hosts:
  - prefix: kuma
    port: 3001
    paths: ["/"]
    promptable: true
wiring:
  vpn:
    middleware_name: kuma-vpn-only-${instance}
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
        - name: uptime-kuma
          image: ${image:kuma}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: UPTIME_KUMA_DB_TYPE
              value: sqlite
          ports:
            - containerPort: 3001
              name: ui
          volumeMounts:
            - name: uptime-kuma-volume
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
        - name: uptime-kuma-volume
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
    $appDir = createKumaFixtureApp();

    $this->artisan("app:validate {$appDir} --allow-undigested --json")
        ->assertExitCode(0)
        ->expectsOutputToContain('"valid":true');

    // Without --allow-undigested it rejects missing @sha256 digest
    $this->artisan("app:validate {$appDir} --json")
        ->assertExitCode(1)
        ->expectsOutputToContain('"valid":false');
});

test('Golden Adoption Diff: Kuma app.yaml renders matching resources, immutable selectors, PVCs, Services, and Ingress vs Blade', function (string $host, string $env, bool $vpnOnly, bool $proxied): void {
    $appDir = createKumaFixtureApp();
    $outDir = TemporaryDirectory::make()->deleteWhenDestroyed();

    $flags = "--domain={$host} --environment={$env} --allow-undigested --output={$outDir->path()}"
        .($vpnOnly ? ' --vpn-only' : '')
        .($proxied ? ' --proxied' : '');

    $this->artisan("app:render {$appDir} {$flags}")->assertExitCode(0);

    $renderedYaml = file_get_contents($outDir->path().'/kuma.yaml');
    expect($renderedYaml)->toBeString();

    $names = ToolInstance::forHost(ClusterTool::KUMA, $host);
    $bladeYaml = view('k8s.kuma.shared', [
        'volumeSize' => fn (string $vol, string $default): string => $default,
        'host' => $host,
        'instance' => $names->instance,
        'isLocal' => $env === 'local',
        'proxied' => $proxied,
        'vpnOnly' => $vpnOnly,
    ])->render();

    $dataDocs = parseYamlDocs($renderedYaml);
    $bladeDocs = parseYamlDocs($bladeYaml);

    expect(array_keys($dataDocs))->toBe(array_keys($bladeDocs));

    foreach ($bladeDocs as $kind => $expected) {
        $actual = $dataDocs[$kind];
        expect($actual['metadata']['name'])->toBe($expected['metadata']['name'])
            ->and($actual['metadata']['namespace'])->toBe($expected['metadata']['namespace'])
            ->and($actual['metadata']['labels'])->toBe($expected['metadata']['labels']);
    }

    // Immutable & critical adoption assertions
    expect($dataDocs['PersistentVolumeClaim']['spec'])->toBe($bladeDocs['PersistentVolumeClaim']['spec'])
        ->and($dataDocs['Deployment']['spec']['selector'])->toBe($bladeDocs['Deployment']['spec']['selector'])
        ->and($dataDocs['Deployment']['spec']['strategy'])->toBe($bladeDocs['Deployment']['spec']['strategy'])
        ->and($dataDocs['Deployment']['spec']['template']['spec']['containers'][0]['image'])
        ->toBe($bladeDocs['Deployment']['spec']['template']['spec']['containers'][0]['image'])
        ->and($dataDocs['Deployment']['spec']['template']['spec']['containers'][0]['ports'])
        ->toBe($bladeDocs['Deployment']['spec']['template']['spec']['containers'][0]['ports'])
        ->and($dataDocs['Deployment']['spec']['template']['spec']['volumes'])
        ->toBe($bladeDocs['Deployment']['spec']['template']['spec']['volumes'])
        ->and($dataDocs['Service']['spec'])->toBe($bladeDocs['Service']['spec'])
        ->and($dataDocs['Ingress']['spec'])->toBe($bladeDocs['Ingress']['spec'])
        ->and($dataDocs['Ingress']['metadata']['annotations'])->toBe($bladeDocs['Ingress']['metadata']['annotations']);
})->with([
    'local default' => ['kuma.dev.test', 'local', false, false],
    'production custom domain with vpn+proxied' => ['status.example.com', 'production', true, true],
]);
