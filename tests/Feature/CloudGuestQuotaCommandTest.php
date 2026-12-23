<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;

/** @return array<string, mixed> */
function cloudGuestQuotaRun(array $options): array
{
    $directory = TemporaryDirectory::make();
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    $output = new BufferedOutput;
    $code = Artisan::call('cloud:guest:quota', ['token' => 'alpha01', '--kubeconfig' => $kubeconfig, '--json' => true, ...$options], $output);
    $lines = preg_split('/\R/', trim($output->fetch())) ?: [];

    return ['code' => $code, 'result' => (array) json_decode((string) end($lines), true)];
}

test('cloud:guest:quota applies the new limits to the guest namespace and reports them', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*' => Process::result(output: "resourcequota/guest-quota configured\n"),
    ]);

    $run = cloudGuestQuotaRun(['--memory' => '2Gi', '--cpu' => '1.5', '--storage' => '10Gi', '--pods' => '30']);

    expect($run['code'])->toBe(0)
        ->and($run['result'])->toMatchArray([
            'success' => true,
            'namespace' => 'larakube-guest-alpha01',
            'quota' => ['memory' => '2Gi', 'cpu' => '1.5', 'storage' => '10Gi', 'pods' => 30],
        ]);

    Process::assertRan(function ($process): bool {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'apply');
    });
});

test('cloud:guest:quota refuses a limit Kubernetes would not understand, before touching the cluster', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    $run = cloudGuestQuotaRun(['--memory' => 'lots']);

    expect($run['code'])->toBe(1)
        ->and($run['result']['success'])->toBeFalse()
        ->and((string) $run['result']['error'])->toContain('memory');
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'apply'));
});
