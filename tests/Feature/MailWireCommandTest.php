<?php

use App\Http\Integrations\Zitadel\Requests\ActivateEmailProviderRequest;
use App\Http\Integrations\Zitadel\Requests\CreateSmtpProviderRequest;
use App\Http\Integrations\Zitadel\Requests\SearchEmailProvidersRequest;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

// Zitadel is an installed sign-on app: its spec ConfigMap answers before any other fake.
beforeEach(function (): void {
    fakeSsoSpec();
});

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
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('pat-token')),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
    ]);

    $this->artisan('mail:wire local --tool=zitadel')
        ->expectsOutputToContain('Wired to Stalwart: Zitadel');

    // The sign-on app is a store package with no `wiring.smtp`: it is wired through its own API,
    // at its registered host, with the token from its credentials Secret.
    Saloon::assertSent(fn ($request) => $request instanceof CreateSmtpProviderRequest
        && $request->body()->get('user') === 'noreply@luchtech.dev'
        && $request->body()->get('senderName') === 'Zitadel');
    Saloon::assertSent(fn ($request) => $request instanceof ActivateEmailProviderRequest);
    Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'zitadel-smtp'));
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

test('mail:wire --domain for a host the app is not installed at says so and wires nothing', function (): void {
    Process::fake(mailWireRegistryFakes([ssoRegistryRow()]));
    Saloon::fake([]);

    $this->artisan('mail:wire production --tool=zitadel --domain=typo.example.com')
        ->expectsOutputToContain("No installed instance of 'zitadel' matches 'typo.example.com'");

    Saloon::assertNothingSent();
});

test('mail:wire for an app that is not installed says no app has that name', function (): void {
    Process::fake(mailWireRegistryFakes([]));

    $this->artisan('mail:wire production --tool=zitadel --domain=sso.example.com')
        ->expectsOutputToContain("Unknown tool 'zitadel': no built-in tool or installed app has that name.");
});
