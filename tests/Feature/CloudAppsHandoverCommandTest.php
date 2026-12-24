<?php

use App\Apps\AppSpecStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeToolRegistry;

/**
 * Runs a handover or handback against a faked cluster holding one install of "blog".
 *
 * @param  array<string, mixed>  $options
 * @param  list<string>  $ran  every kubectl command, in order
 * @param  list<string>  $patches  every body sent to `kubectl patch`
 * @return array{code: int, result: array<string, mixed>, registry: FakeToolRegistry}
 */
function handInstall(string $command, array $options, array &$ran, array &$patches, bool $installed = true, int $applyExit = 0): array
{
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    $registry = FakeToolRegistry::install($installed ? [[
        'tool' => 'blog',
        'instance' => 'blog-example-com',
        'host' => 'blog.example.com',
        'namespace' => 'larakube-guest-alpha01',
        'spec_configmap' => 'blog-app-spec-blog-example-com',
        'version' => '1.0.0',
    ]] : []);

    $specYaml = <<<'YAML'
schema: 1
name: Blog
slug: blog
version: 1.0.0
category: tools
description: A blog.
images:
  app:
    repository: example/blog
    tag: 1.0.0
    digest: sha256:eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee
components:
  - name: blog
    resources:
      requests:
        cpu: 100m
        memory: 256Mi
manifests:
  - file: manifests/shared.yaml
YAML;

    Process::preventStrayProcesses();
    Process::fake(function ($process) use (&$ran, &$patches, $specYaml, $applyExit) {
        $line = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $ran[] = $line;

        return match (true) {
            str_contains($line, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($line, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($line, 'version --client') => Process::result(output: '{"clientVersion":{"minor":"34"}}'),
            str_contains($line, 'get namespace') => Process::result(output: 'namespace/larakube-guest-alpha01'),
            str_contains($line, 'apply -f') => Process::result(output: 'serviceaccount/larakube-deployer-blog-example-com created', exitCode: $applyExit),
            str_contains($line, '{.data.token}') => Process::result(output: base64_encode('deploy-token')),
            str_contains($line, 'crt}') => Process::result(output: 'Q0EtREFUQQ=='),
            str_contains($line, 'cluster.server') => Process::result(output: 'https://203.0.113.10:6443'),
            str_contains($line, 'blog-app-spec-blog-example-com') && str_contains($line, 'patch') => tap(Process::result(output: 'configmap/blog-app-spec-blog-example-com patched'), function () use ($process, &$patches): void {
                $patches[] = (string) $process->input;
            }),
            str_contains($line, 'blog-app-spec-blog-example-com') => Process::result(output: (string) json_encode([
                'kind' => 'ConfigMap',
                'data' => ['spec.yaml' => $specYaml, 'meta.json' => json_encode(['version' => '1.0.0', 'bindings' => ['database' => 'blog_db']])],
            ])),
            default => Process::result(output: ''),
        };
    });

    $output = new BufferedOutput;
    $code = Artisan::call($command, ['app' => 'blog', '--domain' => 'blog.example.com', '--kubeconfig' => $kubeconfig, '--json' => true, ...$options], $output);
    $lines = preg_split('/\R/', trim($output->fetch())) ?: [];

    return ['code' => $code, 'result' => (array) json_decode((string) end($lines), true), 'registry' => $registry];
}

test('cloud:apps:handover makes the deploy-only credential and records that the install deploys from CI', function (): void {
    $ran = $patches = [];
    $run = handInstall('cloud:apps:handover', [], $ran, $patches);

    expect($run['code'])->toBe(0)
        ->and($run['result'])->toMatchArray([
            'success' => true,
            'host' => 'blog.example.com',
            'namespace' => 'larakube-guest-alpha01',
            'context' => 'larakube-deployer-blog-example-com',
        ])
        ->and($run['result']['kubeconfig'])->toContain('namespace: larakube-guest-alpha01')
        ->and($run['result']['kubeconfig'])->toContain('token: deploy-token');

    $meta = json_decode(json_decode($patches[0], true)['data']['meta.json'], true);
    expect($meta)->toBe(['version' => '1.0.0', 'bindings' => ['database' => 'blog_db'], AppSpecStore::DEPLOYS_FROM => 'ci'])
        ->and($run['registry']->stored[0][AppSpecStore::DEPLOYS_FROM])->toBe('ci')
        ->and(collect($ran)->contains(fn (string $line): bool => str_contains($line, 'delete') && str_contains($line, 'secret')))->toBeFalse();
});

test('cloud:apps:handover --rotate issues a new credential', function (): void {
    $ran = $patches = [];
    $run = handInstall('cloud:apps:handover', ['--rotate' => true], $ran, $patches);

    expect($run['code'])->toBe(0)
        ->and(collect($ran)->contains(fn (string $line): bool => str_contains($line, 'delete') && str_contains($line, 'larakube-deployer-blog-example-com-token')))->toBeTrue();
});

test('cloud:apps:handover refuses an app that is not installed at that address', function (): void {
    $ran = $patches = [];
    $run = handInstall('cloud:apps:handover', [], $ran, $patches, installed: false);

    expect($run['code'])->toBe(1)
        ->and($run['result']['success'])->toBeFalse()
        ->and((string) $run['result']['error'])->toContain("isn't installed at blog.example.com")
        ->and($run['result']['kubeconfig'])->toBeNull()
        ->and(collect($ran)->contains(fn (string $line): bool => str_contains($line, 'apply -f')))->toBeFalse();
});

test('cloud:apps:handover records nothing when the credential could not be made', function (): void {
    $ran = $patches = [];
    $run = handInstall('cloud:apps:handover', [], $ran, $patches, applyExit: 1);

    expect($run['code'])->toBe(1)
        ->and($run['result']['kubeconfig'])->toBeNull()
        ->and($patches)->toBeEmpty()
        ->and($run['registry']->stored[0])->not->toHaveKey(AppSpecStore::DEPLOYS_FROM);
});

test('cloud:apps:handback removes the credential and gives the install back to LaraKube Cloud', function (): void {
    $ran = $patches = [];
    $run = handInstall('cloud:apps:handback', [], $ran, $patches);

    expect($run['code'])->toBe(0)
        ->and($run['result'])->toMatchArray(['success' => true, 'namespace' => 'larakube-guest-alpha01']);

    foreach (['rolebinding/larakube-deployer-blog-example-com', 'role/larakube-deployer-blog-example-com', 'secret/larakube-deployer-blog-example-com-token', 'serviceaccount/larakube-deployer-blog-example-com'] as $resource) {
        expect(collect($ran)->contains(fn (string $line): bool => str_contains($line, 'delete') && str_contains($line, $resource)))->toBeTrue();
    }

    $meta = json_decode(json_decode($patches[0], true)['data']['meta.json'], true);
    expect($meta[AppSpecStore::DEPLOYS_FROM])->toBe('cloud')
        ->and($run['registry']->stored[0][AppSpecStore::DEPLOYS_FROM])->toBe('cloud');
});
