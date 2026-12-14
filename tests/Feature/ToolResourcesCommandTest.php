<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeToolRegistry;

/** One zitadel instance: a Deployment reading two Secrets and a ConfigMap, one of them unlabelled. */
function toolResourcesFakes(): array
{
    FakeToolRegistry::install([['tool' => 'zitadel', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']]);

    $deployment = [
        'kind' => 'Deployment',
        'metadata' => ['name' => 'zitadel-jobs-example-com'],
        'spec' => ['template' => ['spec' => [
            'containers' => [[
                'name' => 'zitadel',
                'envFrom' => [['secretRef' => ['name' => 'zitadel-smtp-jobs-example-com']]],
                'env' => [['name' => 'DB_PASSWORD', 'valueFrom' => ['secretKeyRef' => ['name' => 'zitadel-secrets-jobs-example-com', 'key' => 'db-password']]]],
            ]],
            'volumes' => [['name' => 'cfg', 'configMap' => ['name' => 'zitadel-config-jobs-example-com']]],
        ]]],
    ];

    $labelled = [
        // Labelled and not referenced: the custom overlay.
        ['kind' => 'Secret', 'metadata' => ['name' => 'zitadel-custom-jobs-example-com'], 'type' => 'Opaque', 'data' => ['WEBHOOK_TOKEN' => base64_encode('hidden')]],
        ['kind' => 'ConfigMap', 'metadata' => ['name' => 'zitadel-config-jobs-example-com'], 'data' => ['TZ' => 'UTC']],
    ];

    // Referenced but carrying no labels: written by a wire command.
    $unlabelled = ['kind' => 'List', 'items' => [
        ['kind' => 'Secret', 'metadata' => ['name' => 'zitadel-smtp-jobs-example-com'], 'type' => 'Opaque', 'data' => ['SMTP_PASSWORD' => base64_encode('smtp-pass')]],
        ['kind' => 'Secret', 'metadata' => ['name' => 'zitadel-secrets-jobs-example-com'], 'type' => 'Opaque', 'data' => ['db-password' => base64_encode('rotating'), 'encryption-key' => base64_encode('static')]],
    ]];

    $externalSecrets = ['items' => [[
        'metadata' => ['name' => 'zitadel-secrets-jobs-example-com-db'],
        'spec' => ['target' => ['name' => 'zitadel-secrets-jobs-example-com'], 'data' => [['secretKey' => 'db-password']]],
    ]]];

    return [
        '*get deployment,statefulset,daemonset*' => Process::result(output: json_encode(['items' => [$deployment]])),
        '*get configmap,secret*' => Process::result(output: json_encode(['items' => $labelled])),
        '*get secret zitadel-smtp-jobs-example-com zitadel-secrets-jobs-example-com*' => Process::result(output: json_encode($unlabelled)),
        '*get secret zitadel-secrets-jobs-example-com zitadel-smtp-jobs-example-com*' => Process::result(output: json_encode($unlabelled)),
        '*get externalsecret*' => Process::result(output: json_encode($externalSecrets)),
        '*get secret/zitadel-secrets-jobs-example-com*' => Process::result(output: json_encode($unlabelled['items'][1])),
        '*' => Process::result(output: ''),
    ];
}

test('tool:resources finds what the workloads reference, labelled or not, with each key\'s owner', function (): void {
    Process::fake(toolResourcesFakes());

    Artisan::call('tool:resources', ['--tool' => 'zitadel', '--json' => true]);
    $resources = collect(json_decode(Artisan::output(), true)['resources'])->keyBy('name');

    expect($resources->keys()->all())->toEqualCanonicalizing([
        'zitadel-config-jobs-example-com', 'zitadel-custom-jobs-example-com', 'zitadel-secrets-jobs-example-com', 'zitadel-smtp-jobs-example-com',
    ]);

    $owners = fn (string $name): array => collect($resources[$name]['keys'])->pluck('owner', 'key')->all();

    expect($owners('zitadel-secrets-jobs-example-com'))->toBe(['db-password' => 'rotated', 'encryption-key' => 'managed'])
        ->and($owners('zitadel-custom-jobs-example-com'))->toBe(['WEBHOOK_TOKEN' => 'custom'])
        ->and($owners('zitadel-smtp-jobs-example-com'))->toBe(['SMTP_PASSWORD' => 'managed'])
        ->and($resources['zitadel-config-jobs-example-com']['keys'][0])->toBe(['key' => 'TZ', 'owner' => 'managed', 'value' => 'UTC'])
        ->and($resources['zitadel-custom-jobs-example-com']['custom'])->toBeTrue()
        ->and($resources['zitadel-smtp-jobs-example-com']['custom'])->toBeFalse();
});

test('tool:resources never prints a Secret value', function (): void {
    Process::fake(toolResourcesFakes());

    Artisan::call('tool:resources', ['--tool' => 'zitadel', '--json' => true]);
    $output = Artisan::output();

    expect($output)->not->toContain('hidden')
        ->not->toContain('smtp-pass')
        ->not->toContain('rotating')
        ->not->toContain(base64_encode('rotating'));
});

test('tool:secret reveals one key of a Secret the instance uses', function (): void {
    Process::fake(toolResourcesFakes());

    Artisan::call('tool:secret', ['--tool' => 'zitadel', '--name' => 'zitadel-secrets-jobs-example-com', '--key' => 'db-password', '--json' => true]);

    expect(json_decode(Artisan::output(), true))->toBe([
        'success' => true, 'name' => 'zitadel-secrets-jobs-example-com', 'key' => 'db-password', 'value' => 'rotating',
    ]);
});

test('tool:secret refuses a Secret the instance does not use', function (): void {
    Process::fake(toolResourcesFakes());

    $exit = Artisan::call('tool:secret', ['--tool' => 'zitadel', '--name' => 'netbird-secrets-vpn-example-com', '--key' => 'pat', '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['success'])->toBeFalse();
    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'get secret/netbird'));
});
