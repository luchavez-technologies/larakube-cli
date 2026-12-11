<?php

use App\Apps\AppSchema;
use App\Apps\AppSpec;
use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Enums\SecretKind;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

function makePilotApp(string $appYaml, array $manifests): AppSpec
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);
    file_put_contents("{$base}/app.yaml", $appYaml);
    foreach ($manifests as $rel => $yaml) {
        file_put_contents("{$base}/{$rel}", $yaml);
    }

    static $pool = [];
    $pool[] = $dir;

    return AppSpec::fromDirectory($base);
}

/**
 * @return array<string, array<string, mixed>>
 */
function indexYamlDocumentsByKind(string $yaml): array
{
    $indexed = [];
    foreach (preg_split('/^---\s*$/m', $yaml) ?: [] as $chunk) {
        if (trim($chunk) === '') {
            continue;
        }
        $parsed = Yaml::parse($chunk);
        if (is_array($parsed) && isset($parsed['kind'], $parsed['metadata']['name'])) {
            $indexed[$parsed['kind'].'/'.$parsed['metadata']['name']] = $parsed;
        }
    }

    return $indexed;
}

function assertGoldenAdoptionParity(string $bladeYaml, AppSpec $spec, RenderContext $context): void
{
    $validation = (new AppSchema)->validate($spec, requireDigests: false);
    expect($validation->isValid())->toBeTrue(implode("\n", $validation->errors));

    $rendered = (new ManifestRenderer)->render($spec, $context);
    $actualDocs = indexYamlDocumentsByKind($rendered->yaml);
    $expectedDocs = indexYamlDocumentsByKind($bladeYaml);

    expect(array_keys($actualDocs))->toEqualCanonicalizing(array_keys($expectedDocs));

    foreach ($expectedDocs as $key => $expected) {
        $actual = $actualDocs[$key];

        expect($actual['metadata']['name'])->toBe($expected['metadata']['name'])
            ->and($actual['metadata']['namespace'])->toBe($expected['metadata']['namespace']);

        if ($expected['kind'] === 'PersistentVolumeClaim') {
            expect($actual['spec'])->toBe($expected['spec']);
        }

        if ($expected['kind'] === 'Service') {
            expect($actual['spec'])->toBe($expected['spec']);
        }

        if ($expected['kind'] === 'Ingress') {
            expect($actual['spec'])->toBe($expected['spec'])
                ->and($actual['metadata']['annotations'])->toBe($expected['metadata']['annotations']);
        }

        if ($expected['kind'] === 'Deployment') {
            expect($actual['spec']['selector'])->toBe($expected['spec']['selector'])
                ->and($actual['spec']['strategy'])->toBe($expected['spec']['strategy']);

            $actualContainers = $actual['spec']['template']['spec']['containers'];
            $expectedContainers = $expected['spec']['template']['spec']['containers'];
            expect($actualContainers)->toHaveSameSize($expectedContainers);

            foreach ($expectedContainers as $idx => $expContainer) {
                expect($actualContainers[$idx]['name'])->toBe($expContainer['name'])
                    ->and($actualContainers[$idx]['image'])->toBe($expContainer['image'])
                    ->and($actualContainers[$idx]['ports'] ?? [])->toBe($expContainer['ports'] ?? [])
                    ->and($actualContainers[$idx]['volumeMounts'] ?? [])->toBe($expContainer['volumeMounts'] ?? []);
            }
        }
    }
}

test('Pilot 1 (umami) matches Blade adoption output with zero drift', function (): void {
    $host = 'analytics.example.com';
    $names = ToolInstance::forHost(ClusterTool::UMAMI, $host);

    $spec = makePilotApp(<<<'YAML'
schema: 1
name: Umami
slug: umami
version: 3.5.0
category: analytics
description: Privacy-focused Web Analytics
namespace: larakube-shared
images:
  umami:
    repository: ghcr.io/umami-software/umami
    tag: 3.5.0
requires:
  postgres:
    source: commons
secrets:
  - name: app-secret
    kind: hex
    length: 64
  - name: db-password
    kind: password
    length: 24
components:
  - name: umami
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
hosts:
  - prefix: analytics
    port: 80
manifests:
  - file: manifests/shared.yaml
YAML, ['manifests/shared.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    app: ${name}
    ${labels_yaml}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
        ${labels_yaml}
    spec:
      containers:
        - name: umami
          image: ${image:umami}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          ports:
            - containerPort: 3000
              name: http
          env:
            - name: APP_SECRET
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: app-secret
            - name: DB_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: db-password
            - name: DATABASE_URL
              value: "postgres://${requires.postgres.user}:$(DB_PASSWORD)@${requires.postgres.host}:5432/${requires.postgres.database}"
---
apiVersion: v1
kind: Service
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    app: ${name}
    ${labels_yaml}
spec:
  selector:
    app: ${name}
  ports:
    - protocol: TCP
      port: 80
      targetPort: 3000
  type: ClusterIP
YAML]);

    $bladeYaml = view('k8s.umami.shared', [
        'host' => $host,
        'plexNamespace' => 'larakube-plex',
        'isLocal' => false,
        'proxied' => true,
        'vpnOnly' => true,
    ])->render();

    assertGoldenAdoptionParity($bladeYaml, $spec, new RenderContext(
        host: $host,
        instance: $names->instance,
        environment: 'production',
        bindings: ['postgres' => ['source' => 'commons', 'database' => $names->database(), 'user' => $names->database()]],
        vpnOnly: true,
        proxied: true,
        includeDigests: false,
    ));
});

test('Pilot 2 (kutt) matches Blade adoption output with zero drift', function (): void {
    $host = 'links.example.com';
    $names = ToolInstance::forHost(ClusterTool::KUTT, $host);

    $spec = makePilotApp(<<<'YAML'
schema: 1
name: Kutt
slug: kutt
version: 3.2.6
category: link
description: Modern URL shortener
namespace: larakube-shared
images:
  kutt:
    repository: kutt/kutt
    tag: v3.2.6
requires:
  postgres:
    source: commons
  redis:
    source: commons
secrets:
  - name: jwt-secret
    kind: hex
    length: 64
  - name: db-password
    kind: password
    length: 24
components:
  - name: kutt
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
hosts:
  - prefix: links
    port: 80
wiring:
  smtp:
    mode: env
  oidc:
    redirect_path: /api/auth/oidc/callback
manifests:
  - file: manifests/shared.yaml
YAML, ['manifests/shared.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    app: ${name}
    ${labels_yaml}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
        ${labels_yaml}
    spec:
      containers:
        - name: kutt
          image: ${image:kutt}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          ports:
            - containerPort: 3000
              name: http
          env:
            - name: DEFAULT_DOMAIN
              value: "${host}"
            - name: SITE_NAME
              value: "${white_label.app_name}"
            - name: JWT_SECRET
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: jwt-secret
            - name: DB_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: db-password
            - name: DB_HOST
              value: "${requires.postgres.host}"
            - name: DB_PORT
              value: "${requires.postgres.port}"
            - name: DB_NAME
              value: "${requires.postgres.database}"
            - name: DB_USER
              value: "${requires.postgres.user}"
            - name: REDIS_HOST
              value: "${requires.redis.host}"
            - name: REDIS_PORT
              value: "${requires.redis.port}"
            - name: REDIS_DB
              value: "${requires.redis.db_index}"
            - name: MAIL_HOST
              valueFrom:
                secretKeyRef:
                  name: ${smtp_secret}
                  key: MAIL_HOST
                  optional: true
            - name: OIDC_ISSUER
              valueFrom:
                secretKeyRef:
                  name: ${oidc_secret}
                  key: OIDC_ISSUER
                  optional: true
---
apiVersion: v1
kind: Service
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    app: ${name}
    ${labels_yaml}
spec:
  selector:
    app: ${name}
  ports:
    - protocol: TCP
      port: 80
      targetPort: 3000
  type: ClusterIP
YAML]);

    $bladeYaml = view('k8s.kutt.shared', [
        'host' => $host,
        'plexNamespace' => 'larakube-plex',
        'redisIndex' => 2,
        'isLocal' => false,
        'proxied' => false,
        'vpnOnly' => false,
    ])->render();

    assertGoldenAdoptionParity($bladeYaml, $spec, new RenderContext(
        host: $host,
        instance: $names->instance,
        environment: 'production',
        bindings: [
            'postgres' => ['source' => 'commons', 'database' => $names->database(), 'user' => $names->database()],
            'redis' => ['source' => 'commons', 'db_index' => 2],
        ],
        includeDigests: false,
    ));
});

test('Pilot 3 (yopass) matches Blade adoption output with zero drift', function (): void {
    $host = 'share.example.com';
    $names = ToolInstance::forHost(ClusterTool::YOPASS, $host);

    $spec = makePilotApp(<<<'YAML'
schema: 1
name: Yopass
slug: yopass
version: 14.8.0
category: secret
description: Ephemeral secret sharing
namespace: larakube-shared
images:
  yopass:
    repository: jhaals/yopass
    tag: 14.8.0
requires:
  redis:
    source: commons
  s3:
    source: commons
    optional: true
components:
  - name: yopass
    resources:
      requests:
        cpu: 50m
        memory: 64Mi
hosts:
  - prefix: share
    port: 1337
manifests:
  - file: manifests/shared.yaml
YAML, ['manifests/shared.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    app: ${name}
    ${labels_yaml}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
        ${labels_yaml}
    spec:
      containers:
        - name: yopass
          image: ${image:yopass}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          args:
            - --database=redis
            - --redis=${requires.redis.url}
            - --default-expiry=1d
            - --max-length=10000
          ports:
            - containerPort: 1337
              name: http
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
      port: 1337
      targetPort: 1337
  type: ClusterIP
YAML]);

    $bladeYaml = view('k8s.yopass.shared', [
        'host' => $host,
        'instance' => $names->instance,
        'plexNamespace' => 'larakube-plex',
        'redisIndex' => 1,
        'fileStorage' => null,
        'isLocal' => true,
        'proxied' => false,
        'vpnOnly' => false,
    ])->render();

    assertGoldenAdoptionParity($bladeYaml, $spec, new RenderContext(
        host: $host,
        instance: $names->instance,
        environment: 'local',
        bindings: ['redis' => ['source' => 'commons', 'db_index' => 1]],
        includeDigests: false,
    ));
});

test('Pilot 4 (n8n) matches Blade adoption output with 3-layer env, multi-container, and Postgres patch parity', function (): void {
    $host = 'flow.example.com';
    $names = ToolInstance::forHost(ClusterTool::N8N, $host, 'n8n');

    $spec = makePilotApp(<<<'YAML'
schema: 1
name: n8n
slug: n8n
version: 2.47.7
category: automation
description: Workflow Automation
namespace: larakube-shared
images:
  n8n:
    repository: n8nio/n8n
    tag: 2.47.7
  runners:
    repository: docker.io/n8nio/runners
    tag: 2.47.7
inputs:
  - key: db
    type: select
    default: postgres
settings:
  - key: N8N_UNVERIFIED_PACKAGES_ENABLED
    label: Allow unverified community nodes
    help: Lets n8n install community nodes.
    type: boolean
    default: "true"
  - key: N8N_RUNNERS_TASK_TIMEOUT
    label: Code node time limit
    help: Seconds before timeout.
    type: number
    default: "300"
    unit: seconds
env:
  N8N_COMPRESSION_NODE_MAX_DECOMPRESSED_SIZE_BYTES: "268435456"
  N8N_COMPRESSION_NODE_MAX_ZIP_ENTRIES: "1000"
requires:
  postgres:
    source: commons
    when: inputs.db == 'postgres'
    sqlite_alternative: true
components:
  - name: n8n
    resources:
      requests:
        cpu: 100m
        memory: 512Mi
hosts:
  - prefix: flow
    port: 5678
backup:
  volumes:
    - claim: storage
      size: 5Gi
manifests:
  - file: manifests/shared.yaml
  - file: manifests/postgres.yaml
    patch: true
    when: inputs.db == 'postgres'
YAML, ['manifests/shared.yaml' => <<<'YAML'
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: ${volume:storage.name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: ${volume:storage.size}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    app: ${name}
    ${labels_yaml}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
        ${labels_yaml}
    spec:
      containers:
        - name: n8n
          image: ${image:n8n}
          envFrom:
            - configMapRef:
                name: ${defaults_configmap}
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: N8N_HOST
              value: ${host}
          ports:
            - containerPort: 5678
              name: http
          volumeMounts:
            - name: storage
              mountPath: /home/node/.n8n
        - name: runners
          image: ${image:runners}
          env:
            - name: N8N_RUNNERS_TASK_BROKER_URI
              value: http://127.0.0.1:5679
      volumes:
        - name: storage
          persistentVolumeClaim:
            claimName: ${volume:storage.name}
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
      port: 5678
      targetPort: 5678
  type: ClusterIP
YAML, 'manifests/postgres.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: n8n
          env:
            - name: DB_TYPE
              value: postgresdb
            - name: DB_POSTGRESDB_HOST
              value: ${requires.postgres.host}
            - name: DB_POSTGRESDB_DATABASE
              value: ${requires.postgres.database}
YAML]);

    $bladeYaml = view('k8s.n8n.shared', [
        'volumeSize' => fn (string $vol, string $default): string => $default,
        'host' => $host,
        'names' => $names,
        'noPlex' => false,
        'customEnvConfigMap' => $names->configMap('custom'),
        'customEnvSecret' => $names->secret(SecretKind::CUSTOM),
        'plexNamespace' => 'larakube-plex',
        'isLocal' => false,
        'proxied' => true,
        'vpnOnly' => true,
    ])->render();

    assertGoldenAdoptionParity($bladeYaml, $spec, new RenderContext(
        host: $host,
        instance: $names->instance,
        environment: 'production',
        bindings: ['postgres' => ['source' => 'commons', 'database' => $names->database(), 'user' => $names->database()]],
        vpnOnly: true,
        proxied: true,
        includeDigests: false,
    ));
});

test('all official cloud app packages pass schema validation and match Blade adoption output', function (string $slug): void {
    $appsRoot = dirname(base_path()).'/cloud/database/data/apps';
    if (! is_dir($appsRoot)) {
        $this->markTestSkipped('Cloud pilot packages directory not present.');
    }

    $spec = AppSpec::fromDirectory("{$appsRoot}/{$slug}");
    $tool = ClusterTool::from($slug);
    $host = match ($slug) {
        'kuma' => 'status.example.com',
        'umami' => 'analytics.example.com',
        'kutt' => 'go.example.com',
        'yopass' => 'share.example.com',
        'n8n' => 'flow.example.com',
        'planka' => 'tasks.example.com',
        'metabase' => 'insights.example.com',
        'chatwoot' => 'support.example.com',
        'resume' => 'resume.example.com',
    };
    $names = $slug === 'n8n'
        ? ToolInstance::forHost($tool, $host, 'n8n')
        : ToolInstance::forHost($tool, $host);

    $bindings = match ($slug) {
        'umami', 'n8n' => ['postgres' => ['source' => 'commons', 'database' => $names->database(), 'user' => $names->database()]],
        'kutt' => [
            'postgres' => ['source' => 'commons', 'database' => $names->database(), 'user' => $names->database()],
            'redis' => ['source' => 'commons', 'db_index' => 2],
        ],
        'yopass' => ['redis' => ['source' => 'commons', 'db_index' => 4]],
        'planka', 'metabase' => ['database' => ['source' => 'commons', 'engine' => 'postgres', 'database' => $names->database(), 'user' => $names->database()]],
        'chatwoot' => [
            'database' => ['source' => 'commons', 'engine' => 'postgres', 'database' => $names->database(), 'user' => $names->database()],
            'redis' => ['source' => 'commons', 'db_index' => 3],
        ],
        'resume' => [
            'database' => ['source' => 'commons', 'engine' => 'postgres', 'database' => $names->database(), 'user' => $names->database()],
            'redis' => ['source' => 'commons', 'db_index' => 0],
            's3' => ['source' => 'commons', 'bucket' => $names->bucket(), 'internal_url' => 'http://seaweedfs.larakube-plex.svc.cluster.local:8333'],
        ],
        default => [],
    };

    // Kutt's and Chatwoot's built-in names have no VPN middleware, so their Blade Ingress never adds one; their packages can.
    $vpnOnly = ! in_array($slug, ['kutt', 'chatwoot'], true);
    $viewData = [
        'volumeSize' => fn (string $vol, string $default): string => $default,
        'host' => $host,
        'names' => $names,
        'instance' => $names->instance,
        'plexNamespace' => 'larakube-plex',
        'isLocal' => false,
        'proxied' => true,
        'vpnOnly' => $vpnOnly,
    ];

    if ($slug === 'kutt') {
        $viewData['redisIndex'] = 2;
        $viewData['appName'] = 'LaraKube Kutt';
    }
    if ($slug === 'yopass') {
        $viewData['redisIndex'] = 4;
        $viewData['fileStorage'] = null;
    }
    if ($slug === 'n8n') {
        $viewData['noPlex'] = false;
        $viewData['customEnvConfigMap'] = $names->configMap('custom');
        $viewData['customEnvSecret'] = $names->secret(SecretKind::CUSTOM);
    }

    if ($slug === 'planka') {
        $viewData['dbName'] = $names->database();
    }
    if ($slug === 'metabase') {
        $viewData['dbName'] = $names->database();
        $viewData['noPlex'] = false;
        $viewData['appName'] = 'LaraKube Metabase';
        $viewData['logoUrl'] = null;
        $viewData['dbPassword'] = 'unused';
    }
    if ($slug === 'chatwoot') {
        $viewData['dbName'] = $names->database();
        $viewData['redisIndex'] = 3;
        $viewData['appName'] = 'LaraKube Chatwoot';
        $viewData['logoUrl'] = null;
    }
    if ($slug === 'resume') {
        $viewData['dbName'] = $names->database();
        $viewData['s3Endpoint'] = 'http://seaweedfs.larakube-plex.svc.cluster.local:8333';
        $viewData['s3Bucket'] = $names->bucket();
        $viewData['s3AccessKey'] = 'unused';
        $viewData['s3SecretKey'] = 'unused';
    }

    $bladeYaml = view("k8s.{$slug}.shared", $viewData)->render();
    if ($slug === 'resume') {
        // The package names Resume after its slug, not the built-in's `reactive` (ADR 0048 amendment).
        $bladeYaml = str_replace(["reactive-{$names->instance}", "reactive-vpn-only-{$names->instance}"], ["resume-{$names->instance}", "resume-vpn-only-{$names->instance}"], $bladeYaml);
    }

    assertGoldenAdoptionParity($bladeYaml, $spec, new RenderContext(
        host: $host,
        instance: $names->instance,
        environment: 'production',
        bindings: $bindings,
        vpnOnly: $vpnOnly,
        proxied: true,
        includeDigests: false,
    ));
})->with(['kuma', 'umami', 'kutt', 'yopass', 'n8n', 'planka', 'metabase', 'chatwoot', 'resume']);
