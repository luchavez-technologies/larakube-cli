<?php

use App\Apps\AppLifecycleManager;
use App\Services\Kubectl;
use App\Traits\DeploysMonitoringExporters;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;

function monitoringExporters(): object
{
    return new class
    {
        use DeploysMonitoringExporters;

        public function active(string $kubectl = 'kubectl'): bool
        {
            return $this->isMonitoringActive($kubectl);
        }
    };
}

function monitoringExportersSpecYaml(): string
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
components:
  - name: grafana
    resources:
      requests: { cpu: 50m, memory: 128Mi }
  - name: prometheus
    resources:
      requests: { cpu: 150m, memory: 512Mi }
provides:
  monitoring: {}
manifests:
  - file: manifests/grafana.yaml
YAML;
}

function monitoringExportersRegistry(string $instance = 'monitor-example-com'): string
{
    return base64_encode((string) json_encode([[
        'tool' => 'grafana',
        'instance' => $instance,
        'host' => 'monitor.example.com',
        'namespace' => 'larakube-shared',
        'spec_configmap' => "grafana-app-spec-{$instance}",
    ]]));
}

test('isMonitoringActive finds an installed monitoring data app\'s Prometheus Deployment', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: monitoringExportersRegistry()),
        '*get configmap/grafana-app-spec-monitor-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => monitoringExportersSpecYaml()]])),
        '*get deployment prometheus-monitor-example-com *' => Process::result(output: 'deployment.apps/prometheus-monitor-example-com'),
        '*' => Process::result(output: ''),
    ]);

    expect(monitoringExporters()->active())->toBeTrue();
});

test('isMonitoringActive is false when the registered instance\'s Prometheus is gone', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: monitoringExportersRegistry()),
        '*get configmap/grafana-app-spec-monitor-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => monitoringExportersSpecYaml()]])),
        '*' => Process::result(output: ''),
    ]);

    expect(monitoringExporters()->active())->toBeFalse();
});

test('isMonitoringActive is false when no monitoring app is registered', function (): void {
    Process::fake(['*' => Process::result(output: '')]);

    expect(monitoringExporters()->active())->toBeFalse();
});

test('isMonitoringActive scopes to the given kubectl prefix', function (): void {
    Process::fake([
        'kubectl --context=do-sfo3 get secret larakube-tools-registry*' => Process::result(output: monitoringExportersRegistry()),
        'kubectl --context=do-sfo3 get configmap/grafana-app-spec-monitor-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => monitoringExportersSpecYaml()]])),
        'kubectl --context=do-sfo3 get deployment prometheus-monitor-example-com *' => Process::result(output: 'deployment.apps/x'),
        '*' => Process::result(output: ''),
    ]);

    expect(monitoringExporters()->active('kubectl --context=do-sfo3'))->toBeTrue();
});

test('wireSmtp maps host_port to host:port when declared by a package like Grafana', function (): void {
    Process::fake([
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(output: ''),
    ]);

    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Grafana
slug: grafana
version: 10.4.2
category: monitoring
description: Metrics
namespace: larakube-shared
images:
  grafana:
    repository: grafana/grafana
    tag: 10.4.2
components:
  - name: grafana
    resources:
      requests: { cpu: 50m, memory: 128Mi }
wiring:
  smtp:
    mode: env
    static:
      GF_SMTP_ENABLED: "true"
    vars:
      host_port: GF_SMTP_HOST
      user: GF_SMTP_USER
      password: GF_SMTP_PASSWORD
      from: GF_SMTP_FROM_ADDRESS
manifests:
  - file: manifests/grafana.yaml
YAML);

    $result = app(AppLifecycleManager::class)->wireSmtp(
        Kubectl::fromPrefix('kubectl'),
        $spec,
        'monitor',
        'larakube-shared',
        ['host' => 'stalwart-mail.larakube-shared.svc.cluster.local', 'port' => '587', 'user' => 'noreply@example.com', 'password' => 'pw', 'from' => 'noreply@example.com'],
        restart: false,
    );

    expect($result['data']['GF_SMTP_HOST'])->toBe('stalwart-mail.larakube-shared.svc.cluster.local:587')
        ->and($result['data']['GF_SMTP_ENABLED'])->toBe('true');
});
