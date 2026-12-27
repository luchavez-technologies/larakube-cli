<?php

use App\Enums\AppFramework;
use App\Enums\WorkspaceRuntime;
use App\Services\Workspace\WorkspaceSpec;
use Illuminate\Support\Facades\Process;

/**
 * Fakes a cluster. $existing seeds namespaces labelled as workspaces; $seen collects
 * the manifests and Secrets the command applied and every command line it ran.
 *
 * @param  list<string>  $existing
 * @param  array{manifest: ?string, secret: ?array, commands: list<string>}|null  $seen
 */
function fakeWorkspaceCluster(?array &$seen, array $existing = [], array $secret = []): void
{
    $seen = ['manifest' => null, 'secret' => null, 'commands' => []];

    Process::fake(function ($process) use (&$seen, $existing, $secret) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $seen['commands'][] = $cmd;

        if (str_contains($cmd, ' apply -f -')) {
            $input = (string) $process->input;
            $object = json_decode($input, true);
            if (($object['kind'] ?? null) === 'Secret') {
                $seen['secret'] = $object;
            } else {
                $seen['manifest'] = $input;
            }

            return Process::result(output: 'configured');
        }

        if (str_contains($cmd, 'ssh-keygen')) {
            $file = $process->command[array_search('-f', $process->command, true) + 1];
            file_put_contents($file, 'PRIVATE-KEY');
            file_put_contents($file.'.pub', 'ssh-ed25519 AAAA workspace');

            return Process::result();
        }

        if (str_contains($cmd, 'get namespace')) {
            $wanted = preg_match('#luchtech\.dev/workspace=([a-z0-9-]+)#', $cmd, $match) === 1 ? [$match[1]] : null;
            $names = $wanted === null ? $existing : array_values(array_intersect($existing, $wanted));

            return Process::result(output: json_encode(['items' => array_map(fn (string $name): array => [
                'metadata' => ['labels' => ['luchtech.dev/workspace' => $name], 'annotations' => [
                    'luchtech.dev/workspace-repo' => '"https://github.com/acme/app"',
                    'luchtech.dev/workspace-branch' => '"main"',
                    'luchtech.dev/workspace-size' => '"standard"',
                ]],
            ], $names)]));
        }

        if (str_contains($cmd, 'get deployment workspace')) {
            return Process::result(output: json_encode(['spec' => ['replicas' => 1], 'status' => ['readyReplicas' => 1]]));
        }

        if (preg_match('#get secret workspace .*jsonpath=.\{\.data\.([a-z.\\\\-]+)\}#', $cmd, $m) === 1) {
            $key = str_replace('\\', '', $m[1]);

            return Process::result(output: isset($secret[$key]) ? base64_encode($secret[$key]) : '');
        }

        return Process::result(output: 'ok');
    });
}

function workspaceCreate(array $extra = []): Illuminate\Testing\PendingCommand
{
    return test()->artisan('workspace:create', $extra + [
        '--context' => 'orbstack',
        '--name' => 'api',
        '--repo' => 'https://github.com/acme/app',
        '--no-interaction' => true,
    ]);
}

test('the manifest keeps the workspace away from the cluster API and bounded in size', function (): void {
    $manifest = (new WorkspaceSpec)->manifest(['name' => 'api', 'repo' => 'https://github.com/acme/app', 'branch' => 'feature/x', 'size' => 'small', 'gitName' => 'Dev', 'gitEmail' => 'dev@example.com', 'framework' => AppFramework::LARAVEL, 'runtime' => WorkspaceRuntime::PHP, 'runtimeVersion' => '8.4']);

    expect($manifest)->toContain('name: ws-api')
        ->toContain('automountServiceAccountToken: false')
        ->toContain('kind: NetworkPolicy')
        ->toContain('kind: ResourceQuota')
        ->toContain('limits.memory: 2Gi')
        ->toContain('value: "feature/x"')
        ->toContain('image: '.WorkspaceSpec::image(WorkspaceRuntime::PHP, '8.4'))
        // Egress is limited to name lookups and git/package traffic on 22, 80 and 443.
        ->not->toContain('port: 6443');
});

test('a repository on a self-hosted git server opens only the SSH port its URL names', function (): void {
    $spec = new WorkspaceSpec;
    $base = ['name' => 'api', 'branch' => 'main', 'size' => 'small', 'gitName' => 'Dev', 'gitEmail' => 'dev@example.com', 'framework' => AppFramework::LARAVEL, 'runtime' => WorkspaceRuntime::PHP, 'runtimeVersion' => '8.4'];

    expect(WorkspaceSpec::validRepo('ssh://git@git.example.com:2222/acme/app.git'))->toBeTrue()
        ->and(WorkspaceSpec::gitPort('ssh://git@git.example.com:2222/acme/app.git'))->toBe(2222)
        ->and(WorkspaceSpec::gitPort('https://github.com/acme/app'))->toBeNull()
        ->and($spec->manifest($base + ['repo' => 'ssh://git@git.example.com:2222/acme/app.git']))->toContain('port: 2222')
        ->and($spec->manifest($base + ['repo' => 'https://github.com/acme/app']))->not->toContain('2222');
});

test('workspace:create applies the manifest and keeps a secret with a deploy key and no editor password', function (): void {
    fakeWorkspaceCluster($seen);

    workspaceCreate()->expectsOutputToContain("Workspace 'api' is running")->assertExitCode(0);

    expect($seen['manifest'])->toContain('name: ws-api')
        ->and($seen['secret']['metadata']['name'])->toBe('workspace')
        ->and(base64_decode($seen['secret']['data']['deploy-key.pub']))->toBe('ssh-ed25519 AAAA workspace')
        ->and($seen['secret']['data'])->not->toHaveKey('password');
});

test('workspace:create run again keeps the deploy key that is already in the cluster', function (): void {
    fakeWorkspaceCluster($seen, secret: ['deploy-key' => 'KEPT-PRIVATE', 'deploy-key.pub' => 'ssh-ed25519 KEPT']);

    workspaceCreate()->assertExitCode(0);

    expect(base64_decode($seen['secret']['data']['deploy-key']))->toBe('KEPT-PRIVATE');
    Process::assertNotRan(fn ($process): bool => is_array($process->command) && in_array('ssh-keygen', $process->command, true));
});

test('workspace:create refuses a bad name, repository, branch or size without touching the cluster', function (array $flags, string $message): void {
    fakeWorkspaceCluster($seen);

    workspaceCreate($flags)->expectsOutputToContain($message)->assertExitCode(1);

    expect($seen['manifest'])->toBeNull();
})->with([
    'name' => [['--name' => 'Bad_Name'], 'lowercase letters'],
    'repo' => [['--repo' => 'ftp://example.com/x'], 'not a repository URL'],
    'branch' => [['--branch' => 'a..b'], 'not a usable branch'],
    'size' => [['--size' => 'huge'], "Unknown size 'huge'"],
]);

test('workspace:create needs to be told which server when it cannot ask', function (): void {
    fakeWorkspaceCluster($seen);

    expect(fn () => $this->artisan('workspace:create', ['--name' => 'api', '--repo' => 'https://github.com/acme/app', '--no-interaction' => true])->run())
        ->toThrow(App\Exceptions\MissingFlagException::class)
        ->and($seen['manifest'])->toBeNull();
});

test('workspace:list reports each workspace with its status as JSON and never the private deploy key', function (): void {
    fakeWorkspaceCluster($seen, ['api'], ['deploy-key' => 'PRIVATE-PART', 'deploy-key.pub' => 'ssh-ed25519 KEPT']);

    $this->artisan('workspace:list', ['--context' => 'orbstack', '--json' => true, '--no-interaction' => true])
        ->expectsOutputToContain('"status":"running"')
        ->doesntExpectOutputToContain('PRIVATE-PART')
        ->assertExitCode(0);
});

test('workspace:suspend scales the workspace to zero and workspace:resume brings it back', function (): void {
    fakeWorkspaceCluster($seen, ['api']);

    $this->artisan('workspace:suspend', ['--context' => 'orbstack', '--name' => 'api', '--no-interaction' => true])->assertExitCode(0);
    $this->artisan('workspace:resume', ['--context' => 'orbstack', '--name' => 'api', '--no-interaction' => true])->assertExitCode(0);

    expect(implode("\n", $seen['commands']))->toContain('scale deployment/workspace -n ws-api --replicas=0')
        ->toContain('scale deployment/workspace -n ws-api --replicas=1');
});

test('workspace:remove deletes only a namespace that is a workspace', function (): void {
    fakeWorkspaceCluster($seen, ['api']);

    $this->artisan('workspace:remove', ['--context' => 'orbstack', '--name' => 'api', '--force' => true, '--no-interaction' => true])->assertExitCode(0);
    $this->artisan('workspace:remove', ['--context' => 'orbstack', '--name' => 'other', '--force' => true, '--no-interaction' => true])->assertExitCode(1);

    $deletes = array_values(array_filter($seen['commands'], fn (string $c): bool => str_contains($c, ' delete namespace')));

    expect($deletes)->toHaveCount(1)->and($deletes[0])->toContain('ws-api');
});

test('workspace:options lists the sizes for a GUI to draw', function (): void {
    $this->artisan('workspace:options', ['--json' => true])
        ->expectsOutputToContain('"defaultSize":"standard"')
        ->assertExitCode(0);
});

test('every framework has a runtime, a dev command and dev ports', function (AppFramework $framework): void {
    expect($framework->workspaceRuntime())->toBeInstanceOf(WorkspaceRuntime::class)
        ->and($framework->devCommand())->not->toBeEmpty()
        ->and($framework->devPorts())->not->toBeEmpty();
})->with(AppFramework::cases());

test('every runtime offers versions, with a default among them', function (WorkspaceRuntime $runtime): void {
    expect($runtime->versions())->not->toBeEmpty()
        ->and($runtime->versions())->toContain($runtime->defaultVersion());
})->with(WorkspaceRuntime::cases());

test('the manifest exposes the framework\'s dev ports on the pod and the Service', function (): void {
    $manifest = (new WorkspaceSpec)->manifest(['name' => 'api', 'repo' => 'https://github.com/acme/app', 'branch' => 'main', 'size' => 'small', 'gitName' => 'Dev', 'gitEmail' => 'dev@example.com', 'framework' => AppFramework::NEXTJS, 'runtime' => WorkspaceRuntime::NODE, 'runtimeVersion' => '24']);

    expect($manifest)->toContain('containerPort: 3000')
        ->toContain('name: dev-3000')
        ->toContain('image: '.WorkspaceSpec::image(WorkspaceRuntime::NODE, '24'));
});

test('workspace:options lists runtimes and frameworks with their dev commands', function (): void {
    Illuminate\Support\Facades\Artisan::call('workspace:options', ['--json' => true]);

    $options = json_decode(trim(Illuminate\Support\Facades\Artisan::output()), true);
    $laravel = collect($options['frameworks'])->firstWhere('value', 'laravel');

    expect($laravel['runtime'])->toBe('php')
        ->and($laravel['devCommand'])->toBe('composer run dev')
        ->and(collect($options['runtimes'])->firstWhere('value', 'python')['versions'])->toContain('3.13');
});

test('workspace:images also lists the builder images that new pulls', function (): void {
    Illuminate\Support\Facades\Artisan::call('workspace:images', ['--json' => true]);

    $result = json_decode(trim(Illuminate\Support\Facades\Artisan::output()), true);

    expect(array_column($result['builders'], 'image'))->toBe([
        'ghcr.io/luchavez-technologies/larakube-builder/php:8.6',
        'ghcr.io/luchavez-technologies/larakube-builder/php:8.5',
        'ghcr.io/luchavez-technologies/larakube-builder/php:8.4',
        'ghcr.io/luchavez-technologies/larakube-builder/php:8.3',
        'ghcr.io/luchavez-technologies/larakube-builder/python:3.12',
    ]);
});

test('workspace:images lists the published images the CLI pulls, one per version', function (): void {
    Illuminate\Support\Facades\Artisan::call('workspace:images', ['--json' => true]);

    $result = json_decode(trim(Illuminate\Support\Facades\Artisan::output()), true);
    $images = collect($result['images']);
    $published = collect(WorkspaceRuntime::cases())->filter(fn (WorkspaceRuntime $r): bool => $r->published());

    expect($images->firstWhere('image', 'ghcr.io/luchavez-technologies/larakube-workspace/php:8.4'))->not->toBeNull()
        ->and($images->pluck('runtime')->unique()->sort()->values()->all())->toBe($published->map(fn (WorkspaceRuntime $r): string => $r->value)->sort()->values()->all())
        ->and($images)->toHaveCount($published->sum(fn (WorkspaceRuntime $r): int => count($r->versions())));
});

test('workspace:create pulls the published image and pulls it again on every start', function (): void {
    fakeWorkspaceCluster($seen);

    workspaceCreate(['--framework' => 'nextjs', '--context' => 'larakube-203.0.113.9'])->assertExitCode(0);

    expect($seen['manifest'])->toContain('image: ghcr.io/luchavez-technologies/larakube-workspace/node:24')
        ->toContain('imagePullPolicy: Always');
    Process::assertNotRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'docker'));
});

test('workspace:create refuses a runtime with no published image unless a custom one is given', function (): void {
    fakeWorkspaceCluster($seen);

    workspaceCreate(['--framework' => 'django'])->expectsOutputToContain('no published Python workspace image')->assertExitCode(1);

    expect($seen['manifest'])->toBeNull();

    workspaceCreate(['--framework' => 'django', '--image' => 'registry.example.com/team/workspace-python:3.13'])->assertExitCode(0);

    expect($seen['manifest'])->toContain('image: registry.example.com/team/workspace-python:3.13')
        ->toContain('imagePullPolicy: IfNotPresent');
});

test('workspace:create refuses an image reference that is not one', function (): void {
    fakeWorkspaceCluster($seen);

    workspaceCreate(['--image' => 'x; rm -rf /'])->expectsOutputToContain('is not an image reference')->assertExitCode(1);
});

test('workspace:options says which runtimes have an image', function (): void {
    Illuminate\Support\Facades\Artisan::call('workspace:options', ['--json' => true]);

    $options = json_decode(trim(Illuminate\Support\Facades\Artisan::output()), true);

    expect(collect($options['runtimes'])->firstWhere('value', 'php')['published'])->toBeTrue()
        ->and(collect($options['runtimes'])->firstWhere('value', 'python')['published'])->toBeFalse()
        ->and(collect($options['frameworks'])->firstWhere('value', 'django')['available'])->toBeFalse()
        ->and(collect($options['frameworks'])->firstWhere('value', 'laravel')['available'])->toBeTrue();
});

test('a local cluster that shares the computer\'s Docker gets the image pulled here and starts from that copy', function (): void {
    fakeWorkspaceCluster($seen);

    workspaceCreate(['--framework' => 'nextjs'])->assertExitCode(0);

    Process::assertRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, "pull 'ghcr.io/luchavez-technologies/larakube-workspace/node:24'"));
    expect($seen['manifest'])->toContain('imagePullPolicy: IfNotPresent');
});

test('the workspace runs no editor web page: nothing is exposed but the app\'s dev ports, and no visitor is let in', function (): void {
    $manifest = (new WorkspaceSpec)->manifest(['name' => 'api', 'repo' => 'https://github.com/acme/app', 'branch' => 'main', 'size' => 'small', 'gitName' => 'Dev', 'gitEmail' => 'dev@example.com', 'framework' => AppFramework::LARAVEL, 'runtime' => WorkspaceRuntime::PHP, 'runtimeVersion' => '8.4']);

    expect($manifest)->toContain('ingress: []')
        ->toContain('exec sleep infinity')
        ->toContain('workspace-editor-setup')
        ->not->toContain('8080')
        ->not->toContain('PASSWORD')
        ->not->toContain('code-server');
});

test('workspace:open without a terminal prints the app address and the editor command, then holds the tunnel', function (): void {
    fakeWorkspaceCluster($seen, ['api']);

    $this->artisan('workspace:open', ['--context' => 'orbstack', '--name' => 'api', '--json' => true, '--no-interaction' => true])
        ->expectsOutputToContain('exec -it deploy/workspace -- fresh /home/coder/project')
        ->doesntExpectOutputToContain('"url":"http:\/\/127.0.0.1:8080')
        ->doesntExpectOutputToContain('Password')
        ->assertExitCode(0);

    $tunnel = collect($seen['commands'])->first(fn (string $c): bool => str_contains($c, 'port-forward svc/workspace'));

    expect($tunnel)->not->toBeNull()
        ->and($tunnel)->not->toContain(':8080');
});
