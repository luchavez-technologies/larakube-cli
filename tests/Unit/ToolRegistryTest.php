<?php

use App\Enums\ClusterTool;
use App\Exceptions\ClusterAccessRefused;
use App\Services\ToolRegistry;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeToolRegistry;

function toolRegistryRows(): array
{
    return [
        ['tool' => 'forge', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'aliases' => []],
        ['tool' => 'openbao', 'instance' => 'data-example-com', 'host' => 'data.example.com'],
        ['tool' => 'openbao', 'instance' => 'cms-example-com', 'host' => 'cms.example.com'],
    ];
}

test('reads the registry Secret and parses its list', function (): void {
    Process::fake(['*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode(toolRegistryRows())))]);

    $registry = ToolRegistry::on('kubectl');

    expect($registry->rows())->toHaveCount(3)
        ->and($registry->hosts(ClusterTool::OPENBAO))->toBe(['data.example.com', 'cms.example.com']);
    Process::assertRan(fn (PendingProcess $p) => $p->command === "kubectl get secret larakube-tools-registry -n larakube-shared -o jsonpath='{.data.registry\\.json}'");
});

test('a missing Secret reads as an empty registry', function (): void {
    Process::fake(['*' => Process::result(output: '', exitCode: 1)]);

    expect(ToolRegistry::on('kubectl')->rows())->toBeEmpty();
});

test('no instance given means the tool\'s sole row, never a guess between several', function (): void {
    $registry = FakeToolRegistry::install(toolRegistryRows());

    expect($registry->entryBySlug('forge')['host'] ?? null)->toBe('jobs.example.com')
        ->and($registry->entry(ClusterTool::OPENBAO))->toBeNull()
        ->and($registry->host(ClusterTool::OPENBAO, 'cms-example-com'))->toBe('cms.example.com');
});

test('a host resolves to its registered instance, or derives one when unregistered', function (): void {
    $registry = FakeToolRegistry::install(toolRegistryRows());

    expect($registry->instanceForHost(ClusterTool::OPENBAO, 'https://CMS.example.com/'))->toBe('cms-example-com')
        ->and($registry->instanceForHost(ClusterTool::OPENBAO, 'new.example.com'))->toBe('new-example-com')
        ->and($registry->targetsForHost(ClusterTool::OPENBAO, ''))->toBe(['data-example-com', 'cms-example-com'])
        ->and(FakeToolRegistry::install([])->targetsForHost(ClusterTool::OPENBAO, ''))->toBe(['']);
});

test('register heals a legacy row but never overwrites a different instance', function (): void {
    $registry = FakeToolRegistry::install([['tool' => 'openbao', 'instance' => '', 'host' => 'secrets.example.com']]);
    $registry->register(ClusterTool::OPENBAO, ['host' => 'secrets.example.com'], 'secrets-example-com');

    expect($registry->stored)->toHaveCount(1)
        ->and($registry->stored[0]['instance'])->toBe('secrets-example-com');

    $registry->register(ClusterTool::OPENBAO, ['host' => 'other.example.com'], 'other-example-com');

    expect($registry->stored)->toHaveCount(2);
});

test('aliases and unregistering change only the matched row', function (): void {
    $registry = FakeToolRegistry::install(toolRegistryRows());

    $registry->addAlias(ClusterTool::OPENBAO, 'vault.example.com', 'data-example-com');
    $registry->unregister(ClusterTool::OPENBAO, 'cms-example-com');

    expect($registry->aliases(ClusterTool::OPENBAO, 'data-example-com'))->toBe(['vault.example.com'])
        ->and($registry->instanceSlugs(ClusterTool::OPENBAO))->toBe(['data-example-com'])
        ->and($registry->entryBySlug('forge')['aliases'] ?? null)->toBe([])
        ->and($registry->writes)->toHaveCount(2);
});

test('register compares resourceVersion and retries when a concurrent write conflicts', function (): void {
    $initial = [['tool' => 'forge', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'aliases' => []]];
    $concurrent = [
        ...$initial,
        ['tool' => 'forge', 'instance' => 'cms-example-com', 'host' => 'cms.example.com', 'aliases' => []],
    ];

    $writes = 0;
    Process::fake([
        '*get secret larakube-tools-registry*-o jsonpath*resourceVersion*' => Process::sequence([
            Process::result(output: '101'),
            Process::result(output: '102'),
        ]),
        '*get secret larakube-tools-registry*-o jsonpath*registry*' => Process::sequence([
            Process::result(output: base64_encode((string) json_encode($initial))),
            Process::result(output: base64_encode((string) json_encode($concurrent))),
        ]),
        '*create namespace*' => Process::result(output: 'namespace/larakube-shared unchanged'),
        '*create secret generic larakube-tools-registry*' => function (PendingProcess $process) use (&$writes) {
            $writes++;
            if ($writes === 1) {
                return Process::result(
                    errorOutput: 'Error from server (Conflict): Operation cannot be fulfilled on secrets "larakube-tools-registry": the object has been modified',
                    exitCode: 1,
                );
            }

            return Process::result(output: 'secret/larakube-tools-registry configured');
        },
    ]);

    $ok = ToolRegistry::on('kubectl')->register(ClusterTool::OPENBAO, ['host' => 'docs.example.com'], 'docs-example-com');

    expect($ok)->toBeTrue()
        ->and($writes)->toBe(2);

    Process::assertRan(fn (PendingProcess $p): bool => str_contains((string) $p->command, 'patch --local')
        && str_contains((string) $p->command, '"resourceVersion":"101"'));
    Process::assertRan(fn (PendingProcess $p): bool => str_contains((string) $p->command, 'patch --local')
        && str_contains((string) $p->command, '"resourceVersion":"102"'));
});

test('a write never saves rows read before another process changed the registry', function (): void {
    $initial = [['tool' => 'forge', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'aliases' => []]];
    $changed = [
        ...$initial,
        ['tool' => 'forge', 'instance' => 'cms-example-com', 'host' => 'cms.example.com', 'aliases' => []],
    ];
    $written = null;

    Process::fake([
        '*get secret larakube-tools-registry*-o jsonpath*resourceVersion*' => Process::result(output: '205'),
        '*get secret larakube-tools-registry*-o jsonpath*registry*' => Process::sequence([
            Process::result(output: base64_encode((string) json_encode($initial))),
            Process::result(output: base64_encode((string) json_encode($changed))),
        ]),
        '*create namespace*' => Process::result(output: 'namespace/larakube-shared unchanged'),
        '*create secret generic larakube-tools-registry*' => function (PendingProcess $process) use (&$written) {
            preg_match('/--from-file=registry\.json=(\S+)/', (string) $process->command, $match);
            $written = json_decode((string) file_get_contents($match[1]), true);

            return Process::result(output: 'secret/larakube-tools-registry configured');
        },
    ]);

    $registry = ToolRegistry::on('kubectl');
    expect($registry->rows())->toHaveCount(1);

    $registry->register(ClusterTool::OPENBAO, ['host' => 'docs.example.com'], 'docs-example-com');

    expect(array_column($written, 'tool'))->toBe(['forge', 'forge', 'openbao']);
});

test('nothing is written when the registry cannot be read', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(errorOutput: 'Unable to connect to the server', exitCode: 1),
        '*' => Process::result(),
    ]);

    expect(ToolRegistry::on('kubectl')->register(ClusterTool::OPENBAO, ['host' => 'docs.example.com'], 'docs-example-com'))->toBeFalse();
    Process::assertNotRan(fn (PendingProcess $p): bool => str_contains((string) $p->command, 'create secret generic'));
});

test('a cluster that refuses the caller is not read as an empty registry', function (string $refusal): void {
    Process::fake(['*' => Process::result(output: '', errorOutput: $refusal, exitCode: 1)]);

    expect(fn () => ToolRegistry::on('kubectl')->rows())->toThrow(ClusterAccessRefused::class, 'refused the access');
})->with([
    'an expired or replaced token' => 'error: You must be logged in to the server (Unauthorized)',
    'access that does not cover Secrets' => 'Error from server (Forbidden): secrets "larakube-tools-registry" is forbidden',
]);
