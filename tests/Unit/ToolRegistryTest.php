<?php

use App\Enums\ClusterTool;
use App\Services\ToolRegistry;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeToolRegistry;

function toolRegistryRows(): array
{
    return [
        ['tool' => 'windmill', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'aliases' => []],
        ['tool' => 'wordpress', 'instance' => 'data-example-com', 'host' => 'data.example.com'],
        ['tool' => 'wordpress', 'instance' => 'cms-example-com', 'host' => 'cms.example.com'],
    ];
}

test('reads the registry Secret and parses its list', function (): void {
    Process::fake(['*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode(toolRegistryRows())))]);

    $registry = ToolRegistry::on('kubectl');

    expect($registry->rows())->toHaveCount(3)
        ->and($registry->hosts(ClusterTool::WORDPRESS))->toBe(['data.example.com', 'cms.example.com']);
    Process::assertRan(fn (PendingProcess $p) => $p->command === "kubectl get secret larakube-tools-registry -n larakube-shared -o jsonpath='{.data.registry\\.json}'");
});

test('a missing Secret reads as an empty registry', function (): void {
    Process::fake(['*' => Process::result(output: '', exitCode: 1)]);

    expect(ToolRegistry::on('kubectl')->rows())->toBeEmpty();
});

test('no instance given means the tool\'s sole row, never a guess between several', function (): void {
    $registry = FakeToolRegistry::install(toolRegistryRows());

    expect($registry->host(ClusterTool::WINDMILL))->toBe('jobs.example.com')
        ->and($registry->entry(ClusterTool::WORDPRESS))->toBeNull()
        ->and($registry->host(ClusterTool::WORDPRESS, 'cms-example-com'))->toBe('cms.example.com');
});

test('a host resolves to its registered instance, or derives one when unregistered', function (): void {
    $registry = FakeToolRegistry::install(toolRegistryRows());

    expect($registry->instanceForHost(ClusterTool::WORDPRESS, 'https://CMS.example.com/'))->toBe('cms-example-com')
        ->and($registry->instanceForHost(ClusterTool::WORDPRESS, 'new.example.com'))->toBe('new-example-com')
        ->and($registry->targetsForHost(ClusterTool::WORDPRESS, ''))->toBe(['data-example-com', 'cms-example-com'])
        ->and($registry->targetsForHost(ClusterTool::DOCUMENSO, ''))->toBe(['']);
});

test('register heals a legacy row but never overwrites a different instance', function (): void {
    $registry = FakeToolRegistry::install([['tool' => 'stalwart', 'instance' => '', 'host' => 'send.example.com']]);
    $registry->register(ClusterTool::STALWART, ['host' => 'send.example.com'], 'send-example-com');

    expect($registry->stored)->toHaveCount(1)
        ->and($registry->stored[0]['instance'])->toBe('send-example-com');

    $registry->register(ClusterTool::STALWART, ['host' => 'other.example.com'], 'other-example-com');

    expect($registry->stored)->toHaveCount(2);
});

test('aliases and unregistering change only the matched row', function (): void {
    $registry = FakeToolRegistry::install(toolRegistryRows());

    $registry->addAlias(ClusterTool::WINDMILL, 'windmill.example.com');
    $registry->unregister(ClusterTool::WORDPRESS, 'cms-example-com');

    expect($registry->aliases(ClusterTool::WINDMILL))->toBe(['windmill.example.com'])
        ->and($registry->instanceSlugs(ClusterTool::WORDPRESS))->toBe(['data-example-com'])
        ->and($registry->writes)->toHaveCount(2);
});

test('register compares resourceVersion and retries when a concurrent write conflicts', function (): void {
    $initial = [['tool' => 'windmill', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'aliases' => []]];
    $concurrent = [
        ...$initial,
        ['tool' => 'wordpress', 'instance' => 'cms-example-com', 'host' => 'cms.example.com', 'aliases' => []],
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

    $ok = ToolRegistry::on('kubectl')->register(ClusterTool::OUTLINE, ['host' => 'docs.example.com'], 'docs-example-com');

    expect($ok)->toBeTrue()
        ->and($writes)->toBe(2);

    Process::assertRan(fn (PendingProcess $p): bool => str_contains((string) $p->command, 'patch --local')
        && str_contains((string) $p->command, '"resourceVersion":"101"'));
    Process::assertRan(fn (PendingProcess $p): bool => str_contains((string) $p->command, 'patch --local')
        && str_contains((string) $p->command, '"resourceVersion":"102"'));
});

test('a write never saves rows read before another process changed the registry', function (): void {
    $initial = [['tool' => 'windmill', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'aliases' => []]];
    $changed = [
        ...$initial,
        ['tool' => 'wordpress', 'instance' => 'cms-example-com', 'host' => 'cms.example.com', 'aliases' => []],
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

    $registry->register(ClusterTool::OUTLINE, ['host' => 'docs.example.com'], 'docs-example-com');

    expect(array_column($written, 'tool'))->toBe(['windmill', 'wordpress', 'outline']);
});

test('nothing is written when the registry cannot be read', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(errorOutput: 'Unable to connect to the server', exitCode: 1),
        '*' => Process::result(),
    ]);

    expect(ToolRegistry::on('kubectl')->register(ClusterTool::OUTLINE, ['host' => 'docs.example.com'], 'docs-example-com'))->toBeFalse();
    Process::assertNotRan(fn (PendingProcess $p): bool => str_contains((string) $p->command, 'create secret generic'));
});
