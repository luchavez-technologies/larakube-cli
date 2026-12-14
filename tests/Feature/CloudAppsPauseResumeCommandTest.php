<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeToolRegistry;

/** @return array<string, mixed> */
function cloudAppsToggleResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

function makeCloudToggleKubeconfig(TemporaryDirectory $directory): string
{
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return $kubeconfig;
}

test('cloud:apps:pause and cloud:apps:resume refuse a missing or invalid domain without running kubectl', function (string $command, array $options): void {
    Process::fake();

    expect(Artisan::call($command, [...$options, '--json' => true]))->toBe(1)
        ->and(cloudAppsToggleResult(Artisan::output())['success'])->toBeFalse();
    Process::assertNothingRan();
})->with([
    'pause missing domain' => ['cloud:apps:pause', []],
    'pause bad domain' => ['cloud:apps:pause', ['--domain' => 'not a host']],
    'resume missing domain' => ['cloud:apps:resume', []],
    'resume bad domain' => ['cloud:apps:resume', ['--domain' => 'not a host']],
]);

test('cloud:apps:pause and cloud:apps:resume require a valid kubeconfig', function (string $command): void {
    Process::fake();

    expect(Artisan::call($command, ['--domain' => 'jobs.example.com', '--json' => true]))->toBe(1)
        ->and(cloudAppsToggleResult(Artisan::output())['error'])->toContain('kubeconfig');
    Process::assertNothingRan();
})->with(['cloud:apps:pause', 'cloud:apps:resume']);

test('cloud:apps:pause scales the app to zero via tool:pause and emits json', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = makeCloudToggleKubeconfig($directory);
    FakeToolRegistry::install([[
        'tool' => 'stalwart', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'namespace' => 'larakube-shared',
    ]]);

    $calls = [];
    Process::preventStrayProcesses();
    Process::fake(function ($process) use (&$calls) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($cmd, "jsonpath='{.spec.replicas}'") => Process::result(output: ' 2 '),
            str_contains($cmd, ' annotate deployment ') || str_contains($cmd, ' scale deployment') => (function () use (&$calls, $cmd) {
                $calls[] = $cmd;

                return Process::result(output: 'ok');
            })(),
            default => Process::result(output: ''),
        };
    });

    $outerOutput = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:pause', [
        '--domain' => 'JOBS.EXAMPLE.COM',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ], $outerOutput);
    $result = cloudAppsToggleResult($outerOutput->fetch());

    expect($exit)->toBe(0)
        ->and($result)->toBe(['success' => true, 'host' => 'jobs.example.com', 'error' => null])
        ->and($calls)->toHaveCount(2)
        ->and($calls[0])->toContain('annotate deployment stalwart-jobs-example-com -n larakube-shared larakube.app/paused-replicas=')
        ->and($calls[1])->toContain('scale deployment/stalwart-jobs-example-com -n larakube-shared --replicas=0');
});

test('cloud:apps:resume restores the app via tool:resume and emits json', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = makeCloudToggleKubeconfig($directory);
    FakeToolRegistry::install([[
        'tool' => 'stalwart', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'namespace' => 'larakube-shared',
    ]]);

    $calls = [];
    Process::preventStrayProcesses();
    Process::fake(function ($process) use (&$calls) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($cmd, "jsonpath='{.spec.replicas}'") => Process::result(output: ' 0 '),
            str_contains($cmd, 'annotations.larakube\.app/paused-replicas') => Process::result(output: ' 2 '),
            str_contains($cmd, ' annotate deployment ') || str_contains($cmd, ' scale deployment') => (function () use (&$calls, $cmd) {
                $calls[] = $cmd;

                return Process::result(output: 'ok');
            })(),
            default => Process::result(output: ''),
        };
    });

    $outerOutput = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:resume', [
        '--domain' => 'jobs.example.com',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ], $outerOutput);
    $result = cloudAppsToggleResult($outerOutput->fetch());

    expect($exit)->toBe(0)
        ->and($result)->toBe(['success' => true, 'host' => 'jobs.example.com', 'error' => null])
        ->and($calls)->toHaveCount(2)
        ->and($calls[0])->toContain('scale deployment/stalwart-jobs-example-com -n larakube-shared --replicas=2')
        ->and($calls[1])->toContain('annotate deployment stalwart-jobs-example-com -n larakube-shared larakube.app/paused-replicas-');
});

test('cloud:apps:pause returns failure json when the tool is not registered', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = makeCloudToggleKubeconfig($directory);
    FakeToolRegistry::install([[
        'tool' => 'stalwart', 'instance' => 'other-example-com', 'host' => 'other.example.com', 'namespace' => 'larakube-shared',
    ]]);

    Process::preventStrayProcesses();
    Process::fake(function ($process) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            default => Process::result(output: ''),
        };
    });

    $outerOutput = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:pause', [
        '--domain' => 'missing.example.com',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ], $outerOutput);
    $result = cloudAppsToggleResult($outerOutput->fetch());

    expect($exit)->toBe(1)
        ->and($result['success'])->toBeFalse()
        ->and($result['host'])->toBe('missing.example.com')
        ->and($result['error'])->toContain('No tool is registered at missing.example.com');
});
