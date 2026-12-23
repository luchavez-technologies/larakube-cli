<?php

use App\Commands\Cloud\CloudAppsInstallCommand;
use App\Data\GuestQuota;
use App\Enums\ClusterTool;
use App\Exceptions\MissingFlagException;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeToolRegistry;

function guestSpaceKubeconfig(TemporaryDirectory $directory): string
{
    $path = $directory->path('installer.kubeconfig');
    file_put_contents($path, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return $path;
}

/** @return array<string, mixed> */
function guestSpaceJsonOutput(BufferedOutput $output): array
{
    $lines = preg_split('/\R/', trim($output->fetch())) ?: [];

    return (array) json_decode((string) end($lines), true);
}

test('GuestSpace validates guest tokens and renders namespace, quota, limitrange, and networkpolicy manifests', function (): void {
    expect(fn () => GuestSpace::validateToken('ab'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => GuestSpace::validateToken('bad_token!'))->toThrow(InvalidArgumentException::class)
        ->and(GuestSpace::validateToken('  Team1234AB  '))->toBe('team1234ab')
        ->and(GuestSpace::namespace('team1234ab'))->toBe('larakube-guest-team1234ab');

    $manifests = GuestSpace::renderManifests(
        'team1234ab',
        new GuestQuota(memory: '2Gi', cpu: '1500m', storage: '8Gi', pods: 12),
    );

    expect($manifests)
        ->toContain('kind: Namespace')
        ->toContain('name: larakube-guest-team1234ab')
        ->toContain('pod-security.kubernetes.io/enforce: baseline')
        ->toContain('pod-security.kubernetes.io/warn: restricted')
        ->toContain('larakube.app/guest: "team1234ab"')
        ->toContain('kind: ResourceQuota')
        ->toContain('name: guest-quota')
        ->toContain('requests.memory: "2Gi"')
        ->toContain('limits.memory: "4Gi"')
        ->toContain('requests.cpu: "1500m"')
        ->toContain('limits.cpu: "3000m"')
        ->toContain('requests.storage: "8Gi"')
        ->toContain('pods: "12"')
        ->toContain('kind: LimitRange')
        ->toContain('name: guest-defaults')
        ->toContain('kind: NetworkPolicy')
        ->toContain('name: guest-isolation')
        ->toContain('kubernetes.io/metadata.name: traefik')
        ->toContain('kubernetes.io/metadata.name: kube-system')
        ->toContain('app.kubernetes.io/name: traefik')
        ->toContain('endPort: 24')
        ->toContain('port: 26')
        ->toContain('endPort: 464')
        ->toContain('port: 466')
        ->toContain('endPort: 586')
        ->toContain('port: 588')
        ->not->toContain('port: 25')
        ->not->toContain('port: 465')
        ->not->toContain('port: 587')
        ->toContain('kubernetes.io/metadata.name: larakube-plex')
        ->toContain('port: 5432')
        ->toContain('port: 3306')
        ->toContain('port: 6379')
        ->toContain('port: 8333')
        ->toContain('169.254.0.0/16');
});

test('GuestSpace::ensure is idempotent and applies PSA/guest labels out-of-band so tool init apply never strips them', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*' => Process::result(output: "namespace/larakube-guest-alpha99 configured\n"),
    ]);

    $space = app(GuestSpace::class);
    $cluster = Kubectl::forContext('larakube-cloud-installer');

    expect($space->ensure($cluster, 'alpha99', new GuestQuota))->toBeTrue()
        ->and($space->ensure($cluster, 'alpha99', new GuestQuota))->toBeTrue();

    Process::assertRanTimes(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'apply'), 2);
    Process::assertRanTimes(function ($process): bool {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'label namespace larakube-guest-alpha99 --overwrite')
            && str_contains($command, 'pod-security.kubernetes.io/enforce=baseline')
            && str_contains($command, 'pod-security.kubernetes.io/warn=restricted')
            && str_contains($command, 'larakube.app/guest=alpha99')
            && str_contains($command, 'app.kubernetes.io/managed-by=larakube');
    }, 2);
});

test('GuestSpace::runAs scopes ClusterTool namespaces and prevents deleting shared namespaces without mutating owner scope', function (): void {
    expect(ClusterTool::ZITADEL->namespace())->toBe('larakube-sso')
        ->and(ClusterTool::OPENBAO->namespace())->toBe('larakube-secrets')
        ->and(ClusterTool::ZITADEL->removesNamespace())->toBeTrue()
        ->and(ClusterTool::OPENBAO->removesNamespace())->toBeTrue();

    GuestSpace::runAs('team99aa', function (): void {
        expect(GuestSpace::activeToken())->toBe('team99aa')
            ->and(ClusterTool::ZITADEL->namespace())->toBe('larakube-guest-team99aa')
            ->and(ClusterTool::OPENBAO->namespace())->toBe('larakube-guest-team99aa')
            ->and(ClusterTool::OPENBAO->removesNamespace())->toBeFalse();
    });

    expect(GuestSpace::activeToken())->toBeNull()
        ->and(ClusterTool::ZITADEL->namespace())->toBe('larakube-sso')
        ->and(ClusterTool::OPENBAO->namespace())->toBe('larakube-secrets')
        ->and(ClusterTool::OPENBAO->removesNamespace())->toBeTrue();
});

test('isolated shared-server apps render dynamic guest namespaces instead of hardcoded larakube-shared', function (string $toolName, string $view): void {
    $tool = ClusterTool::from($toolName);

    GuestSpace::runAs('demo55zz', function () use ($tool, $view): void {
        $ns = $tool->namespace();
        expect($ns)->toBe('larakube-guest-demo55zz');

        $rendered = view($view, [
            'namespace' => $ns,
            'domain' => 'app.demo.test',
            'host' => 'app.demo.test',
            'instance' => 'app-demo-test',
            'adminToken' => 'test-admin-token',
            'plexNamespace' => 'larakube-plex',
            'allowRegistration' => false,
            'dbName' => 'sendrec_app_demo_test',
            's3Endpoint' => 'http://seaweedfs.larakube-plex.svc.cluster.local:8333',
            's3PublicEndpoint' => 'https://s3.demo.test',
            'ssoWired' => false,
            's3AccessKey' => 'access',
            's3SecretKey' => 'secret',
            's3Bucket' => 'sendrec-app-demo-test',
            'smtpSecret' => 'sendrec-smtp-app-demo-test',
            'isLocal' => false,
            'proxied' => false,
            'vpnOnly' => false,
            'volumeSize' => fn (string $volume, string $default): string => $default,
            'image' => 'example/app:latest',
            'storageClass' => 'local-path',
            'secretName' => 'app-secret',
            'serviceName' => 'app-svc',
            'deploymentName' => 'app-dep',
            'pvcName' => 'app-pvc',
            'ingressName' => 'app-ing',
            'tls' => false,
            'adminEmail' => 'admin@demo.test',
            'dbConfig' => ['type' => 'sqlite', 'host' => '', 'port' => 5432, 'database' => '', 'username' => '', 'password' => '', 'prefix' => ''],
            'encryptionKey' => 'test-key',
            'password' => 'secret-pass',
            'ssoConfig' => null,
            'smtpConfig' => null,
        ])->render();

        expect($rendered)
            ->toContain("namespace: {$ns}")
            ->not->toContain('namespace: larakube-shared');
    });
})->with([
    'openbao' => ['openbao', 'k8s.openbao.openbao'],
]);

test('ToolRegistry tracks guest metadata and unregisters all entries for a departed guest', function (): void {
    $registry = FakeToolRegistry::install([
        [
            'tool' => 'zitadel',
            'host' => 'pb-owner.example.com',
            'namespace' => 'larakube-sso',
            'storage' => 'sqlite',
            'installed_at' => '2026-12-01T00:00:00Z',
        ],
        [
            'tool' => 'zitadel',
            'host' => 'pb-guest.example.com',
            'namespace' => 'larakube-guest-guest01',
            'guest' => 'guest01',
            'storage' => 'sqlite',
            'installed_at' => '2026-12-02T00:00:00Z',
        ],
        [
            'tool' => 'external-dns',
            'host' => 'dns-guest.example.com',
            'namespace' => 'larakube-guest-guest01',
            'guest' => 'guest01',
            'storage' => 'sqlite',
            'installed_at' => '2026-12-02T00:00:00Z',
        ],
        [
            'tool' => 'stalwart',
            'host' => 'other-guest.example.com',
            'namespace' => 'larakube-guest-guest02',
            'guest' => 'guest02',
            'storage' => 'postgres',
            'installed_at' => '2026-12-02T00:00:00Z',
        ],
    ]);

    expect(array_column($registry->entriesForGuest('guest01'), 'tool'))->toBe(['zitadel', 'external-dns'])
        ->and($registry->unregisterGuest('guest01'))->toBeTrue()
        ->and($registry->entriesForGuest('guest01'))->toBeEmpty()
        ->and(array_column($registry->rows(), 'host'))->toBe(['pb-owner.example.com', 'other-guest.example.com']);
});

test('CloudAppsInstallCommand forwards guest and quota flags and rejects platform tools in guest mode', function (string $platformTool): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    $output = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:install', [
        'app' => $platformTool,
        '--domain' => "{$platformTool}.example.com",
        '--guest' => 'team0001',
        '--kubeconfig' => guestSpaceKubeconfig($directory),
        '--json' => true,
    ], $output);

    $result = guestSpaceJsonOutput($output);

    expect($exit)->toBe(1)
        ->and($result['success'])->toBeFalse()
        ->and((string) $result['error'])->toContain('cannot be installed in a guest namespace');
})->with(['plex', 'openbao', 'zitadel', 'netbird']);

test('CloudAppsInstallCommand maps guest and quota flags onto delegated data-app install arguments', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());
    $command->setInput(new ArrayInput([
        'app' => 'stalwart',
        '--domain' => 'mail.guest.example.com',
        '--guest' => 'team0001',
    ], $command->getDefinition()));

    $arguments = (fn (): array => $this->dataInstallArguments('stalwart', 'larakube-cloud-installer', 'team0001'))->call($command);

    expect($arguments)->toMatchArray([
        'environment' => 'production',
        '--app' => 'stalwart',
        '--domain' => 'mail.guest.example.com',
        '--guest' => 'team0001',
    ]);
});

test('cloud:apps:pause, cloud:apps:resume, and cloud:apps:remove target the guest namespace when --guest is passed', function (): void {
    $directory = TemporaryDirectory::make();
    $kubeconfig = guestSpaceKubeconfig($directory);
    FakeToolRegistry::install([
        [
            'tool' => 'stalwart',
            'host' => 'pb-guest.example.com',
            'namespace' => 'larakube-guest-team44',
            'guest' => 'team44',
            'storage' => 'sqlite',
            'installed_at' => '2026-12-01T00:00:00Z',
        ],
    ]);

    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*scale*' => Process::result(output: "deployment.apps/stalwart-pb-guest-example-com scaled\n"),
        '*wait*' => Process::result(output: "condition met\n"),
        '*delete*' => Process::result(output: "deleted\n"),
        '*get*' => Process::result(output: '[]'),
    ]);

    $pauseOut = new BufferedOutput;
    expect(Artisan::call('cloud:apps:pause', [
        '--domain' => 'pb-guest.example.com',
        '--guest' => 'team44',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ], $pauseOut))->toBe(0);

    $resumeOut = new BufferedOutput;
    expect(Artisan::call('cloud:apps:resume', [
        '--domain' => 'pb-guest.example.com',
        '--guest' => 'team44',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ], $resumeOut))->toBe(0);

    Process::assertRan(fn ($p): bool => str_contains(is_array($p->command) ? implode(' ', $p->command) : (string) $p->command, 'scale')
        && str_contains(is_array($p->command) ? implode(' ', $p->command) : (string) $p->command, 'larakube-guest-team44'));

    $removeOut = new BufferedOutput;
    $removeExit = Artisan::call('cloud:apps:remove', [
        'app' => 'stalwart',
        '--domain' => 'pb-guest.example.com',
        '--guest' => 'team44',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ], $removeOut);
    $removeResult = guestSpaceJsonOutput($removeOut);

    expect($removeExit)->toBe(0)
        ->and($removeResult['success'])->toBeTrue()
        ->and($removeResult['namespace'])->toBe('larakube-guest-team44');
});

test('guest:remove requires --force when non-interactive and deletes the guest namespace when forced', function (): void {
    FakeToolRegistry::install([
        [
            'tool' => 'stalwart',
            'host' => 'pb-owner.example.com',
            'namespace' => 'larakube-shared',
            'storage' => 'sqlite',
            'installed_at' => '2026-12-01T00:00:00Z',
        ],
        [
            'tool' => 'stalwart',
            'host' => 'notes-guest.example.com',
            'namespace' => 'larakube-guest-departed1',
            'guest' => 'departed1',
            'storage' => 'sqlite',
            'installed_at' => '2026-12-02T00:00:00Z',
        ],
    ]);

    expect(fn () => Artisan::call('guest:remove', [
        'token' => 'departed1',
        '--environment' => 'production',
        '--context' => 'larakube-cloud-installer',
        '--no-interaction' => true,
    ]))->toThrow(MissingFlagException::class);

    Process::preventStrayProcesses();
    Process::fake([
        '*delete*' => Process::result(output: "namespace \"larakube-guest-departed1\" deleted\n"),
        '*get*' => Process::result(output: '{}'),
        '*' => Process::result(output: ''),
    ]);

    $out = new BufferedOutput;
    $exit = Artisan::call('guest:remove', [
        'token' => 'departed1',
        '--environment' => 'production',
        '--context' => 'larakube-cloud-installer',
        '--force' => true,
        '--json' => true,
    ], $out);

    $result = guestSpaceJsonOutput($out);
    $registry = ToolRegistry::on(Kubectl::forContext('larakube-cloud-installer'));

    expect($exit)->toBe(0)
        ->and($result['success'])->toBeTrue()
        ->and($result['namespace'])->toBe('larakube-guest-departed1')
        ->and($registry->entriesForGuest('departed1'))->toBeEmpty()
        ->and(array_column($registry->rows(), 'host'))->toBe(['pb-owner.example.com']);

    Process::assertRan(fn ($p): bool => str_contains(is_array($p->command) ? implode(' ', $p->command) : (string) $p->command, 'delete namespace larakube-guest-departed1'));
});

test('guest:show and cloud:guest:show report live ResourceQuota usage as JSON', function (): void {
    $quotaJson = json_encode([
        'apiVersion' => 'v1',
        'kind' => 'ResourceQuota',
        'status' => [
            'used' => ['requests.memory' => '256Mi', 'requests.cpu' => '150m', 'pods' => '2'],
            'hard' => ['requests.memory' => '1Gi', 'requests.cpu' => '1', 'pods' => '20'],
        ],
    ], JSON_THROW_ON_ERROR);

    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*resourcequota*' => Process::result(output: $quotaJson),
    ]);

    $showOut = new BufferedOutput;
    expect(Artisan::call('guest:show', [
        'token' => 'alpha01',
        '--environment' => 'production',
        '--context' => 'larakube-cloud-installer',
        '--json' => true,
    ], $showOut))->toBe(0)
        ->and(guestSpaceJsonOutput($showOut))->toMatchArray([
            'exists' => true,
            'token' => 'alpha01',
            'namespace' => 'larakube-guest-alpha01',
            'used' => ['requests.memory' => '256Mi', 'requests.cpu' => '150m', 'pods' => '2'],
            'hard' => ['requests.memory' => '1Gi', 'requests.cpu' => '1', 'pods' => '20'],
        ]);

    $directory = TemporaryDirectory::make();
    $cloudOut = new BufferedOutput;
    expect(Artisan::call('cloud:guest:show', [
        'token' => 'alpha01',
        '--kubeconfig' => guestSpaceKubeconfig($directory),
        '--json' => true,
    ], $cloudOut))->toBe(0);

    $cloudResult = guestSpaceJsonOutput($cloudOut);

    expect($cloudResult)->toMatchArray([
        'success' => true,
        'token' => 'alpha01',
        'namespace' => 'larakube-guest-alpha01',
    ])->and($cloudResult['usage']['used']['pods'])->toBe('2');
});

test('cloud:guest:remove deletes the guest namespace with a short-lived kubeconfig', function (): void {
    $directory = TemporaryDirectory::make();
    FakeToolRegistry::install([
        [
            'tool' => 'stalwart',
            'host' => 'pb.example.com',
            'namespace' => 'larakube-guest-team88',
            'guest' => 'team88',
            'storage' => 'sqlite',
            'installed_at' => '2026-12-01T00:00:00Z',
        ],
    ]);

    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*delete*' => Process::result(output: "namespace \"larakube-guest-team88\" deleted\n"),
        '*get*' => Process::result(output: '{}'),
        '*' => Process::result(output: ''),
    ]);

    $out = new BufferedOutput;
    $exit = Artisan::call('cloud:guest:remove', [
        'token' => 'team88',
        '--kubeconfig' => guestSpaceKubeconfig($directory),
        '--json' => true,
    ], $out);

    $result = guestSpaceJsonOutput($out);

    expect($exit)->toBe(0)
        ->and($result['success'])->toBeTrue()
        ->and($result['token'])->toBe('team88')
        ->and($result['namespace'])->toBe('larakube-guest-team88');
});

test('a rented space gives its backup room the server owner provides, outside the renter quota', function (): void {
    $docs = collect(preg_split('/^---$/m', GuestSpace::renderManifests('team1234ab', new GuestQuota(memory: '1Gi', cpu: '1', storage: '5Gi', pods: 6))))
        ->map(fn (string $doc) => Symfony\Component\Yaml\Yaml::parse(trim($doc)))
        ->filter()
        ->keyBy(fn (array $doc) => $doc['kind'].'/'.$doc['metadata']['name']);

    expect($docs['PriorityClass/larakube-backup'])->toMatchArray(['value' => 0, 'preemptionPolicy' => 'Never', 'globalDefault' => false]);

    // The renter's own apps: everything except backup pods.
    $apps = $docs['ResourceQuota/guest-quota']['spec'];
    expect($apps['scopeSelector']['matchExpressions'][0])->toBe(['scopeName' => 'PriorityClass', 'operator' => 'NotIn', 'values' => ['larakube-backup']])
        ->and($apps['hard'])->toHaveKeys(['requests.cpu', 'limits.memory', 'pods'])
        ->and($apps['hard'])->not->toHaveKey('requests.storage');

    // Disk can't be counted by a scoped quota, so it keeps its own.
    expect($docs['ResourceQuota/guest-storage']['spec']['hard'])->toBe(['requests.storage' => '5Gi', 'persistentvolumeclaims' => '10']);

    // Backup pods only, and small: the class buys no extra room for anything else.
    $backup = $docs['ResourceQuota/guest-backup']['spec'];
    expect($backup['scopeSelector']['matchExpressions'][0])->toBe(['scopeName' => 'PriorityClass', 'operator' => 'In', 'values' => ['larakube-backup']])
        ->and($backup['hard'])->toBe(['pods' => '2', 'requests.cpu' => '100m', 'requests.memory' => '128Mi', 'limits.cpu' => '1', 'limits.memory' => '512Mi']);
});

test('a rented space usage includes its disk from the storage quota', function (): void {
    $quota = fn (array $used, array $hard) => Process::result(output: (string) json_encode(['kind' => 'ResourceQuota', 'status' => ['used' => $used, 'hard' => $hard]]));
    Process::fake([
        '*resourcequota guest-quota*' => $quota(['pods' => '1'], ['pods' => '6']),
        '*resourcequota guest-storage*' => $quota(['requests.storage' => '5Gi'], ['requests.storage' => '10Gi']),
    ]);

    $usage = app(GuestSpace::class)->usage(Kubectl::forContext('kiri'), 'team1234ab');

    expect($usage['used'])->toBe(['pods' => '1', 'requests.storage' => '5Gi'])
        ->and($usage['hard'])->toBe(['pods' => '6', 'requests.storage' => '10Gi']);
});
