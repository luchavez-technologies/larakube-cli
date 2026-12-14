<?php

use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Commands\Dns\DnsInitCommand;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;

/** Load a declarative package from the sibling cloud repository. */
function packageFromCloud(string $slug): AppSpec
{
    $path = base_path("../cloud/database/data/apps/{$slug}");
    if (! is_dir($path)) {
        test()->markTestSkipped("Sibling cloud repository not present at {$path}.");
    }

    $spec = AppSpec::fromDirectory($path);
    $validation = (new AppSchema)->validate($spec, requireDigests: true);
    expect($validation->errors)->toBeEmpty("Schema validation failed for {$slug}: ".implode('; ', $validation->errors));

    return $spec;
}

/** Find the first document in rendered YAML by kind and optional metadata.name. */
function findDoc(array $docs, string $kind, ?string $name = null): ?array
{
    foreach ($docs as $doc) {
        if (($doc['kind'] ?? null) !== $kind) {
            continue;
        }
        if ($name !== null && ($doc['metadata']['name'] ?? null) !== $name) {
            continue;
        }

        return $doc;
    }

    return null;
}

test('LiveKit package validates and renders VPS hostPort vs managed LoadBalancer Services', function (): void {
    $spec = packageFromCloud('livekit');
    $renderer = new ManifestRenderer;

    $vps = $renderer->render($spec, new RenderContext(
        host: 'meet.example.com',
        instance: 'meet',
        clusterType: 'vps',
        cloudProvider: 'do',
    ));

    $livekitDeploy = findDoc($vps->documents, 'Deployment', 'livekit-meet');
    expect($livekitDeploy)->not->toBeNull();
    $containerPorts = $livekitDeploy['spec']['template']['spec']['containers'][0]['ports'];
    expect($containerPorts)->toContain(['name' => 'rtc-tcp', 'containerPort' => 7881, 'protocol' => 'TCP', 'hostPort' => 7881])
        ->and($containerPorts)->toContain(['name' => 'rtc-udp', 'containerPort' => 7882, 'protocol' => 'UDP', 'hostPort' => 7882]);

    $vpsPortSvc = findDoc($vps->documents, 'Service', 'livekit-ports-meet');
    expect($vpsPortSvc['spec']['type'] ?? null)->toBe('ClusterIP')
        ->and(findDoc($vps->documents, 'Ingress', 'livekit-meet'))->not->toBeNull()
        ->and(findDoc($vps->documents, 'Ingress', 'livekit-meet-jwt')['spec']['rules'][0]['host'] ?? null)->toBe('jwt.meet.example.com');

    $eks = $renderer->render($spec, new RenderContext(
        host: 'meet.example.com',
        instance: 'meet',
        clusterType: 'managed',
        cloudProvider: 'aws',
    ));
    $eksPortSvc = findDoc($eks->documents, 'Service', 'livekit-ports-meet');
    expect($eksPortSvc['spec']['type'] ?? null)->toBe('LoadBalancer')
        ->and($eksPortSvc['metadata']['annotations']['service.beta.kubernetes.io/aws-load-balancer-type'] ?? null)->toBe('nlb')
        ->and(findDoc($eks->documents, 'Deployment', 'livekit-meet')['spec']['template']['spec']['containers'][0]['ports'][1]['hostPort'] ?? null)->toBeNull();

    $gke = $renderer->render($spec, new RenderContext(
        host: 'meet.example.com',
        instance: 'meet',
        clusterType: 'managed',
        cloudProvider: 'gcp',
    ));
    expect(findDoc($gke->documents, 'Service', 'livekit-ports-meet')['spec']['loadBalancerClass'] ?? null)
        ->toBe('networking.gke.io/l4-regional-external');

    $doks = $renderer->render($spec, new RenderContext(
        host: 'meet.example.com',
        instance: 'meet',
        clusterType: 'managed',
        cloudProvider: 'do',
    ));
    expect(findDoc($doks->documents, 'Service', 'livekit-ports-meet')['metadata']['annotations']['service.beta.kubernetes.io/do-loadbalancer-healthcheck-protocol'] ?? null)
        ->toBe('tcp');
});

test('Grafana package renders full stack, no_logs/no_traces toggles, readOnly hostPaths, and db options', function (): void {
    $spec = packageFromCloud('grafana');
    $renderer = new ManifestRenderer;

    $full = $renderer->render($spec, new RenderContext(
        host: 'grafana.example.com',
        instance: 'monitor',
        inputs: ['db' => 'postgres', 'no_logs' => false, 'no_traces' => false],
    ));

    $promtail = findDoc($full->documents, 'DaemonSet', 'promtail-monitor');
    expect($promtail)->not->toBeNull()
        ->and(findDoc($full->documents, 'Deployment', 'loki-monitor'))->not->toBeNull()
        ->and(findDoc($full->documents, 'Deployment', 'tempo-monitor'))->not->toBeNull()
        ->and(findDoc($full->documents, 'Deployment', 'prometheus-monitor'))->not->toBeNull()
        ->and(findDoc($full->documents, 'Deployment', 'kube-state-metrics-monitor'))->not->toBeNull()
        ->and(findDoc($full->documents, 'ConfigMap', 'grafana-monitor-datasources')['data'] ?? [])
        ->toHaveKeys(['prometheus.yaml', 'loki.yaml', 'tempo.yaml']);

    foreach ($promtail['spec']['template']['spec']['containers'][0]['volumeMounts'] as $mount) {
        if (in_array($mount['name'], ['pods', 'containers'], true)) {
            expect($mount['readOnly'] ?? false)->toBeTrue();
        }
    }

    $trimmed = $renderer->render($spec, new RenderContext(
        host: 'grafana.example.com',
        instance: 'monitor',
        inputs: ['db' => 'sqlite', 'no_logs' => true, 'no_traces' => true],
    ));

    expect(findDoc($trimmed->documents, 'DaemonSet', 'promtail-monitor'))->toBeNull()
        ->and(findDoc($trimmed->documents, 'Deployment', 'loki-monitor'))->toBeNull()
        ->and(findDoc($trimmed->documents, 'Deployment', 'tempo-monitor'))->toBeNull()
        ->and(findDoc($trimmed->documents, 'PersistentVolumeClaim', 'grafana-storage-monitor'))->not->toBeNull()
        ->and(findDoc($trimmed->documents, 'ConfigMap', 'grafana-monitor-datasources')['data'] ?? [])
        ->toHaveKeys(['prometheus.yaml'])
        ->not->toHaveKeys(['loki.yaml', 'tempo.yaml']);
});

test('Matrix package renders VPS TURN port range and custom Ingress and refuses managed clusters', function (): void {
    $spec = packageFromCloud('matrix');
    $renderer = new ManifestRenderer;

    $vps = $renderer->render($spec, new RenderContext(
        host: 'chat.example.com',
        instance: 'chat',
        clusterType: 'vps',
        cloudProvider: 'do',
        inputs: ['meet_host' => 'meet.example.com'],
    ));

    $coturn = findDoc($vps->documents, 'Deployment', 'coturn-chat');
    expect($coturn)->not->toBeNull();
    $coturnPorts = $coturn['spec']['template']['spec']['containers'][0]['ports'];
    expect($coturnPorts)->toHaveCount(22)
        ->and($coturnPorts[0])->toBe(['name' => 'turn-udp', 'containerPort' => 3478, 'protocol' => 'UDP', 'hostPort' => 3478])
        ->and($coturnPorts[2])->toBe(['name' => 'relay-49160', 'containerPort' => 49160, 'protocol' => 'UDP', 'hostPort' => 49160]);

    $ingress = findDoc($vps->documents, 'Ingress', 'synapse-chat');
    expect($ingress)->not->toBeNull();
    $synapseDeploy = findDoc($vps->documents, 'Deployment', 'synapse-chat');
    $initEnvFrom = array_column($synapseDeploy['spec']['template']['spec']['initContainers'][0]['envFrom'] ?? [], 'secretRef');
    $initScript = $synapseDeploy['spec']['template']['spec']['initContainers'][0]['command'][2] ?? '';
    expect($initEnvFrom)->toContain(['name' => 'synapse-meet-chat', 'optional' => true])
        ->and($initScript)->toContain('MEET_JWT_URL');

    $paths = array_column($ingress['spec']['rules'][0]['http']['paths'], 'path');
    expect($paths)->toBe(['/_matrix', '/_synapse', '/.well-known/matrix', '/'])
        ->and(fn () => $renderer->render($spec, new RenderContext(
            host: 'chat.example.com',
            instance: 'chat',
            clusterType: 'managed',
            cloudProvider: 'aws',
        )))->toThrow(InvalidArgumentException::class, 'requires a VPS server');
});

test('Stalwart package renders mail ports with externalTrafficPolicy Local and JMAP setup Job', function (): void {
    $spec = packageFromCloud('stalwart');
    $renderer = new ManifestRenderer;

    $managed = $renderer->render($spec, new RenderContext(
        host: 'mail.example.com',
        instance: 'mail',
        clusterType: 'managed',
        cloudProvider: 'aws',
    ));

    $mailPortSvc = findDoc($managed->documents, 'Service', 'stalwart-ports-mail');
    expect($mailPortSvc['spec']['type'] ?? null)->toBe('LoadBalancer')
        ->and($mailPortSvc['spec']['externalTrafficPolicy'] ?? null)->toBe('Local')
        ->and(array_column($mailPortSvc['spec']['ports'], 'port'))->toBe([25, 587, 465, 993, 4190]);

    $setupJob = findDoc($managed->documents, 'Job', 'stalwart-setup-mail');
    $setupConfig = findDoc($managed->documents, 'ConfigMap', 'stalwart-setup-mail');
    expect($setupJob)->not->toBeNull()
        ->and($setupConfig)->not->toBeNull();

    $steps = json_decode((string) $setupConfig['data']['steps.json'], true);
    expect(array_column($steps, 'name'))->toBe(['trust-reverse-proxy', 'enable-permissive-cors'])
        ->and($steps[0]['skip_when']['json_path'])->toBe('methodResponses.0.1.list.0.useXForwarded');
});

test('NetBird package renders Postgres and SQLite variants, h2c Services, and gRPC/OAuth Ingress', function (): void {
    $spec = packageFromCloud('netbird');
    $renderer = new ManifestRenderer;

    $postgres = $renderer->render($spec, new RenderContext(
        host: 'vpn.example.com',
        instance: 'vpn',
        inputs: ['db' => 'postgres', 'sso_domain' => 'example.com'],
    ));

    $mgmtEnv = $postgres->documents ? findDoc($postgres->documents, 'Deployment', 'netbird-vpn')['spec']['template']['spec']['containers'][0]['env'] : [];
    expect(array_column($mgmtEnv, 'name'))->toContain('NETBIRD_STORE_ENGINE', 'NB_STORE_ENGINE_POSTGRES_DSN', 'NB_SETUP_PAT_ENABLED')
        ->and(findDoc($postgres->documents, 'Service', 'netbird-vpn')['metadata']['annotations']['traefik.ingress.kubernetes.io/service.serversscheme'] ?? null)->toBe('h2c')
        ->and(findDoc($postgres->documents, 'Service', 'signal-vpn')['metadata']['annotations']['traefik.ingress.kubernetes.io/service.serversscheme'] ?? null)->toBe('h2c');

    $ingress = findDoc($postgres->documents, 'Ingress', 'netbird-vpn');
    $paths = array_column($ingress['spec']['rules'][0]['http']['paths'], 'path');
    expect($paths)->toContain('/signalexchange.SignalExchange/', '/relay', '/management.ManagementService/', '/oauth2', '/');

    $sqlite = $renderer->render($spec, new RenderContext(
        host: 'vpn.example.com',
        instance: 'vpn',
        inputs: ['db' => 'sqlite'],
    ));
    $sqliteEnv = findDoc($sqlite->documents, 'Deployment', 'netbird-vpn')['spec']['template']['spec']['containers'][0]['env'];
    expect(array_column($sqliteEnv, 'name'))->not->toContain('NETBIRD_STORE_ENGINE');
});

test('ExternalDNS package validates as a critical platform package and renders Cloudflare, Route53, and Google Cloud DNS', function (): void {
    $spec = packageFromCloud('external-dns');
    expect($spec->isPlatformPackage())->toBeTrue()
        ->and($spec->provides('dns'))->not->toBeNull()
        ->and($spec->hosts)->toBeEmpty();

    $renderer = new ManifestRenderer;
    $regex = DnsInitCommand::domainFilterRegex(['ourfridays.com', 'larakube.app']);
    expect($regex)->toBe('^(?:.*\.)?(?:ourfridays\.com|larakube\.app)$');

    $cf = $renderer->render($spec, new RenderContext(
        host: '',
        instance: 'shared',
        inputs: [
            'provider' => 'cloudflare',
            'provider_label' => 'cloudflare',
            'zones' => 'ourfridays.com,larakube.app',
            'domain_filter_regex' => $regex,
            'owner_id' => 'larakube-abc12345-shared',
            'credential_secret' => 'cloudflare-token-shared',
        ],
    ));

    $cfDeploy = findDoc($cf->documents, 'Deployment', 'external-dns-shared');
    expect($cfDeploy)->not->toBeNull()
        ->and($cfDeploy['spec']['selector']['matchLabels']['app'] ?? null)->toBe('external-dns-shared')
        ->and($cfDeploy['metadata']['annotations']['luchtech.dev/dns-domain'] ?? null)->toBe('ourfridays.com,larakube.app')
        ->and($cfDeploy['metadata']['annotations']['luchtech.dev/dns-owner-id'] ?? null)->toBe('larakube-abc12345-shared')
        ->and($cfDeploy['metadata']['annotations']['luchtech.dev/dns-provider'] ?? null)->toBe('cloudflare')
        ->and(findDoc($cf->documents, 'ServiceAccount', 'external-dns-shared'))->not->toBeNull()
        ->and(findDoc($cf->documents, 'ClusterRole', 'external-dns'))->not->toBeNull()
        ->and(findDoc($cf->documents, 'ClusterRoleBinding', 'external-dns-shared')['roleRef']['name'] ?? null)->toBe('external-dns');

    $cfContainer = $cfDeploy['spec']['template']['spec']['containers'][0];
    expect($cfContainer['args'])->toContain('--provider=cloudflare', "--regex-domain-filter={$regex}", '--txt-owner-id=larakube-abc12345-shared')
        ->and($cfContainer['envFrom'])->toHaveCount(2)
        ->and(array_column($cfContainer['env'], 'name'))->toContain('CF_API_TOKEN');

    $aws = $renderer->render($spec, new RenderContext(
        host: '',
        instance: 'example-com',
        inputs: [
            'provider' => 'aws',
            'provider_label' => 'route53',
            'zones' => 'example.com',
            'domain_filter_regex' => DnsInitCommand::domainFilterRegex(['example.com']),
            'owner_id' => 'larakube-abc12345-example-com',
            'credential_secret' => 'route53-credential-example-com',
        ],
    ));
    $awsContainer = findDoc($aws->documents, 'Deployment', 'external-dns-example-com')['spec']['template']['spec']['containers'][0];
    expect(array_column($awsContainer['env'], 'name'))->toContain('AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION');

    $gcp = $renderer->render($spec, new RenderContext(
        host: '',
        instance: 'example-com',
        inputs: [
            'provider' => 'google',
            'provider_label' => 'google',
            'zones' => 'example.com',
            'domain_filter_regex' => DnsInitCommand::domainFilterRegex(['example.com']),
            'owner_id' => 'larakube-abc12345-example-com',
            'credential_secret' => 'google-dns-credential-example-com',
            'google_project' => 'my-gcp-project',
        ],
    ));
    $gcpDeploy = findDoc($gcp->documents, 'Deployment', 'external-dns-example-com');
    $gcpContainer = $gcpDeploy['spec']['template']['spec']['containers'][0];
    $gcpEnv = array_column($gcpContainer['env'], 'value', 'name');
    expect($gcpEnv['EXTERNAL_DNS_GOOGLE_PROJECT'] ?? null)->toBe('my-gcp-project')
        ->and($gcpEnv['GOOGLE_APPLICATION_CREDENTIALS'] ?? null)->toBe('/etc/google-cloud-dns/credentials.json')
        ->and(array_column($gcpContainer['volumeMounts'], 'mountPath'))->toContain('/etc/google-cloud-dns');
});
