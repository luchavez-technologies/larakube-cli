<?php

use App\Apps\InstalledApp;
use App\Enums\ClusterTool;
use LaraKube\AppSchema\AppSpec;
use Tests\Support\FakeToolRegistry;

test('ToolRegistry manages data app rows by slug alongside built-in ClusterTool rows', function (): void {
    $registry = FakeToolRegistry::install([
        ['tool' => 'grafana', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com'],
    ]);

    expect($registry->registerSlug('custom-hermes', [
        'host' => 'hermes.example.com',
        'namespace' => 'larakube-custom-hermes',
        'source' => 'data',
        'version' => '1.0.0',
        'spec_configmap' => 'custom-hermes-app-spec-hermes-example-com',
    ], 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('custom-hermes', 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('grafana', 'jobs-example-com'))->toBeTrue()
        ->and($registry->has(ClusterTool::GRAFANA, 'jobs-example-com'))->toBeTrue()
        ->and($registry->entriesBySlug('custom-hermes'))->toHaveCount(1)
        ->and($registry->entryBySlug('custom-hermes')['version'])->toBe('1.0.0')
        ->and($registry->unregisterSlug('custom-hermes', 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('custom-hermes'))->toBeFalse()
        ->and($registry->has(ClusterTool::GRAFANA, 'jobs-example-com'))->toBeTrue();
});

test('InstalledApp provides uniform metadata across built-in and data apps', function (): void {
    $builtIn = InstalledApp::fromClusterTool(ClusterTool::GRAFANA, [
        'tool' => 'grafana',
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
        ->and($builtIn->slug())->toBe('grafana')
        ->and($builtIn->deploymentName())->toBe('grafana-jobs-example-com')
        ->and($builtIn->namespace())->toBe('larakube-shared')
        ->and($dataApp->isDataApp())->toBeTrue()
        ->and($dataApp->isBuiltIn())->toBeFalse()
        ->and($dataApp->deploymentName())->toBe('photon-gallery-example-com')
        ->and($dataApp->namespace())->toBe('larakube-shared')
        ->and($dataApp->customEnvConfigMapName())->toBe('photon-custom-gallery-example-com')
        ->and($dataApp->bindings()['postgres']['host'])->toBe('rds.example.com');
});
