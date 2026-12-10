<?php

use Symfony\Component\Yaml\Yaml;

test('openbao manifest renders valid multi-document YAML', function (): void {
    openBaoRegistered();
    $rendered = view('k8s.openbao.openbao', [
        'namespace' => 'larakube-secrets',
        'image' => 'openbao/openbao:2.6.1',
        'port' => 8200,
        'instance' => 'secrets-example-com',
        'host' => 'secrets.luchtech.dev',
    ])->render();

    $documents = array_values(array_filter(
        array_map('trim', preg_split('/^---$/m', $rendered)),
        fn (string $doc) => $doc !== '',
    ));

    expect($documents)->not->toBeEmpty();

    foreach ($documents as $document) {
        try {
            $parsed = Yaml::parse($document);
            expect($parsed)->toBeArray()->and($parsed['kind'] ?? null)->not->toBeNull();
        } catch (Throwable $e) {
            echo "\n--- FAILED DOCUMENT ---\n".$document."\n--- END DOCUMENT ---\n";
            throw $e;
        }
    }
});

test('openbao data volume is a PersistentVolumeClaim, not emptyDir', function (): void {
    openBaoRegistered();
    // Regression guard: OpenBao's own secret store (storage "file" in
    // bao.hcl, mounted at /openbao/data) was shipped on emptyDir — wiped on
    // any pod restart/reschedule, with nothing to restore from. Found live
    // 2026-07-31, zero restarts so far, but a landmine. Fixed by adding a
    // dedicated PVC; this test locks the fix in.
    $rendered = view('k8s.openbao.openbao', [
        'namespace' => 'larakube-secrets',
        'image' => 'openbao/openbao:2.6.1',
        'port' => 8200,
        'instance' => 'secrets-example-com',
        'host' => null,
    ])->render();

    $documents = array_values(array_filter(
        array_map('trim', preg_split('/^---$/m', $rendered)),
        fn (string $doc) => $doc !== '',
    ));

    $pvc = null;
    $deployment = null;
    foreach ($documents as $document) {
        $parsed = Yaml::parse($document);
        if (($parsed['kind'] ?? null) === 'PersistentVolumeClaim' && ($parsed['metadata']['name'] ?? null) === 'openbao-storage-secrets-example-com') {
            $pvc = $parsed;
        }
        if (($parsed['kind'] ?? null) === 'Deployment' && ($parsed['metadata']['name'] ?? null) === 'openbao-secrets-example-com') {
            $deployment = $parsed;
        }
    }

    expect($pvc)->not->toBeNull()
        ->and($pvc['spec']['accessModes'] ?? null)->toBe(['ReadWriteOnce'])
        ->and($deployment)->not->toBeNull();
    $volumes = $deployment['spec']['template']['spec']['volumes'] ?? [];
    $dataVolume = collect($volumes)->firstWhere('name', 'data');

    expect($dataVolume)->not->toBeNull()->not->toHaveKey('emptyDir')
        ->and($dataVolume['persistentVolumeClaim']['claimName'] ?? null)->toBe('openbao-storage-secrets-example-com');
});

test('openbao runs under its own ServiceAccount with a system:auth-delegator binding', function (): void {
    openBaoRegistered();
    // Needed for OpenBao's Vault Kubernetes auth backend to validate other
    // pods' ServiceAccount tokens via the TokenReview API — without this,
    // auth/kubernetes/login rejects every request. Dedicated SA (not the
    // implicit "default") so this permission is scoped to OpenBao alone.
    $rendered = view('k8s.openbao.openbao', [
        'namespace' => 'larakube-secrets',
        'image' => 'openbao/openbao:2.6.1',
        'port' => 8200,
        'instance' => 'secrets-example-com',
        'host' => null,
    ])->render();

    $documents = array_values(array_filter(
        array_map('trim', preg_split('/^---$/m', $rendered)),
        fn (string $doc) => $doc !== '',
    ));

    $sa = null;
    $binding = null;
    $deployment = null;
    foreach ($documents as $document) {
        $parsed = Yaml::parse($document);
        if (($parsed['kind'] ?? null) === 'ServiceAccount' && ($parsed['metadata']['name'] ?? null) === 'openbao-secrets-example-com') {
            $sa = $parsed;
        }
        if (($parsed['kind'] ?? null) === 'ClusterRoleBinding' && ($parsed['metadata']['name'] ?? null) === 'openbao-auth-delegator-secrets-example-com') {
            $binding = $parsed;
        }
        if (($parsed['kind'] ?? null) === 'Deployment' && ($parsed['metadata']['name'] ?? null) === 'openbao-secrets-example-com') {
            $deployment = $parsed;
        }
    }

    expect($sa)->not->toBeNull()
        ->and($binding)->not->toBeNull()
        ->and($binding['roleRef']['name'] ?? null)->toBe('system:auth-delegator')
        ->and($binding['subjects'][0]['name'] ?? null)->toBe('openbao-secrets-example-com')
        ->and($deployment['spec']['template']['spec']['serviceAccountName'] ?? null)->toBe('openbao-secrets-example-com');
});

test('openbao has no auto-unseal hook when autoUnseal is omitted (safe default for other callers of this view — the openbao init always passes it explicitly)', function (): void {
    openBaoRegistered();
    $rendered = view('k8s.openbao.openbao', [
        'namespace' => 'larakube-secrets',
        'image' => 'openbao/openbao:2.6.1',
        'port' => 8200,
        'instance' => 'secrets-example-com',
        'host' => null,
    ])->render();

    expect($rendered)->not->toContain('postStart')
        ->and($rendered)->not->toContain('bao operator unseal');
});

test('openbao gets an auto-unseal postStart hook when autoUnseal is true', function (): void {
    openBaoRegistered();
    $rendered = view('k8s.openbao.openbao', [
        'namespace' => 'larakube-secrets',
        'image' => 'openbao/openbao:2.6.1',
        'port' => 8200,
        'instance' => 'secrets-example-com',
        'host' => null,
        'autoUnseal' => true,
    ])->render();

    $documents = array_values(array_filter(
        array_map('trim', preg_split('/^---$/m', $rendered)),
        fn (string $doc) => $doc !== '',
    ));

    $deployment = null;
    foreach ($documents as $document) {
        $parsed = Yaml::parse($document);
        if (($parsed['kind'] ?? null) === 'Deployment' && ($parsed['metadata']['name'] ?? null) === 'openbao-secrets-example-com') {
            $deployment = $parsed;
        }
    }

    expect($deployment)->not->toBeNull();
    $container = $deployment['spec']['template']['spec']['containers'][0];
    expect($container['lifecycle']['postStart']['exec']['command'] ?? null)->not->toBeNull();

    $volumes = $deployment['spec']['template']['spec']['volumes'] ?? [];
    $bootstrap = collect($volumes)->firstWhere('name', 'bootstrap');
    expect($bootstrap)->not->toBeNull();
    // optional: true — a fresh install (before tool:init --tool=openbao creates
    // openbao-secrets-secrets-example-com) must still start; the hook just no-ops.
    expect($bootstrap['secret']['optional'] ?? null)->toBeTrue();
    expect($bootstrap['secret']['secretName'] ?? null)->toBe('openbao-secrets-secrets-example-com');
});

test('openbao health checks allow slow answers so a busy node does not restart it', function (): void {
    openBaoRegistered();
    $rendered = view('k8s.openbao.openbao', [
        'namespace' => 'larakube-secrets',
        'image' => 'openbao/openbao:2.6.1',
        'port' => 8200,
        'instance' => 'secrets-example-com',
        'host' => 'secrets.example.com',
    ])->render();

    $deployment = collect(preg_split('/^---$/m', $rendered))
        ->map(fn (string $doc) => Yaml::parse(trim($doc)) ?? [])
        ->first(fn (array $doc) => ($doc['kind'] ?? null) === 'Deployment');
    $container = $deployment['spec']['template']['spec']['containers'][0];

    expect($container['readinessProbe']['timeoutSeconds'])->toBe(5)
        ->and($container['livenessProbe']['timeoutSeconds'])->toBe(5)
        ->and($container['livenessProbe']['failureThreshold'])->toBe(6);
});
