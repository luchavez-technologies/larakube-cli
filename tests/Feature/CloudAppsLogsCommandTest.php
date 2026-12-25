<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeToolRegistry;

/**
 * A kubeconfig and a cluster with one app whose `kubectl logs` answers as given.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: array<string, mixed>, 1: list<string>, 2: string}
 */
function cloudAppsLogs(array $options = [], string $logs = "2026-01-01T00:00:00Z Listening\n2026-01-01T00:00:01Z GET /up 200\n", int $exitCode = 0, string $error = ''): array
{
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");
    FakeToolRegistry::install([['tool' => 'james-blog', 'instance' => 'blog-example-com', 'host' => 'blog.example.com', 'namespace' => 'larakube-guest-abc']]);

    $reads = [];
    Process::preventStrayProcesses();
    Process::fake(function ($process) use (&$reads, $logs, $exitCode, $error) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($cmd, ' logs ') => (function () use (&$reads, $cmd, $logs, $exitCode, $error) {
                $reads[] = $cmd;

                return Process::result(output: $exitCode === 0 ? $logs : '', errorOutput: $error, exitCode: $exitCode);
            })(),
            default => Process::result(output: ''),
        };
    });

    $exit = Artisan::call('cloud:apps:logs', ['--kubeconfig' => $kubeconfig, '--domain' => 'blog.example.com', '--json' => true, ...$options]);
    $output = Artisan::output();
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return [['exit' => $exit, ...(array) json_decode((string) end($lines), true)], $reads, $output];
}

test('cloud:apps:logs reads the newest lines of the app\'s web part', function (): void {
    [$result, $reads, $output] = cloudAppsLogs();

    expect($result)->toMatchArray(['exit' => 0, 'success' => true, 'host' => 'blog.example.com', 'part' => 'james-blog-blog-example-com', 'lines' => 2, 'error' => null])
        ->and($reads)->toHaveCount(1)
        ->and($reads[0])->toContain('logs -n larakube-guest-abc deploy/james-blog-blog-example-com --tail=300 --timestamps --all-containers')
        ->and($reads[0])->not->toContain('--previous')
        ->and($output)->toContain('GET /up 200');
});

test('cloud:apps:logs reads the run before the last restart, within the line limit', function (): void {
    [$result, $reads] = cloudAppsLogs(['--previous' => true, '--lines' => '999999']);

    expect($result['success'])->toBeTrue()
        ->and($reads[0])->toContain('--tail=2000')
        ->and($reads[0])->toContain('--previous')
        ->and($reads[0])->not->toContain('--all-containers');
});

test('cloud:apps:logs says so when a part never restarted or has nothing running', function (array $options, string $error, string $says): void {
    [$result] = cloudAppsLogs($options, exitCode: 1, error: $error);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toBe($says);
})->with([
    'no earlier run' => [['--previous' => true], 'Error from server (BadRequest): previous terminated container "web" in pod "x" not found', "The app's web part hasn't restarted, so there is no earlier run to read."],
    'still starting' => [[], 'Error from server (BadRequest): container "web" in pod "x" is waiting to start: ContainerCreating', "The app's web part is still starting. Try again in a minute."],
    'paused' => [[], 'error: timed out waiting for the condition', "The app's web part is paused or has nothing running, so there is nothing to read."],
]);

test('cloud:apps:logs refuses a part the app does not have', function (): void {
    [$result, $reads] = cloudAppsLogs(['--part' => 'worker']);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toBe('This app has no worker part.')
        ->and($reads)->toBeEmpty();
});

test('cloud:apps:logs says nothing was printed for an empty log', function (): void {
    [$result, , $output] = cloudAppsLogs(logs: '');

    expect($result)->toMatchArray(['success' => true, 'lines' => 0])
        ->and($output)->toContain('Nothing has been printed yet.');
});
