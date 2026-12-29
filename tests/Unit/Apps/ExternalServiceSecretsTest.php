<?php

use App\Apps\ExternalServiceSecrets;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;
use Tests\Support\FakeKubectl;

function externalSecretsSpec(): AppSpec
{
    return AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Drive
slug: drive
version: 1.0.0
category: productivity
description: Files
images:
  app:
    repository: example/drive
    tag: 1.0.0
components:
  - name: drive
manifests: []
YAML);
}

test('a bucket outside the server gets its key pair in a Secret, and the saved binding names only that Secret', function (): void {
    $fake = FakeKubectl::install();
    $spec = externalSecretsSpec();

    $clean = ExternalServiceSecrets::sync(Kubectl::forContext('kiri'), 'larakube-shared', $spec, 'x', [
        's3' => ['source' => 'external', 'internal_url' => 'https://storage.example.com', 'bucket' => 'drive-files', 'region' => 'auto', 'access_key' => 'key-id', 'secret_key' => 'key-secret'],
        'postgres' => ['source' => 'commons', 'database' => 'drive_x'],
    ], []);

    $secret = $spec->tokenName('external-s3', 'x');
    $stored = $fake->object(new ResourceRef('Secret', $secret, 'larakube-shared'));

    expect($clean['s3'])->toBe(['source' => 'external', 'internal_url' => 'https://storage.example.com', 'bucket' => 'drive-files', 'region' => 'auto', 'credentials_secret' => $secret])
        ->and($clean['postgres'])->toBe(['source' => 'commons', 'database' => 'drive_x'])
        ->and(array_keys($stored['data'] ?? $stored['stringData'] ?? []))->toEqualCanonicalizing(['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY'])
        ->and(json_encode($clean))->not->toContain('key-secret');
});

test('a bucket whose key the server already holds is saved with where that key is', function (): void {
    FakeKubectl::install();
    $spec = externalSecretsSpec();

    $clean = ExternalServiceSecrets::sync(Kubectl::forContext('kiri'), 'larakube-shared', $spec, 'x', [
        's3' => ['source' => 'external', 'internal_url' => 'https://storage.example.com', 'bucket' => 'drive-files'],
    ], []);

    expect($clean['s3']['credentials_secret'])->toBe($spec->tokenName('external-s3', 'x'));
});

test('an outside database keeps its password in a Secret, as before', function (): void {
    $fake = FakeKubectl::install();
    $spec = externalSecretsSpec();

    $clean = ExternalServiceSecrets::sync(Kubectl::forContext('kiri'), 'larakube-shared', $spec, 'x', [
        'postgres' => ['source' => 'external', 'host' => 'db.example.com', 'password' => 'db-pass'],
    ], []);

    $secret = $spec->tokenName('external-postgres', 'x');

    expect($clean['postgres'])->toBe(['source' => 'external', 'host' => 'db.example.com', 'password_secret_name' => $secret, 'password_secret_key' => 'password'])
        ->and($fake->object(new ResourceRef('Secret', $secret, 'larakube-shared')))->not->toBeNull();
});
