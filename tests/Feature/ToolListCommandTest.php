<?php

use App\Http\Integrations\OpenBao\Requests\DynamicNoBodyRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('tool:list detects tools live on the cluster even if missing from registry secret and auto-reconciles their host', function (): void {
    Process::fake([
        // Empty registry secret
        '*get secret larakube-tools-registry*' => Process::result(output: ''),
        // Stalwart (Mail) is present on cluster
        '*deployment -l luchtech.dev/tool=stalwart -n larakube-shared*' => Process::result(output: 'deployment.apps/stalwart created'),
        // Ingress holds send.luchtech.dev
        '*get ingress -n larakube-shared -o jsonpath*' => Process::result(output: 'send.luchtech.dev'),
        // Catch-all process
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $mailRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'stalwart'))[0] ?? null;

    expect($mailRow)->not->toBeNull()
        ->and($mailRow['installed'])->toBeTrue()
        ->and($mailRow['url'])->toBe('https://send.luchtech.dev');
});

test('tool:list surfaces OpenBao rotation status for an installed DB-backed tool', function (): void {
    // Regression guard: this rotation column replaces the ad-hoc, now-deleted
    // "Cluster Tools using Plex" section that used to live on plex:show —
    // confirmed live 2026-08-02 that section had drifted (still said 'gitea'
    // after the Forgejo rename) and duplicated logic ClusterTool already owns.
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                openBaoRegistryRow(),
                ['tool' => 'stalwart', 'instance' => '', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'send.luchtech.dev'],
            ])),
        ),
        '*deployment stalwart -n larakube-shared*' => Process::result(output: 'deployment.apps/stalwart created'),
        '*get secret openbao-secrets-secrets-example-com*' => base64_encode('s.test-token'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        DynamicNoBodyRequest::class => openBaoFake([
            // One listing answers every row; no per-role lookup.
            '*/database/static-roles?list=true' => ['data' => ['keys' => ['stalwart']]],
        ]),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $mailRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'stalwart'))[0] ?? null;

    expect($mailRow)->not->toBeNull()
        ->and($mailRow['db_role'])->toBe('stalwart')
        ->and($mailRow['rotation'])->toContain('OpenBao');

    // A tool with no Commons database at all (e.g. DNS) never even checks —
    // no per-row port-forward for something that can never have a schedule.
    $dnsRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'external-dns'))[0] ?? null;
    expect($dnsRow['db_role'])->toBeNull()
        ->and($dnsRow['rotation'])->toBe('N/A');
});

test('tool:list tells no static roles at all apart from OpenBao being unreachable', function (int $status, string $rotation): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                openBaoRegistryRow(),
                ['tool' => 'stalwart', 'instance' => '', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'send.luchtech.dev'],
            ])),
        ),
        '*deployment stalwart -n larakube-shared*' => Process::result(output: 'deployment.apps/stalwart created'),
        '*get secret openbao-secrets-secrets-example-com*' => base64_encode('s.test-token'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        DynamicNoBodyRequest::class => openBaoFake([
            '*/database/static-roles?list=true' => MockResponse::make(['errors' => []], $status),
        ]),
    ]);

    Artisan::call('tool:list local --json');

    expect(collect(json_decode(Artisan::output(), true))->firstWhere('tool', 'stalwart')['rotation'])->toBe($rotation);
})->with([
    'no roles yet (404)' => [404, 'manual (.env)'],
    'sealed or erroring (503)' => [503, 'unreachable'],
]);

test('tool:list lists multiple registered instances of a tool as separate rows', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'zitadel', 'instance' => '', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'notes.luchtech.dev'],
                ['tool' => 'zitadel', 'instance' => 'docs', 'installedAt' => '2026-08-02T00:00:00+00:00', 'host' => 'wiki.luchtech.dev'],
            ])),
        ),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $notesRows = array_values(array_filter($output, fn ($r) => $r['tool'] === 'zitadel'));
    expect($notesRows)->toHaveCount(2)
        ->and($notesRows[0]['instance'])->toBe('')
        ->and($notesRows[0]['brand'])->toBe('Zitadel')
        ->and($notesRows[1]['instance'])->toBe('docs')
        ->and($notesRows[1]['brand'])->toBe('Zitadel [docs]');
});

test('tool:list surfaces OpenBao KV secret sync status for wired and unwired tools', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                openBaoRegistryRow(),
                ['tool' => 'stalwart', 'instance' => 'main', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'send.luchtech.dev'],
                ['tool' => 'netbird', 'instance' => 'main', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'vpn.luchtech.dev'],
            ])),
        ),
        // Stalwart (Mail) has its OpenBao KV sync ExternalSecret on the cluster;
        // NetBird never got its KV sync wired, so it isn't listed.
        '*get externalsecret -n * -o name*' => Process::result(output: "externalsecret.external-secrets.io/stalwart-store-main\n"),
        '*get secret openbao-secrets-secrets-example-com*' => base64_encode('s.test-token'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        DynamicNoBodyRequest::class => openBaoFake([
            '*static-roles/*' => ['data' => ['db_name' => 'plex-postgres']],
        ]),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $mailRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'stalwart'))[0] ?? null;
    $vpnRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'netbird'))[0] ?? null;

    expect($mailRow['sync'])->toBe('synced')
        ->and($vpnRow['sync'])->toBe('unsynced');

    // A tool with no OpenBao KV sync surface (e.g. DNS) never even checks.
    $dnsRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'external-dns'))[0] ?? null;
    expect($dnsRow['sync'])->toBe('N/A');
});

test('tool:list also treats the dynamic "{secret}-db" ExternalSecret as synced, not just the bare legacy name', function (): void {
    // Regression guard: tool:init --tool=openbao's static KV-mirror sweep deliberately
    // skips creating the bare-named ExternalSecret once a tool's dynamic
    // '{secret}-db' one exists (secrets:wire's own, to avoid racing it) — so
    // a properly secrets:wire'd tool only ever HAS the '-db' name. Checking
    // just the bare name showed "unsynced" forever for every correctly
    // rotated tool, right next to Rotation showing the opposite.
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                openBaoRegistryRow(),
                ['tool' => 'netbird', 'instance' => 'design-luchtech-dev', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'design.luchtech.dev'],
            ])),
        ),
        // Only the dynamic '-db' ExternalSecret exists.
        '*get externalsecret -n * -o name*' => Process::result(output: "externalsecret.external-secrets.io/netbird-secrets-design-luchtech-dev-db\n"),
        '*get secret openbao-secrets-secrets-example-com*' => base64_encode('s.test-token'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        DynamicNoBodyRequest::class => openBaoFake([
            '*static-roles/*' => ['data' => ['db_name' => 'plex-postgres']],
        ]),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $designRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'netbird'))[0] ?? null;
    expect($designRow['sync'])->toBe('synced');
});

test('tool:list --registry-only answers from the registry alone, with no live probes, and marks rows unverified', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'netbird', 'instance' => '', 'installedAt' => '2026-09-01T00:00:00+00:00', 'host' => 'vpn.example.com'],
        ]))),
        // Stalwart is live on the cluster but unregistered: only the full check may find it.
        '*deployment stalwart -n larakube-shared*' => Process::result(output: 'deployment.apps/stalwart'),
        '*' => Process::result(output: ''),
    ]);

    expect(Artisan::call('tool:list local --registry-only --json'))->toBe(0);
    $rows = collect(json_decode(Artisan::output(), true))->keyBy('tool');

    expect($rows['netbird']['installed'])->toBeTrue()
        ->and($rows['netbird']['host'])->toBe('vpn.example.com')
        ->and($rows['netbird']['verified'])->toBeFalse()
        ->and($rows['netbird']['sso'])->toBe('unverified')
        ->and($rows['stalwart']['installed'])->toBeFalse()
        ->and($rows['stalwart']['verified'])->toBeFalse()
        ->and($rows['stalwart']['sso'])->toBe('unverified');

    Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'deployment stalwart'));
    Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'get ingress'));
});

test('a full tool:list marks its rows verified', function (): void {
    Process::fake(['*' => Process::result(output: '')]);

    Artisan::call('tool:list local --json');

    expect(collect(json_decode(Artisan::output(), true))->pluck('verified')->unique()->all())->toBe([true]);
});

test('tool:list --installed filters out uninstalled tools', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'stalwart', 'instance' => 'main', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'send.luchtech.dev'],
            ])),
        ),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --installed --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $tools = array_column($output, 'tool');
    expect($tools)->toContain('stalwart')
        ->not->toContain('analytics');
});

test('tool:list never advertises unshipped tools (analytics, uptime)', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $tools = array_column($output, 'tool');

    expect($tools)->not->toContain('analytics')
        ->not->toContain('uptime');
});

/**
 * Deployments as they actually appear on a real cluster: a mix of
 * convention-following names, deliberately unsuffixed components, a headless
 * controller, and unrelated infrastructure.
 */
function toolListRefreshFakes(string $registryJson = ''): void
{
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: $registryJson),
        '*get deployment *larakube-shared*' => Process::result(output: implode("\n", [
            'stalwart-notes-luchtech-dev',   // conforms
            'external-dns-luchtech-dev',     // conforms, but DNS is headless
            'stalwart',                      // no suffix -> skipped
            'kube-state-metrics',            // not a tool at all
        ])),
        '*get deployment *larakube-vpn*' => Process::result(output: 'netbird-relay-monitor-luchtech-dev'),
        '*get deployment -n*' => Process::result(output: ''),
        "*get ingress -n 'larakube-shared'*" => Process::result(
            output: 'notes.luchtech.dev',
        ),
        "*get ingress -n 'larakube-vpn'*" => Process::result(
            output: 'monitor.luchtech.dev',
        ),
        '*get ingress -n*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);
}

/**
 * Run the refresh and return BOTH streams: Artisan's own output (tables,
 * $this->line) and Termwind's (laraKubeInfo/laraKubeWarn), which TestCase
 * otherwise points at a NullOutput so it never reaches Artisan::output().
 *
 * @return array{0: string, 1: string}
 */
function toolListRefreshRun(): array
{
    $termwind = new Symfony\Component\Console\Output\BufferedOutput;
    Termwind\renderUsing($termwind);

    try {
        Artisan::call('tool:list local --refresh --dry-run --no-interaction');
    } finally {
        Termwind\renderUsing(new Symfony\Component\Console\Output\NullOutput);
    }

    return [Artisan::output(), $termwind->fetch()];
}

test('a full tool:list adopts live, unregistered convention tools into the registry', function (): void {
    $registry = Tests\Support\FakeToolRegistry::install();
    toolListRefreshFakes();

    expect(Artisan::call('tool:list local --json --no-interaction'))->toBe(0);

    $stored = collect($registry->stored)->keyBy(fn (array $row): string => $row['tool'].'|'.$row['instance']);
    $notes = collect(json_decode(Artisan::output(), true))->firstWhere('tool', 'stalwart');

    // Adopted with the identity --refresh derives, so the registry-only view sees it next time.
    expect($stored['stalwart|notes-luchtech-dev']['host'] ?? null)->toBe('notes.luchtech.dev')
        ->and($notes['installed'])->toBeTrue()
        ->and($notes['instance'])->toBe('notes-luchtech-dev')
        // An unsuffixed Deployment is never registered under a guessed instance.
        ->and($stored->keys()->filter(fn (string $key): bool => str_starts_with($key, 'stalwart|') && $key !== 'stalwart|notes-luchtech-dev')->all())->toBeEmpty();
});

test('tool:list --registry-only never writes to the registry', function (): void {
    $registry = Tests\Support\FakeToolRegistry::install();
    toolListRefreshFakes();

    Artisan::call('tool:list local --json --registry-only --no-interaction');

    expect($registry->writes)->toBeEmpty();
});

test('tool:list --refresh discovers only convention-following deployments', function (): void {
    toolListRefreshFakes();
    [$output] = toolListRefreshRun();

    // Instance and host are derived independently, then matched by round-tripping
    // the host back through instanceSlugFromHost() — not guessed.
    expect($output)->toContain('notes')
        ->toContain('notes-luchtech-dev')
        ->toContain('notes.luchtech.dev')
        // The enum gap that made this invisible is closed.
        ->toContain('monitor-luchtech-dev');
});

test('tool:list --refresh skips unsuffixed deployments and reports them as a migration list', function (): void {
    toolListRefreshFakes();
    [$output, $termwind] = toolListRefreshRun();

    // A bare `stalwart` carries no recoverable identity, so it is listed for migration
    // rather than silently registered under a guessed instance.
    expect($termwind)->toContain('no instance suffix')
        ->and($output)->toContain('stalwart')
        ->toContain('kube-state-metrics')
        // ...and never becomes a registry row.
        ->and($output)->not->toContain('stalwart  ');
});

test('tool:list --refresh excludes headless tools by design, not as a migration failure', function (): void {
    toolListRefreshFakes();
    [$output, $termwind] = toolListRefreshRun();

    // ExternalDNS conforms to the convention but has no ingress of its own.
    // service() === null already models that, so it is reported as headless —
    // never as a row needing a host, and never as a migration failure.
    expect($termwind)->toContain('headless')
        ->toContain('dns')
        ->and($output)->not->toContain('external-dns');
});

test('tool:list --refresh --dry-run never writes to the registry', function (): void {
    toolListRefreshFakes();
    [, $termwind] = toolListRefreshRun();

    expect($termwind)->toContain('Nothing changed');

    Process::assertNotRan(fn ($process) => str_contains(
        (string) $process->command, 'create secret generic larakube-tools-registry',
    ));
});

test('tool:list maps legacy registered tools to canonical tools with multi-category descriptors', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'openbao', 'instance' => 'docs-luchtech-dev', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'docs.luchtech.dev'],
            ])),
        ),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $openbaoRow = array_values(array_filter($output, fn ($r) => $r['tool'] === 'openbao'))[0] ?? null;

    expect($openbaoRow)->not->toBeNull()
        ->and($openbaoRow['installed'])->toBeTrue()
        ->and($openbaoRow['brand'])->toBe('OpenBao [docs-luchtech-dev]')
        ->and($openbaoRow['categories'])->toBe(['security', 'devops'])
        ->and($openbaoRow['tagline'])->toBe('Secrets Vault & Encryption')
        ->and($openbaoRow['name'])->toBe('OpenBao')
        ->and($openbaoRow['logo'])->toBe('openbao')
        ->and($openbaoRow['paid'])->toBeFalse();
});

test('tool:list prunes leaked subcomponents, duplicate unshipped tools, and invalid single-instance entries', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'netbird', 'instance' => 'vpn-luchtech-dev', 'host' => 'vpn.luchtech.dev'],
                ['tool' => 'netbird', 'instance' => 'client-vpn-luchtech-dev', 'host' => 'vpn.luchtech.dev'],
                ['tool' => 'netbird', 'instance' => 'dashboard-vpn-luchtech-dev', 'host' => 'vpn.luchtech.dev'],
                ['tool' => 'gitea', 'instance' => 'git-luchtech-dev', 'host' => 'git.luchtech.dev'],
                ['tool' => 'openbao', 'instance' => 'monitor-luchtech-dev', 'host' => 'monitor.luchtech.dev'],
                ['tool' => 'openbao', 'instance' => 'openbao-forwarder'],
            ])),
        ),
        '*get deployment -n larakube-shared*' => Process::result(output: ''),
        '*get deployment -n larakube-secrets*' => Process::result(output: ''),
        '*get deployment -n larakube-vpn*' => Process::result(output: ''),
        '*create secret generic larakube-tools-registry*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);

    $netbirdRows = array_values(array_filter($output, fn ($r) => $r['tool'] === 'netbird' && $r['installed']));
    expect($netbirdRows)->toHaveCount(1)
        ->and($netbirdRows[0]['instance'])->toBe('vpn-luchtech-dev');

    $openbaoRows = array_values(array_filter($output, fn ($r) => $r['tool'] === 'openbao' && $r['installed']));
    expect($openbaoRows)->toHaveCount(1)
        ->and($openbaoRows[0]['instance'])->toBe('monitor-luchtech-dev');

    $giteaRows = array_values(array_filter($output, fn ($r) => $r['tool'] === 'gitea' && $r['installed']));
    expect($giteaRows)->toBeEmpty();
});

test('discoverConventionTools only discovers primary components and ignores subcomponents and forwarders', function (): void {
    Process::fake([
        '*config get-contexts*' => Process::result(output: 'local'),
        '*get secret larakube-tools-registry*' => Process::result(output: ''),
        '*get deployment*larakube-vpn*' => Process::result(
            output: "netbird-vpn-luchtech-dev\nnetbird-client-vpn-luchtech-dev\nnetbird-dashboard-vpn-luchtech-dev\nnetbird-relay-vpn-luchtech-dev\nnetbird-signal-vpn-luchtech-dev",
        ),
        '*get ingress*larakube-vpn*' => Process::result(output: 'vpn.luchtech.dev'),
        '*get deployment*larakube-secrets*' => Process::result(
            output: "openbao-forwarder\nopenbao-monitor-luchtech-dev",
        ),
        '*get ingress*larakube-secrets*' => Process::result(output: 'monitor.luchtech.dev'),
        '*create secret generic larakube-tools-registry*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $command = new class extends App\Commands\Tool\ToolListCommand
    {
        public function testDiscovery(): array
        {
            return $this->discoverConventionTools('kubectl');
        }
    };

    $discovered = $command->testDiscovery();
    expect($discovered['found'])->toHaveKey('netbird|vpn-luchtech-dev')
        ->and($discovered['found'])->toHaveKey('openbao|monitor-luchtech-dev')
        ->and(array_keys($discovered['found']))->not->toContain('netbird|client-vpn-luchtech-dev')
        ->and(array_keys($discovered['found']))->not->toContain('netbird|dashboard-vpn-luchtech-dev')
        ->and(array_keys($discovered['found']))->not->toContain('netbird|relay-vpn-luchtech-dev')
        ->and(array_keys($discovered['found']))->not->toContain('netbird|signal-vpn-luchtech-dev')
        ->and(array_keys($discovered['found']))->not->toContain('openbao|openbao-forwarder')
        ->and($discovered['skipped'])->toContain('netbird-client-vpn-luchtech-dev')
        ->and($discovered['skipped'])->toContain('netbird-dashboard-vpn-luchtech-dev')
        ->and($discovered['skipped'])->toContain('netbird-relay-vpn-luchtech-dev')
        ->and($discovered['skipped'])->toContain('netbird-signal-vpn-luchtech-dev')
        ->and($discovered['skipped'])->toContain('openbao-forwarder');
});

test('tool:list prunes ghost engine entries sharing the same host when its deployment does not exist on cluster', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'openbao', 'instance' => 'jobs-luchtech-dev', 'host' => 'jobs.luchtech.dev'],
                ['tool' => 'forgejo', 'instance' => '', 'host' => 'jobs.luchtech.dev'],
            ])),
        ),
        // Only openbao is deployed
        '*get deployment -n larakube-secrets*' => Process::result(output: 'openbao-jobs-luchtech-dev'),
        '*create secret generic larakube-tools-registry*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);

    $openbaoRows = array_values(array_filter($output, fn ($r) => $r['tool'] === 'openbao' && $r['installed']));
    expect($openbaoRows)->toHaveCount(1)
        ->and($openbaoRows[0]['host'])->toBe('jobs.luchtech.dev');

    $forgejoRows = array_values(array_filter($output, fn ($r) => $r['tool'] === 'forgejo' && $r['installed']));
    expect($forgejoRows)->toBeEmpty();
});

test('tool:list prunes ghost multi-instance entries that lack both host and named instance when valid instances exist', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'openbao', 'instance' => 'pocket-test-1', 'host' => 'pocket-test-1.larakube.app'],
                ['tool' => 'openbao', 'instance' => 'pocket-test-2', 'host' => 'pocket-test-2.larakube.app'],
                ['tool' => 'openbao', 'instance' => null, 'host' => null],
            ])),
        ),
        '*get deployment -n larakube-secrets*' => Process::result(output: "openbao-pocket-test-1\nopenbao-pocket-test-2"),
        '*create secret generic larakube-tools-registry*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);

    $openbaoRows = array_values(array_filter($output, fn ($r) => $r['tool'] === 'openbao' && $r['installed']));
    expect($openbaoRows)->toHaveCount(2)
        ->and(array_column($openbaoRows, 'instance'))->toEqualCanonicalizing(['pocket-test-1', 'pocket-test-2'])
        ->and(array_column($openbaoRows, 'host'))->toEqualCanonicalizing(['pocket-test-1.larakube.app', 'pocket-test-2.larakube.app']);
});

test('every tool row carries the fields its install form asks, installed or not', function (): void {
    Process::fake(['*' => Process::result(output: '')]);

    Artisan::call('tool:list local --registry-only --json');
    $rows = collect(json_decode(Artisan::output(), true))->keyBy('tool');

    $zitadel = collect($rows['zitadel']['initFields'])->keyBy('key');

    expect($rows['zitadel']['installed'])->toBeFalse()
        ->and($zitadel->keys()->all())->toBe(['domain', 'adminEmail', 'noPlex', 'vpnOnly', 'proxied'])
        ->and($zitadel->keys()->all())->not->toContain('db');

    foreach ($rows as $row) {
        expect($row['initFields'])->toBeArray()->each->toHaveKeys(['key', 'type', 'label', 'flag']);
    }
});

test('each tool row says whether it can run as more than one instance, so a GUI never passes --domain to one that cannot', function (): void {
    Process::fake(['*' => Process::result(output: '')]);

    Artisan::call('tool:list local --registry-only --json');
    $rows = collect(json_decode(Artisan::output(), true))->keyBy('tool');

    expect($rows['stalwart']['multiInstance'])->toBeFalse();
    foreach ($rows as $row) {
        expect($row['multiInstance'])->toBeBool();
    }
});

test('an installed tool row names what the instance holds on the Commons', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'zitadel', 'instance' => 'wiki-example-com', 'installedAt' => '2026-09-01T00:00:00+00:00', 'host' => 'wiki.example.com'],
        ]))),
        '*' => Process::result(output: ''),
    ]);

    Artisan::call('tool:list local --registry-only --json');
    $row = collect(json_decode(Artisan::output(), true))->firstWhere('tool', 'zitadel');

    expect($row['commons']['databases'])->not->toBeEmpty()
        ->and($row['commons'])->toHaveKeys(['databases', 'redis', 'buckets']);
});

test('a --no-plex instance never reports a Commons tenant, even though the tool itself can join one', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'netbird', 'instance' => 'vpn-lite-larakube-app', 'installedAt' => '2026-09-01T00:00:00+00:00', 'host' => 'vpn-lite.larakube.app', 'noPlex' => true],
        ]))),
        '*' => Process::result(output: ''),
    ]);

    Artisan::call('tool:list local --registry-only --json');
    $row = collect(json_decode(Artisan::output(), true))->firstWhere('tool', 'netbird');

    expect($row['commons'])->toBe(['databases' => [], 'redis' => [], 'buckets' => []]);
});

test('app:list command alias executes identically to tool:list', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([]))),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('app:list local --registry-only --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($output)->toBeArray()
        ->and(collect($output)->pluck('tool'))->toContain('openbao', 'zitadel');
});

test('tool:list surfaces LiveKit Meet wiring status for Matrix chat data app', function (): void {
    $matrixSpec = <<<'YAML'
schema: 1
name: Matrix
slug: matrix
version: 1.159.0
category: communication
description: Team chat
namespace: larakube-shared
images:
  synapse:
    repository: matrixdotorg/synapse
    tag: v1.159.0
components:
  - name: synapse
    resources:
      requests: { cpu: 100m, memory: 256Mi }
provides:
  chat: {}
wiring:
  smtp:
    mode: env
    vars:
      host: SMTP_HOST
  oidc:
    redirect_path: /_synapse/client/oidc/callback
    vars:
      client_id: SYNAPSE_OIDC_CLIENT_ID
manifests:
  - file: manifests/matrix.yaml
YAML;

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'matrix', 'source' => 'data', 'instance' => 'chat-luchtech-dev', 'host' => 'chat.luchtech.dev', 'namespace' => 'larakube-shared', 'spec_configmap' => 'synapse-app-spec-chat-luchtech-dev', 'installedAt' => '2026-09-01T00:00:00+00:00'],
        ]))),
        '*get configmap*synapse-app-spec-chat-luchtech-dev*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $matrixSpec]])),
        '*get secret -n larakube-shared -o name*' => Process::result(output: "secret/synapse-meet-chat-luchtech-dev\n"),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $matrixRow = collect($output)->firstWhere('tool', 'matrix');
    $stalwartRow = collect($output)->firstWhere('tool', 'stalwart');

    expect($matrixRow['meet'])->toBe('wired')
        ->and($stalwartRow['meet'])->toBe('N/A');
});

test('tool:list reports a row paused when its Deployment is scaled to zero with the pause-replicas annotation', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'installedAt' => '2026-09-01T00:00:00+00:00'],
            ['tool' => 'openbao', 'instance' => 'data-example-com', 'host' => 'data.example.com', 'installedAt' => '2026-09-01T00:00:00+00:00'],
        ]))),
        '*get deployment -n larakube-secrets -o json*' => Process::result(output: (string) json_encode([
            'items' => [
                ['metadata' => ['name' => 'openbao-jobs-example-com', 'annotations' => ['larakube.app/paused-replicas' => '1']], 'spec' => ['replicas' => 0]],
                ['metadata' => ['name' => 'openbao-data-example-com'], 'spec' => ['replicas' => 1]],
            ],
        ])),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0);
    $jobsRow = collect($output)->firstWhere('instance', 'jobs-example-com');
    $dataRow = collect($output)->firstWhere('instance', 'data-example-com');

    expect($jobsRow['paused'])->toBeTrue()
        ->and($dataRow['paused'])->toBeFalse();
});

test('tool:list does not report a running Deployment paused just because a stale pause marker remains', function (): void {
    // Paused means scaled to zero; a marker on a running Deployment doesn't make it paused.
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'installedAt' => '2026-09-01T00:00:00+00:00'],
        ]))),
        '*get deployment -n larakube-secrets -o json*' => Process::result(output: (string) json_encode([
            'items' => [
                ['metadata' => ['name' => 'openbao-jobs-example-com', 'annotations' => ['larakube.app/paused-replicas' => '1']], 'spec' => ['replicas' => 1]],
            ],
        ])),
        '*' => Process::result(output: ''),
    ]);

    Artisan::call('tool:list local --json');

    expect(collect(json_decode(Artisan::output(), true))->firstWhere('tool', 'openbao')['paused'])->toBeFalse();
});

test('tool:list --registry-only never reports paused (unverified)', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'installedAt' => '2026-09-01T00:00:00+00:00'],
        ]))),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --registry-only --json');
    $output = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and(collect($output)->firstWhere('tool', 'openbao')['paused'])->toBeFalse();
});

test('tool:list lists each kind of wiring resource once per namespace, not once per app and feature', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'openbao', 'instance' => 'git-example-com', 'host' => 'git.example.com', 'installedAt' => '2026-09-01T00:00:00+00:00'],
            ['tool' => 'stalwart', 'instance' => 'sign-example-com', 'host' => 'sign.example.com', 'installedAt' => '2026-09-01T00:00:00+00:00'],
        ]))),
        '*' => Process::result(output: ''),
    ]);

    Artisan::call('tool:list local --json');

    Process::assertRanTimes(fn ($process): bool => str_contains((string) $process->command, 'get secret -n larakube-secrets -o name'), 1);
    Process::assertNotRan(fn ($process): bool => preg_match('/get secret [a-z][a-z0-9-]*-(smtp|oidc)\b/', (string) $process->command) === 1);
});

test('tool:list reads wiring from the instance\'s canonical Secret names, the ones the wire commands write', function (): void {
    $matrixSpec = <<<'YAML'
schema: 1
name: Matrix
slug: matrix
version: 1.159.0
category: communication
description: Team chat
namespace: larakube-shared
images:
  synapse:
    repository: matrixdotorg/synapse
    tag: v1.159.0
components:
  - name: synapse
    resources:
      requests: { cpu: 100m, memory: 256Mi }
wiring:
  smtp:
    mode: env
    vars:
      host: SMTP_HOST
  oidc:
    redirect_path: /_synapse/client/oidc/callback
    vars:
      client_id: SYNAPSE_OIDC_CLIENT_ID
manifests:
  - file: manifests/matrix.yaml
YAML;

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ['tool' => 'matrix', 'source' => 'data', 'instance' => 'monitor-example-com', 'host' => 'monitor.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'synapse-app-spec-monitor-example-com', 'installedAt' => '2026-09-01T00:00:00+00:00'],
        ]))),
        '*get configmap*synapse-app-spec-monitor-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $matrixSpec]])),
        '*get secret -n larakube-shared -o name*' => Process::result(output: "secret/synapse-smtp-monitor-example-com\nsecret/synapse-oidc-monitor-example-com\n"),
        '*' => Process::result(output: ''),
    ]);

    Artisan::call('tool:list local --json');
    $row = collect(json_decode(Artisan::output(), true))->firstWhere('tool', 'matrix');

    expect($row['mail'])->toBe('wired')
        ->and($row['sso'])->toBe('wired');
});
