<?php

use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function writeTempApp(string $appYaml, array $manifests): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);
    file_put_contents("{$base}/app.yaml", $appYaml);
    foreach ($manifests as $name => $content) {
        file_put_contents("{$base}/{$name}", $content);
    }

    // Keep directory alive for the duration of the test run via static pool.
    static $pool = [];
    $pool[] = $dir;

    return $base;
}

function validDigest(): string
{
    return 'sha256:'.str_repeat('a', 64);
}

function minimalValidAppYaml(array $overrides = []): string
{
    $digest = validDigest();
    $slug = $overrides['slug'] ?? 'sample';
    $exceptions = $overrides['exceptions'] ?? '';
    $extra = $overrides['extra'] ?? '';

    return <<<YAML
schema: 1
name: Sample App
slug: {$slug}
version: 1.0.0
category: utility
description: Minimal sample app
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
components:
  - name: {$slug}
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
manifests:
  - file: manifests/shared.yaml
{$exceptions}{$extra}
YAML;
}

function minimalValidManifest(): string
{
    return <<<'YAML'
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
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML;
}

test('validates a well-formed app definition with OIDC and settings', function (): void {
    $yaml = minimalValidAppYaml([
        'slug' => 'photon',
        'extra' => <<<'YAML'
settings:
  - key: PHOTON_TASK_TIMEOUT
    label: Task Timeout
    help: Seconds per task
    type: number
    default: "300"
wiring:
  oidc:
    redirect_path: /auth/callback
YAML,
    ]);

    $manifest = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  selector:
    matchLabels:
      app: ${name}
  template:
    spec:
      containers:
        - name: photon
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${defaults_configmap}
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: PHOTON_HOST
              value: ${host}
YAML;

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect($result->isValid())->toBeTrue($result->errors === [] ? '' : implode("\n", $result->errors));
});

test('refuses un-digested images when requireDigests is enabled', function (): void {
    $yaml = str_replace('digest: '.validDigest(), 'digest: ""', minimalValidAppYaml());
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);

    $schema = new AppSchema;
    $spec = AppSpec::fromDirectory($dir);

    expect($schema->validate($spec)->isValid())->toBeFalse()
        ->and($schema->validate($spec, requireDigests: false)->isValid())->toBeTrue();
});

test('refuses hostPath, hostNetwork, hostPID, and privileged containers', function (string $badBlock, string $expectedError): void {
    $manifest = <<<YAML
apiVersion: apps/v1
kind: Deployment
metadata:
  name: \${name}
  namespace: \${namespace}
spec:
  template:
    spec:
{$badBlock}
YAML;

    $dir = writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect($result->isValid())->toBeFalse()
        ->and(implode("\n", $result->errors))->toContain($expectedError);
})->with([
    'hostNetwork' => [
        <<<'YAML'
      hostNetwork: true
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML,
        'hostNetwork: true',
    ],
    'hostPID' => [
        <<<'YAML'
      hostPID: true
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML,
        'hostPID: true',
    ],
    'hostPath' => [
        <<<'YAML'
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
      volumes:
        - name: host
          hostPath:
            path: /var/run/docker.sock
YAML,
        'hostPath',
    ],
    'privileged' => [
        <<<'YAML'
      containers:
        - name: app
          image: ${image:app}
          securityContext:
            privileged: true
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML,
        'securityContext.privileged: true',
    ],
]);

test('refuses ClusterRoleBinding unless official exception exists and never for community', function (): void {
    $crb = <<<'YAML'
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRoleBinding
metadata:
  name: sample-binding
YAML;

    $withoutException = writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => $crb]);
    $withException = writeTempApp(minimalValidAppYaml([
        'exceptions' => <<<'YAML'
exceptions:
  - kind: ClusterRoleBinding
    reason: Read-only dashboard RBAC binding required for cluster view.
YAML,
    ]), ['manifests/shared.yaml' => $crb]);

    $schema = new AppSchema;

    expect($schema->validate(AppSpec::fromDirectory($withoutException))->isValid())->toBeFalse()
        ->and($schema->validate(AppSpec::fromDirectory($withException), community: false)->isValid())->toBeTrue()
        ->and($schema->validate(AppSpec::fromDirectory($withException), community: true)->isValid())->toBeFalse();
});

test('refuses hardcoded namespace, literal Secrets, and disallowed kinds', function (): void {
    $manifest = <<<'YAML'
apiVersion: v1
kind: ConfigMap
metadata:
  name: bad-cm
  namespace: kube-system
data:
  a: b
---
apiVersion: v1
kind: Secret
metadata:
  name: bad-secret
  namespace: ${namespace}
stringData:
  password: supersecretliteral
---
apiVersion: apiextensions.k8s.io/v1
kind: CustomResourceDefinition
metadata:
  name: foo.example.com
YAML;

    $dir = writeTempApp(minimalValidAppYaml(), ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $joined = implode("\n", $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($joined)->toContain('kube-system')
        ->and($joined)->toContain('literal stringData.password')
        ->and($joined)->toContain('CustomResourceDefinition');
});

test('refuses missing custom envFrom refs and Layer 1 overlap in inline env', function (): void {
    $yaml = minimalValidAppYaml([
        'extra' => <<<'YAML'
env:
  TZ: UTC
YAML,
    ]);

    $manifest = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: app
          image: ${image:app}
          env:
            - name: TZ
              value: America/New_York
YAML;

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $joined = implode("\n", $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($joined)->toContain('${custom_env_configmap}')
        ->and($joined)->toContain('${defaults_configmap}')
        ->and($joined)->toContain("defines 'TZ' inline");
});

test('refuses hardcoded svc.cluster.local when requires.postgres is declared and unknown placeholders', function (): void {
    $yaml = minimalValidAppYaml([
        'extra' => <<<'YAML'
requires:
  postgres:
    source: commons
YAML,
    ]);

    $manifest = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: DB_HOST
              value: postgres.larakube-plex.svc.cluster.local
            - name: BAD_PH
              value: ${unknown.magic}
YAML;

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $joined = implode("\n", $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($joined)->toContain('.svc.cluster.local')
        ->and($joined)->toContain('${unknown.magic}');
});

test('requires redirect_path when OIDC wiring is configured', function (): void {
    $yaml = minimalValidAppYaml([
        'extra' => <<<'YAML'
wiring:
  oidc:
    required: true
YAML,
    ]);

    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect($result->isValid())->toBeFalse()
        ->and(implode("\n", $result->errors))->toContain('redirect_path');
});

test('requires.database.engines lists known engines only, and only under database', function (string $requires, ?string $error): void {
    $dir = writeTempApp(minimalValidAppYaml(['extra' => "requires:\n{$requires}\n"]), ['manifests/shared.yaml' => minimalValidManifest()]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    if ($error === null) {
        expect(array_filter($result->errors, fn (string $e): bool => str_contains($e, 'engines')))->toBeEmpty();

        return;
    }

    expect(implode("\n", $result->errors))->toContain($error);
})->with([
    'known engines' => ["  database:\n    engines: [postgres, mysql, sqlite]", null],
    'unknown engine' => ["  database:\n    engines: [postgres, oracle]", 'requires.database.engines must list one or more of: postgres, mysql, mariadb, sqlite.'],
    'empty list' => ["  database:\n    engines: []", 'requires.database.engines must list one or more of'],
    'not under database' => ["  postgres:\n    engines: [postgres]", 'requires.postgres.engines is only for requires.database.'],
]);

test('a when guard can read what the Commons gave the app', function (): void {
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  database:\n    engines: [postgres, mysql]\n"]);
    $yaml = str_replace("manifests:\n  - file: manifests/shared.yaml", "manifests:\n  - file: manifests/shared.yaml\n  - file: manifests/mysql.yaml\n    patch: true\n    when: requires.database.engine == 'mysql'", $yaml);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest(), 'manifests/mysql.yaml' => minimalValidManifest()]);

    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));

    expect(array_filter($result->errors, fn (string $e): bool => str_contains($e, 'when condition')))->toBeEmpty();
});

/** The validation errors for `requires.<key>.buckets:` with the given YAML, on an otherwise valid app. */
function appSchemaBucketErrors(string $buckets, string $key = 's3'): string
{
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  {$key}:\n    buckets:\n{$buckets}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);

    return implode("\n", (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors);
}

test('requires.s3.buckets accepts names, and {name, public} entries', function (string $buckets): void {
    expect(appSchemaBucketErrors($buckets))->not->toContain('buckets');
})->with([
    'plain names' => ["      - storage\n      - uploads"],
    'public entry' => ["      - name: public\n        public: true\n      - name: private\n        public: false"],
    'longest allowed name' => ['      - abcdefghijklmnopqrst'],
]);

test('requires.s3.buckets is only for requires.s3', function (): void {
    expect(appSchemaBucketErrors('      - storage', 'database'))->toContain('requires.database.buckets is only for requires.s3.');
});

test('requires.s3.buckets rejects the wrong shape, names and entry keys', function (string $buckets, string $error): void {
    expect(appSchemaBucketErrors($buckets))->toContain($error);
})->with([
    'not a list (a map)' => ['      name: storage', 'requires.s3.buckets must be a list of one or more buckets.'],
    'empty list' => ['      []', 'requires.s3.buckets must be a list of one or more buckets.'],
    'upper-case name' => ['      - Bad_Name', 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes'],
    'name too long (21 characters)' => ['      - abcdefghijklmnopqrstu', 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes'],
    'name ends in a dash' => ['      - bucket-', 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes'],
    'unknown entry key' => ["      - name: public\n        public: true\n        versioning: true", "requires.s3.buckets entry 'public' may only set name and public."],
    'non-bool public' => ["      - name: public\n        public: 'yes'", "requires.s3.buckets entry 'public': public must be true or false."],
    'duplicate name' => ["      - private\n      - private", "requires.s3.buckets lists 'private' twice."],
]);

test('a manifest may use ${requires.s3.buckets.<name>} for a declared bucket', function (): void {
    $manifest = <<<'YAML'
apiVersion: v1
kind: ConfigMap
metadata:
  name: ${name}-files
  namespace: ${namespace}
data:
  bucket: ${requires.s3.buckets.private}
YAML;
    $yaml = minimalValidAppYaml(['extra' => "requires:\n  s3:\n    buckets:\n      - name: private\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => $manifest]);

    $errors = (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors;

    expect(array_filter($errors, fn (string $e): bool => str_contains($e, 'private')))->toBeEmpty();
});

test('wiring.oidc.rbac_roles maps keys prefixed with the slug to labels', function (string $roles, ?string $error): void {
    $yaml = minimalValidAppYaml(['extra' => "wiring:\n  oidc:\n    redirect_path: /auth/callback\n    rbac_roles:\n{$roles}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $result = (new AppSchema)->validate(AppSpec::fromDirectory($dir));
    $roleErrors = array_values(array_filter($result->errors, fn (string $e): bool => str_contains($e, 'rbac_roles')));

    if ($error === null) {
        expect($roleErrors)->toBeEmpty()
            ->and(AppSpec::fromDirectory($dir)->oidcRbacRoles())->toBe(['sample-user' => 'Can sign in']);

        return;
    }
    expect(implode("\n", $roleErrors))->toContain($error);
})->with([
    'valid' => ['      sample-user: Can sign in', null],
    'another app\'s role' => ['      grafana-admin: Admin', "must be lowercase letters, digits and dashes, starting with 'sample-'"],
    'uppercase' => ['      sample-Admin: Admin', 'starting with'],
    'no label' => ["      sample-user: ''", 'needs a label'],
    'a list' => ['      - sample-user', 'must map each role key to a label'],
]);

test('a later host may be a subdomain served by another component while a condition holds', function (string $hosts, ?string $error): void {
    $yaml = minimalValidAppYaml(['extra' => "hosts:\n{$hosts}\n"]);
    $dir = writeTempApp($yaml, ['manifests/shared.yaml' => minimalValidManifest()]);
    $hostErrors = array_values(array_filter(
        (new AppSchema)->validate(AppSpec::fromDirectory($dir))->errors,
        fn (string $e): bool => str_starts_with($e, 'hosts'),
    ));

    if ($error === null) {
        expect($hostErrors)->toBeEmpty();

        return;
    }
    expect(implode("\n", $hostErrors))->toContain($error);
})->with([
    'valid' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    port: 9980\n    subdomain: true\n    service: sample\n    when: inputs.office", null],
    'first host as subdomain' => ["  - prefix: app\n    port: 80\n    subdomain: true", 'is the host the app is installed on'],
    'first host with when' => ["  - prefix: app\n    port: 80\n    when: inputs.office", 'is the host the app is installed on'],
    'unknown component' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    service: nope", 'must name one of the app\'s components (sample)'],
    'bad condition' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    when: rm -rf", 'hosts.office.when:'],
    'subdomain not a boolean' => ["  - prefix: app\n    port: 80\n  - prefix: office\n    subdomain: yes-please", 'subdomain must be true or false'],
    'not a DNS label' => ["  - prefix: app\n    port: 80\n  - prefix: Office_Docs\n    subdomain: true", 'valid DNS label'],
    'declared twice' => ["  - prefix: app\n    port: 80\n  - prefix: app\n    port: 81", 'hosts.app is declared twice'],
]);
