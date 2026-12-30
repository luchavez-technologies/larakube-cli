<?php

use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Services\GuestSpace;
use App\Support\Labels;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

function makeRendererTestApp(string $appYaml, array $files): AppSpec
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);
    file_put_contents("{$base}/app.yaml", $appYaml);
    foreach ($files as $rel => $content) {
        file_put_contents("{$base}/{$rel}", $content);
    }

    static $pool = [];
    $pool[] = $dir;

    return AppSpec::fromDirectory($base);
}

test('renders defaults ConfigMap, strategic merge patch, Commons vs external AWS RDS bindings, and engine Ingress', function (): void {
    $digest = 'sha256:'.str_repeat('b', 64);
    $appYaml = <<<YAML
schema: 1
name: DemoApp
slug: demo
version: 1.0.0
category: productivity
description: Demo app
images:
  app:
    repository: example/demo
    tag: 1.2.3
    digest: {$digest}
inputs:
  - key: db
    type: select
    default: postgres
settings:
  - key: LOG_LEVEL
    label: Log Level
    help: App log level
    type: string
    default: info
requires:
  postgres:
    source: commons
components:
  - name: demo
    resources:
      requests:
        cpu: 100m
        memory: 256Mi
hosts:
  - prefix: demo
    port: 8080
    paths: ["/"]
manifests:
  - file: manifests/shared.yaml
  - file: manifests/pg.yaml
    patch: true
    when: inputs.db == 'postgres'
YAML;

    $shared = <<<'YAML'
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
                name: ${defaults_configmap}
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
---
apiVersion: v1
kind: Service
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  selector:
    app: ${name}
  ports:
    - port: 8080
      targetPort: 8080
YAML;

    $pgPatch = <<<'YAML'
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
          env:
            - name: DB_HOST
              value: ${requires.postgres.host}
            - name: DB_SSL_MODE
              value: ${requires.postgres.ssl_mode}
            - name: DB_SSL_ENABLED
              value: "${requires.postgres.ssl_enabled}"
            - name: DB_URL
              value: ${requires.postgres.url}
YAML;

    $spec = makeRendererTestApp($appYaml, [
        'manifests/shared.yaml' => $shared,
        'manifests/pg.yaml' => $pgPatch,
    ]);

    $renderer = new ManifestRenderer;

    // 1. Default Commons rendering
    $commons = $renderer->render($spec, new RenderContext(
        host: 'demo.example.com',
        instance: 'demo-example-com',
        environment: 'production',
        vpnOnly: true,
        proxied: true,
        aliasHosts: ['alias.example.com'],
    ));

    $docs = $commons->documents;
    expect($docs)->toHaveCount(5); // defaults ConfigMap, Deployment, Service, Ingress, VPN Middleware

    // VPN-only ships its own Middleware, so the Ingress never points at a missing one.
    expect($docs[4]['kind'])->toBe('Middleware')
        ->and($docs[4]['metadata']['name'])->toBe('demo-vpn-only-demo-example-com')
        ->and($docs[4]['spec']['ipAllowList']['sourceRange'])->toContain('100.64.0.0/10');

    $defaultsCm = $docs[0];
    $deployment = $docs[1];
    $ingress = $docs[3];

    expect($defaultsCm['kind'])->toBe('ConfigMap')
        ->and($defaultsCm['metadata']['name'])->toBe('demo-defaults-demo-example-com')
        ->and($defaultsCm['data'])->toBe(['LOG_LEVEL' => 'info'])
        ->and($deployment['metadata']['namespace'])->toBe('larakube-demo')
        ->and($deployment['metadata']['labels'][Labels::TOOL])->toBe('demo')
        ->and($deployment['spec']['template']['spec']['containers'][0]['env'])->toBe([
            ['name' => 'DB_HOST', 'value' => 'postgres.larakube-plex.svc.cluster.local'],
            ['name' => 'DB_SSL_MODE', 'value' => 'disable'],
            ['name' => 'DB_SSL_ENABLED', 'value' => 'false'],
            ['name' => 'DB_URL', 'value' => 'postgres://demo_demo_example_com@postgres.larakube-plex.svc.cluster.local:5432/demo_demo_example_com?sslmode=disable'],
        ])
        ->and($ingress['kind'])->toBe('Ingress')
        ->and($ingress['metadata']['annotations']['traefik.ingress.kubernetes.io/router.tls.certresolver'])->toBe('letsencrypt')
        ->and($ingress['metadata']['annotations']['external-dns.alpha.kubernetes.io/cloudflare-proxied'])->toBe('true')
        ->and($ingress['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'])->toBe('larakube-demo-demo-vpn-only-demo-example-com@kubernetescrd')
        ->and($ingress['spec']['tls'][0]['hosts'])->toBe(['demo.example.com', 'alias.example.com']);

    // 2. Rebound to External AWS RDS Postgres (zero manifest changes)
    $rds = $renderer->render($spec, new RenderContext(
        host: 'demo.example.com',
        instance: 'demo-example-com',
        environment: 'production',
        bindings: [
            'postgres' => [
                'source' => 'external',
                'host' => 'mydb.abc.us-east-1.rds.amazonaws.com',
                'port' => '5432',
                'database' => 'demo_prod',
                'user' => 'demo_admin',
                'ssl_mode' => 'require',
            ],
        ],
    ));

    expect($rds->documents[1]['spec']['template']['spec']['containers'][0]['env'])->toBe([
        ['name' => 'DB_HOST', 'value' => 'mydb.abc.us-east-1.rds.amazonaws.com'],
        ['name' => 'DB_SSL_MODE', 'value' => 'require'],
        ['name' => 'DB_SSL_ENABLED', 'value' => 'true'],
        ['name' => 'DB_URL', 'value' => 'postgresql://demo_admin@mydb.abc.us-east-1.rds.amazonaws.com:5432/demo_prod?sslmode=require'],
    ]);

    // 3. ADR 0047 GuestSpace isolation switches namespace transparently
    $guest = $renderer->render($spec, new RenderContext(
        host: 'demo.guest.test',
        instance: 'demo-guest-test',
        environment: 'local',
        guestToken: 'acme99',
    ));

    expect($guest->documents[1]['metadata']['namespace'])->toBe(GuestSpace::namespace('acme99'))
        ->and(Yaml::parse(explode("\n---\n", $guest->yaml)[3])['metadata']['annotations'])->not->toHaveKey('traefik.ingress.kubernetes.io/router.tls.certresolver');
});

/** A package that supports two database engines and optional S3, in the generalized format. */
function rendererEnginesApp(): AppSpec
{
    $digest = 'sha256:'.str_repeat('c', 64);
    $appYaml = <<<YAML
schema: 1
name: Metrics
slug: metrics
version: 1.0.0
category: analytics
description: Engine choice demo
images:
  app:
    repository: example/metrics
    tag: 1.0.0
    digest: {$digest}
requires:
  database:
    engines: [postgres, mysql]
  s3:
    source: commons
    optional: true
components:
  - name: metrics
manifests:
  - file: manifests/shared.yaml
  - file: manifests/mysql.yaml
    patch: true
    when: requires.database.engine == 'mysql'
  - file: manifests/s3.yaml
    patch: true
    when: cluster.has_s3
YAML;

    $shared = <<<'YAML'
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
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: metrics
          image: ${image:app}
          env:
            - name: DB_HOST
              value: ${requires.database.host}
            - name: DB_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: ${requires.database.credentials_secret}
                  key: DB_PASSWORD
YAML;

    $mysql = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: metrics
          env:
            - name: DB_TYPE
              value: ${requires.database.engine}
YAML;

    $s3 = <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
spec:
  template:
    spec:
      containers:
        - name: metrics
          env:
            - name: S3_BUCKET
              value: ${requires.s3.bucket}
YAML;

    return makeRendererTestApp($appYaml, ['manifests/shared.yaml' => $shared, 'manifests/mysql.yaml' => $mysql, 'manifests/s3.yaml' => $s3]);
}

/** @return array<string, mixed> name => value or valueFrom of the Deployment's env */
function rendererEnginesEnv(AppSpec $spec, array $bindings): array
{
    $rendered = (new ManifestRenderer)->render($spec, new RenderContext(host: 'bi.example.com', instance: 'bi-example-com', environment: 'production', bindings: $bindings));
    $deployment = [];
    foreach (array_map(fn (string $doc) => Yaml::parse($doc), explode("\n---\n", $rendered->yaml)) as $doc) {
        if (($doc['kind'] ?? '') === 'Deployment') {
            $deployment = $doc;
        }
    }

    $env = [];
    foreach ($deployment['spec']['template']['spec']['containers'][0]['env'] ?? [] as $variable) {
        $env[$variable['name']] = $variable['value'] ?? $variable['valueFrom'];
    }

    return $env;
}

test('a package picks its manifest variant from the engine the Commons gave it, and reads its own login Secret', function (): void {
    $spec = rendererEnginesApp();

    $mysql = rendererEnginesEnv($spec, ['database' => ['source' => 'commons', 'engine' => 'mysql', 'host' => 'mysql.larakube-plex.svc.cluster.local', 'credentials_secret' => 'metrics-database-bi-example-com']]);
    expect($mysql['DB_TYPE'])->toBe('mysql')
        ->and($mysql['DB_HOST'])->toBe('mysql.larakube-plex.svc.cluster.local')
        ->and($mysql['DB_PASSWORD']['secretKeyRef'])->toBe(['name' => 'metrics-database-bi-example-com', 'key' => 'DB_PASSWORD']);

    $postgres = rendererEnginesEnv($spec, ['database' => ['source' => 'commons', 'engine' => 'postgres']]);
    expect($postgres)->not->toHaveKey('DB_TYPE')
        ->and($postgres['DB_HOST'])->toBe('postgres.larakube-plex.svc.cluster.local')
        ->and($postgres['DB_PASSWORD']['secretKeyRef']['name'])->toBe('metrics-database-bi-example-com');
});

test('an optional service is applied only when the Commons gave it to the app', function (): void {
    $spec = rendererEnginesApp();
    $database = ['source' => 'commons', 'engine' => 'postgres'];

    expect(rendererEnginesEnv($spec, ['database' => $database]))->not->toHaveKey('S3_BUCKET')
        ->and(rendererEnginesEnv($spec, ['database' => $database, 's3' => ['source' => 'commons', 'bucket' => 'metrics-storage-bi-example-com']])['S3_BUCKET'])->toBe('metrics-storage-bi-example-com');
});

test('$${...} renders as a literal ${...} and passes validation, while ${...} placeholders still resolve', function (): void {
    $appYaml = <<<'YAML'
schema: 1
name: Literal
slug: literal
version: 1.0.0
category: devops
description: Literal escape app
images:
  app:
    repository: example/literal
    tag: 1.0.0
components:
  - name: literal
manifests:
  - file: manifests/shared.yaml
YAML;
    $config = <<<'YAML'
apiVersion: v1
kind: ConfigMap
metadata:
  name: ${name}-files
  namespace: ${namespace}
data:
  entrypoint.sh: |
    export URL="https://$${HOST}/x"
    echo "${host}"
YAML;
    $spec = makeRendererTestApp($appYaml, ['manifests/shared.yaml' => $config]);

    $rendered = (new ManifestRenderer)->render($spec, new RenderContext(host: 'lit.example.com', instance: 'lit-example-com', environment: 'production'));
    $script = collect($rendered->documents)->firstWhere('kind', 'ConfigMap')['data']['entrypoint.sh'];

    expect($script)->toBe("export URL=\"https://\${HOST}/x\"\necho \"lit.example.com\"")
        ->and(implode("\n", (new LaraKube\AppSchema\AppSchema)->validate($spec, requireDigests: false)->errors))->not->toContain('placeholder');
});

/** The data of the one ConfigMap a bucket test app renders, with the given bindings. */
function rendererBucketsData(array $bindings): array
{
    $appYaml = <<<'YAML'
schema: 1
name: Buckets
slug: photon
version: 1.0.0
category: utility
description: Declares two buckets
images:
  app:
    repository: example/photon
    tag: 1.0.0
requires:
  s3:
    buckets:
      - name: public
        public: true
      - private
components:
  - name: photon
manifests:
  - file: manifests/shared.yaml
YAML;
    $manifest = <<<'YAML'
apiVersion: v1
kind: ConfigMap
metadata:
  name: ${name}-buckets
  namespace: ${namespace}
data:
  first: ${requires.s3.bucket}
  public: ${requires.s3.buckets.public}
  private: ${requires.s3.buckets.private}
YAML;
    $spec = makeRendererTestApp($appYaml, ['manifests/shared.yaml' => $manifest]);
    $rendered = (new ManifestRenderer)->render($spec, new RenderContext(host: 'photon.example.com', instance: 'cv-example-com', environment: 'production', bindings: $bindings));

    return collect($rendered->documents)->firstWhere('kind', 'ConfigMap')['data'];
}

test('each declared s3 bucket renders by name, from the Commons names, and the first is requires.s3.bucket', function (): void {
    expect(rendererBucketsData(['s3' => ['source' => 'commons', 'engine' => 'seaweedfs']]))->toMatchArray([
        'first' => 'photon-public-cv-example-com',
        'public' => 'photon-public-cv-example-com',
        'private' => 'photon-private-cv-example-com',
    ]);
});

test('a binding that names its buckets renders those names for each declared bucket', function (): void {
    $data = rendererBucketsData(['s3' => [
        'source' => 'external',
        'bucket' => 'acme-first',
        'buckets' => ['public' => 'acme-open', 'private' => 'acme-closed'],
    ]]);

    expect($data)->toMatchArray([
        'first' => 'acme-first',
        'public' => 'acme-open',
        'private' => 'acme-closed',
    ]);
});

test('writes an empty emptyDir or podSelector back as an object, and an empty list as a list', function (): void {
    $digest = 'sha256:'.str_repeat('c', 64);
    $spec = makeRendererTestApp(<<<YAML
schema: 1
name: EmptyMaps
slug: emptymaps
version: 1.0.0
category: productivity
description: Empty maps
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
manifests:
  - file: manifests/app.yaml
YAML, ['manifests/app.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
spec:
  template:
    spec:
      containers:
        - name: app
          image: ${image:app}
          args: []
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
      volumes:
        - name: scratch
          emptyDir: {}
---
apiVersion: networking.k8s.io/v1
kind: NetworkPolicy
metadata:
  name: ${name}
spec:
  podSelector: {}
YAML]);

    $yaml = app(ManifestRenderer::class)->render($spec, new RenderContext(host: 'app.example.com', instance: 'app-example-com'))->yaml;

    expect($yaml)->toMatch('/emptyDir: \\{\\s*\\}/')
        ->and($yaml)->toMatch('/podSelector: \\{\\s*\\}/')
        ->and($yaml)->toContain('args: []')
        ->and($yaml)->not->toContain('emptyDir: []');
});

test('a host path can send its traffic to another Service port', function (): void {
    $digest = 'sha256:'.str_repeat('d', 64);
    $spec = makeRendererTestApp(<<<YAML
schema: 1
name: PathPorts
slug: pathports
version: 1.0.0
category: productivity
description: Path ports
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
hosts:
  - prefix: app
    port: 80
    paths:
      - /
      - { path: /ws/, port: 3001 }
manifests:
  - file: manifests/app.yaml
YAML, ['manifests/app.yaml' => <<<'YAML'
apiVersion: v1
kind: Service
metadata:
  name: ${name}
spec:
  ports:
    - port: 80
YAML]);

    $rendered = app(ManifestRenderer::class)->render($spec, new RenderContext(host: 'app.example.com', instance: 'app-example-com'));
    $ingress = array_values(array_filter($rendered->documents, fn (array $doc): bool => $doc['kind'] === 'Ingress'))[0];

    expect(array_map(fn (array $p): array => [$p['path'], $p['backend']['service']['port']['number']], $ingress['spec']['rules'][0]['http']['paths']))
        ->toBe([['/', 80], ['/ws/', 3001]]);
});

/** A package with one default setting, and two Deployments: one mounts the defaults, one doesn't. */
function rendererDefaultsChecksumApp(string $value): AppSpec
{
    $digest = 'sha256:'.str_repeat('f', 64);

    return makeRendererTestApp(<<<YAML
schema: 1
name: Defaults
slug: defaults
version: 1.0.0
category: productivity
description: Defaults checksum
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
env:
  TELEMETRY_OFF: "{$value}"
manifests:
  - file: manifests/app.yaml
YAML, ['manifests/app.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
spec:
  template:
    spec:
      containers:
        - name: app
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${defaults_configmap}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}-other
spec:
  template:
    spec:
      containers:
        - name: other
          image: ${image:app}
YAML]);
}

test('a pod that mounts the defaults carries their checksum, so changing a default restarts it', function (): void {
    $render = function (string $value): array {
        $docs = app(ManifestRenderer::class)->render(rendererDefaultsChecksumApp($value), new RenderContext(host: 'app.example.com', instance: 'app-example-com'))->documents;

        return array_values(array_filter($docs, fn (array $doc): bool => $doc['kind'] === 'Deployment'));
    };

    [$mounting, $other] = $render('true');
    [$changed] = $render('false');
    [$same] = $render('true');
    $key = ManifestRenderer::DEFAULTS_CHECKSUM_ANNOTATION;

    expect($mounting['spec']['template']['metadata']['annotations'][$key])->toBeString()->toHaveLength(64)
        ->and($changed['spec']['template']['metadata']['annotations'][$key])->not->toBe($mounting['spec']['template']['metadata']['annotations'][$key])
        ->and($same['spec']['template']['metadata']['annotations'][$key])->toBe($mounting['spec']['template']['metadata']['annotations'][$key])
        ->and($other['spec']['template']['metadata']['annotations'][$key] ?? null)->toBeNull();
});

function rendererOfficeHostApp(string $officeHost = "    subdomain: true\n    service: suite-office\n    when: inputs.office"): AppSpec
{
    $digest = 'sha256:'.str_repeat('e', 64);

    return makeRendererTestApp(<<<YAML
schema: 1
name: Suite
slug: suite
version: 1.0.0
category: productivity
description: Two web hosts
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
inputs:
  - key: office
    label: Office
    type: toggle
    default: false
components:
  - name: suite
  - name: suite-office
hosts:
  - prefix: drive
    port: 80
  - prefix: office
    port: 9980
{$officeHost}
manifests:
  - file: manifests/app.yaml
YAML, ['manifests/app.yaml' => <<<'YAML'
apiVersion: v1
kind: ConfigMap
metadata:
  name: ${name}-csp
data:
  frame-src: "https://${hosts.office}"
YAML]);
}

test('a subdomain host is named after the main host, served by its own component, and only given an Ingress while its condition holds', function (): void {
    $render = fn (bool $office): array => app(ManifestRenderer::class)->render(
        rendererOfficeHostApp(),
        new RenderContext(host: 'drive.example.com', instance: 'drive-example-com', inputs: ['office' => $office]),
    )->documents;

    $ingresses = fn (array $docs): array => array_values(array_filter($docs, fn (array $d): bool => $d['kind'] === 'Ingress'));
    $csp = fn (array $docs): array => array_values(array_filter($docs, fn (array $d): bool => $d['kind'] === 'ConfigMap' && $d['metadata']['name'] === 'suite-drive-example-com-csp'))[0];

    $off = $render(false);
    expect($ingresses($off))->toHaveCount(1)
        ->and($csp($off)['data']['frame-src'])->toBe('https://office.drive.example.com');

    $on = $ingresses($render(true));
    expect($on)->toHaveCount(2);
    $office = $on[1];
    expect($office['metadata']['name'])->toBe('suite-drive-example-com-office')
        ->and($office['spec']['rules'][0]['host'])->toBe('office.drive.example.com')
        ->and($office['spec']['tls'][0]['hosts'])->toBe(['office.drive.example.com'])
        ->and($office['spec']['rules'][0]['http']['paths'][0]['backend']['service'])->toBe(['name' => 'suite-office-drive-example-com', 'port' => ['number' => 9980]])
        ->and($on[0]['spec']['rules'][0]['http']['paths'][0]['backend']['service']['name'])->toBe('suite-drive-example-com');
});

test('an address the package routes itself keeps its own Ingress, and the others still get one', function (): void {
    $digest = 'sha256:'.str_repeat('e', 64);
    $spec = makeRendererTestApp(<<<YAML
schema: 1
name: Talk
slug: talk
version: 1.0.0
category: productivity
description: Splits its main address over two Services
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
hosts:
  - prefix: talk
    port: 80
  - prefix: login
    port: 8080
    subdomain: true
    service: login
manifests:
  - file: manifests/app.yaml
YAML, ['manifests/app.yaml' => <<<'YAML'
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: ${name}
spec:
  rules:
    - host: ${host}
      http:
        paths:
          - path: /api
            pathType: Prefix
            backend: {service: {name: api, port: {number: 8008}}}
YAML]);

    $documents = app(ManifestRenderer::class)->render($spec, new RenderContext(host: 'talk.example.com', instance: 'talk-example-com'))->documents;
    $ingresses = array_values(array_filter($documents, fn (array $d): bool => $d['kind'] === 'Ingress'));

    expect($ingresses)->toHaveCount(2)
        ->and($ingresses[0]['spec']['rules'][0]['http']['paths'][0]['path'])->toBe('/api')
        ->and($ingresses[1]['spec']['rules'][0]['host'])->toBe('login.talk.example.com')
        ->and($ingresses[1]['spec']['rules'][0]['http']['paths'][0]['backend']['service']['port']['number'])->toBe(8080);
});

test('a host the caller names wins over the subdomain rule, and a host without it shares the main host', function (): void {
    $spec = rendererOfficeHostApp();
    expect($spec->hostNames('drive.example.com'))->toBe(['drive' => 'drive.example.com', 'office' => 'office.drive.example.com'])
        ->and($spec->hostNames('drive.example.com', ['office' => 'docs.example.com']))->toBe(['drive' => 'drive.example.com', 'office' => 'docs.example.com'])
        ->and($spec->reservedExtraHosts('drive.example.com'))->toBe(['office.drive.example.com'])
        ->and(rendererOfficeHostApp('')->reservedExtraHosts('drive.example.com'))->toBeEmpty();
});

/** A package whose first host lists its own Middleware, and whose second host lists none. */
function rendererHostMiddlewaresApp(): AppSpec
{
    $digest = 'sha256:'.str_repeat('e', 64);

    return makeRendererTestApp(<<<YAML
schema: 1
name: HostMw
slug: hostmw
version: 1.0.0
category: productivity
description: Host middlewares
images:
  app:
    repository: example/app
    tag: 1.0.0
    digest: {$digest}
hosts:
  - prefix: app
    port: 80
    middlewares:
      - \${name}-headers
  - prefix: api
    port: 80
manifests:
  - file: manifests/app.yaml
YAML, ['manifests/app.yaml' => <<<'YAML'
apiVersion: v1
kind: Service
metadata:
  name: ${name}
spec:
  ports:
    - port: 80
---
apiVersion: traefik.io/v1alpha1
kind: Middleware
metadata:
  name: ${name}-headers
spec:
  headers:
    customRequestHeaders:
      X-Example: "1"
YAML]);
}

test('a host\'s own middlewares follow the VPN-only one on its Ingress, by their rendered names', function (): void {
    $rendered = app(ManifestRenderer::class)->render(rendererHostMiddlewaresApp(), new RenderContext(
        host: 'app.example.com',
        instance: 'app-example-com',
        vpnOnly: true,
    ));
    $ingresses = array_values(array_filter($rendered->documents, fn (array $doc): bool => $doc['kind'] === 'Ingress'));
    $middlewares = array_map(fn (array $ingress): string => $ingress['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'] ?? '', $ingresses);

    expect($ingresses)->toHaveCount(2)
        ->and($middlewares[0])->toBe('larakube-hostmw-hostmw-vpn-only-app-example-com@kubernetescrd,larakube-hostmw-hostmw-app-example-com-headers@kubernetescrd')
        ->and($middlewares[1])->toBe('larakube-hostmw-hostmw-vpn-only-app-example-com@kubernetescrd');
});

test('a host\'s own middlewares are the only ones when the app is neither VPN-only nor behind SSO', function (): void {
    $rendered = app(ManifestRenderer::class)->render(rendererHostMiddlewaresApp(), new RenderContext(
        host: 'app.example.com',
        instance: 'app-example-com',
    ));
    $ingresses = array_values(array_filter($rendered->documents, fn (array $doc): bool => $doc['kind'] === 'Ingress'));

    expect($ingresses[0]['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'])
        ->toBe('larakube-hostmw-hostmw-app-example-com-headers@kubernetescrd')
        ->and($ingresses[1]['metadata']['annotations'])->not->toHaveKey('traefik.ingress.kubernetes.io/router.middlewares');
});

test('a label or selector value over 63 characters is shortened the same way everywhere, and names are kept', function (): void {
    $spec = makeRendererTestApp(<<<'YAML'
schema: 1
name: Long Named App
slug: luchtech-laravel-rust-test
version: 1.0.0
category: devops
description: Long names
images:
  app:
    repository: example/app
    tag: 1.0.0
components:
  - name: luchtech-laravel-rust-test
manifests:
  - file: manifests/worker.yaml
YAML, ['manifests/worker.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: luchtech-laravel-rust-test-worker-${instance}
  labels:
    app: luchtech-laravel-rust-test-worker-${instance}
spec:
  selector:
    matchLabels:
      app: luchtech-laravel-rust-test-worker-${instance}
  template:
    metadata:
      labels:
        app: luchtech-laravel-rust-test-worker-${instance}
    spec:
      containers:
        - name: worker
          image: example/app:1.0.0
---
apiVersion: v1
kind: Service
metadata:
  name: luchtech-laravel-rust-test-worker-${instance}
spec:
  selector:
    app: luchtech-laravel-rust-test-worker-${instance}
  ports:
    - port: 80
YAML]);

    $rendered = (new ManifestRenderer)->render($spec, new RenderContext(instance: 'laravel-rust-test-luchtech-dev', host: 'laravel-rust-test.luchtech.dev'));
    [$deployment, $service] = $rendered->documents;
    $long = 'luchtech-laravel-rust-test-worker-laravel-rust-test-luchtech-dev';
    $short = ManifestRenderer::fitLabelValue($long);

    expect(strlen($short))->toBeLessThanOrEqual(63)
        ->and($short)->not->toBe(ManifestRenderer::fitLabelValue($long.'x'))
        ->and($deployment['metadata']['name'])->toBe($long)
        ->and($deployment['metadata']['labels']['app'])->toBe($short)
        ->and($deployment['spec']['selector']['matchLabels']['app'])->toBe($short)
        ->and($deployment['spec']['template']['metadata']['labels']['app'])->toBe($short)
        ->and($service['spec']['selector']['app'])->toBe($short)
        ->and(ManifestRenderer::fitLabelValue('short-enough'))->toBe('short-enough');
});

test('a pod that reads a Commons login Secret rolls when that login changes, and other pods do not', function (): void {
    $spec = makeRendererTestApp(<<<'YAML'
schema: 1
name: Shop
slug: shop
version: 1.0.0
category: devops
description: Logins
images:
  app:
    repository: example/shop
    tag: 1.0.0
components:
  - name: shop
manifests:
  - file: manifests/app.yaml
YAML, ['manifests/app.yaml' => <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: shop-web
spec:
  selector:
    matchLabels:
      app: shop-web
  template:
    metadata:
      labels:
        app: shop-web
    spec:
      containers:
        - name: web
          image: example/shop:1.0.0
          envFrom:
            - secretRef:
                name: shop-redis
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: shop-static
spec:
  selector:
    matchLabels:
      app: shop-static
  template:
    metadata:
      labels:
        app: shop-static
    spec:
      containers:
        - name: static
          image: example/shop:1.0.0
YAML]);

    $render = fn (string $checksum): array => (new ManifestRenderer)->render($spec, new RenderContext(host: 'shop.example.com', instance: 'shop-example-com', secretChecksums: ['shop-redis' => $checksum, 'other-secret' => 'x']))->documents;
    $annotation = fn (array $doc): ?string => $doc['spec']['template']['metadata']['annotations'][ManifestRenderer::SECRETS_CHECKSUM_ANNOTATION] ?? null;

    [$web, $static] = $render('first');
    [$webAfter] = $render('second');

    expect($annotation($web))->not->toBeNull()
        ->and($annotation($webAfter))->not->toBe($annotation($web))
        ->and($annotation($static))->toBeNull();
});
