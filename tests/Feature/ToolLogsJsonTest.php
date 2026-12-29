<?php

use App\Support\Labels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeToolRegistry;

function toolLogsJsonFakes(): array
{
    FakeToolRegistry::install([['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com']]);

    $pods = ['items' => [
        ['metadata' => ['name' => 'openbao-secrets-example-com-abc', 'labels' => [Labels::COMPONENT => 'openbao']]],
        ['metadata' => ['name' => 'openbao-db-secrets-example-com-def', 'labels' => [Labels::COMPONENT => 'db']]],
    ]];

    return [
        '*get pods*' => Process::result(output: json_encode($pods)),
        '* logs *' => Process::result(output: implode("\n", [
            '[pod/openbao-secrets-example-com-abc/openbao] 2026-11-18T01:00:02.000000000Z started',
            '[pod/openbao-db-secrets-example-com-def/db] 2026-11-18T01:00:01.000000000Z listening',
            'not a log line',
        ])),
        '*' => Process::result(output: ''),
    ];
}

test('--json merges every component\'s lines in time order, each tagged with its component', function (): void {
    Process::fake(toolLogsJsonFakes());

    Artisan::call('openbao:logs', ['--json' => true, '--domain' => 'secrets.example.com']);
    $payload = json_decode(Artisan::output(), true);

    expect($payload['components'])->toEqualCanonicalizing(['openbao', 'db'])
        ->and(array_column($payload['lines'], 'component'))->toBe(['db', 'openbao'])
        ->and($payload['lines'][0])->toMatchArray(['pod' => 'openbao-db-secrets-example-com-def', 'container' => 'db', 'line' => 'listening']);
});

test('--json passes --since-time through, so a caller can ask only for new lines', function (): void {
    Process::fake(toolLogsJsonFakes());

    Artisan::call('openbao:logs', ['--json' => true, '--domain' => 'secrets.example.com', '--since-time' => '2026-11-18T01:00:00Z']);

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, ' logs ')
        && str_contains((string) $process->command, '--since-time=2026-11-18T01:00:00Z')
        && str_contains((string) $process->command, '--prefix'));
});

test('--json reads a tool registered without an instance through its own Deployments\' pod selectors', function (): void {
    FakeToolRegistry::install([['tool' => 'openbao', 'instance' => '']]);

    Process::fake([
        '*get deployments*' => Process::result(output: json_encode(['items' => [
            ['metadata' => ['name' => 'openbao-secrets-larakube-app'], 'spec' => ['selector' => ['matchLabels' => ['app' => 'openbao-secrets-larakube-app']]]],
            ['metadata' => ['name' => 'traefik'], 'spec' => ['selector' => ['matchLabels' => ['app' => 'traefik']]]],
        ]])),
        '*get pods*app=openbao-secrets-larakube-app*' => Process::result(output: json_encode(['items' => [
            ['metadata' => ['name' => 'openbao-secrets-larakube-app-7d5b-qsbdh', 'labels' => ['app' => 'openbao-secrets-larakube-app']]],
        ]])),
        '* logs *app=openbao-secrets-larakube-app*' => Process::result(output: '[pod/openbao-secrets-larakube-app-7d5b-qsbdh/openbao] 2026-11-19T12:31:42.000000000Z Core unsealed and ready'),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('openbao:logs', ['--json' => true]);
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload['instance'])->toBeNull()
        ->and($payload['lines'])->toHaveCount(1)
        ->and($payload['lines'][0]['line'])->toBe('Core unsealed and ready');
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'app=traefik'));
});
