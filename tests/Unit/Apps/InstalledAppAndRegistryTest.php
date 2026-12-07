<?php

use App\Apps\AppSpec;
use App\Apps\InstalledApp;
use App\Enums\ClusterTool;
use Tests\Support\FakeToolRegistry;

test('ToolRegistry manages data app rows by slug alongside built-in ClusterTool rows', function (): void {
    $registry = FakeToolRegistry::install([
        ['tool' => 'n8n', 'instance' => 'flow-example-com', 'host' => 'flow.example.com'],
    ]);

    expect($registry->registerSlug('custom-hermes', [
        'host' => 'hermes.example.com',
        'namespace' => 'larakube-custom-hermes',
        'source' => 'data',
        'version' => '1.0.0',
        'spec_configmap' => 'custom-hermes-app-spec-hermes-example-com',
    ], 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('custom-hermes', 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('n8n', 'flow-example-com'))->toBeTrue()
        ->and($registry->has(ClusterTool::N8N, 'flow-example-com'))->toBeTrue()
        ->and($registry->entriesBySlug('custom-hermes'))->toHaveCount(1)
        ->and($registry->entryBySlug('custom-hermes')['version'])->toBe('1.0.0')
        ->and($registry->unregisterSlug('custom-hermes', 'hermes-example-com'))->toBeTrue()
        ->and($registry->hasSlug('custom-hermes'))->toBeFalse()
        ->and($registry->has(ClusterTool::N8N, 'flow-example-com'))->toBeTrue();
});

test('InstalledApp provides uniform metadata across built-in and data apps', function (): void {
    $builtIn = InstalledApp::fromClusterTool(ClusterTool::KUMA, [
        'tool' => 'kuma',
        'instance' => 'status-example-com',
        'host' => 'status.example.com',
    ]);

    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Uptime Kuma
slug: kuma
version: 2.5.12
category: uptime
description: Monitoring and status pages
namespace: larakube-shared
images:
  kuma:
    repository: louislam/uptime-kuma
    tag: 2.5.12
    digest: sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd
components:
  - name: kuma
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
manifests:
  - file: manifests/shared.yaml
YAML);

    $dataApp = InstalledApp::fromDataApp($spec, [
        'tool' => 'kuma',
        'instance' => 'status-example-com',
        'host' => 'status.example.com',
        'namespace' => 'larakube-shared',
        'version' => '2.5.12',
    ], [
        'bindings' => ['postgres' => ['source' => 'external', 'host' => 'rds.example.com']],
    ]);

    expect($builtIn->isBuiltIn())->toBeTrue()
        ->and($builtIn->isDataApp())->toBeFalse()
        ->and($builtIn->slug())->toBe('kuma')
        ->and($builtIn->deploymentName())->toBe('kuma-status-example-com')
        ->and($builtIn->namespace())->toBe('larakube-shared')
        ->and($dataApp->isDataApp())->toBeTrue()
        ->and($dataApp->isBuiltIn())->toBeFalse()
        ->and($dataApp->deploymentName())->toBe('kuma-status-example-com')
        ->and($dataApp->namespace())->toBe('larakube-shared')
        ->and($dataApp->customEnvConfigMapName())->toBe('kuma-custom-status-example-com')
        ->and($dataApp->bindings()['postgres']['host'])->toBe('rds.example.com');
});
