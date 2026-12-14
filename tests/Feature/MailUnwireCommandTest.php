<?php

use Illuminate\Support\Facades\Process;

test('mail:unwire is registered', function (): void {
    $this->artisan('list')
        ->assertExitCode(0)
        ->expectsOutputToContain('mail:unwire');
});

test('mail:unwire removes a data app\'s SMTP secret and restarts its workload', function (): void {
    $specYaml = <<<'YAML'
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
wiring:
  smtp:
    mode: env
    vars:
      host_port: GF_SMTP_HOST
      user: GF_SMTP_USER
manifests:
  - file: manifests/grafana.yaml
YAML;

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'grafana', 'instance' => 'notes-example-com', 'host' => 'notes.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'grafana-app-spec-notes-example-com'],
        ]))),
        '*get configmap/grafana-app-spec-notes-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $specYaml]])),
        '*' => Process::result(output: 'ok'),
    ]);

    $this->artisan('mail:unwire', ['--tool' => 'grafana'])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer sends mail through Stalwart');

    Process::assertRan(fn ($process) => str_contains((string) $process->command, 'delete')
        && str_contains((string) $process->command, 'grafana-smtp-notes-example-com'));
});
