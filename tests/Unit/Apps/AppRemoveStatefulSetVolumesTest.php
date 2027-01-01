<?php

use App\Apps\AppLifecycleManager;
use App\Apps\AppSpecStore;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/** An installed app whose database is a StatefulSet with a volumeClaimTemplate, plus stray volumes. */
function appRemoveStatefulSetInstall(FakeKubectl $fake): string
{
    $ns = 'larakube-dbapp';
    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: DbApp
slug: dbapp
version: 1.0.0
category: devops
description: StatefulSet removal test app
images:
  app:
    repository: example/dbapp
    tag: 1.0.0
components:
  - name: dbapp
manifests: []
YAML);
    (new AppSpecStore)->save(Kubectl::forContext('kiri'), $ns, $spec, 'x', ['appliedResources' => [
        ['kind' => 'StatefulSet', 'name' => 'db-x', 'namespace' => $ns],
        ['kind' => 'PersistentVolumeClaim', 'name' => 'files-x', 'namespace' => $ns],
    ], 'bindings' => [
        'postgres' => ['source' => 'commons', 'database' => 'dbapp_x'],
        'redis' => ['source' => 'commons', 'user' => 'dbapp_x', 'db_index' => 2],
        'mysql' => ['source' => 'external', 'database' => 'elsewhere'],
    ]]);

    $pvc = fn (string $name): array => ['apiVersion' => 'v1', 'kind' => 'PersistentVolumeClaim', 'metadata' => ['name' => $name, 'namespace' => $ns]];
    $fake->with(['apiVersion' => 'apps/v1', 'kind' => 'StatefulSet', 'metadata' => ['name' => 'db-x', 'namespace' => $ns],
        'spec' => ['volumeClaimTemplates' => [['metadata' => ['name' => 'data']]]]])
        ->with($pvc('data-db-x-0'))->with($pvc('data-db-x-1'))->with($pvc('files-x'))
        ->with($pvc('data-db-xyz-0'))->with($pvc('unrelated'));
    FakeToolRegistry::install();

    return (new AppSpecStore)->configMapName($spec, 'x');
}

test('a plain remove deletes the volumes a StatefulSet made, and only those', function (): void {
    $fake = FakeKubectl::install();
    $configMap = appRemoveStatefulSetInstall($fake);

    $summary = app(AppLifecycleManager::class)->remove(Kubectl::forContext('kiri'), 'dbapp', 'x', 'larakube-dbapp', $configMap);

    expect($summary['deleted'])->toContain('persistentvolumeclaim/data-db-x-0', 'persistentvolumeclaim/data-db-x-1', 'persistentvolumeclaim/files-x')
        ->not->toContain('persistentvolumeclaim/data-db-xyz-0')
        ->not->toContain('persistentvolumeclaim/unrelated')
        // Its Commons tenants, for app:remove to release; the external database isn't one.
        ->and($summary['commonsTenants'])->toBe(['dbapp_x'])
        ->and($summary['skippedExternalServices'])->toBe(['mysql']);
});

test('remove with keep-data keeps every volume', function (): void {
    $fake = FakeKubectl::install();
    $configMap = appRemoveStatefulSetInstall($fake);

    $summary = app(AppLifecycleManager::class)->remove(Kubectl::forContext('kiri'), 'dbapp', 'x', 'larakube-dbapp', $configMap, keepData: true);

    expect(implode(' ', $summary['deleted']))->not->toContain('persistentvolumeclaim')
        ->and($summary['deleted'])->toContain('statefulset/db-x');
});

test('finished pods that hold a volume of the app are cleared first, so the volume can go', function (): void {
    $fake = FakeKubectl::install();
    $configMap = appRemoveStatefulSetInstall($fake);
    $pod = fn (string $name, string $phase, string $claim): array => ['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => $name, 'namespace' => 'larakube-dbapp'],
        'spec' => ['volumes' => [['name' => 'tmp', 'emptyDir' => []], ['name' => 'v', 'persistentVolumeClaim' => ['claimName' => $claim]]]], 'status' => ['phase' => $phase]];
    $fake->with($pod('backup-done', 'Succeeded', 'files-x'))->with($pod('backup-failed', 'Failed', 'data-db-x-0'))
        ->with($pod('backup-running', 'Running', 'files-x'))->with($pod('other-done', 'Succeeded', 'unrelated'));

    app(AppLifecycleManager::class)->remove(Kubectl::forContext('kiri'), 'dbapp', 'x', 'larakube-dbapp', $configMap);

    $left = array_column(array_column(Kubectl::forContext('kiri')->raw(['get', 'pods', '-n', 'larakube-dbapp', '-o', 'json'])->json()['items'] ?? [], 'metadata'), 'name');
    expect($left)->toEqualCanonicalizing(['backup-running', 'other-done']);
});
