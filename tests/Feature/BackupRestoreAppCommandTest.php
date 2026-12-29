<?php

use App\Apps\InstalledApp;
use App\Commands\Backup\BackupRestoreAppCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;

function restoreAppInstall(string $instance, bool $withDatabase = true, string $wiring = ''): InstalledApp
{
    $spec = AppSpec::fromYaml($wiring.<<<'YAML'
schema: 1
name: Flow
slug: flow
version: 1.0.0
category: automation
description: Workflows
namespace: larakube-shared
images:
  flow:
    repository: example/flow
    tag: 1.0.0
    digest: sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd
components:
  - name: flow
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
secrets:
  - key: encryption-key
manifests:
  - file: manifests/shared.yaml
YAML);

    return InstalledApp::fromDataApp($spec, ['tool' => 'flow', 'instance' => $instance, 'host' => "{$instance}.apps.example.com", 'namespace' => 'larakube-guest-abc123', 'source' => 'data'], [
        'bindings' => $withDatabase ? ['postgres' => ['source' => 'commons', 'database' => str_replace('-', '_', $instance), 'password_secret_name' => "{$instance}-database"]] : [],
    ]);
}

/**
 * Runs backup:restore-app with the installs on "this server" given, downloads stood in by empty
 * files, and the restore itself recorded instead of run.
 *
 * @param  list<InstalledApp>  $installed
 */
function restoreAppCommand(array $installed, object $seen): void
{
    app(Kernel::class)->registerCommand(new class($installed, $seen) extends BackupRestoreAppCommand
    {
        /** @param  list<InstalledApp>  $installed */
        public function __construct(private array $installed, private object $seen)
        {
            parent::__construct();
        }

        protected function installedDataAppsForBackup(string $kubectl): array
        {
            return $this->installed;
        }

        protected function prepareIdentity(): bool
        {
            return true;
        }

        protected function fetchItem(array $config, string $stamp, array $item, string $work): bool
        {
            return touch("{$work}/".substr($item['object'], 0, -4));
        }

        protected function restoreMany(string $kubectl, string $work, string $object, array $picked): int
        {
            $this->seen->picked = $picked;
            $this->seen->files = array_map('basename', glob("{$work}/*") ?: []);

            return 0;
        }
    });
}

function restoreAppManifest(bool $owned = true, bool $connected = false): string
{
    $owner = fn (string $role): array => $owned ? ['app' => 'flow', 'instance' => 'flow-old', 'role' => $role] : [];

    return (string) json_encode(['version' => 1, 'taken_at' => '2026-12-24T03:17:00Z', 'encryption' => 'age', 'scope' => 'guest:abc123', 'items' => [
        ['kind' => 'database', 'name' => 'flow_old', 'object' => 'db-flow_old.sql.gz.age', 'bytes' => 2048, ...$owner('postgres')],
        ['kind' => 'secret', 'name' => 'flow-old-credentials', 'object' => 'sec-flow-old-credentials.json.age', 'bytes' => 300, ...$owner('keys')],
        ['kind' => 'database', 'name' => 'other_app', 'object' => 'db-other_app.sql.gz.age', 'bytes' => 100, ...($owned ? ['app' => 'other', 'instance' => 'other-main', 'role' => 'postgres'] : [])],
        ...($connected ? [
            ['kind' => 'secret', 'name' => 'flow-oidc-flow-old', 'object' => 'sec-flow-oidc-flow-old.json.age', 'bytes' => 200, ...$owner('oidc')],
            ['kind' => 'secret', 'name' => 'flow-custom-flow-old', 'object' => 'sec-flow-custom-flow-old.json.age', 'bytes' => 200, ...$owner('custom')],
        ] : []),
    ], 'missing' => [], 'paused' => []]);
}

/**
 * A rented space with its own backup destination, and the manifest of one backup in it.
 *
 * @return array<string, mixed>
 */
function restoreAppFakes(string $manifest): array
{
    $val = fn (string $v) => Process::result(output: base64_encode($v));

    return [
        '*larakube-backup-config*larakube-guest-abc123*bucket*' => $val('renter-backups'),
        '*larakube-backup-config*larakube-guest-abc123*endpoint*' => $val('https://acct.r2.cloudflarestorage.com'),
        '*larakube-backup-config*larakube-guest-abc123*access-key*' => $val('AK'),
        '*larakube-backup-config*larakube-guest-abc123*secret-key*' => $val('SK'),
        '*larakube-backup-config*larakube-guest-abc123*region*' => $val('auto'),
        '*larakube-backup-config*larakube-guest-abc123*recipient*' => $val('age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7'),
        '*manifest.json*' => Process::result(output: $manifest),
        '*' => Process::result(output: ''),
    ];
}

function restoreAppArgs(string $into): string
{
    return "backup:restore-app local --guest=abc123 --context=kiri --backup=2026-12-24-031700 --app=flow --from=flow-old --into={$into} --force --no-interaction";
}

test('one app from a backup goes into another install of it, under that install\'s own names, keys first', function (): void {
    Process::fake(restoreAppFakes(restoreAppManifest()));
    $seen = new stdClass;
    $new = restoreAppInstall('flow-new');
    restoreAppCommand([$new, restoreAppInstall('flow-other')], $seen);

    $this->artisan(restoreAppArgs('flow-new'))->assertExitCode(0);

    $keys = $new->appSpec()->credentialsSecretName('flow-new');
    expect($seen->picked)->toBe([['kind' => 'secret', 'name' => $keys], ['kind' => 'database', 'name' => 'flow_new']])
        ->and($seen->files)->toEqualCanonicalizing(["sec-{$keys}.json", 'db-flow_new.sql.gz']);
});

test('nothing is restored when the install has no place for part of the app', function (): void {
    Process::fake(restoreAppFakes(restoreAppManifest()));
    $seen = new stdClass;
    restoreAppCommand([restoreAppInstall('flow-new', withDatabase: false)], $seen);

    $this->artisan(restoreAppArgs('flow-new'))
        ->assertExitCode(1)
        ->expectsOutputToContain('has no place for: database flow_old');

    expect(isset($seen->picked))->toBeFalse();
});

test('the app has to be installed first', function (): void {
    Process::fake(restoreAppFakes(restoreAppManifest()));
    $seen = new stdClass;
    restoreAppCommand([restoreAppInstall('flow-other')], $seen);

    $this->artisan(restoreAppArgs('flow-new'))
        ->assertExitCode(1)
        ->expectsOutputToContain("isn't installed here as 'flow-new'");
});

test('a backup that does not say which app owns what is refused', function (): void {
    Process::fake(restoreAppFakes(restoreAppManifest(owned: false)));
    $seen = new stdClass;
    restoreAppCommand([restoreAppInstall('flow-new')], $seen);

    $this->artisan(restoreAppArgs('flow-new'))
        ->assertExitCode(1)
        ->expectsOutputToContain('Take a new backup');
});

test('the receiving install can be named by its address', function (): void {
    Process::fake(restoreAppFakes(restoreAppManifest()));
    $seen = new stdClass;
    restoreAppCommand([restoreAppInstall('flow-new')], $seen);

    $this->artisan(restoreAppArgs('flow-new.apps.example.com'))->assertExitCode(0);

    expect(array_column($seen->picked, 'name'))->toContain('flow_new');
});

test('an app\'s sign-on and its owner\'s settings go into the new install with its data', function (): void {
    Process::fake(restoreAppFakes(restoreAppManifest(connected: true)));
    $seen = new stdClass;
    $wiring = "wiring:\n  oidc:\n    env:\n      SSO_CLIENT_ID: '{{ client_id }}'\n";
    $new = restoreAppInstall('flow-new', wiring: $wiring);
    restoreAppCommand([$new], $seen);

    $this->artisan(restoreAppArgs('flow-new'))->assertExitCode(0);

    expect(collect($seen->picked)->where('kind', 'secret')->pluck('name')->all())->toEqualCanonicalizing([
        $new->appSpec()->credentialsSecretName('flow-new'),
        $new->appSpec()->tokenName('oidc', 'flow-new'),
        $new->appSpec()->tokenName('custom', 'flow-new'),
    ]);
});

test('sign-on from a backup is refused by an install whose version cannot be connected to it', function (): void {
    Process::fake(restoreAppFakes(restoreAppManifest(connected: true)));
    $seen = new stdClass;
    restoreAppCommand([restoreAppInstall('flow-new')], $seen);

    $this->artisan(restoreAppArgs('flow-new'))
        ->expectsOutputToContain('has no place for: secret flow-oidc-flow-old')
        ->assertExitCode(1);
});
