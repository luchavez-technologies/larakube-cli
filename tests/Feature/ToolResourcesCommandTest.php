<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeToolRegistry;

/** One Windmill instance: a Deployment reading two Secrets and a ConfigMap, one of them unlabelled. */
function toolResourcesFakes(): array
{
    FakeToolRegistry::install([['tool' => 'windmill', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']]);

    $deployment = [
        'kind' => 'Deployment',
        'metadata' => ['name' => 'windmill-jobs-example-com'],
        'spec' => ['template' => ['spec' => [
            'containers' => [[
                'name' => 'windmill',
                'envFrom' => [['secretRef' => ['name' => 'windmill-smtp-jobs-example-com']]],
                'env' => [['name' => 'DB_PASSWORD', 'valueFrom' => ['secretKeyRef' => ['name' => 'windmill-secrets-jobs-example-com', 'key' => 'db-password']]]],
            ]],
            'volumes' => [['name' => 'cfg', 'configMap' => ['name' => 'windmill-config-jobs-example-com']]],
        ]]],
    ];

    $labelled = [
        // Labelled and not referenced: the custom overlay.
        ['kind' => 'Secret', 'metadata' => ['name' => 'windmill-custom-jobs-example-com'], 'type' => 'Opaque', 'data' => ['WEBHOOK_TOKEN' => base64_encode('hidden')]],
        ['kind' => 'ConfigMap', 'metadata' => ['name' => 'windmill-config-jobs-example-com'], 'data' => ['TZ' => 'UTC']],
    ];

    // Referenced but carrying no labels: written by a wire command.
    $unlabelled = ['kind' => 'List', 'items' => [
        ['kind' => 'Secret', 'metadata' => ['name' => 'windmill-smtp-jobs-example-com'], 'type' => 'Opaque', 'data' => ['SMTP_PASSWORD' => base64_encode('smtp-pass')]],
        ['kind' => 'Secret', 'metadata' => ['name' => 'windmill-secrets-jobs-example-com'], 'type' => 'Opaque', 'data' => ['db-password' => base64_encode('rotating'), 'encryption-key' => base64_encode('static')]],
    ]];

    $externalSecrets = ['items' => [[
        'metadata' => ['name' => 'windmill-secrets-jobs-example-com-db'],
        'spec' => ['target' => ['name' => 'windmill-secrets-jobs-example-com'], 'data' => [['secretKey' => 'db-password']]],
    ]]];

    return [
        '*get deployment,statefulset,daemonset*' => Process::result(output: json_encode(['items' => [$deployment]])),
        '*get configmap,secret*' => Process::result(output: json_encode(['items' => $labelled])),
        '*get secret windmill-smtp-jobs-example-com windmill-secrets-jobs-example-com*' => Process::result(output: json_encode($unlabelled)),
        '*get secret windmill-secrets-jobs-example-com windmill-smtp-jobs-example-com*' => Process::result(output: json_encode($unlabelled)),
        '*get externalsecret*' => Process::result(output: json_encode($externalSecrets)),
        '*get secret/windmill-secrets-jobs-example-com*' => Process::result(output: json_encode($unlabelled['items'][1])),
        '*' => Process::result(output: ''),
    ];
}

test('tool:resources finds what the workloads reference, labelled or not, with each key\'s owner', function (): void {
    Process::fake(toolResourcesFakes());

    Artisan::call('tool:resources', ['--tool' => 'windmill', '--json' => true]);
    $resources = collect(json_decode(Artisan::output(), true)['resources'])->keyBy('name');

    expect($resources->keys()->all())->toEqualCanonicalizing([
        'windmill-config-jobs-example-com', 'windmill-custom-jobs-example-com', 'windmill-secrets-jobs-example-com', 'windmill-smtp-jobs-example-com',
    ]);

    $owners = fn (string $name): array => collect($resources[$name]['keys'])->pluck('owner', 'key')->all();

    expect($owners('windmill-secrets-jobs-example-com'))->toBe(['db-password' => 'rotated', 'encryption-key' => 'managed'])
        ->and($owners('windmill-custom-jobs-example-com'))->toBe(['WEBHOOK_TOKEN' => 'custom'])
        ->and($owners('windmill-smtp-jobs-example-com'))->toBe(['SMTP_PASSWORD' => 'managed'])
        ->and($resources['windmill-config-jobs-example-com']['keys'][0])->toBe(['key' => 'TZ', 'owner' => 'managed', 'value' => 'UTC'])
        ->and($resources['windmill-custom-jobs-example-com']['custom'])->toBeTrue()
        ->and($resources['windmill-smtp-jobs-example-com']['custom'])->toBeFalse();
});

test('tool:resources never prints a Secret value', function (): void {
    Process::fake(toolResourcesFakes());

    Artisan::call('tool:resources', ['--tool' => 'windmill', '--json' => true]);
    $output = Artisan::output();

    expect($output)->not->toContain('hidden')
        ->not->toContain('smtp-pass')
        ->not->toContain('rotating')
        ->not->toContain(base64_encode('rotating'));
});

test('tool:secret reveals one key of a Secret the instance uses', function (): void {
    Process::fake(toolResourcesFakes());

    Artisan::call('tool:secret', ['--tool' => 'windmill', '--name' => 'windmill-secrets-jobs-example-com', '--key' => 'db-password', '--json' => true]);

    expect(json_decode(Artisan::output(), true))->toBe([
        'success' => true, 'name' => 'windmill-secrets-jobs-example-com', 'key' => 'db-password', 'value' => 'rotating',
    ]);
});

test('tool:secret refuses a Secret the instance does not use', function (): void {
    Process::fake(toolResourcesFakes());

    $exit = Artisan::call('tool:secret', ['--tool' => 'windmill', '--name' => 'netbird-secrets-vpn-example-com', '--key' => 'pat', '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['success'])->toBeFalse();
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'get secret/netbird'));
});
