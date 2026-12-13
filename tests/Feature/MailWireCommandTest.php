<?php

use App\Http\Integrations\Zitadel\Requests\ActivateEmailProviderRequest;
use App\Http\Integrations\Zitadel\Requests\CreateSmtpProviderRequest;
use App\Http\Integrations\Zitadel\Requests\SearchEmailProvidersRequest;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('mail:wire --forget clears the cached sender and exits (no Stalwart needed)', function (): void {
    Process::fake([
        '*delete secret stalwart-sender*' => Process::result(output: 'secret "stalwart-sender" deleted'),
    ]);

    $this->artisan('mail:wire --forget')
        ->assertExitCode(0)
        ->expectsOutputToContain('Cleared cached sender credentials');

    Process::assertRan(fn ($process) => str_contains($process->command, 'delete secret stalwart-sender'));
});

test('mail:wire --tool=zitadel configures Zitadel SMTP via API', function (): void {
    ssoRegistered();
    Saloon::fake([
        SearchEmailProvidersRequest::class => MockResponse::make(['result' => []]),
        CreateSmtpProviderRequest::class => MockResponse::make(['id' => 'smtp-123']),
        ActivateEmailProviderRequest::class => MockResponse::make([], 200),
    ]);

    Process::fake([
        '*get secret stalwart-sender*' => Process::result(output: base64_encode('noreply@luchtech.dev')),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('pat-token')),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
    ]);

    $this->artisan('mail:wire local --tool=zitadel')
        ->expectsOutputToContain('Wired to Stalwart: Zitadel (Identity Provider & SSO)');
});

test('mail:wire --domain targets that host\'s instance, even pasted as a URL', function (): void {
    $specYaml = <<<'YAML'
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
    vars:
      host_port: GF_SMTP_HOST
      user: GF_SMTP_USER
manifests:
  - file: manifests/grafana.yaml
YAML;

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ssoRegistryRow(),
            ['tool' => 'grafana', 'instance' => 'notes-example-com', 'host' => 'notes.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'grafana-app-spec-notes-example-com'],
        ]))),
        '*get configmap/grafana-app-spec-notes-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $specYaml]])),
        '*get secret stalwart-sender*' => Process::result(output: base64_encode('noreply@example.com')),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('mail:wire local --tool=grafana --domain=https://Notes.Example.com/')
        ->expectsOutputToContain('Wired to Stalwart');

    Process::assertRan(fn ($process) => ($secret = appliedSecret($process)) !== null
        && $secret['name'] === 'grafana-smtp-notes-example-com');
});

function mailWireRegistryFakes(array $rows): array
{
    return [
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode($rows))),
        '*get secret stalwart-sender*' => Process::result(output: base64_encode('noreply@example.com')),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(output: ''),
    ];
}

test('mail:wire --domain for a host with no instance names the hosts that have one', function (): void {
    Process::fake(mailWireRegistryFakes([
        ['tool' => 'matrix', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
    ]));

    $this->artisan('mail:wire production --tool=matrix --domain=typo.example.com')
        ->expectsOutputToContain('has no instance at typo.example.com')
        ->expectsOutputToContain('notes.example.com');
});

test('mail:wire for a tool with no instance at all says how to install it', function (): void {
    Process::fake(mailWireRegistryFakes([]));

    $this->artisan('mail:wire production --tool=matrix --domain=notes.example.com')
        ->expectsOutputToContain('is not installed. Run `larakube tool:init production --tool=matrix` first.');
});
