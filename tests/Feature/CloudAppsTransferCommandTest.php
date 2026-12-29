<?php

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;

/** Both servers' kubeconfigs as LaraKube Cloud makes them: the same names in each. */
function cloudTransferKubeconfig(TemporaryDirectory $directory, string $file, string $server): string
{
    $path = $directory->path($file);
    file_put_contents($path, Yaml::dump([
        'apiVersion' => 'v1', 'kind' => 'Config', 'current-context' => 'larakube-cloud-installer',
        'clusters' => [['name' => 'server', 'cluster' => ['server' => $server]]],
        'users' => [['name' => 'installer', 'user' => ['token' => 'not-a-real-token']]],
        'contexts' => [['name' => 'larakube-cloud-installer', 'context' => ['cluster' => 'server', 'user' => 'installer']]],
    ], 6));

    return $path;
}

/** Stands in for app:transfer, recording what it was asked and printing the steps it "ran". */
function cloudTransferStub(object $seen, int $exit, array $steps, string $last = ''): void
{
    app(Kernel::class)->registerCommand(new class($seen, $exit, $steps, $last) extends Command
    {
        protected $signature = 'app:transfer {environment} {--app=} {--domain=} {--from-context=} {--context=} {--force}';

        public function __construct(private object $seen, private int $exit, private array $steps, private string $last)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->seen->options = array_intersect_key($this->options(), array_flip(['app', 'domain', 'from-context', 'context', 'force']));
            foreach ($this->steps as $step) {
                $this->line("::step {$step}");
            }
            if ($this->last !== '') {
                $this->line($this->last);
            }

            return $this->exit;
        }
    });
}

function cloudTransferFakes(?object $seen = null): void
{
    Process::preventStrayProcesses();
    Process::fake(function ($process) use ($seen) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($cmd, 'jsonpath={.current-context}')) {
            preg_match('/--kubeconfig (\S+)/', $cmd, $m);
            if ($seen !== null && str_contains($m[1], 'larakube-moving-from-')) {
                $seen->fromFile = $m[1];
            }

            return Process::result(output: (string) Yaml::parse((string) file_get_contents($m[1]))['current-context']);
        }

        return Process::result(output: str_contains($cmd, '--flatten') ? "apiVersion: v1\nkind: Config\n" : '');
    });
}

/** @return array<string, mixed> */
function cloudTransferResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

test('cloud:apps:transfer gives each server a context of its own, though both kubeconfigs use the same names', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $to = cloudTransferKubeconfig($directory, 'to.kubeconfig', 'https://203.0.113.20:6443');
    $from = cloudTransferKubeconfig($directory, 'from.kubeconfig', 'https://203.0.113.10:6443');
    $seen = new stdClass;
    cloudTransferFakes($seen);
    cloudTransferStub($seen, 0, ['checking', 'copying', 'pausing', 'filling', 'address']);

    // The folder the kubeconfigs arrive in is read-only in a real job.
    chmod($directory->path(), 0500);
    $out = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:transfer', ['--kubeconfig' => $to, '--from-kubeconfig' => $from, '--app' => 'flow', '--domain' => 'FLOW.example.com', '--json' => true], $out);
    chmod($directory->path(), 0700);

    $copy = $seen->fromFile;
    $renamed = Yaml::parse((string) file_get_contents($copy));

    expect($exit)->toBe(0)
        ->and($seen->options)->toBe(['app' => 'flow', 'domain' => 'flow.example.com', 'from-context' => 'larakube-cloud-installer-moving-from', 'context' => 'larakube-cloud-installer', 'force' => true])
        ->and($renamed['contexts'][0]['context'])->toBe(['cluster' => 'server-moving-from', 'user' => 'installer-moving-from'])
        ->and($renamed['clusters'][0])->toBe(['name' => 'server-moving-from', 'cluster' => ['server' => 'https://203.0.113.10:6443']])
        ->and(substr(sprintf('%o', fileperms($copy)), -3))->toBe('600')
        ->and(dirname($copy))->not->toBe($directory->path())
        ->and(cloudTransferResult($out->fetch()))->toBe(['success' => true, 'app' => 'flow', 'host' => 'flow.example.com', 'step' => 'address', 'error' => null]);
});

test('cloud:apps:transfer reports the step a failed move stopped at', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $to = cloudTransferKubeconfig($directory, 'to.kubeconfig', 'https://203.0.113.20:6443');
    $from = cloudTransferKubeconfig($directory, 'from.kubeconfig', 'https://203.0.113.10:6443');
    cloudTransferFakes();
    cloudTransferStub(new stdClass, 1, ['checking', 'copying'], 'Could not read from the old server: database flow_old. Nothing was changed.');

    $out = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:transfer', ['--kubeconfig' => $to, '--from-kubeconfig' => $from, '--app' => 'flow', '--domain' => 'flow.example.com', '--json' => true], $out);
    $result = cloudTransferResult($out->fetch());

    expect($exit)->toBe(1)
        ->and($result['step'])->toBe('copying')
        ->and($result['error'])->toContain('Could not read from the old server');
});

test('cloud:apps:transfer needs a kubeconfig for both servers', function (array $missing): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    cloudTransferFakes();
    $arguments = [
        '--kubeconfig' => cloudTransferKubeconfig($directory, 'to.kubeconfig', 'https://203.0.113.20:6443'),
        '--from-kubeconfig' => cloudTransferKubeconfig($directory, 'from.kubeconfig', 'https://203.0.113.10:6443'),
        '--app' => 'flow', '--domain' => 'flow.example.com', '--json' => true,
    ];

    $out = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:transfer', [...$arguments, ...$missing], $out);

    expect($exit)->toBe(1)->and(cloudTransferResult($out->fetch())['success'])->toBeFalse();
})->with([
    'no destination' => [['--kubeconfig' => '/nowhere/to.kubeconfig']],
    'no source' => [['--from-kubeconfig' => '/nowhere/from.kubeconfig']],
    'no app' => [['--app' => '']],
]);
