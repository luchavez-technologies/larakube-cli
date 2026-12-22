<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeToolRegistry;

/** @return array<string, mixed> */
function cloudAppsUpdateResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

function cloudAppsUpdateKubeconfig(TemporaryDirectory $directory): string
{
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return $kubeconfig;
}

/**
 * Stands in for app:update, recording what it was asked and answering with $exit.
 *
 * @param  list<array<string, mixed>>  $calls
 */
function cloudAppsUpdateFakeAppUpdate(array &$calls, int $exit = 0): void
{
    app(Kernel::class)->registerCommand(new class($calls, $exit) extends Command
    {
        protected $signature = 'app:update {environment=local} {--app=} {--release=} {--domain=} {--context=} {--force} {--approve-critical} {--json}';

        /** @param  list<array<string, mixed>>  $calls */
        public function __construct(private array &$calls, private readonly int $exit)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->calls[] = ['app' => $this->option('app'), 'release' => $this->option('release'), 'domain' => $this->option('domain'), 'force' => (bool) $this->option('force'), 'approve_critical' => (bool) $this->option('approve-critical')];
            if ($this->exit !== 0) {
                $this->error('Blog v2.0.0 is marked breaking; take a backup before upgrading. Pass --force after backing up.');
            }

            return $this->exit;
        }
    });
}

/** Fakes kubectl for one install of blog at blog.example.com, whose Deployment starts when $starts. */
function cloudAppsUpdateCluster(bool $starts): void
{
    FakeToolRegistry::install([[
        'tool' => 'blog', 'instance' => 'blog-example-com', 'host' => 'blog.example.com', 'namespace' => 'larakube-blog', 'version' => '1.0.0',
    ]]);
    Process::preventStrayProcesses();
    Process::fake(function ($process) use ($starts) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($cmd, 'get deployment') => Process::result(output: (string) json_encode(['items' => [
                ['metadata' => ['name' => 'blog-example-com'], 'spec' => ['replicas' => 1]],
                ['metadata' => ['name' => 'blog-example-com-paused-worker'], 'spec' => ['replicas' => 0]],
            ]])),
            str_contains($cmd, 'rollout status deployment/blog-example-com ') => Process::result(output: '', exitCode: $starts ? 0 : 1),
            default => Process::result(output: ''),
        };
    });
}

test('refuses Plex Commons, a bad slug, a missing host and a missing release before touching the server', function (array $options, string $error): void {
    Process::fake();

    expect(Artisan::call('cloud:apps:update', [...$options, '--json' => true]))->toBe(1)
        ->and(cloudAppsUpdateResult(Artisan::output())['error'])->toContain($error);
    Process::assertNothingRan();
})->with([
    'plex' => [['app' => 'plex', '--domain' => 'a.example.com', '--release' => '1.0.0'], 'cannot update plex'],
    'bad slug' => [['app' => '../bad', '--domain' => 'a.example.com', '--release' => '1.0.0'], 'cannot update ../bad'],
    'no host' => [['app' => 'blog', '--release' => '1.0.0'], 'Pass --domain'],
    'bad host' => [['app' => 'blog', '--domain' => 'not a host', '--release' => '1.0.0'], 'not a valid host'],
    'no release' => [['app' => 'blog', '--domain' => 'blog.example.com'], 'Pass --release'],
]);

test('updates the install at that host, keeps its answers, and waits for the new version to start', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    cloudAppsUpdateCluster(starts: true);
    $calls = [];
    cloudAppsUpdateFakeAppUpdate($calls);

    $output = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:update', ['app' => 'blog', '--domain' => 'Blog.Example.com', '--release' => '1.1.0', '--kubeconfig' => cloudAppsUpdateKubeconfig($directory), '--json' => true], $output);

    expect($exit)->toBe(0)
        ->and(cloudAppsUpdateResult($output->fetch()))->toMatchArray(['success' => true, 'host' => 'blog.example.com', 'from' => '1.0.0', 'release' => '1.1.0', 'applied' => true, 'error' => null])
        ->and($calls)->toBe([['app' => 'blog', 'release' => '1.1.0', 'domain' => 'blog.example.com', 'force' => false, 'approve_critical' => false]]);
    // A part scaled to zero (paused) isn't waited on.
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'paused-worker --timeout'));
});

test('passes on the approval to update a critical platform package', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    cloudAppsUpdateCluster(starts: true);
    $calls = [];
    cloudAppsUpdateFakeAppUpdate($calls);

    $exit = Artisan::call('cloud:apps:update', ['app' => 'blog', '--domain' => 'blog.example.com', '--release' => '1.1.0', '--approve-critical' => true, '--kubeconfig' => cloudAppsUpdateKubeconfig($directory), '--json' => true], new BufferedOutput);

    expect($exit)->toBe(0)
        ->and($calls[0]['approve_critical'])->toBeTrue();
});

test('a new version that never starts fails the update, saying it was applied', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    cloudAppsUpdateCluster(starts: false);
    $calls = [];
    cloudAppsUpdateFakeAppUpdate($calls);

    $output = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:update', ['app' => 'blog', '--domain' => 'blog.example.com', '--release' => '1.1.0', '--kubeconfig' => cloudAppsUpdateKubeconfig($directory), '--json' => true], $output);
    $result = cloudAppsUpdateResult($output->fetch());

    expect($exit)->toBe(1)
        ->and($result)->toMatchArray(['success' => false, 'applied' => true])
        ->and($result['error'])->toContain("blog-example-com didn't start within 5 minutes");
});

test('a breaking release is never forced: app:update refuses it and nothing waits', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    cloudAppsUpdateCluster(starts: true);
    $calls = [];
    cloudAppsUpdateFakeAppUpdate($calls, exit: 1);

    $output = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:update', ['app' => 'blog', '--domain' => 'blog.example.com', '--release' => '2.0.0', '--kubeconfig' => cloudAppsUpdateKubeconfig($directory), '--json' => true], $output);
    $result = cloudAppsUpdateResult($output->fetch());

    expect($exit)->toBe(1)
        ->and($result)->toMatchArray(['success' => false, 'applied' => false])
        ->and($result['error'])->toContain('marked breaking');
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'rollout status'));
});

test('an app not installed at that host is refused before anything changes', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    cloudAppsUpdateCluster(starts: true);
    $calls = [];
    cloudAppsUpdateFakeAppUpdate($calls);

    expect(Artisan::call('cloud:apps:update', ['app' => 'blog', '--domain' => 'other.example.com', '--release' => '1.1.0', '--kubeconfig' => cloudAppsUpdateKubeconfig($directory), '--json' => true]))->toBe(1)
        ->and(cloudAppsUpdateResult(Artisan::output())['error'])->toContain("isn't installed at other.example.com")
        ->and($calls)->toBeEmpty();
});
