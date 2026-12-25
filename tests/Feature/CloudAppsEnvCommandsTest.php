<?php

use App\Apps\AppSpecStore;
use App\Services\Kubectl;
use Illuminate\Support\Facades\Artisan;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * An installed package app in a rented space, with one Deployment, and the kubeconfig LaraKube Cloud
 * hands over.
 *
 * @return array{0: FakeKubectl, 1: TemporaryDirectory, 2: string, 3: string} the last is the name of the app's settings ConfigMap
 */
function cloudAppsEnvInstall(): array
{
    $fake = FakeKubectl::install();
    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Stacked
slug: stacked
version: 1.0.0
category: devops
description: Settings test app
images:
  app:
    repository: example/stacked
    tag: 1.0.0
components:
  - name: stacked
manifests: []
settings:
  - key: MAX_UPLOAD_MB
    label: Largest upload
    help: In megabytes.
    default: "20"
YAML);
    (new AppSpecStore)->save(Kubectl::forContext('larakube-cloud-installer'), 'larakube-guest-abcd', $spec, 'db-example-com', ['inputs' => []]);
    FakeToolRegistry::install([[
        'tool' => 'stacked', 'host' => 'db.example.com', 'instance' => 'db-example-com', 'source' => 'data',
        'namespace' => 'larakube-guest-abcd', 'spec_configmap' => (new AppSpecStore)->configMapName($spec, 'db-example-com'),
    ]]);
    $fake->with([
        'apiVersion' => 'apps/v1', 'kind' => 'Deployment',
        'metadata' => ['name' => 'stacked-db-example-com', 'namespace' => 'larakube-guest-abcd'],
        'spec' => ['replicas' => 1, 'template' => ['spec' => ['containers' => [['name' => 'stacked']]]]],
    ]);

    $directory = TemporaryDirectory::make();
    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return [$fake, $directory, $kubeconfig, $spec->tokenName('custom', 'db-example-com')];
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function cloudAppsEnv(string $command, string $kubeconfig, array $options = []): array
{
    $exit = Artisan::call($command, ['--kubeconfig' => $kubeconfig, '--app' => 'stacked', '--domain' => 'db.example.com', '--json' => true, ...$options]);
    $lines = preg_split('/\R/', trim(Artisan::output())) ?: [];

    return ['exit' => $exit, ...(array) json_decode((string) end($lines), true)];
}

/** @param  array<string, mixed>  $changes */
function cloudAppsEnvChanges(TemporaryDirectory $directory, array $changes): string
{
    file_put_contents($file = $directory->path('changes.json'), json_encode($changes));

    return $file;
}

test('cloud:apps:env:set stores a credential as a secret whatever it was sent as, and cloud:apps:env never sends one back', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsEnvInstall();

    $saved = cloudAppsEnv('cloud:apps:env:set', $kubeconfig, ['--guest' => 'abcd', '--changes-file' => cloudAppsEnvChanges($directory, [
        'set' => ['MAIL_FROM_ADDRESS' => 'hello@example.com', 'STRIPE_SECRET' => 'sk_sent_as_plain', 'DATABASE_URL' => 'postgres://app:pw@db.internal/app'],
        'secret' => ['LICENSE' => 'kept-hidden-by-choice'],
        'unset' => [],
    ])]);

    expect($saved['error'])->toBeNull()
        ->and($saved['env_changed'])->toBe(['saved' => ['MAIL_FROM_ADDRESS'], 'hidden' => ['STRIPE_SECRET', 'DATABASE_URL', 'LICENSE'], 'removed' => []]);

    $read = cloudAppsEnv('cloud:apps:env', $kubeconfig, ['--guest' => 'abcd']);
    expect($read)->toMatchArray(['exit' => 0, 'success' => true, 'host' => 'db.example.com'])
        ->and($read['env']['items'])->toBe([
            ['key' => 'DATABASE_URL', 'hidden' => true, 'value' => null],
            ['key' => 'LICENSE', 'hidden' => true, 'value' => null],
            ['key' => 'MAIL_FROM_ADDRESS', 'hidden' => false, 'value' => 'hello@example.com'],
            ['key' => 'STRIPE_SECRET', 'hidden' => true, 'value' => null],
        ])
        ->and($read['env']['settings'])->toBe([['key' => 'MAX_UPLOAD_MB', 'label' => 'Largest upload', 'help' => 'In megabytes.', 'default' => '20']])
        ->and(json_encode($read))->not->toContain('sk_sent_as_plain')->not->toContain('kept-hidden-by-choice')->not->toContain('app:pw');
    $directory->delete();
});

test('a value saved as plain before its name looked like a credential is still not sent back', function (): void {
    [$fake, $directory, $kubeconfig, $configMap] = cloudAppsEnvInstall();
    $fake->with(['apiVersion' => 'v1', 'kind' => 'ConfigMap', 'metadata' => ['name' => $configMap, 'namespace' => 'larakube-guest-abcd'], 'data' => ['API_TOKEN' => 'left-in-plain-sight', 'COLOR' => 'teal']]);

    $read = cloudAppsEnv('cloud:apps:env', $kubeconfig);

    expect(collect($read['env']['items'])->pluck('value', 'key')->all())->toBe(['API_TOKEN' => null, 'COLOR' => 'teal']);
    $directory->delete();
});

test('a renter\'s request never changes an app outside the renter\'s space, and bad changes change nothing', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsEnvInstall();
    $before = count($fake->calls());

    expect(cloudAppsEnv('cloud:apps:env:set', $kubeconfig, ['--guest' => 'wxyz', '--changes-file' => cloudAppsEnvChanges($directory, ['set' => ['A' => 'b']])])['error'])->toContain('not in this rented space')
        ->and(cloudAppsEnv('cloud:apps:env:set', $kubeconfig, ['--changes-file' => cloudAppsEnvChanges($directory, ['set' => ['9LIVES' => 'b']])])['error'])->toContain('not a setting name')
        ->and(cloudAppsEnv('cloud:apps:env:set', $kubeconfig, ['--changes-file' => cloudAppsEnvChanges($directory, ['set' => ['A' => 'b'], 'unset' => ['A']])])['error'])->toContain('more than once')
        ->and(cloudAppsEnv('cloud:apps:env:set', $kubeconfig, ['--changes-file' => cloudAppsEnvChanges($directory, [])])['error'])->toContain('nothing to change')
        ->and(cloudAppsEnv('cloud:apps:env:set', $kubeconfig)['error'])->toContain('--changes-file')
        ->and(collect(array_slice($fake->calls(), $before))->filter(fn (array $args): bool => in_array($args[0] ?? '', ['apply', 'patch'], true)))->toBeEmpty();
    $directory->delete();
});
