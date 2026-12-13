<?php

use App\Data\WorkloadResourceProfile;
use App\Services\K8s\ManifestResourceParser;

function netbirdRenderedManifest(): string
{
    return implode("\n---\n", (new App\Services\K8s\ToolFootprint)->renderManifests(App\Enums\ClusterTool::NETBIRD));
}

/** @return list<WorkloadResourceProfile> */
function parseManifest(string $rendered): array
{
    return (new ManifestResourceParser)->parse($rendered);
}

test('cpu quantity parsing handles millicores and bare cores', function (): void {
    expect(ManifestResourceParser::cpuQuantityToMillicores('500m'))->toBe(500)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('1'))->toBe(1000)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('0.5'))->toBe(500)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('2'))->toBe(2000)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('garbage'))->toBeNull();
});

test('cpu quantity parsing reads the metrics API nano/microcores, rounding up', function (): void {
    expect(ManifestResourceParser::cpuQuantityToMillicores('123456789n'))->toBe(124)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('2000000n'))->toBe(2)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('1n'))->toBe(1)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('0n'))->toBe(0)
        ->and(ManifestResourceParser::cpuQuantityToMillicores('250500u'))->toBe(251);
});

test('memory quantity parsing handles binary and decimal suffixes, distinct from cpu', function (): void {
    // The same "m" suffix means something totally different for memory than
    // for CPU — "128m" as memory is nonsensical and must not silently parse.
    expect(ManifestResourceParser::memoryQuantityToBytes('512Mi'))->toBe(512 * 1024 ** 2)
        ->and(ManifestResourceParser::memoryQuantityToBytes('1Gi'))->toBe(1024 ** 3)
        ->and(ManifestResourceParser::memoryQuantityToBytes('1G'))->toBe(1000 ** 3)
        // Nodes report allocatable memory in Ki; decimal kilo is a lowercase k.
        ->and(ManifestResourceParser::memoryQuantityToBytes('8131764Ki'))->toBe(8131764 * 1024)
        ->and(ManifestResourceParser::memoryQuantityToBytes('128k'))->toBe(128 * 1000)
        ->and(ManifestResourceParser::memoryQuantityToBytes('128ki'))->toBeNull()
        ->and(ManifestResourceParser::memoryQuantityToBytes('1Ti'))->toBe(1024 ** 4)
        ->and(ManifestResourceParser::memoryQuantityToBytes('garbage'))->toBeNull();
});

test('netbird stack parses declared resources across both Deployment and DaemonSet components', function (): void {
    $profiles = parseManifest(netbirdRenderedManifest());

    $byContainer = [];
    foreach ($profiles as $profile) {
        foreach ($profile->containers as $container) {
            $byContainer[$container->name] = [$profile, $container];
        }
    }

    foreach (['management', 'dashboard', 'signal', 'relay', 'client'] as $name) {
        expect($byContainer)->toHaveKey($name);
        [, $container] = $byContainer[$name];
        expect($container->declared)->toBeTrue()
            ->and($container->requestsCpuMillicores)->not->toBeNull()
            ->and($container->requestsMemoryBytes)->not->toBeNull();
    }

    [$clientWorkload] = $byContainer['client'];
    expect($clientWorkload->kind)->toBe('Deployment')
        ->and($clientWorkload->replicas)->toBe(1);
});

test('DaemonSet workloads default to 1 replica per live node for capacity calculation', function (): void {
    $profiles = parseManifest(<<<'YAML'
apiVersion: apps/v1
kind: DaemonSet
metadata:
  name: node-agent
  namespace: larakube-shared
spec:
  template:
    spec:
      containers:
        - name: agent
          image: example/agent:1.0
          resources:
            requests:
              cpu: 50m
              memory: 64Mi
YAML);

    expect($profiles)->toHaveCount(1)
        ->and($profiles[0]->kind)->toBe('DaemonSet')
        ->and($profiles[0]->replicas)->toBe(1);
});

test('an undeclared container falls back to the floor instead of counting as zero demand', function (): void {
    $rendered = <<<'YAML'
    apiVersion: apps/v1
    kind: Deployment
    metadata:
      name: example
      namespace: larakube-shared
    spec:
      replicas: 2
      template:
        spec:
          containers:
            - name: app
              image: example:1.0
    YAML;

    $profiles = parseManifest($rendered);

    expect($profiles)->toHaveCount(1);

    $profile = $profiles[0];
    expect($profile->kind)->toBe('Deployment')
        ->and($profile->replicas)->toBe(2)
        ->and($profile->containers[0]->declared)->toBeFalse()
        ->and($profile->containers[0]->requestsCpuMillicores)->toBeNull()
        ->and($profile->requestsCpuMillicoresPerReplica(undeclaredFloorMillicores: 50))->toBe(50)
        ->and($profile->requestsMemoryBytesPerReplica(undeclaredFloorBytes: 67108864))->toBe(67108864);
});

test('ignores non-workload documents and initContainers', function (): void {
    $rendered = <<<'YAML'
    apiVersion: v1
    kind: Service
    metadata:
      name: example
      namespace: larakube-shared
    spec:
      selector:
        app: example
    ---
    apiVersion: apps/v1
    kind: Deployment
    metadata:
      name: example
      namespace: larakube-shared
    spec:
      replicas: 1
      template:
        spec:
          initContainers:
            - name: migrate
              image: example:1.0
          containers:
            - name: app
              image: example:1.0
              resources:
                requests:
                  cpu: 50m
                  memory: 64Mi
    YAML;

    $profiles = parseManifest($rendered);

    expect($profiles)->toHaveCount(1)
        ->and($profiles[0]->kind)->toBe('Deployment')
        ->and($profiles[0]->containers)->toHaveCount(1)
        ->and($profiles[0]->containers[0]->name)->toBe('app');
});
