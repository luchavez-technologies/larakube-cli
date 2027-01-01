<?php

use App\Data\ConfigData;
use App\Enums\DnsProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * Every cluster type renders Traefik from its own template, so a version bump
 * or RBAC change has to land in all of them at once.
 */
function traefikManifestsRender(string $view): array
{
    $rendered = view($view, match ($view) {
        'k8s.traefik-cloud' => ['email' => 'ops@example.com', 'ip' => '203.0.113.10'],
        'k8s.traefik-managed' => ['email' => 'ops@example.com', 'loadBalancerName' => 'lb-example'],
        default => [],
    })->render();

    return array_values(array_filter(array_map(
        fn (string $doc) => Yaml::parse($doc),
        array_filter(preg_split('/^---\s*$/m', $rendered), fn (string $doc) => trim($doc) !== ''),
    )));
}

test('Traefik runs the pinned image and can read what its providers watch', function (string $view): void {
    $documents = collect(traefikManifestsRender($view));

    $deployment = $documents->first(fn ($d) => ($d['kind'] ?? null) === 'Deployment' && $d['metadata']['name'] === 'traefik');
    $role = $documents->first(fn ($d) => ($d['kind'] ?? null) === 'ClusterRole');
    $coreResources = collect($role['rules'])->first(fn ($rule) => $rule['apiGroups'] === [''])['resources'];

    expect($deployment['spec']['template']['spec']['containers'][0]['image'])->toBe(ConfigData::TRAEFIK_IMAGE)
        ->and($coreResources)->toContain('services', 'secrets', 'configmaps');
})->with(['k8s.traefik-cloud', 'k8s.traefik-managed', 'k8s.traefik-install']);

test('a connection that stays open is not ended after a minute', function (string $view): void {
    $deployment = collect(traefikManifestsRender($view))->first(fn ($d) => ($d['kind'] ?? null) === 'Deployment' && $d['metadata']['name'] === 'traefik');

    expect($deployment['spec']['template']['spec']['containers'][0]['args'])
        ->toContain('--entrypoints.websecure.transport.respondingTimeouts.readTimeout=0');
})->with(['k8s.traefik-cloud', 'k8s.traefik-managed', 'k8s.traefik-install']);

test('the Traefik image is pinned to an exact release, never a floating minor tag', function (): void {
    expect(ConfigData::TRAEFIK_IMAGE)->toMatch('/^traefik:v\d+\.\d+\.\d+$/');
});

test('the DNS challenge swaps the HTTP challenge for Cloudflare and injects the token from the Traefik Secret', function (string $view): void {
    $rendered = view($view, [
        'email' => 'ops@example.com',
        'ip' => '203.0.113.10',
        'loadBalancerName' => 'lb-example',
        'dnsChallenge' => true,
        'dnsProvider' => DnsProvider::CLOUDFLARE,
    ])->render();

    $container = collect(Yaml::parse(
        collect(preg_split('/^---\s*$/m', $rendered))->first(fn ($doc) => str_contains($doc, 'kind: Deployment')),
    )['spec']['template']['spec']['containers'])->first();

    expect($container['args'])
        ->toContain('--certificatesresolvers.letsencrypt.acme.dnschallenge.provider=cloudflare')
        ->not->toContain('--certificatesresolvers.letsencrypt.acme.httpchallenge.entrypoint=web')
        ->and($container['env'])->toBe([[
            'name' => 'CF_DNS_API_TOKEN',
            'valueFrom' => ['secretKeyRef' => ['name' => 'traefik-acme-cloudflare', 'key' => 'token']],
        ]]);
})->with(['k8s.traefik-cloud', 'k8s.traefik-managed']);

test('the DNS challenge renders the Route53 provider flag and AWS credential env vars', function (string $view): void {
    $rendered = view($view, [
        'email' => 'ops@example.com',
        'ip' => '203.0.113.10',
        'loadBalancerName' => 'lb-example',
        'dnsChallenge' => true,
        'dnsProvider' => DnsProvider::ROUTE53,
    ])->render();

    $container = collect(Yaml::parse(
        collect(preg_split('/^---\s*$/m', $rendered))->first(fn ($doc) => str_contains($doc, 'kind: Deployment')),
    )['spec']['template']['spec']['containers'])->first();

    expect($container['args'])
        ->toContain('--certificatesresolvers.letsencrypt.acme.dnschallenge.provider=route53')
        ->not->toContain('--certificatesresolvers.letsencrypt.acme.httpchallenge.entrypoint=web')
        ->and(collect($container['env'])->pluck('name')->all())->toBe(['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_REGION'])
        ->and(collect($container['env'])->pluck('valueFrom.secretKeyRef.name')->unique()->all())->toBe(['traefik-acme-route53']);
})->with(['k8s.traefik-cloud', 'k8s.traefik-managed']);

test('the DNS challenge renders the Google provider flag, GCE env vars, and mounted credentials volume', function (string $view): void {
    $rendered = view($view, [
        'email' => 'ops@example.com',
        'ip' => '203.0.113.10',
        'loadBalancerName' => 'lb-example',
        'dnsChallenge' => true,
        'dnsProvider' => DnsProvider::GOOGLE,
    ])->render();

    $deployment = Yaml::parse(
        collect(preg_split('/^---\s*$/m', $rendered))->first(fn ($doc) => str_contains($doc, 'kind: Deployment')),
    );
    $container = collect($deployment['spec']['template']['spec']['containers'])->first();
    $volumes = $deployment['spec']['template']['spec']['volumes'] ?? [];

    expect($container['args'])
        ->toContain('--certificatesresolvers.letsencrypt.acme.dnschallenge.provider=gcloud')
        ->not->toContain('--certificatesresolvers.letsencrypt.acme.httpchallenge.entrypoint=web')
        ->and(collect($container['env'])->pluck('name')->all())->toBe(['GCE_PROJECT', 'GCE_SERVICE_ACCOUNT_FILE'])
        ->and(collect($container['volumeMounts'])->pluck('name')->all())->toContain('traefik-acme-google')
        ->and(collect($volumes)->pluck('name')->all())->toContain('traefik-acme-google');
})->with(['k8s.traefik-cloud', 'k8s.traefik-managed']);

test('the HTTP challenge stays the default and carries no Cloudflare token', function (): void {
    $rendered = view('k8s.traefik-cloud', ['email' => 'ops@example.com', 'ip' => '203.0.113.10'])->render();

    expect($rendered)
        ->toContain('--certificatesresolvers.letsencrypt.acme.httpchallenge.entrypoint=web')
        ->not->toContain('dnschallenge')
        ->not->toContain('CF_DNS_API_TOKEN');
});

test('traefik-install renders LoadBalancer without hostNetwork when hostNetwork is false (macOS OrbStack / Linux)', function (): void {
    $rendered = view('k8s.traefik-install', ['hostNetwork' => false])->render();
    $documents = collect(array_values(array_filter(array_map(
        fn (string $doc) => Yaml::parse($doc),
        array_filter(preg_split('/^---\s*$/m', $rendered), fn (string $doc) => trim($doc) !== ''),
    ))));

    $deployment = $documents->first(fn ($d) => ($d['kind'] ?? null) === 'Deployment' && $d['metadata']['name'] === 'traefik');
    $service = $documents->first(fn ($d) => ($d['kind'] ?? null) === 'Service' && $d['metadata']['name'] === 'traefik');

    expect($deployment['spec']['template']['spec']['hostNetwork'] ?? null)->toBeNull()
        ->and($deployment['spec']['strategy']['type'] ?? null)->toBeNull()
        ->and($service['spec']['type'])->toBe('LoadBalancer');
});

test('traefik-install renders ClusterIP with hostNetwork, Recreate strategy, and ClusterFirstWithHostNet dnsPolicy when hostNetwork is true (WSL2)', function (): void {
    $rendered = view('k8s.traefik-install', ['hostNetwork' => true])->render();
    $documents = collect(array_values(array_filter(array_map(
        fn (string $doc) => Yaml::parse($doc),
        array_filter(preg_split('/^---\s*$/m', $rendered), fn (string $doc) => trim($doc) !== ''),
    ))));

    $deployment = $documents->first(fn ($d) => ($d['kind'] ?? null) === 'Deployment' && $d['metadata']['name'] === 'traefik');
    $service = $documents->first(fn ($d) => ($d['kind'] ?? null) === 'Service' && $d['metadata']['name'] === 'traefik');

    expect($deployment['spec']['template']['spec']['hostNetwork'])->toBeTrue()
        ->and($deployment['spec']['template']['spec']['dnsPolicy'])->toBe('ClusterFirstWithHostNet')
        ->and($deployment['spec']['strategy']['type'])->toBe('Recreate')
        ->and($service['spec']['type'])->toBe('ClusterIP');
});

test('the visit log is kept without the visitor\'s address', function (string $view): void {
    $deployment = collect(traefikManifestsRender($view))->first(fn ($d) => ($d['kind'] ?? null) === 'Deployment' && $d['metadata']['name'] === 'traefik');
    $args = $deployment['spec']['template']['spec']['containers'][0]['args'];

    expect($args)->toContain('--accesslog', '--accesslog.format=json', '--accesslog.fields.names.ClientAddr=drop', '--accesslog.fields.names.ClientHost=drop', '--accesslog.fields.names.ClientPort=drop')
        // Asking for request headers would bring X-Forwarded-For back.
        ->and(collect($args)->filter(fn (string $arg): bool => str_contains(strtolower($arg), 'accesslog.fields.headers'))->all())->toBeEmpty();
})->with(['k8s.traefik-install', 'k8s.traefik-managed', 'k8s.traefik-cloud']);
