<?php

use App\Http\Integrations\Cloudflare\Requests\ListZonesRequest;
use App\Services\CertificateMethod;
use App\Services\Kubectl;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

afterEach(fn () => MockClient::destroyGlobal());

/**
 * A cluster whose router gets certificates through Cloudflare for $zones.
 *
 * @param  array<string, string>  $addresses  host => the method its Ingress has
 */
function certificateCluster(array $zones, bool $dns = true, bool $newRouter = true, array $addresses = []): void
{
    MockClient::global([ListZonesRequest::class => $zones === []
        ? MockResponse::make(['success' => false], 403)
        : MockResponse::make(['success' => true, 'result' => array_map(fn (string $zone): array => ['id' => "id-{$zone}", 'name' => $zone], $zones), 'result_info' => ['total_pages' => 1]])]);

    Process::fake(function ($process) use ($dns, $newRouter, $addresses) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return match (true) {
            str_contains($command, 'traefik-acme-cloudflare') && str_contains($command, '-o name') => Process::result($dns ? 'secret/traefik-acme-cloudflare' : ''),
            str_contains($command, 'traefik-acme-cloudflare') => Process::result(str_contains($command, 'json') && ! str_contains($command, 'jsonpath') ? (string) json_encode(['data' => ['token' => base64_encode('cf-token')]]) : base64_encode('cf-token')),
            str_contains($command, 'deployment traefik') => Process::result('["--certificatesresolvers.letsencrypt.acme.dnschallenge.provider=cloudflare"'.($newRouter ? ',"--certificatesresolvers.letsencrypt-http.acme.httpchallenge.entrypoint=web"' : '').']'),
            str_contains($command, 'get ingress -A') => Process::result((string) json_encode(['items' => array_map(fn (string $host, string $method): array => [
                'metadata' => ['namespace' => 'apps', 'name' => str_replace('.', '-', $host), 'annotations' => ['traefik.ingress.kubernetes.io/router.tls.certresolver' => $method]],
                'spec' => ['rules' => [['host' => $host]]],
            ], array_keys($addresses), $addresses)])),
            default => Process::result(),
        };
    });
}

function certificateMethodFor(array $hosts, bool $installed = false): string
{
    return app(CertificateMethod::class)->for(Kubectl::forContext('test'), $hosts, $installed);
}

test('a domain in the connected account uses its DNS, and any other domain only has to point at the server', function (): void {
    certificateCluster(['example.com']);

    expect(certificateMethodFor(['shop.example.com']))->toBe('letsencrypt')
        ->and(certificateMethodFor(['shop.example.org']))->toBe('letsencrypt-http')
        ->and(certificateMethodFor(['shop.example.com', 'shop.example.org']))->toBe('letsencrypt-http')
        ->and(certificateMethodFor(['notexample.com']))->toBe('letsencrypt-http');
});

test('a server with no DNS provider keeps its one method', function (): void {
    certificateCluster([], dns: false);

    expect(certificateMethodFor(['shop.example.org']))->toBe('letsencrypt');
});

test('a new app on an outside domain is stopped while the router is too old, and one already there is left alone', function (): void {
    certificateCluster(['example.com'], newRouter: false);

    expect(fn () => certificateMethodFor(['shop.example.org']))->toThrow(RuntimeException::class, "Update the server's router")
        ->and(certificateMethodFor(['shop.example.org'], installed: true))->toBe('letsencrypt')
        ->and(certificateMethodFor(['shop.example.com']))->toBe('letsencrypt');
});

test('when the account can\'t be read, an app keeps the method it has', function (): void {
    certificateCluster([], addresses: ['shop.example.org' => 'letsencrypt-http']);

    expect(certificateMethodFor(['shop.example.org']))->toBe('letsencrypt-http')
        ->and(certificateMethodFor(['new.example.org']))->toBe('letsencrypt')
        ->and(app(CertificateMethod::class)->settle(Kubectl::forContext('test')))->toBeEmpty();
});

test('settling moves only the addresses whose method does not fit their domain', function (): void {
    certificateCluster(['example.com'], addresses: [
        'fine.example.com' => 'letsencrypt',
        'outside.example.org' => 'letsencrypt',
        'joined.example.com' => 'letsencrypt-http',
        'own.example.net' => 'custom',
    ]);

    expect(app(CertificateMethod::class)->settle(Kubectl::forContext('test')))->toBe(['outside.example.org', 'joined.example.com']);
    Process::assertRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'outside-example-org') && str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'certresolver=letsencrypt-http'));
});

test('a project\'s method is recorded for its workflow, but not while the router has only one', function (bool $newRouter): void {
    certificateCluster(['example.com'], newRouter: $newRouter);
    app(CertificateMethod::class)->recordForProject(Kubectl::forContext('test'), 'shop-production', ['shop.example.org']);

    $wrote = fn ($process): bool => str_contains((string) $process->input, 'larakube-deploy') && str_contains((string) $process->input, 'letsencrypt-http');
    $newRouter ? Process::assertRan($wrote) : Process::assertNotRan($wrote);
})->with([true, false]);

test('the rule changes only the certificate method of rendered manifests', function (): void {
    $yaml = "    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt\n    other: letsencrypt\n    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt-http\n";
    $sed = new Symfony\Component\Process\Process(['sed', CertificateMethod::rewriteRule(CertificateMethod::HTTP)], input: $yaml);
    $sed->mustRun();

    expect($sed->getOutput())->toBe("    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt-http\n    other: letsencrypt\n    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt-http\n");
});

test('every deploy workflow gives its addresses the recorded method', function (string $view): void {
    expect((string) file_get_contents(resource_path("views/k8s/{$view}.blade.php")))
        ->toContain('get configmap '.CertificateMethod::PROJECT_CONFIG_MAP.' ')
        ->toContain('{.data.'.CertificateMethod::PROJECT_KEY.'}')
        ->toContain('certresolver: ${cert_method:-letsencrypt}');
})->with(['cloud-pilot-deploy', 'cloud-pilot-deploy-server', 'cloud-pilot-deploy-static', 'cloud-pilot-deploy-gitlab']);
