<?php

use App\Commands\Cloud\CloudAppsRunCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeToolRegistry;

/** @return array<string, mixed> */
function cloudAppsRunResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

/**
 * A kubeconfig, a command file, and a cluster with one app whose exec answers as given.
 *
 * @return array{0: array<string, mixed>, 1: list<string>}
 */
function cloudAppsRun(string $command, int $exitCode = 0, string $replicas = '1', string $part = 'web'): array
{
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");
    file_put_contents($file = $directory->path('command.json'), json_encode(['command' => $command]));
    FakeToolRegistry::install([['tool' => 'james-blog', 'instance' => 'blog-example-com', 'host' => 'blog.example.com', 'namespace' => 'larakube-guest-abc']]);

    $execs = [];
    Process::preventStrayProcesses();
    Process::fake(function ($process) use (&$execs, $exitCode, $replicas) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($cmd, "jsonpath='{.spec.replicas}'") => Process::result(output: $replicas),
            str_contains($cmd, ' exec ') => (function () use (&$execs, $cmd, $exitCode) {
                $execs[] = $cmd;

                return Process::result(output: "Imported 12 records.\n", exitCode: $exitCode);
            })(),
            default => Process::result(output: ''),
        };
    });

    $exit = Artisan::call('cloud:apps:run', ['--kubeconfig' => $kubeconfig, '--domain' => 'blog.example.com', '--command-file' => $file, '--part' => $part, '--json' => true]);

    return [['exit' => $exit, ...cloudAppsRunResult(Artisan::output())], $execs];
}

test('cloud:apps:run runs the command in the app\'s web part and reports how it ended', function (): void {
    [$result, $execs] = cloudAppsRun('php artisan pb:import --fresh');

    expect($result)->toMatchArray(['exit' => 0, 'success' => true, 'host' => 'blog.example.com', 'part' => 'james-blog-blog-example-com', 'exit_code' => 0, 'error' => null])
        ->and($execs)->toHaveCount(1)
        ->and($execs[0])->toContain('exec -n larakube-guest-abc deploy/james-blog-blog-example-com -- sh -c')
        ->and($execs[0])->toContain("'php artisan pb:import --fresh'");
});

test('cloud:apps:run fails with the command\'s exit code', function (): void {
    [$result] = cloudAppsRun('php artisan nope', exitCode: 3);

    expect($result)->toMatchArray(['exit' => 1, 'success' => false, 'exit_code' => 3, 'error' => 'The command ended with exit code 3.']);
});

test('cloud:apps:run refuses a paused app and a command that is empty or has more than one line', function (string $command, string $replicas, string $says): void {
    [$result, $execs] = cloudAppsRun($command, replicas: $replicas);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain($says)
        ->and($execs)->toBeEmpty();
})->with([
    'paused' => ['php artisan migrate', '0', 'paused'],
    'empty' => ['  ', '1', 'no command'],
    'two lines' => ["ls\nrm -rf /", '1', 'one line'],
]);

test('cloud:apps:run refuses a part the app does not have instead of running elsewhere', function (string $part, string $says): void {
    [$result, $execs] = cloudAppsRun('php artisan pb:import', part: $part);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain($says)
        ->and($execs)->toBeEmpty();
})->with([
    'no worker' => ['worker', 'has no worker part'],
    'unknown' => ['database', '--part is one of'],
]);

test('each part maps to its own Deployment', function (): void {
    $deployments = ['queue-worker-app-blog', 'queue-worker-app-worker-blog', 'queue-worker-app-scheduler-blog'];

    expect(CloudAppsRunCommand::deploymentFor($deployments, 'web'))->toBe('queue-worker-app-blog')
        ->and(CloudAppsRunCommand::deploymentFor($deployments, 'worker'))->toBe('queue-worker-app-worker-blog')
        ->and(CloudAppsRunCommand::deploymentFor($deployments, 'scheduler'))->toBe('queue-worker-app-scheduler-blog')
        ->and(CloudAppsRunCommand::deploymentFor(['blog'], 'scheduler'))->toBeNull();
});
