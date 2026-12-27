<?php

/**
 * cloud:router:status and cloud:router:update: whether a server's router is the one this release
 * ships, and applying it again for LaraKube Cloud.
 */

use App\Data\ConfigData;
use App\Support\RouterRevision;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(fn () => Prompt::interactive(false));

/** @return array{code: int, result: array<string, mixed>} */
function cloudRouterRun(string $command): array
{
    $directory = TemporaryDirectory::make();
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    $output = new BufferedOutput;
    $code = Artisan::call($command, ['--kubeconfig' => $kubeconfig, '--json' => true], $output);
    $lines = preg_split('/\R/', trim($output->fetch())) ?: [];

    return ['code' => $code, 'result' => (array) json_decode((string) end($lines), true)];
}

function cloudRouterDeployment(string $image, ?string $revision): string
{
    return (string) json_encode([
        'metadata' => ['annotations' => $revision === null ? [] : [RouterRevision::ANNOTATION => $revision]],
        'spec' => ['template' => ['spec' => ['containers' => [['image' => $image]]]]],
    ]);
}

/** @return array<string, mixed> */
function cloudRouterKubeconfigFakes(): array
{
    return [
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ];
}

test('each template stamps the router with its own fingerprint, which moves with the template and the image', function (): void {
    $revisions = array_map(RouterRevision::of(...), RouterRevision::VIEWS);

    expect($revisions)->each->toMatch('/^[0-9a-f]{12}$/')
        ->and(array_unique($revisions))->toHaveCount(3);

    foreach (RouterRevision::VIEWS as $view) {
        $rendered = view($view, ['email' => 'ops@example.com', 'ip' => '203.0.113.10', 'loadBalancerName' => 'lb-example'])->render();
        expect($rendered)->toContain(RouterRevision::ANNOTATION.': "'.RouterRevision::of($view).'"');
    }
});

test('cloud:router:status says whether the router is the one this release ships', function (string $image, ?string $revision, bool $upToDate, ?string $reason): void {
    Process::preventStrayProcesses();
    Process::fake([
        ...cloudRouterKubeconfigFakes(),
        '*get deployment traefik -n traefik -o json*' => Process::result(output: cloudRouterDeployment($image, $revision)),
    ]);

    $run = cloudRouterRun('cloud:router:status');

    expect($run['code'])->toBe(0)
        ->and($run['result'])->toMatchArray([
            'success' => true, 'installed' => true, 'image' => $image, 'up_to_date' => $upToDate,
            'wanted_image' => ConfigData::TRAEFIK_IMAGE, 'reason' => $reason,
        ]);
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'apply'));
})->with([
    'this release, this template' => fn () => [ConfigData::TRAEFIK_IMAGE, RouterRevision::of('k8s.traefik-cloud'), true, null],
    'a managed cluster\'s template counts too' => fn () => [ConfigData::TRAEFIK_IMAGE, RouterRevision::of('k8s.traefik-managed'), true, null],
    'an older image' => fn () => ['traefik:v3.0.0', RouterRevision::of('k8s.traefik-cloud'), false, 'A newer version of the router is available.'],
    'the same image from an older template' => fn () => [ConfigData::TRAEFIK_IMAGE, 'aaaaaaaaaaaa', false, 'The router\'s settings changed in this release.'],
    'set up before routers were stamped' => fn () => [ConfigData::TRAEFIK_IMAGE, null, false, 'The router\'s settings changed in this release.'],
]);

test('cloud:router:status reports a server with no router, and reads nothing else', function (): void {
    Process::preventStrayProcesses();
    Process::fake([...cloudRouterKubeconfigFakes(), '*get deployment traefik -n traefik -o json*' => Process::result(output: '')]);

    $run = cloudRouterRun('cloud:router:status');

    expect($run['code'])->toBe(0)
        ->and($run['result'])->toMatchArray(['success' => true, 'installed' => false, 'up_to_date' => false, 'version' => null]);
});

test('cloud:router:update applies the router again and reports the version it left', function (): void {
    Process::fake([
        ...cloudRouterKubeconfigFakes(),
        // Listed first: "-o jsonpath" would match the "-o json" read below.
        '*containers[0].args*' => Process::result(output: '["--providers.kubernetesingress.ingressendpoint.ip=203.0.113.10"]'),
        '*get deployment traefik -n traefik -o json*' => Process::sequence()
            ->push(Process::result(output: cloudRouterDeployment('traefik:v3.0.0', null)))
            // Applying reads the router too; every read after the first sees the new one.
            ->whenEmpty(Process::result(output: cloudRouterDeployment(ConfigData::TRAEFIK_IMAGE, RouterRevision::of('k8s.traefik-cloud')))),
        '*' => Process::result(output: ''),
    ]);

    $run = cloudRouterRun('cloud:router:update');

    expect($run['code'])->toBe(0)
        ->and($run['result'])->toMatchArray(['success' => true, 'was_version' => '3.0.0', 'up_to_date' => true, 'image' => ConfigData::TRAEFIK_IMAGE]);
    Process::assertRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'apply'));
});

test('cloud:router:update fails when the router is still behind afterwards', function (): void {
    Process::fake([
        ...cloudRouterKubeconfigFakes(),
        '*containers[0].args*' => Process::result(output: '["--providers.kubernetesingress.ingressendpoint.ip=203.0.113.10"]'),
        '*get deployment traefik -n traefik -o json*' => Process::result(output: cloudRouterDeployment('traefik:v3.0.0', null)),
        '*' => Process::result(output: ''),
    ]);

    $run = cloudRouterRun('cloud:router:update');

    expect($run['code'])->toBe(1)
        ->and($run['result']['success'])->toBeFalse()
        ->and((string) $run['result']['error'])->toStartWith('The router could not be updated.');
});

test('cloud:router:update does not set a router up on a server that has none', function (): void {
    Process::preventStrayProcesses();
    Process::fake([...cloudRouterKubeconfigFakes(), '*get deployment traefik -n traefik -o json*' => Process::result(output: '')]);

    $run = cloudRouterRun('cloud:router:update');

    expect($run['code'])->toBe(1)
        ->and((string) $run['result']['error'])->toContain('no router');
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'apply'));
});
