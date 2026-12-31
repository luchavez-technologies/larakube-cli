<?php

use App\Http\Integrations\Stalwart\Requests\JmapRequest;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

/**
 * Normalize a JmapRequest's in-memory body through JSON — some fields
 * (dkimManagement.algorithms and similar) are stdClass in memory, cast to
 * plain arrays by encoding/decoding, matching Stalwart's own wire shape.
 */
function stalwartJmapBody(mixed $pendingRequest): array
{
    return json_decode(json_encode($pendingRequest->getRequest()->body()->all()), true);
}

test('stalwart:show detects a local wizard-skip install and shows "already configured" instead of wizard instructions', function (): void {
    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   1d'),
        '*get secret stalwart-secrets*' => Process::result(output: base64_encode('admin-pass')),
        '*port-forward*' => Process::result(output: ''),
        '*get configmap stalwart-config*' => Process::result(output: 'stalwart-config   1   1d'),
        '*get configmap plex-commons*' => json_encode([
            'version' => 1,
            'services' => ['postgres' => ['enabled' => true]],
        ]),
        '*exec *' => Process::result(output: 'success'),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        JmapRequest::class => function ($pendingRequest) {
            $body = stalwartJmapBody($pendingRequest);
            $method = $body['methodCalls'][0][0] ?? '';

            $store = match ($method) {
                'x:BlobStore/get' => ['@type' => 'S3', 'region' => ['customEndpoint' => 'http://seaweedfs.larakube-plex.svc.cluster.local:8333']],
                'x:InMemoryStore/get' => ['@type' => 'Redis'],
                'x:SearchStore/get' => ['@type' => 'Meilisearch'],
                default => null,
            };

            return MockResponse::make([
                'methodResponses' => [[$method, ['list' => $store !== null ? [$store] : []], 'c1']],
            ]);
        },
    ]);

    $this->artisan('stalwart:show')
        ->assertExitCode(0)
        ->expectsOutputToContain('already configured')
        ->doesntExpectOutputToContain('replace Stalwart\'s embedded RocksDB');
});

test('stalwart:show falls back to the original wizard hint when stalwart-config does not exist', function (): void {
    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   1d'),
        '*get secret stalwart-secrets*' => Process::result(output: base64_encode('admin-pass')),
        '*port-forward*' => Process::result(output: ''),
        '*get configmap stalwart-config*' => Process::result(output: '', exitCode: 1),
        '*get configmap plex-commons*' => json_encode([
            'version' => 1,
            'services' => ['postgres' => ['enabled' => true]],
        ]),
        '*' => Process::result(),
    ]);

    $this->artisan('stalwart:show')
        ->assertExitCode(0)
        ->expectsOutputToContain('replace Stalwart\'s embedded RocksDB');
});

test('the store hint never mixes the postgres superuser with STALWART_STORE_PASSWORD', function (): void {
    // Two mutually exclusive credential paths used to be printed together:
    // username `postgres` (superuser) alongside "use STALWART_STORE_PASSWORD"
    // (the dedicated `stalwart` role's password). Pairing them fails auth.
    $source = (string) file_get_contents(base_path('app/Traits/InteractsWithPlex.php'));

    // The superuser username and the env-var advice must sit in opposite
    // branches of the same conditional, never in one straight-line block.
    expect($source)->toContain('$openBaoBootstrapped')
        ->and(substr_count($source, 'STALWART_STORE_PASSWORD'))->toBeGreaterThan(0);

    $hintSection = substr($source, (int) strpos($source, '7. Configure stores'));
    $hintSection = substr($hintSection, 0, (int) strpos($hintSection, 'mail:restart'));

    // Both credentials still appear (one per branch), but the block must carry
    // the explicit warning against combining them.
    expect($hintSection)->toContain('Do NOT use the postgres superuser here')
        ->and($hintSection)->toContain('STALWART_STORE_PASSWORD')
        ->and($hintSection)->toContain('Username: <fg=blue>postgres');
});

test('the store hint warns that switching stores empties the directory', function (): void {
    // Accounts, domains and DKIM keys live in Stalwart's data store and are not
    // migrated — an operator who switches mid-flight silently loses them.
    $source = (string) file_get_contents(base_path('app/Traits/InteractsWithPlex.php'));

    expect($source)->toContain('EMPTY directory')
        ->and($source)->toContain('are NOT migrated');
});

test('stalwart:show discovers Stalwart via InstalledDataApps::providing("mail") without a built-in deployment probe', function (): void {
    $specYaml = <<<'YAML'
schema: 1
name: Stalwart
slug: stalwart
version: 0.15.0
category: communication
description: All-in-one mail server
namespace: larakube-shared
images:
  stalwart:
    repository: stalwartlabs/stalwart
    tag: v0.15.0
components:
  - name: stalwart
    resources:
      requests: { cpu: 50m, memory: 128Mi }
provides:
  mail: {}
manifests:
  - file: manifests/stalwart.yaml
YAML;

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            [
                'tool' => 'stalwart',
                'source' => 'data',
                'instance' => 'mail-example-com',
                'host' => 'mail.example.com',
                'namespace' => 'larakube-shared',
                'spec_configmap' => 'stalwart-app-spec-mail-example-com',
            ],
        ]))),
        '*get configmap/stalwart-app-spec-mail-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $specYaml]])),
        '*get secret stalwart-credentials-mail-example-com*' => Process::result(output: base64_encode('super-secret-pass')),
        '*' => Process::result(output: ''),
    ]);

    expect(Illuminate\Support\Facades\Artisan::call('stalwart:show local --json'))->toBe(0);

    $payload = json_decode(Illuminate\Support\Facades\Artisan::output(), true);
    expect($payload)->toBeArray()
        ->and($payload['installed'])->toBeTrue()
        ->and($payload['host'])->toBe('mail.example.com')
        ->and($payload['adminPassword'])->toBe('super-secret-pass');
});
