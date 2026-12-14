<?php

use App\Data\ResourceRef;
use App\Exceptions\MissingFlagException;
use App\Http\Integrations\Cloudflare\Requests\ListZonesRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * ExternalDNS is one instance per GROUP — a stable name covering one or more
 * DNS zones that share a single credential, backed by the signed `external-dns`
 * Cloud package. The safety properties: `--regex-domain-filter` (matching only
 * the zones in the group; without it, `--policy=sync` deletes records in every
 * zone the token can see) and `--txt-owner-id` (ownership registry, one per group;
 * a shared value made two clusters delete each other's records).
 */
function dnsPackagePath(): string
{
    $path = base_path('../cloud/database/data/apps/external-dns');
    if (! is_dir($path)) {
        test()->markTestSkipped("Sibling cloud repository not present at {$path}.");
    }

    return $path;
}

function dnsFakes(string $clusterId = 'abc12345', array $overrides = []): array
{
    // Overrides must be merged BEFORE the '*' catch-all. Process::fake matches
    // patterns in insertion order, and array_merge appends *new* keys at the
    // end — so an override added after the catch-all would never be reached.
    return array_merge(
        [
            '*get configmap larakube-cluster*' => Process::result(output: $clusterId),
            '*create namespace larakube-shared*' => Process::result(output: 'created'),
            '*apply*-f -*' => Process::result(output: 'applied'),
            '*get deployments*' => Process::result(output: ''),
        ],
        $overrides,
        ['*' => Process::result(output: '')],
    );
}

/** The token's discoverable Cloudflare zones — cloudflareListZones()'s Saloon-based call. */
function dnsZonesSaloonFake(array $zones): void
{
    Saloon::fake([
        ListZonesRequest::class => MockResponse::make([
            'success' => true,
            'result' => array_values(array_map(
                fn (string $zone, int $i) => ['id' => "zone-{$i}", 'name' => $zone],
                $zones,
                array_keys($zones),
            )),
            'result_info' => ['total_pages' => 1],
        ]),
    ]);
}

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('dns:init refuses the local environment', function (): void {
    $this->artisan('dns:init local')
        ->expectsOutputToContain('only supported on cloud environments')
        ->assertExitCode(1);
});

test('dns:init requires a token before anything else', function (): void {
    Process::fake(dnsFakes());

    $this->artisan('dns:init prod --context=ctx --no-interaction --force')->run();
})->throws(MissingFlagException::class, 'Missing required --cloudflare-token');

test('dns:init manages the sole zone the token can see when --zone= is omitted', function (): void {
    Process::fake(dnsFakes());
    dnsZonesSaloonFake(['example.com']);
    $pkg = dnsPackagePath();

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --cloudflare-token=t --no-interaction --force")
        ->assertExitCode(0)
        ->expectsOutputToContain('ExternalDNS is managing example.com');
});

test('dns:init stamps the deployed manifest with the provider actually used', function (): void {
    // This annotation is what lets dns:list later tell a Cloudflare zone from a Route53 one.
    $appliedManifest = '';

    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => function ($process) use (&$appliedManifest) {
            $appliedManifest .= (string) $process->input;

            return Process::result(output: 'applied');
        },
    ]));
    dnsZonesSaloonFake(['example.com']);
    $pkg = dnsPackagePath();

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --cloudflare-token=t --no-interaction --force")
        ->assertExitCode(0);

    expect($appliedManifest)->toContain('luchtech.dev/dns-provider: cloudflare');
});

test('dns:init auto-names a multi-zone instance after the environment when no human is present to ask', function (): void {
    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => Process::result(output: 'applied'),
    ]));
    dnsZonesSaloonFake(['ourfridays.com', 'larakube.app']);
    $pkg = dnsPackagePath();

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --cloudflare-token=t --no-interaction --force")
        ->assertExitCode(0)
        ->expectsOutputToContain("using 'prod'")
        ->expectsOutputToContain('external-dns-prod');
});

test('two clusters sharing one multi-zone token auto-name into two different groups, never colliding', function (): void {
    // A shared/derived owner ID across clusters deletes the other cluster's DNS records.
    $appliedByEnv = [];
    $pkg = dnsPackagePath();

    foreach (['prod', 'staging'] as $env) {
        Process::fake(dnsFakes('abc12345', [
            '*apply*-f -*' => function ($process) use (&$appliedByEnv, $env) {
                $input = (string) $process->input;
                if (str_starts_with(ltrim($input), 'apiVersion:')) {
                    $appliedByEnv[$env] = $input;
                }

                return Process::result(output: 'applied');
            },
        ]));
        dnsZonesSaloonFake(['ourfridays.com', 'larakube.app']);

        $this->artisan("dns:init {$env} --path={$pkg} --context=ctx --cloudflare-token=t --no-interaction --force")
            ->assertExitCode(0);
    }

    expect($appliedByEnv['prod'])->toContain('--txt-owner-id=larakube-abc12345-prod')
        ->and($appliedByEnv['staging'])->toContain('--txt-owner-id=larakube-abc12345-staging');
});

test('dns:init confines the instance to one zone and gives it a cluster-unique owner', function (): void {
    $applied = null;
    $pkg = dnsPackagePath();

    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => function ($process) use (&$applied) {
            $input = (string) $process->input;
            if (str_starts_with(ltrim($input), 'apiVersion:')) {
                $applied = $input;
            }

            return Process::result(output: 'applied');
        },
    ]));
    dnsZonesSaloonFake(['example.com']);

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --zone=example.com --cloudflare-token=t --no-interaction --force")
        ->assertExitCode(0);

    expect($applied)->not->toBeNull('the ExternalDNS manifest was never applied')
        ->and($applied)->toContain('--regex-domain-filter=^(?:.*\.)?(?:example\.com)$')
        ->and($applied)->toContain('--txt-owner-id=larakube-abc12345-example-com');
});

test('dns:init manages several zones sharing one token under one named group', function (): void {
    $applied = null;
    $pkg = dnsPackagePath();

    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => function ($process) use (&$applied) {
            $input = (string) $process->input;
            if (str_starts_with(ltrim($input), 'apiVersion:')) {
                $applied = $input;
            }

            return Process::result(output: 'applied');
        },
    ]));
    dnsZonesSaloonFake(['ourfridays.com', 'larakube.app']);

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --group=shared --cloudflare-token=t --no-interaction --force")
        ->assertExitCode(0)
        ->expectsOutputToContain('ExternalDNS is managing ourfridays.com, larakube.app')
        ->expectsOutputToContain('external-dns-shared');

    expect($applied)->not->toBeNull()
        ->and($applied)->toContain('--regex-domain-filter=^(?:.*\.)?(?:ourfridays\.com|larakube\.app)$')
        ->and($applied)->toContain('--txt-owner-id=larakube-abc12345-shared');
});

test('dns:init --zone= narrows discovery to a subset of what the token can see', function (): void {
    $applied = null;
    $pkg = dnsPackagePath();

    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => function ($process) use (&$applied) {
            $input = (string) $process->input;
            if (str_starts_with(ltrim($input), 'apiVersion:')) {
                $applied = $input;
            }

            return Process::result(output: 'applied');
        },
    ]));
    dnsZonesSaloonFake(['ourfridays.com', 'larakube.app', 'nexa.site']);

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --group=shared --zone=ourfridays.com --zone=larakube.app --cloudflare-token=t --no-interaction --force")
        ->assertExitCode(0);

    expect($applied)->toContain('--regex-domain-filter=^(?:.*\.)?(?:ourfridays\.com|larakube\.app)$')
        ->and($applied)->not->toContain('nexa\.site');
});

test('dns:init refuses when --zone= names something the token cannot see', function (): void {
    Process::fake(dnsFakes());
    dnsZonesSaloonFake(['example.com']);

    $this->artisan('dns:init prod --context=ctx --zone=other.example --cloudflare-token=t --no-interaction --force')
        ->expectsOutputToContain("can't see: other.example")
        ->assertExitCode(1);
});

test('dns:init refuses when a zone in scope is already managed under a different instance', function (): void {
    Process::fake(dnsFakes('abc12345', [
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-example-com',
                'labels' => ['luchtech.dev/dns-zone' => 'example-com'],
                'annotations' => ['luchtech.dev/dns-domain' => 'example.com'],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
    ]));
    dnsZonesSaloonFake(['example.com']);

    $this->artisan('dns:init prod --context=ctx --group=different-name --zone=example.com --cloudflare-token=t --no-interaction --force')
        ->expectsOutputToContain("already managed by 'external-dns-example-com'")
        ->assertExitCode(1);
});

test('two clusters managing the same zone get different owner ids', function (): void {
    // Identical owner ids made each cluster treat the other's records as orphans and delete them.
    $owners = [];
    $pkg = dnsPackagePath();

    foreach (['clusterAA', 'clusterBB'] as $clusterId) {
        $applied = null;

        Process::fake(dnsFakes($clusterId, [
            '*apply*-f -*' => function ($process) use (&$applied) {
                $input = (string) $process->input;
                if (str_starts_with(ltrim($input), 'apiVersion:')) {
                    $applied = $input;
                }

                return Process::result(output: 'applied');
            },
        ]));
        dnsZonesSaloonFake(['example.com']);

        $this->artisan("dns:init prod --path={$pkg} --context=ctx --zone=example.com --cloudflare-token=t --no-interaction --force")
            ->assertExitCode(0);

        preg_match('/--txt-owner-id=(\S+)/', (string) $applied, $m);
        $owners[] = $m[1] ?? null;
    }

    expect($owners[0])->not->toBeNull()
        ->and($owners[1])->not->toBeNull()
        ->and($owners[0])->not->toBe($owners[1]);
});

test('dns:init refuses to deploy when it cannot establish a cluster identity', function (): void {
    // Falling back to a shared constant owner id is the bug — better to refuse.
    Process::fake(dnsFakes('', [
        '*get configmap larakube-cluster*' => Process::result(output: '', exitCode: 1),
        '*create -f *' => Process::result(output: '', exitCode: 1),
    ]));
    dnsZonesSaloonFake(['example.com']);

    $this->artisan('dns:init prod --context=ctx --zone=example.com --cloudflare-token=t --no-interaction --force')
        ->assertExitCode(1);
});

test('the token secret is named after the resolved group', function (): void {
    $secret = null;
    $pkg = dnsPackagePath();

    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => function ($process) use (&$secret) {
            $manifest = json_decode((string) $process->input, true);
            if (($manifest['kind'] ?? null) === 'Secret'
                && ! str_starts_with((string) ($manifest['metadata']['name'] ?? ''), 'external-dns-custom-')) {
                $secret = $manifest;
            }

            return Process::result(output: 'applied');
        },
    ]));
    dnsZonesSaloonFake(['other.co.uk']);

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --zone=other.co.uk --cloudflare-token=second-account-token --no-interaction --force")
        ->assertExitCode(0);

    expect($secret['metadata']['name'])->toBe('cloudflare-token-other-co-uk')
        ->and(base64_decode($secret['data']['token']))->toBe('second-account-token');
    Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'second-account-token'));
});

test('dns:remove is a no-op when the cluster manages nothing', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('dns:remove prod --context=ctx --force')
        ->expectsOutputToContain('No ExternalDNS instances')
        ->assertExitCode(0);
});

test('dns:remove warns that existing DNS records survive removal', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-example-com',
                'labels' => ['luchtech.dev/dns-zone' => 'example-com'],
                'annotations' => [
                    'luchtech.dev/dns-domain' => 'example.com',
                    'luchtech.dev/dns-owner-id' => 'larakube-abc12345-example-com',
                ],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*delete *' => Process::result(output: 'deleted'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('dns:remove prod --context=ctx --zone=example.com --force')
        ->expectsOutputToContain('still exist at your DNS provider')
        ->assertExitCode(0);
});

test('dns:remove rejects a zone this cluster does not manage', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-example-com',
                'labels' => ['luchtech.dev/dns-zone' => 'example-com'],
                'annotations' => ['luchtech.dev/dns-domain' => 'example.com'],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('dns:remove prod --context=ctx --zone=nope.com --force')
        ->expectsOutputToContain('is not managed by this cluster')
        ->assertExitCode(1);
});

test('dns:remove refuses a bare --zone= that is part of a multi-zone group', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-shared',
                'labels' => ['luchtech.dev/dns-zone' => 'shared'],
                'annotations' => ['luchtech.dev/dns-domain' => 'ourfridays.com,larakube.app'],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('dns:remove prod --context=ctx --zone=ourfridays.com --force')
        ->expectsOutputToContain("is part of the 'shared' instance")
        ->assertExitCode(1);

    Process::assertNotRan(fn ($process) => str_contains(
        is_string($process->command) ? $process->command : implode(' ', (array) $process->command),
        'delete deployment',
    ));
});

test('dns:remove --group= removes every zone in a multi-zone instance', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-shared',
                'labels' => ['luchtech.dev/dns-zone' => 'shared'],
                'annotations' => ['luchtech.dev/dns-domain' => 'ourfridays.com,larakube.app'],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*delete *' => Process::result(output: 'deleted'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('dns:remove prod --context=ctx --group=shared --force')
        ->expectsOutputToContain('ExternalDNS removed for')
        ->assertExitCode(0);

    Process::assertRan(fn ($process) => str_contains(
        is_string($process->command) ? $process->command : implode(' ', (array) $process->command),
        'delete deployment/external-dns-shared',
    ));
});

test('dns:remove removes data-app resources via AppLifecycleManager and keeps shared ClusterRole until last instance', function (): void {
    $fake = FakeKubectl::install();
    $pkg = dnsPackagePath();
    $specYaml = file_get_contents("{$pkg}/app.yaml");

    $fake->with([
        'apiVersion' => 'apps/v1',
        'kind' => 'Deployment',
        'metadata' => [
            'name' => 'external-dns-alpha',
            'namespace' => 'larakube-shared',
            'labels' => [
                'app.kubernetes.io/name' => 'external-dns',
                'luchtech.dev/dns-zone' => 'alpha',
            ],
            'annotations' => [
                'luchtech.dev/dns-domain' => 'alpha.com',
                'luchtech.dev/dns-owner-id' => 'larakube-abc12345-alpha',
            ],
        ],
        'status' => ['replicas' => 1, 'readyReplicas' => 1],
    ])->with([
        'apiVersion' => 'apps/v1',
        'kind' => 'Deployment',
        'metadata' => [
            'name' => 'external-dns-beta',
            'namespace' => 'larakube-shared',
            'labels' => [
                'app.kubernetes.io/name' => 'external-dns',
                'luchtech.dev/dns-zone' => 'beta',
            ],
            'annotations' => [
                'luchtech.dev/dns-domain' => 'beta.com',
                'luchtech.dev/dns-owner-id' => 'larakube-abc12345-beta',
            ],
        ],
        'status' => ['replicas' => 1, 'readyReplicas' => 1],
    ])->with([
        'apiVersion' => 'rbac.authorization.k8s.io/v1',
        'kind' => 'ClusterRole',
        'metadata' => ['name' => 'external-dns', 'namespace' => 'larakube-shared'],
    ])->with([
        'apiVersion' => 'rbac.authorization.k8s.io/v1',
        'kind' => 'ClusterRoleBinding',
        'metadata' => ['name' => 'external-dns-alpha', 'namespace' => 'larakube-shared'],
    ])->with([
        'apiVersion' => 'v1',
        'kind' => 'Secret',
        'metadata' => ['name' => 'cloudflare-token-alpha', 'namespace' => 'larakube-shared'],
        'data' => ['token' => base64_encode('t1')],
    ])->with([
        'apiVersion' => 'v1',
        'kind' => 'ConfigMap',
        'metadata' => ['name' => 'external-dns-app-spec-alpha', 'namespace' => 'larakube-shared'],
        'data' => [
            'spec.yaml' => $specYaml,
            'meta.json' => json_encode([
                'version' => '0.24.0',
                'appliedResources' => [
                    ['kind' => 'ServiceAccount', 'name' => 'external-dns-alpha', 'namespace' => 'larakube-shared'],
                    ['kind' => 'ClusterRole', 'name' => 'external-dns', 'namespace' => 'larakube-shared'],
                    ['kind' => 'ClusterRoleBinding', 'name' => 'external-dns-alpha', 'namespace' => 'larakube-shared'],
                    ['kind' => 'Deployment', 'name' => 'external-dns-alpha', 'namespace' => 'larakube-shared'],
                ],
            ]),
        ],
    ]);

    $registry = FakeToolRegistry::install([
        ['tool' => 'external-dns', 'source' => 'data', 'instance' => 'alpha', 'namespace' => 'larakube-shared', 'spec_configmap' => 'external-dns-app-spec-alpha'],
        ['tool' => 'external-dns', 'source' => 'data', 'instance' => 'beta', 'namespace' => 'larakube-shared', 'spec_configmap' => 'external-dns-app-spec-beta'],
    ]);

    $this->artisan('dns:remove prod --context=ctx --zone=alpha.com --force')
        ->expectsOutputToContain('ExternalDNS removed for: alpha.com')
        ->assertExitCode(0);

    expect($fake->has(new ResourceRef('Deployment', 'external-dns-alpha', 'larakube-shared')))->toBeFalse()
        ->and($fake->has(new ResourceRef('ClusterRoleBinding', 'external-dns-alpha', 'larakube-shared')))->toBeFalse()
        ->and($fake->has(new ResourceRef('Secret', 'cloudflare-token-alpha', 'larakube-shared')))->toBeFalse()
        ->and($fake->has(new ResourceRef('ConfigMap', 'external-dns-app-spec-alpha', 'larakube-shared')))->toBeFalse()
        ->and($fake->has(new ResourceRef('ClusterRole', 'external-dns', 'larakube-shared')))->toBeTrue()
        ->and($registry->hasSlug('external-dns', 'alpha'))->toBeFalse()
        ->and($registry->hasSlug('external-dns', 'beta'))->toBeTrue();
});

test('dns:list surfaces the owner id, which is how zone conflicts are diagnosed', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-example-com',
                'labels' => ['luchtech.dev/dns-zone' => 'example-com'],
                'annotations' => [
                    'luchtech.dev/dns-domain' => 'example.com',
                    'luchtech.dev/dns-owner-id' => 'larakube-abc12345-example-com',
                ],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('dns:list prod --context=ctx --json');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload[0]['zone'])->toBe('example.com')
        ->and($payload[0]['owner'])->toBe('larakube-abc12345-example-com')
        ->and($payload[0]['ready'])->toBeTrue()
        ->and($payload[0]['provider'])->toBe('cloudflare');
});

test('dns:list reports the provider a zone is actually managed through', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-example-com',
                'labels' => ['luchtech.dev/dns-zone' => 'example-com'],
                'annotations' => [
                    'luchtech.dev/dns-domain' => 'example.com',
                    'luchtech.dev/dns-owner-id' => 'larakube-abc12345-example-com',
                    'luchtech.dev/dns-provider' => 'route53',
                ],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('dns:list prod --context=ctx --json');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload[0]['provider'])->toBe('route53');
});

test('dns:list shows one row per zone for a multi-zone group, sharing the same instance', function (): void {
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-shared',
                'labels' => ['luchtech.dev/dns-zone' => 'shared'],
                'annotations' => [
                    'luchtech.dev/dns-domain' => 'ourfridays.com,larakube.app',
                    'luchtech.dev/dns-owner-id' => 'larakube-abc12345-shared',
                ],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('dns:list prod --context=ctx --json');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload)->toHaveCount(2)
        ->and(array_column($payload, 'zone'))->toBe(['larakube.app', 'ourfridays.com'])
        ->and($payload[0]['slug'])->toBe($payload[1]['slug']);
});

test('dns:init reuses the stored Cloudflare token instead of demanding it again', function (): void {
    Process::fake(dnsFakes(overrides: [
        '*get secret -n larakube-shared -o name*' => Process::result(output: "secret/cloudflare-token-luchtech-dev\nsecret/unrelated"),
        '*get secret cloudflare-token-luchtech-dev*' => Process::result(output: base64_encode('cf-stored-token')),
    ]));

    dnsZonesSaloonFake(['luchtech.dev']);
    $pkg = dnsPackagePath();

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --no-interaction --force")
        ->assertExitCode(0)
        ->expectsOutputToContain('Reusing the stored Cloudflare token');
});

test('dns:init manages a Route53 zone when --provider=route53 is given', function (): void {
    $secret = null;
    $appliedManifest = '';
    $pkg = dnsPackagePath();

    Process::fake(dnsFakes('abc12345', [
        '*command -v aws*' => Process::result(output: '/usr/local/bin/aws'),
        '*route53 list-hosted-zones*' => Process::result(output: (string) json_encode([
            'HostedZones' => [['Id' => '/hostedzone/Z123', 'Name' => 'example.com.']],
        ])),
        '*apply*-f -*' => function ($process) use (&$secret, &$appliedManifest) {
            $input = (string) $process->input;
            $appliedManifest .= $input;
            $manifest = json_decode($input, true);
            if (($manifest['kind'] ?? null) === 'Secret'
                && ! str_starts_with((string) ($manifest['metadata']['name'] ?? ''), 'external-dns-custom-')) {
                $secret = $manifest;
            }

            return Process::result(output: 'applied');
        },
    ]));

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --provider=route53 --aws-access-key-id=AKIAFAKE --aws-secret-access-key=shh --aws-region=us-west-2 --no-interaction --force")
        ->assertExitCode(0)
        ->expectsOutputToContain('ExternalDNS is managing example.com');

    expect($secret['metadata']['name'])->toBe('route53-credential-example-com')
        ->and(base64_decode($secret['data']['access_key_id']))->toBe('AKIAFAKE')
        ->and(base64_decode($secret['data']['secret_access_key']))->toBe('shh')
        ->and(base64_decode($secret['data']['region']))->toBe('us-west-2')
        ->and($appliedManifest)->toContain('luchtech.dev/dns-provider: route53');
    Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'shh'));
});

test('dns:init --provider=route53 refuses non-interactively without the aws CLI', function (): void {
    Process::fake(dnsFakes('abc12345', [
        '*command -v aws*' => Process::result(output: '', exitCode: 1),
    ]));

    $this->artisan('dns:init prod --context=ctx --provider=route53 --aws-access-key-id=AKIAFAKE --aws-secret-access-key=shh --no-interaction --force')
        ->expectsOutputToContain('AWS CLI is required')
        ->assertExitCode(1);
});

test('dns:init --provider=route53 requires the access key flags non-interactively', function (): void {
    Process::fake(dnsFakes('abc12345', [
        '*command -v aws*' => Process::result(output: '/usr/local/bin/aws'),
    ]));

    $this->artisan('dns:init prod --context=ctx --provider=route53 --no-interaction --force')->run();
})->throws(MissingFlagException::class, 'Missing required --aws-access-key-id');

test('dns:init takes the token from LARAKUBE_CLOUDFLARE_TOKEN so it never reaches argv', function (): void {
    $secret = null;
    $pkg = dnsPackagePath();

    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => function ($process) use (&$secret) {
            $manifest = json_decode((string) $process->input, true);
            if (($manifest['kind'] ?? null) === 'Secret'
                && ! str_starts_with((string) ($manifest['metadata']['name'] ?? ''), 'external-dns-custom-')) {
                $secret = $manifest;
            }

            return Process::result(output: 'applied');
        },
    ]));
    dnsZonesSaloonFake(['example.com']);
    putenv('LARAKUBE_CLOUDFLARE_TOKEN=env-token');

    try {
        $this->artisan("dns:init prod --path={$pkg} --context=ctx --no-interaction --force")->assertExitCode(0);
    } finally {
        putenv('LARAKUBE_CLOUDFLARE_TOKEN');
    }

    expect(base64_decode($secret['data']['token']))->toBe('env-token');
});

test('dns:init manages a Google Cloud DNS zone when --provider=google is given', function (): void {
    $secret = null;
    $appliedManifest = '';
    $pkg = dnsPackagePath();
    $tempDir = Spatie\TemporaryDirectory\TemporaryDirectory::make()->deleteWhenDestroyed();
    $saFile = $tempDir->path('sa.json');
    file_put_contents($saFile, json_encode(['project_id' => 'my-gcp-project', 'private_key' => 'fake-key']));

    Process::fake(dnsFakes('abc12345', [
        '*command -v gcloud*' => Process::result(output: '/usr/local/bin/gcloud'),
        '*dns managed-zones list*' => Process::result(output: (string) json_encode([
            ['name' => 'zone-example', 'dnsName' => 'example.com.'],
        ])),
        '*apply*-f -*' => function ($process) use (&$secret, &$appliedManifest) {
            $input = (string) $process->input;
            $appliedManifest .= $input;
            $manifest = json_decode($input, true);
            if (($manifest['kind'] ?? null) === 'Secret'
                && ! str_starts_with((string) ($manifest['metadata']['name'] ?? ''), 'external-dns-custom-')) {
                $secret = $manifest;
            }

            return Process::result(output: 'applied');
        },
    ]));

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --provider=google --gcp-credentials={$saFile} --gcp-project=my-gcp-project --no-interaction --force")
        ->assertExitCode(0)
        ->expectsOutputToContain('ExternalDNS is managing example.com');

    expect($secret['metadata']['name'])->toBe('google-dns-credential-example-com')
        ->and(base64_decode($secret['data']['project_id']))->toBe('my-gcp-project')
        ->and(json_decode(base64_decode($secret['data']['credentials.json']), true)['project_id'])->toBe('my-gcp-project')
        ->and($appliedManifest)->toContain('luchtech.dev/dns-provider: google');
});

test('dns:init --provider=google refuses non-interactively without gcloud', function (): void {
    Process::fake(dnsFakes('abc12345', [
        '*command -v gcloud*' => Process::result(output: '', exitCode: 1),
    ]));

    $this->artisan('dns:init prod --context=ctx --provider=google --gcp-credentials=/fake.json --gcp-project=proj --no-interaction --force')
        ->expectsOutputToContain('Google Cloud SDK (gcloud) is required')
        ->assertExitCode(1);
});

test('dns:init --provider=google requires credentials non-interactively', function (): void {
    Process::fake(dnsFakes('abc12345', [
        '*command -v gcloud*' => Process::result(output: '/usr/local/bin/gcloud'),
    ]));

    $this->artisan('dns:init prod --context=ctx --provider=google --no-interaction --force')->run();
})->throws(MissingFlagException::class, 'Missing required --gcp-credentials');

test('dns:init labels the group as a data app instance and registers it with spec ConfigMap', function (): void {
    $registry = FakeToolRegistry::install();
    $applied = '';
    $pkg = dnsPackagePath();

    Process::fake(dnsFakes('abc12345', [
        '*apply*-f -*' => function ($process) use (&$applied) {
            $applied .= (string) $process->input."\n";

            return Process::result(output: 'applied');
        },
    ]));
    dnsZonesSaloonFake(['example.com']);

    $this->artisan("dns:init prod --path={$pkg} --context=ctx --cloudflare-token=t --no-interaction --force")
        ->assertExitCode(0);

    $entry = collect($registry->stored)->firstWhere('tool', 'external-dns');

    expect($applied)->toContain('luchtech.dev/tool: external-dns')
        ->and($applied)->toContain('luchtech.dev/instance: example-com')
        ->and($applied)->toContain('app: external-dns-example-com')
        ->and($applied)->toContain('external-dns-app-spec-example-com')
        ->and($entry)->not->toBeNull()
        ->and($entry['instance'])->toBe('example-com')
        ->and($entry['source'])->toBe('data')
        ->and($entry['spec_configmap'])->toBe('external-dns-app-spec-example-com');
});

test('dns:remove unregisters the group it removes', function (): void {
    $registry = FakeToolRegistry::install([['tool' => 'external-dns', 'instance' => 'example-com']]);
    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => [
                'name' => 'external-dns-example-com',
                'labels' => ['luchtech.dev/dns-zone' => 'example-com'],
                'annotations' => ['luchtech.dev/dns-domain' => 'example.com', 'luchtech.dev/dns-owner-id' => 'larakube-abc12345-example-com'],
            ],
            'status' => ['readyReplicas' => 1],
        ]]])),
        '*delete *' => Process::result(output: 'deleted'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('dns:remove prod --context=ctx --zone=example.com --force')->assertExitCode(0);

    expect(collect($registry->stored)->where('tool', 'external-dns')->all())->toBeEmpty();
});
