<?php

use App\Support\Labels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Command\Command;
use Tests\Support\FakeToolRegistry;

test('tool:logs --json emits structured logs for a registered data app', function (): void {
    FakeToolRegistry::install([
        [
            'tool' => 'hermes',
            'instance' => 'hermes-example-com',
            'host' => 'hermes.example.com',
            'namespace' => 'larakube-hermes',
            'source' => 'data',
            'spec_configmap' => 'hermes-app-spec-hermes-example-com',
        ],
    ]);

    $specYaml = <<<'YAML'
schema: 1
name: Hermes
slug: hermes
version: 1.0.0
category: ai
description: Autonomous agent
images:
  hermes:
    repository: example/hermes
    tag: 1.0.0
    digest: sha256:eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee
components:
  - name: hermes
    resources:
      requests:
        cpu: 100m
        memory: 256Mi
manifests:
  - file: manifests/shared.yaml
YAML;

    $specConfigMapJson = json_encode([
        'apiVersion' => 'v1',
        'kind' => 'ConfigMap',
        'metadata' => ['name' => 'hermes-app-spec-hermes-example-com', 'namespace' => 'larakube-hermes'],
        'data' => [
            'spec.yaml' => $specYaml,
            'meta.json' => json_encode(['version' => '1.0.0']),
        ],
    ]);

    $podsJson = json_encode([
        'items' => [
            [
                'metadata' => [
                    'name' => 'hermes-hermes-example-com-abc123',
                    'labels' => [
                        Labels::TOOL => 'hermes',
                        Labels::INSTANCE => 'hermes-example-com',
                        Labels::COMPONENT => 'hermes',
                    ],
                ],
            ],
        ],
    ]);

    $logsOutput = "[pod/hermes-hermes-example-com-abc123/hermes] 2026-12-08T00:10:00Z Ready\n";

    Process::fake([
        '*get configmap/hermes-app-spec-hermes-example-com*' => Process::result(output: (string) $specConfigMapJson),
        '*get pods*' => Process::result(output: (string) $podsJson),
        '* logs *' => Process::result(output: $logsOutput),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:logs', ['environment' => 'local', '--tool' => 'hermes', '--json' => true]);
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(Command::SUCCESS)
        ->and($payload)->toBeArray()
        ->and($payload['success'])->toBeTrue()
        ->and($payload['instance'])->toBe('hermes-example-com')
        ->and($payload['components'])->toBe(['hermes'])
        ->and($payload['lines'][0]['line'] ?? null)->toBe('Ready');
});

test('tool:logs --json also supports built-in ClusterTool apps and rejects unknown slugs', function (): void {
    FakeToolRegistry::install([
        [
            'tool' => 'outline',
            'instance' => 'notes-dev-test',
            'host' => 'notes.dev.test',
        ],
    ]);

    $podsJson = json_encode([
        'items' => [
            [
                'metadata' => [
                    'name' => 'outline-notes-dev-test-xyz',
                    'labels' => [
                        Labels::TOOL => 'outline',
                        Labels::INSTANCE => 'notes-dev-test',
                        Labels::COMPONENT => 'outline',
                    ],
                ],
            ],
        ],
    ]);

    Process::fake([
        '*get pods*' => Process::result(output: (string) $podsJson),
        '* logs *' => Process::result(output: "[pod/outline-notes-dev-test-xyz/outline] 2026-12-08T00:11:00Z Listening\n"),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:logs', ['environment' => 'local', '--tool' => 'outline', '--json' => true]);
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(Command::SUCCESS)
        ->and($payload['components'])->toBe(['outline'])
        ->and($payload['lines'][0]['line'] ?? null)->toBe('Listening');

    $badExit = Artisan::call('tool:logs', ['environment' => 'local', '--tool' => 'does-not-exist', '--json' => true]);
    $badPayload = json_decode(Artisan::output(), true);

    expect($badExit)->toBe(Command::FAILURE)
        ->and($badPayload['success'])->toBeFalse();
});
