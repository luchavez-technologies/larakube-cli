<?php

use App\Data\ConfigData;
use App\Traits\InteractsWithMonitoring;
use Illuminate\Support\Facades\Process;

function monitoringReader(): object
{
    return new class
    {
        use InteractsWithMonitoring;

        public function access(string $env, ?ConfigData $config, ?string $context = null): ?array
        {
            return $this->monitoringAccess($env, $config, $context);
        }
    };
}

function monitoringSpecYaml(): string
{
    return <<<'YAML'
schema: 1
name: Grafana
slug: grafana
version: 10.4.2
category: monitoring
description: Metrics and dashboards
namespace: larakube-shared
images:
  grafana:
    repository: grafana/grafana
    tag: 10.4.2
secrets:
  - name: admin-password
    kind: password
    length: 24
components:
  - name: grafana
    resources:
      requests: { cpu: 50m, memory: 128Mi }
provides:
  monitoring: {}
manifests:
  - file: manifests/grafana.yaml
YAML;
}

test('monitoringAccess is null when no monitoring data app is installed', function (): void {
    Process::fake(['*' => Process::result(output: '')]);
    expect(monitoringReader()->access('local', null))->toBeNull();
});

test('monitoringAccess returns host, password, Prometheus, and Loki URLs when a monitoring data app is installed', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([[
            'tool' => 'grafana',
            'instance' => 'monitor',
            'host' => 'grafana.example.com',
            'namespace' => 'larakube-shared',
            'spec_configmap' => 'grafana-app-spec-monitor',
        ]]))),
        '*get configmap/grafana-app-spec-monitor*' => Process::result(output: json_encode(['data' => ['spec.yaml' => monitoringSpecYaml()]])),
        '*get secret*grafana-credentials-monitor*{.data.admin-password}*' => Process::result(output: base64_encode('s3cr3t')),
        '*' => Process::result(output: ''),
    ]);

    $access = monitoringReader()->access('local', null);

    expect($access)->not->toBeNull()
        ->and($access['host'])->toBe('grafana.example.com')
        ->and($access['password'])->toBe('s3cr3t')
        ->and($access['prometheus'])->toBe('prometheus-monitor.larakube-shared.svc.cluster.local:9090')
        ->and($access['loki'])->toBe('loki-monitor.larakube-shared.svc.cluster.local:3100');
});
