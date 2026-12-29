<?php

use App\Enums\ClusterTool;
use App\Http\Integrations\Zitadel\Requests\CreateActionRequest;
use App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest;
use App\Http\Integrations\Zitadel\Requests\CreateProjectRequest;
use App\Http\Integrations\Zitadel\Requests\CreateProjectRoleRequest;
use App\Http\Integrations\Zitadel\Requests\GetFlowRequest;
use App\Http\Integrations\Zitadel\Requests\GetProjectRequest;
use App\Http\Integrations\Zitadel\Requests\SearchActionsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectAppsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectRolesRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest;
use App\Http\Integrations\Zitadel\Requests\SetFlowTriggerActionsRequest;
use App\Support\Labels;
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

test('meet:wire labels the Synapse Meet and config Secrets with ToolInstance labels', function (): void {
    $homeserver = base64_encode("server_name: \"chat.example.com\"\nreport_stats: false\n");
    $specYaml = <<<'YAML'
schema: 1
name: LiveKit
slug: livekit
version: 1.13.5
category: communication
description: WebRTC SFU
namespace: larakube-shared
images:
  livekit:
    repository: livekit/livekit-server
    tag: v1.13.5
components:
  - name: livekit
    resources:
      requests: { cpu: 100m, memory: 128Mi }
hosts:
  - prefix: meet
    port: 7880
    paths: ["/"]
  - prefix: jwt
    subdomain: true
    service: lk-jwt
    port: 8080
    paths: ["/"]
provides:
  sfu: {}
manifests:
  - file: manifests/livekit.yaml
YAML;

    $matrixSpecYaml = <<<'YAML'
schema: 1
name: Matrix
slug: matrix
version: 1.159.0
category: communication
description: Federated team chat
namespace: larakube-shared
images:
  synapse:
    repository: matrixdotorg/synapse
    tag: v1.159.0
components:
  - name: synapse
    resources:
      requests: { cpu: 100m, memory: 256Mi }
provides:
  chat: {}
manifests:
  - file: manifests/matrix.yaml
YAML;

    Process::fake([
        '*get configmap/livekit-app-spec-meet-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $specYaml]])),
        '*get configmap/synapse-app-spec-chat-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $matrixSpecYaml]])),
        '*get deployment synapse-chat-example-com*' => Process::result(output: 'synapse-chat-example-com 1/1'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ['tool' => 'livekit', 'host' => 'meet.example.com', 'instance' => 'meet-example-com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'livekit-app-spec-meet-example-com'],
            ['tool' => 'matrix', 'host' => 'chat.example.com', 'instance' => 'chat-example-com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'synapse-app-spec-chat-example-com'],
        ]))),
        '*apply -f *' => Process::result(output: 'applied'),
        '*rollout *' => Process::result(output: 'restarted'),
    ]);

    $this->artisan('meet:wire local --tool=matrix --no-interaction')
        ->assertExitCode(0);

    Process::assertRan(fn ($job): bool => ($secret = appliedSecret($job)) !== null
        && $secret['name'] === 'synapse-meet-chat-example-com'
        && ($secret['labels'][Labels::TOOL] ?? null) === 'matrix'
        && ($secret['labels'][Labels::INSTANCE] ?? null) === 'chat-example-com');
});

test('mail:wire labels the cached Stalwart sender Secret and target SMTP Secret', function (): void {
    $specYaml = <<<'YAML'
schema: 1
name: Outline
slug: outline
version: 0.80.0
category: productivity
description: Team wiki
namespace: larakube-shared
images:
  outline:
    repository: outlinewiki/outline
    tag: 0.80.0
components:
  - name: outline
    resources:
      requests: { cpu: 50m, memory: 128Mi }
wiring:
  smtp:
    mode: env
    vars:
      host: SMTP_HOST
      port: SMTP_PORT
      user: SMTP_USERNAME
      password: SMTP_PASSWORD
      from: SMTP_FROM_EMAIL
manifests:
  - file: manifests/shared.yaml
YAML;

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ['tool' => 'stalwart', 'host' => 'mail.example.com', 'instance' => 'mail-example-com'],
            ['tool' => 'outline', 'host' => 'cms.example.com', 'instance' => 'cms-example-com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'outline-app-spec-cms-example-com'],
        ]))),
        '*get configmap/outline-app-spec-cms-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $specYaml]])),
        '*get secret stalwart-sender-mail-example-com*' => Process::result(output: ''),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart-mail-example-com 1/1'),
        '*exec deploy/stalwart-mail-example-com*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
        '*apply -f *' => Process::result(output: 'applied'),
        '*rollout restart deployment/outline-cms-example-com*' => Process::result(output: 'restarted'),
    ]);

    $this->artisan('mail:wire local --tool=outline --sender=noreply@example.com --app-password=secret')
        ->assertExitCode(0);

    Process::assertRan(fn ($job): bool => ($secret = appliedSecret($job)) !== null
        && $secret['name'] === 'stalwart-sender-mail-example-com'
        && ($secret['labels'][Labels::TOOL] ?? null) === 'stalwart'
        && ($secret['labels'][Labels::INSTANCE] ?? null) === 'mail-example-com');

    Process::assertRan(fn ($job): bool => ($secret = appliedSecret($job)) !== null
        && $secret['name'] === 'outline-smtp-cms-example-com'
        && ($secret['labels'][Labels::TOOL] ?? null) === 'outline'
        && ($secret['labels'][Labels::INSTANCE] ?? null) === 'cms-example-com');
});

test('sso:wire labels Zitadel app registration Secrets and target OIDC Secrets', function (): void {
    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make([
            'appId' => 'app-1',
            'clientId' => 'cid-1',
            'clientSecret' => 'csec-1',
        ]),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'openbao', 'host' => 'monitor.example.com', 'instance' => 'monitor-example-com'],
        ]))),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('pat-token')),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com 1/1'),
        '*get deployment*openbao*' => Process::result(output: 'openbao-monitor-example-com 1/1'),
        '*get secret openbao-secrets-monitor-example-com*' => Process::result(output: base64_encode('root-token')),
        '*exec -i deploy/openbao-monitor-example-com*' => Process::result(output: ''),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/*openbao*' => Process::result(output: 'updated'),
        '*rollout restart deployment/*openbao*' => Process::result(output: 'restarted'),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'openbao', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0);

    Process::assertRan(fn ($job): bool => ($secret = appliedSecret($job)) !== null
        && $secret['name'] === 'openbao-sso-monitor-example-com'
        && ($secret['labels'][Labels::TOOL] ?? null) === ClusterTool::OPENBAO->value
        && ($secret['labels'][Labels::INSTANCE] ?? null) === 'monitor-example-com');

    Process::assertRan(fn ($job): bool => ($secret = appliedSecret($job)) !== null
        && str_starts_with($secret['name'], 'openbao-oidc')
        && ($secret['labels'][Labels::TOOL] ?? null) === ClusterTool::OPENBAO->value
        && ($secret['labels'][Labels::INSTANCE] ?? null) === 'monitor-example-com');
});

test('secrets:wire labels VaultDynamicSecret, ExternalSecret, and target Secret template', function (): void {
    $rendered = view('k8s.openbao.eso-db-static', [
        'namespace' => 'larakube-shared',
        'openbaoServer' => 'http://openbao.larakube-secrets.svc.cluster.local:8200',
        'secretName' => 'stalwart-secrets-design-example-com',
        'roleName' => 'stalwart_design_example_com',
        'passwordKey' => 'db-password',
        'labels' => [
            Labels::TOOL => 'stalwart',
            Labels::INSTANCE => 'design-example-com',
        ],
    ])->render();

    $expected = [Labels::TOOL => 'stalwart', Labels::INSTANCE => 'design-example-com'];
    [$generator, $externalSecret] = array_map(
        fn (string $doc): array => Symfony\Component\Yaml\Yaml::parse($doc),
        preg_split('/^---$/m', $rendered) ?: [],
    );

    expect($generator['metadata']['labels'])->toBe($expected)
        ->and($externalSecret['metadata']['labels'])->toBe($expected)
        ->and($externalSecret['spec']['target']['template']['metadata']['labels'])->toBe($expected);
});
