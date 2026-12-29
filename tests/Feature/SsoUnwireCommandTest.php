<?php

use App\Http\Integrations\Netbird\Requests\DeleteIdentityProviderRequest;
use App\Http\Integrations\Netbird\Requests\ListIdentityProvidersRequest;
use App\Http\Integrations\Zitadel\Requests\DeleteProjectAppRequest;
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

test('sso:unwire is registered', function (): void {
    ssoRegistered();
    $this->artisan('list')
        ->assertExitCode(0)
        ->expectsOutputToContain('sso:unwire');
});

function ssoUnwireGrafanaSpecYaml(): string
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
wiring:
  oidc:
    redirect_path: /login/generic_oauth
    rbac_roles:
      grafana-user: Viewer
manifests:
  - file: manifests/grafana.yaml
YAML;
}

test('sso:unwire --domain= targets a specific instance instead of always the default', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'grafana', 'instance' => 'docs-example-com', 'host' => 'docs.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'grafana-app-spec-docs-example-com'],
            ['tool' => 'grafana', 'instance' => 'other-example-com', 'host' => 'other.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'grafana-app-spec-other-example-com'],
        ]))),
        '*get configmap/grafana-app-spec-docs-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => ssoUnwireGrafanaSpecYaml()]])),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*delete*' => Process::result(output: 'deleted'),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([DeleteProjectAppRequest::class => MockResponse::make([], 200)]);

    $this->artisan('sso:unwire', ['--tool' => 'grafana', '--domain' => 'docs.example.com', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer signs in through Zitadel');

    Process::assertRan(fn ($process) => str_contains($process->command, 'grafana-oidc-docs-example-com'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'grafana-sso-docs-example-com'));
});

test('sso:unwire deletes the Zitadel app and data-app OIDC secret', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'grafana', 'instance' => 'grafana-dev-test', 'host' => 'grafana.dev.test', 'namespace' => 'larakube-shared', 'spec_configmap' => 'grafana-app-spec-grafana-dev-test'],
        ]))),
        '*get configmap/grafana-app-spec-grafana-dev-test*' => Process::result(output: json_encode(['data' => ['spec.yaml' => ssoUnwireGrafanaSpecYaml()]])),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*grafana-sso*project-id*' => Process::result(output: base64_encode('proj-1')),
        '*grafana-sso*app-id*' => Process::result(output: base64_encode('app-1')),
        '*delete*' => Process::result(output: 'deleted'),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([DeleteProjectAppRequest::class => MockResponse::make([], 200)]);

    $this->artisan('sso:unwire', ['--tool' => 'grafana'])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer signs in through Zitadel');
});

function ssoUnwireNetbirdSpecYaml(): string
{
    return <<<'YAML'
schema: 1
name: NetBird
slug: netbird
version: 0.36.0
category: networking
description: Zero-Trust VPN
namespace: larakube-shared
images:
  netbird:
    repository: netbirdio/management
    tag: 0.36.0
components:
  - name: netbird
    resources:
      requests: { cpu: 50m, memory: 128Mi }
provides:
  vpn: {}
wiring:
  oidc:
    redirect_path: /oauth2/callback
    post_logout_redirect_paths:
      - /oauth2/logout/callback
    rbac_roles:
      netbird-user: Can join the VPN via SSO
manifests:
  - file: manifests/netbird.yaml
YAML;
}

test('sso:unwire deregisters NetBird\'s Zitadel identity provider via its own REST API', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'netbird', 'source' => 'data', 'instance' => 'vpn-example-com', 'host' => 'vpn.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'netbird-app-spec-vpn-example-com'],
        ]))),
        '*get configmap/netbird-app-spec-vpn-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => ssoUnwireNetbirdSpecYaml()]])),
        '*get deployment netbird*' => Process::result(output: 'netbird-vpn-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*netbird-sso-vpn-example-com*project-id*' => Process::result(output: base64_encode('proj-1')),
        '*netbird-sso-vpn-example-com*app-id*' => Process::result(output: base64_encode('app-vpn')),
        '*delete*' => Process::result(output: 'deleted'),
        '*netbird-secrets*data.pat*' => Process::result(output: base64_encode('netbird-pat')),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        DeleteProjectAppRequest::class => MockResponse::make([], 200),
        ListIdentityProvidersRequest::class => MockResponse::make([
            ['id' => 'idp-1', 'type' => 'zitadel', 'name' => 'Zitadel'],
        ], 200),
        DeleteIdentityProviderRequest::class => MockResponse::make([], 200),
    ]);

    $this->artisan('sso:unwire', ['--tool' => 'netbird', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer signs in through Zitadel');

    Saloon::assertSent(fn ($request) => $request instanceof DeleteIdentityProviderRequest
        && str_contains($request->resolveEndpoint(), 'idp-1'));

    Process::assertRan(fn ($process) => str_contains($process->command, 'netbird-oidc-vpn-example-com'));
});

test('sso:unwire for NetBird is a clean no-op when no zitadel identity provider is registered', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'netbird', 'source' => 'data', 'instance' => 'vpn-example-com', 'host' => 'vpn.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'netbird-app-spec-vpn-example-com'],
        ]))),
        '*get configmap/netbird-app-spec-vpn-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => ssoUnwireNetbirdSpecYaml()]])),
        '*get deployment netbird*' => Process::result(output: 'netbird-vpn-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*netbird-sso*' => Process::result(output: '', exitCode: 1),
        '*delete*' => Process::result(output: 'deleted'),
        '*netbird-secrets*data.pat*' => Process::result(output: base64_encode('netbird-pat')),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        ListIdentityProvidersRequest::class => MockResponse::make([], 200),
    ]);

    $this->artisan('sso:unwire', ['--tool' => 'netbird', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer signs in through Zitadel');

    Saloon::assertNotSent(DeleteIdentityProviderRequest::class);
});

test('sso:unwire removes the same OIDC secret sso:wire wrote', function (): void {
    $spec = LaraKube\AppSchema\AppSpec::fromYaml(ssoUnwireNetbirdSpecYaml());

    expect($spec->tokenName('oidc', 'vpn-luchtech-dev'))
        ->toBe('netbird-oidc-vpn-luchtech-dev');
});

test('sso:unwire lists only tools that are actually wired, by host', function (): void {
    Process::fake([
        '*larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'openbao', 'instance' => 'secrets-luchtech-dev', 'host' => 'secrets.luchtech.dev'],
            ['tool' => 'openbao', 'instance' => 'vault-luchtech-dev', 'host' => 'vault.luchtech.dev'],
        ]))),
        '*get secret openbao-oidc-secrets-luchtech-dev*' => Process::result(output: 'openbao-oidc-secrets-luchtech-dev  Opaque  2  1d'),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('sso:unwire', ['--no-interaction' => false])
        ->doesntExpectOutputToContain('vault.luchtech.dev')
        ->expectsOutputToContain('no longer uses Zitadel SSO');
});

test('sso:unwire says nothing is wired rather than listing every capable tool', function (): void {
    Process::fake([
        '*larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'openbao', 'instance' => 'secrets-luchtech-dev', 'host' => 'secrets.luchtech.dev'],
        ]))),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('sso:unwire', ['--no-interaction' => false])
        ->assertExitCode(1)
        ->expectsOutputToContain('No tools are currently wired');
});
