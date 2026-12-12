<?php

use App\Apps\AppSecretGenerator;
use LaraKube\AppSchema\AppSpec;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use Tests\Support\FakeKubectl;

test('AppSecretGenerator generates requested kinds and preserves existing values when reuse_existing is true', function (): void {
    $fake = FakeKubectl::install();
    $kubectl = Kubectl::forContext('kiri');
    $generator = new AppSecretGenerator;

    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: VaultApp
slug: vaultapp
version: 1.0.0
category: security
description: Secrets test app
images:
  app:
    repository: example/vault
    tag: 1.0.0
secrets:
  - name: db-password
    kind: password
    length: 24
    reuse_existing: true
  - name: hex-key
    kind: hex
    length: 32
    reuse_existing: true
  - name: b64-key
    kind: base64
    length: 24
    reuse_existing: true
  - name: uuid-id
    kind: uuid
    reuse_existing: true
  - name: plain-token
    kind: random_string
    length: 20
    reuse_existing: true
  - name: token-hash
    kind: argon2id
    hash_of: plain-token
    reuse_existing: true
components:
  - name: vaultapp
manifests:
  - file: manifests/shared.yaml
YAML);

    $first = $generator->sync($kubectl, 'larakube-vaultapp', $spec, 'vault-example-com');
    $secretRef = new ResourceRef('Secret', 'vaultapp-credentials-vault-example-com', 'larakube-vaultapp');

    expect($fake->has($secretRef))->toBeTrue()
        ->and($first['db-password'])->toHaveLength(24)
        ->and($first['hex-key'])->toHaveLength(32)
        ->and(password_verify($first['plain-token'], $first['token-hash']))->toBeTrue();

    // Second run preserves every existing value idempotently
    $second = $generator->sync($kubectl, 'larakube-vaultapp', $spec, 'vault-example-com');

    expect($second)->toBe($first);
});
