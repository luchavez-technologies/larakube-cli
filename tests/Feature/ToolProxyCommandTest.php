<?php

use App\Http\Integrations\Cloudflare\Requests\GetZoneSettingRequest;
use App\Http\Integrations\Cloudflare\Requests\ListZonesRequest;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Tests\Support\FakeToolRegistry;

/**
 * tool:proxy / tool:unproxy switch one instance's proxy by annotating its
 * Ingress and remember the choice in the registry. $annotations collects the
 * annotate commands the fake cluster receives.
 */
function toolProxyCluster(?array &$annotations, bool $vpnOnly = false, bool $dnsChallenge = true): void
{
    $annotations = [];
    Process::fake(function ($process) use (&$annotations, $vpnOnly, $dnsChallenge) {
        $cmd = (string) $process->command;

        return match (true) {
            str_contains($cmd, ' annotate ingress ') => (function () use (&$annotations, $cmd) {
                $annotations[] = $cmd;

                return Process::result(output: 'annotated');
            })(),
            str_contains($cmd, 'get ingress -n larakube-secrets -o json') => Process::result(output: (string) json_encode(['items' => [[
                'metadata' => ['name' => 'openbao-jobs-example-com', 'namespace' => 'larakube-secrets'],
                'spec' => ['rules' => [['host' => 'jobs.example.com']]],
            ]]])),
            str_contains($cmd, 'get ingress/openbao-jobs-example-com') => Process::result(output: (string) json_encode([
                'metadata' => ['name' => 'openbao-jobs-example-com', 'annotations' => $vpnOnly
                    ? ['traefik.ingress.kubernetes.io/router.middlewares' => 'larakube-secrets-openbao-vpn-only-jobs-example-com@kubernetescrd']
                    : []],
            ])),
            str_contains($cmd, 'get secret traefik-acme-cloudflare -n traefik -o name') => Process::result(output: $dnsChallenge ? 'secret/traefik-acme-cloudflare' : ''),
            str_contains($cmd, 'get secret traefik-acme-cloudflare -n traefik -o jsonpath') => Process::result(output: base64_encode('cf-token')),
            str_contains($cmd, 'app.kubernetes.io/name=external-dns') => Process::result(output: (string) json_encode(['items' => [[
                'metadata' => ['annotations' => ['luchtech.dev/dns-domain' => 'example.com', 'luchtech.dev/dns-owner-id' => 'o'], 'labels' => ['luchtech.dev/dns-zone' => 'example-com']],
                'status' => ['readyReplicas' => 1],
            ]]])),
            default => Process::result(output: ''),
        };
    });
    Saloon::fake([
        ListZonesRequest::class => MockResponse::make(['success' => true, 'result' => [['id' => 'z1', 'name' => 'example.com']], 'result_info' => ['total_pages' => 1]]),
        GetZoneSettingRequest::class => MockResponse::make(['success' => true, 'result' => ['id' => 'ssl', 'value' => 'strict']]),
    ]);
}

function toolProxyRegistry(?bool $proxied = null): FakeToolRegistry
{
    return FakeToolRegistry::install([array_filter([
        'tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'proxied' => $proxied,
    ], fn ($value) => $value !== null)]);
}

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('tool:proxy annotates the instance\'s Ingress and remembers it', function (): void {
    toolProxyCluster($annotations);
    $registry = toolProxyRegistry();

    $this->artisan('tool:proxy production --domain=jobs.example.com --context=ctx')->assertExitCode(0);

    expect($annotations)->toHaveCount(1)
        ->and($annotations[0])->toContain('annotate ingress openbao-jobs-example-com -n larakube-secrets external-dns.alpha.kubernetes.io/cloudflare-proxied=true --overwrite')
        ->and($registry->entryForHost(App\Enums\ClusterTool::OPENBAO, 'jobs.example.com')['proxied'])->toBeTrue();
});

test('tool:unproxy removes the annotation and remembers DNS-only', function (): void {
    toolProxyCluster($annotations);
    $registry = toolProxyRegistry(proxied: true);

    $this->artisan('tool:unproxy production --domain=jobs.example.com --context=ctx')->assertExitCode(0);

    expect($annotations[0])->toContain('external-dns.alpha.kubernetes.io/cloudflare-proxied- --overwrite')
        ->and($registry->entryForHost(App\Enums\ClusterTool::OPENBAO, 'jobs.example.com')['proxied'])->toBeFalse();
});

test('tool:proxy runs the same checks as --proxied and changes nothing when they fail', function (): void {
    toolProxyCluster($annotations, dnsChallenge: false);
    $registry = toolProxyRegistry();

    $this->artisan('tool:proxy production --domain=jobs.example.com --context=ctx')->assertExitCode(1);

    expect($annotations)->toBe([])
        ->and($registry->writes)->toBeEmpty();
});

test('a VPN-only instance is never proxied', function (): void {
    toolProxyCluster($annotations, vpnOnly: true);
    toolProxyRegistry();

    $this->artisan('tool:proxy production --domain=jobs.example.com --context=ctx')->assertExitCode(1);

    expect($annotations)->toBe([]);
});

test('an unknown host names the registered ones', function (): void {
    toolProxyCluster($annotations);
    toolProxyRegistry();

    $this->artisan('tool:proxy production --domain=typo.example.com --context=ctx')->assertExitCode(1);

    expect($annotations)->toBe([]);
});
