<?php

use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function writePortsApp(string $yaml, ?string $manifest = null): AppSpec
{
    $temp = TemporaryDirectory::make()->deleteWhenDestroyed();
    static $pool = [];
    $pool[] = $temp;
    $dir = $temp->path();
    mkdir("{$dir}/manifests", 0755, true);
    file_put_contents("{$dir}/app.yaml", $yaml);
    file_put_contents("{$dir}/manifests/app.yaml", $manifest ?? <<<'YAML'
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
        - name: media
          image: ${image:app}
          ports:
            - containerPort: 7880
              name: http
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
spec:
  selector:
    app: ${name}
  ports:
    - name: http
      port: 80
      targetPort: 7880
YAML);

    return AppSpec::fromDirectory($dir);
}

test('render injects hostPort and ClusterIP service on VPS, expanding port ranges', function (): void {
    $spec = writePortsApp(<<<'YAML'
schema: 1
name: Meet SFU
slug: meet-sfu
version: 1.0.0
category: communication
description: Test media server
vps_only: true
images:
  app:
    repository: livekit/livekit-server
    tag: v1.13.5
components:
  - name: media
    resources:
      requests:
        cpu: 100m
        memory: 128Mi
ports:
  - name: rtc-tcp
    protocol: tcp
    port: 7881
    component: media
  - name: rtc-udp
    protocol: udp
    port: 7882
    component: media
  - name: relay
    protocol: udp
    range: "49160-49162"
    component: media
manifests:
  - file: manifests/app.yaml
YAML);

    $rendered = app(ManifestRenderer::class)->render($spec, new RenderContext(
        host: 'meet.example.com',
        instance: 'meet-example-com',
        environment: 'production',
        clusterType: 'vps',
    ));

    $deployment = collect($rendered->documents)->firstWhere('kind', 'Deployment');
    $ports = $deployment['spec']['template']['spec']['containers'][0]['ports'];

    expect(collect($ports)->pluck('hostPort', 'name')->all())->toBe([
        'http' => null,
        'rtc-tcp' => 7881,
        'rtc-udp' => 7882,
        'relay-49160' => 49160,
        'relay-49161' => 49161,
        'relay-49162' => 49162,
    ]);

    $portService = collect($rendered->documents)->first(fn (array $doc): bool => ($doc['kind'] ?? '') === 'Service'
        && ($doc['metadata']['name'] ?? '') === 'media-ports-meet-example-com');

    expect($portService)->not->toBeNull()
        ->and($portService['spec']['type'])->toBe('ClusterIP')
        ->and($portService['spec']['ports'])->toHaveCount(5);
});

test('render creates provider-tuned LoadBalancer service on managed clusters with no hostPort', function (
    string $provider,
    array $expectedAnnotations,
    ?string $expectedClass,
): void {
    $spec = writePortsApp(<<<'YAML'
schema: 1
name: Relay
slug: relay
version: 1.0.0
category: communication
description: Test relay
images:
  app:
    repository: example/relay
    tag: 1.0.0
components:
  - name: media
    resources:
      requests:
        cpu: 50m
        memory: 64Mi
ports:
  - name: turn-tcp
    protocol: tcp
    port: 3478
    component: media
    preserve_client_ip: true
  - name: turn-udp
    protocol: udp
    port: 3478
    component: media
    preserve_client_ip: true
manifests:
  - file: manifests/app.yaml
YAML);

    $rendered = app(ManifestRenderer::class)->render($spec, new RenderContext(
        host: 'relay.example.com',
        instance: 'relay-example-com',
        environment: 'production',
        clusterType: 'managed',
        cloudProvider: $provider,
    ));

    $deployment = collect($rendered->documents)->firstWhere('kind', 'Deployment');
    $ports = $deployment['spec']['template']['spec']['containers'][0]['ports'];

    expect(array_filter(array_column($ports, 'hostPort')))->toBeEmpty();

    $portService = collect($rendered->documents)->first(fn (array $doc): bool => ($doc['kind'] ?? '') === 'Service'
        && ($doc['metadata']['name'] ?? '') === 'media-ports-relay-example-com');

    expect($portService['spec']['type'])->toBe('LoadBalancer')
        ->and($portService['spec']['externalTrafficPolicy'])->toBe('Local')
        ->and($portService['metadata']['annotations'] ?? [])->toBe($expectedAnnotations)
        ->and($portService['spec']['loadBalancerClass'] ?? null)->toBe($expectedClass);
})->with([
    'eks' => [
        'eks',
        [
            'service.beta.kubernetes.io/aws-load-balancer-type' => 'nlb',
            'service.beta.kubernetes.io/aws-load-balancer-enable-tcp-udp-listener' => 'true',
        ],
        null,
    ],
    'gke' => [
        'gke',
        [],
        'networking.gke.io/l4-regional-external',
    ],
    'doks' => [
        'doks',
        ['service.beta.kubernetes.io/do-loadbalancer-healthcheck-protocol' => 'tcp'],
        null,
    ],
    'aks' => [
        'aks',
        [],
        null,
    ],
]);

test('render refuses vps_only or port-range packages on managed clusters', function (): void {
    $spec = writePortsApp(<<<'YAML'
schema: 1
name: Media
slug: media
version: 1.0.0
category: communication
description: Range app
vps_only: true
images:
  app:
    repository: example/media
    tag: 1.0.0
components:
  - name: media
    resources:
      requests:
        cpu: 50m
        memory: 64Mi
ports:
  - name: rtp
    protocol: udp
    range: "49160-49165"
    component: media
manifests:
  - file: manifests/app.yaml
YAML);

    app(ManifestRenderer::class)->render($spec, new RenderContext(
        host: 'media.example.com',
        instance: 'media-example-com',
        environment: 'production',
        clusterType: 'managed',
        cloudProvider: 'eks',
    ));
})->throws(InvalidArgumentException::class, 'requires a VPS server');
