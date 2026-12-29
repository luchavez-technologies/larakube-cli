<?php

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Enums\ClusterTool;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;
use Tests\Support\FakeToolRegistry;

test('ToolRegistry manages data app rows by slug alongside built-in ClusterTool rows', function (): void {
    $registry = FakeToolRegistry::install([
        ['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com'],
    ]);

    expect($registry->registerSlug('custom-hermes', [
        'host' => 'hermes.example.com',
        'namespace' => 'larakube-custom-hermes',
        'source' => 'data',
        'version' => '1.0.0',
        'spec_configmap' => 'custom-hermes-app-spec-hermes-example-com',
    ], 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('custom-hermes', 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('openbao', 'jobs-example-com'))->toBeTrue()
        ->and($registry->has(ClusterTool::OPENBAO, 'jobs-example-com'))->toBeTrue()
        ->and($registry->entriesBySlug('custom-hermes'))->toHaveCount(1)
        ->and($registry->entryBySlug('custom-hermes')['version'])->toBe('1.0.0')
        ->and($registry->unregisterSlug('custom-hermes', 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('custom-hermes'))->toBeFalse()
        ->and($registry->has(ClusterTool::OPENBAO, 'jobs-example-com'))->toBeTrue();
});

test('InstalledApp provides uniform metadata across built-in and data apps', function (): void {
    $builtIn = InstalledApp::fromClusterTool(ClusterTool::OPENBAO, [
        'tool' => 'openbao',
        'instance' => 'jobs-example-com',
        'host' => 'jobs.example.com',
    ]);

    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Photon
slug: photon
version: 1.4.0
category: media
description: Photo gallery
namespace: larakube-shared
images:
  photon:
    repository: example/photon
    tag: 1.4.0
    digest: sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd
components:
  - name: photon
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
manifests:
  - file: manifests/shared.yaml
YAML);

    $dataApp = InstalledApp::fromDataApp($spec, [
        'tool' => 'photon',
        'instance' => 'gallery-example-com',
        'host' => 'gallery.example.com',
        'namespace' => 'larakube-shared',
        'version' => '1.4.0',
    ], [
        'bindings' => ['postgres' => ['source' => 'external', 'host' => 'rds.example.com']],
    ]);

    expect($builtIn->isBuiltIn())->toBeTrue()
        ->and($builtIn->isDataApp())->toBeFalse()
        ->and($builtIn->slug())->toBe('openbao')
        ->and($builtIn->deploymentName())->toBe('openbao-jobs-example-com')
        ->and($builtIn->namespace())->toBe('larakube-secrets')
        ->and($dataApp->isDataApp())->toBeTrue()
        ->and($dataApp->isBuiltIn())->toBeFalse()
        ->and($dataApp->deploymentName())->toBe('photon-gallery-example-com')
        ->and($dataApp->namespace())->toBe('larakube-shared')
        ->and($dataApp->customEnvConfigMapName())->toBe('photon-custom-gallery-example-com')
        ->and($dataApp->bindings()['postgres']['host'])->toBe('rds.example.com');
});

test('an installed zitadel is a data app like any other: found by name, by what it provides, and in the full list', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
        ssoRegistryRow(),
    ]);
    Process::fake(ssoSpecFakes());

    $apps = app(InstalledDataApps::class);
    $found = $apps->find('kubectl', 'zitadel');

    expect($found?->isDataApp())->toBeTrue()
        ->and($found?->slug())->toBe('zitadel')
        ->and($found?->instance())->toBe('sso-example-com')
        ->and($found?->namespace())->toBe('larakube-sso')
        ->and($apps->find('kubectl', 'zitadel', 'sso.example.com')?->instance())->toBe('sso-example-com')
        ->and(array_map(fn (InstalledApp $app): string => $app->slug(), $apps->providing('kubectl', 'oidc_provider')))->toBe(['zitadel'])
        ->and($apps->providing('kubectl', 'git_forge'))->toBeEmpty()
        ->and(array_map(fn (InstalledApp $app): string => $app->slug(), $apps->all('kubectl')))->toBe(['zitadel'])
        ->and($apps->find('kubectl', 'openbao'))->toBeNull();
});
