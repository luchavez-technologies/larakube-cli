<?php

use App\Apps\AppSpecStore;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;
use Tests\Support\FakeKubectl;

test('AppSpecStore saves and loads per-instance spec ConfigMap while stripping secret inputs', function (): void {
    $fake = FakeKubectl::install();
    $kubectl = Kubectl::forContext('kiri');
    $store = new AppSpecStore;

    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: photon
slug: photon
version: 1.2.0
category: media
description: Photo gallery
inputs:
  - key: db
    type: select
  - key: oidc_client_secret
    type: secret
images:
  photon:
    repository: example/photon
    tag: 1.4.0
    digest: sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc
components:
  - name: photon
manifests:
  - file: manifests/shared.yaml
YAML);

    $ok = $store->save(
        kubectl: $kubectl,
        namespace: 'larakube-shared',
        spec: $spec,
        instance: 'photon-example-com',
        meta: [
            'version' => '1.2.0',
            'inputs' => [
                'db' => 'postgres',
                'oidc_client_secret' => 'do-not-store-in-configmap',
            ],
            'bindings' => [
                'postgres' => ['source' => 'commons'],
            ],
            'appliedResources' => [
                ['kind' => 'Deployment', 'name' => 'photon-photon-example-com', 'namespace' => 'larakube-shared'],
            ],
        ],
    );

    expect($ok)->toBeTrue()
        ->and($fake->has(new ResourceRef('ConfigMap', 'photon-app-spec-photon-example-com', 'larakube-shared')))->toBeTrue();

    $loaded = $store->load($kubectl, 'larakube-shared', 'photon-app-spec-photon-example-com');

    expect($loaded)->not->toBeNull()
        ->and($loaded['spec']->slug)->toBe('photon')
        ->and($loaded['spec']->version)->toBe('1.2.0')
        ->and($loaded['meta']['inputs'])->toBe(['db' => 'postgres'])
        ->and($loaded['meta']['inputs'])->not->toHaveKey('oidc_client_secret')
        ->and($loaded['meta']['bindings']['postgres']['source'])->toBe('commons');
});

test('diffPrunableResources returns removed stateless resources while protecting PVC and Secret', function (): void {
    $store = new AppSpecStore;

    $previous = [
        ['kind' => 'Deployment', 'name' => 'app-old-worker', 'namespace' => 'larakube-shared'],
        ['kind' => 'ConfigMap', 'name' => 'app-old-cm', 'namespace' => 'larakube-shared'],
        ['kind' => 'PersistentVolumeClaim', 'name' => 'app-storage', 'namespace' => 'larakube-shared'],
        ['kind' => 'Secret', 'name' => 'app-credentials', 'namespace' => 'larakube-shared'],
        ['kind' => 'Deployment', 'name' => 'app-main', 'namespace' => 'larakube-shared'],
    ];

    $current = [
        ['kind' => 'Deployment', 'name' => 'app-main', 'namespace' => 'larakube-shared'],
    ];

    $prunable = $store->diffPrunableResources($previous, $current);

    expect($prunable)->toHaveCount(2)
        ->and($prunable[0]->ref())->toBe('deployment/app-old-worker')
        ->and($prunable[1]->ref())->toBe('configmap/app-old-cm');
});
