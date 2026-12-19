<?php

use App\Support\Templates\CanonicalJson;

/** @param  array<string, mixed>  $signedExtra  More of the manifest to sign, such as a team release's team. */
function makeSignedDataReleasePayload(string $slug = 'photon', string $version = '1.4.0', array $signedExtra = []): array
{
    $keyPair = sodium_crypto_sign_keypair();
    $secretKey = sodium_crypto_sign_secretkey($keyPair);
    $publicKey = base64_encode(sodium_crypto_sign_publickey($keyPair));
    $digest = 'sha256:'.str_repeat('a', 64);

    $appYaml = <<<YAML
schema: 1
name: Photon
slug: {$slug}
version: {$version}
category: analytics
description: Signed Phase 2 test app
namespace: larakube-shared
images:
  app:
    repository: example/photon
    tag: {$version}
    digest: {$digest}
inputs:
  - key: db
    label: Database Backend
    type: select
    default: postgres
  - key: workspace_title
    label: Workspace Title
    type: string
secrets:
  - name: admin-password
    kind: password
    length: 24
  - name: db-password
    kind: password
    length: 24
    when: "inputs.db == 'postgres'"
components:
  - name: photon
    resources:
      requests:
        cpu: 100m
        memory: 256Mi
hosts:
  - prefix: photon
    port: 3000
access:
  url: "https://\${host}"
  username: "admin@example.com"
  password_secret:
    name: "\${credentials_secret}"
    key: admin-password
manifests:
  - file: manifests/shared.yaml
YAML;

    $sharedYaml = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: photon
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          ports:
            - containerPort: 3000
---
apiVersion: v1
kind: Service
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  selector:
    app: ${name}
  ports:
    - protocol: TCP
      port: 3000
      targetPort: 3000
  type: ClusterIP
YAML;

    $manifest = [
        'app' => $slug,
        'engine' => 'default',
        'version' => $version,
        'contract' => 1,
        'format' => 'app-yaml',
        'security' => false,
        'images' => ['app' => "example/photon:{$version}@{$digest}"],
        'files' => [
            'app.yaml' => 'sha256:'.hash('sha256', $appYaml),
            'manifests/shared.yaml' => 'sha256:'.hash('sha256', $sharedYaml),
        ],
        'services' => [],
        'requirements' => [],
        ...$signedExtra,
    ];

    $signature = base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($manifest), $secretKey));

    return [
        'key_id' => 'dev-data-app',
        'public_key' => $publicKey,
        'payload' => [
            'app' => ['multi_instance' => true],
            'manifest' => $manifest,
            'signature' => $signature,
            'key_id' => 'dev-data-app',
            'files' => [
                ['path' => 'app.yaml', 'content' => $appYaml],
                ['path' => 'manifests/shared.yaml', 'content' => $sharedYaml],
            ],
        ],
    ];
}
