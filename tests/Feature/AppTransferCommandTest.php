<?php

use App\Apps\AppResources;
use App\Apps\InstalledApp;
use App\Commands\App\AppTransferCommand;
use App\Enums\DatabaseDriver;
use App\Services\Kubectl;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;

/** `$withFiles`: true for a bucket on the server's shared storage, or the name of one kept outside the server. */
function transferInstall(string $instance, bool $withDatabase = true, bool $loginInKeys = false, bool|string $withFiles = false, string $setup = ''): InstalledApp
{
    $spec = AppSpec::fromYaml($setup.<<<'YAML'
schema: 1
name: Flow
slug: flow
version: 1.0.0
category: automation
description: Workflows
namespace: larakube-flow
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
wiring:
  oidc:
    env:
      SSO_CLIENT_ID: '{{ client_id }}'
manifests:
  - file: manifests/shared.yaml
YAML);

    return InstalledApp::fromDataApp($spec, ['tool' => 'flow', 'instance' => $instance, 'host' => 'flow.example.com', 'namespace' => 'larakube-flow', 'source' => 'data'], [
        'bindings' => ($withDatabase ? ['postgres' => ['source' => 'commons', 'database' => str_replace('-', '_', $instance)] + ($loginInKeys
            ? ['password_secret_name' => $spec->credentialsSecretName($instance), 'password_secret_key' => 'db-password']
            : ['password_secret_name' => "{$instance}-database"])] : []) + match (true) {
                is_string($withFiles) => ['s3' => ['source' => 'external', 'bucket' => $withFiles, 'buckets' => ['storage' => $withFiles], 'internal_url' => 'https://outside.example', 'credentials_secret' => "{$instance}-s3"]],
                $withFiles => ['s3' => ['source' => 'commons', 'bucket' => "{$instance}-files", 'buckets' => ["{$instance}-files"], 'internal_url' => 'http://storage.example', 'credentials_secret' => "{$instance}-s3"]],
                default => [],
            },
    ]);
}

/**
 * Runs app:transfer between an "old" and a "new" server whose installs are given, with reading,
 * pausing and filling recorded instead of run.
 *
 * @param  list<InstalledApp>  $onOld
 * @param  list<InstalledApp>  $onNew
 */
function transferCommand(array $onOld, array $onNew, object $seen, array $unreadable = []): void
{
    $seen->events = [];
    $seen->filled = [];
    $seen->onNew ??= [];
    app(Kernel::class)->registerCommand(new class($onOld, $onNew, $seen, $unreadable) extends AppTransferCommand
    {
        public function __construct(private array $onOld, private array $onNew, private object $seen, private array $unreadable)
        {
            parent::__construct();
        }

        protected function resizer(): AppResources
        {
            return $this->seen->resizer ?? parent::resizer();
        }

        protected function installedDataAppsForBackup(string $kubectl): array
        {
            return str_contains($kubectl, 'old-box') ? $this->onOld : $this->onNew;
        }

        protected function renterBackedUpNamespaces(string $kubectl): array
        {
            return [];
        }

        protected function commonsDatabaseDriver(string $kubectl, string $plexNamespace = 'larakube-plex'): ?DatabaseDriver
        {
            return DatabaseDriver::POSTGRESQL;
        }

        protected function backupVolumeTargets(string $kubectl): array
        {
            return $this->seen->volumes ?? [];
        }

        protected function collectVolumes(string $kubectl, array $targets, string $work, array &$failures): array
        {
            return [];
        }

        protected function isPaused(string $kubectl, InstalledApp $install): bool
        {
            return $this->seen->oldIsPaused ?? false;
        }

        protected function collectDatabases(string $kubectl, DatabaseDriver $driver, array $databases, string $work, array &$failures): void
        {
            foreach ($databases as $db) {
                in_array($db, $this->unreadable, true) ? $failures[] = "database {$db}" : touch("{$work}/db-{$db}.sql.gz");
            }
        }

        protected function collectSecrets(string $kubectl, array $secrets, string $work, array &$failures): void
        {
            foreach ($secrets as $secret) {
                // The old copy was never given hidden settings of its own.
                if (! str_contains($secret['name'], '-custom-')) {
                    file_put_contents("{$work}/sec-{$secret['name']}.json", json_encode(['data' => ['encryption-key' => 'old-key', 'db-password' => 'old-login']]));
                }
            }
        }

        protected function toggle(string $command, string $context, string $domain): bool
        {
            $this->seen->events[] = "{$command} on {$context}";

            return true;
        }

        protected function restoreSecret(string $kubectl, string $work, string $name): bool
        {
            $this->seen->events[] = "fill secret {$name}".(is_file("{$work}/sec-{$name}.json") ? '' : ' (no file)');
            $this->seen->filled[$name] = json_decode((string) @file_get_contents("{$work}/sec-{$name}.json"), true)['data'] ?? null;

            return true;
        }

        protected function freeBytes(string $folder): int
        {
            $this->seen->folder = $folder;

            return $this->seen->freeBytes ?? 100 * 1024 ** 3;
        }

        protected function bucketBytes(string $kubectl, string $namespace, array $bucket): ?int
        {
            return $this->seen->bucketBytes ?? 1024;
        }

        protected function collectBucket(string $kubectl, string $namespace, array $bucket, string $work): bool
        {
            $this->seen->events[] = "read files {$bucket['name']} with {$bucket['secret']}";

            return in_array($bucket['name'], $this->unreadable, true) ? false : touch("{$work}/bkt-{$bucket['name']}.tar.gz");
        }

        protected function restoreBucket(string $kubectl, string $namespace, array $bucket, string $work): bool
        {
            $this->seen->events[] = "fill files {$bucket['name']} with {$bucket['secret']}".(is_file("{$work}/bkt-{$bucket['name']}.tar.gz") ? '' : ' (no file)');

            return true;
        }

        protected function secretData(string $kubectl, string $namespace, string $name): array
        {
            return $this->seen->onNew[$name] ?? [];
        }

        protected function restoreDatabase(string $kubectl, string $work, string $database): bool
        {
            $this->seen->events[] = "fill database {$database}".(is_file("{$work}/db-{$database}.sql.gz") ? '' : ' (no file)');

            return true;
        }

        protected function restartToolParts(Kubectl $cluster, string $domain, string $guest = ''): array
        {
            $this->seen->events[] = 'restart new';

            return ['success' => true];
        }

        protected function runSetupJob(Kubectl $cluster, string $namespace, array $job): bool
        {
            $this->seen->events[] = "run {$job['kind']} {$job['metadata']['name']} in {$namespace}";

            return $this->seen->setupWorks ?? true;
        }
    });
}

function transferArgs(): string
{
    return 'app:transfer production --app=flow --domain=flow.example.com --from-context=old-box --context=new-box --force --no-interaction';
}

function transferIngressFakes(): array
{
    return [
        '*get ingress -n*' => Process::result(output: json_encode(['items' => [
            ['metadata' => ['name' => 'flow-web'], 'spec' => ['rules' => [['host' => 'flow.example.com']]]],
            ['metadata' => ['name' => 'other'], 'spec' => ['rules' => [['host' => 'other.example.com']]]],
        ]])),
        '*' => Process::result(output: ''),
    ];
}

test('files in shared storage move too, read and filled with each copy\'s own key, after keys and the database', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old', withFiles: true)], [transferInstall('flow-new', withFiles: true)], $seen);

    $this->artisan(transferArgs())->assertExitCode(0);

    expect($seen->events[0])->toBe('read files flow-old-files with flow-old-s3')
        ->and($seen->events[1])->toBe('tool:pause on old-box')
        ->and(array_slice($seen->events, -3))->toBe(['fill database flow_new', 'fill files flow-new-files with flow-new-s3', 'restart new']);
});

test('files move between two servers\' own storage even when both call the bucket and its address the same', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow', withFiles: true)], [transferInstall('flow', withFiles: true)], $seen);

    $this->artisan(transferArgs())->assertExitCode(0);

    expect($seen->events)->toContain('read files flow-files with flow-s3')
        ->and($seen->events)->toContain('fill files flow-files with flow-s3');
});

test('files on the old server go into the new copy\'s bucket outside its server', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old', withFiles: true)], [transferInstall('flow-new', withFiles: 'flow-outside')], $seen);

    $this->artisan(transferArgs())->assertExitCode(0);

    expect($seen->events[0])->toBe('read files flow-old-files with flow-old-s3')
        ->and($seen->events)->toContain('fill files flow-outside with flow-new-s3');
});

test('files both copies keep in the same bucket outside their servers stay where they are', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old', withFiles: 'flow-outside')], [transferInstall('flow-new', withFiles: 'flow-outside')], $seen);

    $this->artisan(transferArgs())->assertExitCode(0);

    expect(array_filter($seen->events, fn (string $event): bool => str_contains($event, 'files')))->toBeEmpty()
        ->and($seen->events)->toContain('fill database flow_new');
});

test('a move stops before changing anything when the shared-storage files are too many or can\'t be read', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    $seen->bucketBytes = 6 * 1024 ** 3;
    transferCommand([transferInstall('flow-old', withFiles: true)], [transferInstall('flow-new', withFiles: true)], $seen);

    $this->artisan(transferArgs())->expectsOutputToContain('more than a move carries')->assertExitCode(1);
    expect($seen->events)->toBe([]);

    $seen = new stdClass;
    transferCommand([transferInstall('flow-old', withFiles: true)], [transferInstall('flow-new', withFiles: true)], $seen, ['flow-old-files']);

    $this->artisan(transferArgs())->expectsOutputToContain('Could not read from the old server')->assertExitCode(1);
    expect($seen->events)->toBe(['read files flow-old-files with flow-old-s3']);
});

test('an app too big for this machine is refused before anything is read or paused', function (int $free, bool $fits): void {
    Process::fake([
        '*pg_database_size*' => Process::result(output: 'flow_old|'.(2 * 1024 ** 3)."\nother|".(50 * 1024 ** 3)."\n"),
        '*du -sk*' => Process::result(output: (1024 ** 2)."\t/data\n"),
        ...transferIngressFakes(),
    ]);
    $seen = new stdClass;
    $seen->freeBytes = $free * 1024 ** 3;
    $seen->bucketBytes = 1024 ** 3;
    $disk = "backup:\n  volumes:\n    - claim: data\n      deployment: flow\n      container: flow\n      paths: [/data]\n";
    $seen->volumes = [['name' => 'flow-data-flow-old', 'namespace' => 'larakube-flow', 'deployment' => 'flow', 'container' => 'flow', 'paths' => ['/data']]];
    transferCommand([transferInstall('flow-old', withFiles: true, setup: $disk)], [transferInstall('flow-new', withFiles: true, setup: $disk)], $seen);

    $run = $this->artisan(transferArgs());
    $fits ? $run->assertExitCode(0) : $run->expectsOutputToContain('Nothing was changed')->assertExitCode(1);
    unset($run);

    expect($seen->events === [])->toBe(! $fits)
        ->and($seen->folder)->toStartWith(home_path('.larakube/moves/'));
})->with(['too big' => [4, false], 'fits' => [5, true]]);

test('a database login the new server gave the new copy is kept when its keys are filled', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    $new = transferInstall('flow-new', loginInKeys: true);
    $keys = $new->appSpec()->credentialsSecretName('flow-new');
    $seen->onNew = [$keys => ['encryption-key' => 'new-key', 'db-password' => 'new-login']];
    transferCommand([transferInstall('flow-old', loginInKeys: true)], [$new], $seen);

    $this->artisan(transferArgs())->assertExitCode(0);

    expect($seen->filled[$keys])->toBe(['encryption-key' => 'old-key', 'db-password' => 'new-login']);
});

test('a move stops before filling anything when the new copy\'s database login can\'t be read', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old', loginInKeys: true)], [transferInstall('flow-new', loginInKeys: true)], $seen);

    $this->artisan(transferArgs())->expectsOutputToContain('database login')->assertExitCode(1);

    expect($seen->events)->toBe(['tool:pause on old-box']);
});

test('an app moves to its install on another server: read, pause the old one, fill keys first, then the address', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    $new = transferInstall('flow-new');
    transferCommand([transferInstall('flow-old')], [$new], $seen);

    $this->artisan(transferArgs())
        ->expectsOutputToContain('::step checking')
        ->expectsOutputToContain('::step copying')
        ->expectsOutputToContain('::step pausing')
        ->expectsOutputToContain('::step filling')
        ->expectsOutputToContain('::step address')
        ->assertExitCode(0);

    $spec = $new->appSpec();
    expect($seen->events)->toBe([
        'tool:pause on old-box',
        'fill secret '.$spec->credentialsSecretName('flow-new'),
        'fill secret '.$spec->tokenName('oidc', 'flow-new'),
        'fill database flow_new',
        'restart new',
    ]);

    // Only the old copy's Ingress for this address goes, and it is kept first.
    Process::assertRan(fn ($p) => str_contains($p->command, 'old-box') && str_contains($p->command, 'delete ingress') && str_contains($p->command, 'flow-web'));
    Process::assertNotRan(fn ($p) => str_contains($p->command, 'delete ingress') && str_contains($p->command, "'other'"));
    Process::assertNotRan(fn ($p) => str_contains($p->command, 'new-box') && str_contains($p->command, 'delete ingress'));
});

test('every address the app answers on is given up, and what an earlier try released stays kept', function (): void {
    $labels = fn (string $tool, string $instance): array => ['luchtech.dev/tool' => $tool, 'luchtech.dev/instance' => $instance];
    $ingress = fn (string $name, string $host, array $labels): array => ['metadata' => ['name' => $name, 'labels' => $labels], 'spec' => ['rules' => [['host' => $host]]]];
    $kept = null;
    Process::fake([
        '*get ingress -n*' => Process::result(output: json_encode(['items' => [
            $ingress('flow-web', 'flow.example.com', $labels('flow', 'flow-old')),
            $ingress('flow-auth', 'auth.flow.example.com', $labels('flow', 'flow-old')),
            $ingress('flow-second', 'flow.example.org', $labels('flow', 'flow-second')),
            $ingress('other', 'other.example.com', $labels('other', 'flow-old')),
        ]])),
        '*get configmap*released-address*' => Process::result(output: json_encode(['data' => ['ingresses.json' => json_encode([$ingress('flow-admin', 'admin.flow.example.com', [])])]])),
        '*apply -f -*' => function ($process) use (&$kept) {
            $applied = json_decode((string) $process->input, true);
            if (($applied['kind'] ?? null) === 'ConfigMap') {
                $kept = array_column(array_column(json_decode($applied['data']['ingresses.json'], true), 'metadata'), 'name');
            }

            return Process::result(output: '');
        },
        '*' => Process::result(output: ''),
    ]);
    transferCommand([transferInstall('flow-old')], [transferInstall('flow-new')], new stdClass);

    $this->artisan(transferArgs())->assertExitCode(0);

    expect($kept)->toBe(['flow-admin', 'flow-web', 'flow-auth']);
    foreach (['flow-web' => true, 'flow-auth' => true, 'flow-second' => false, 'other' => false] as $name => $goes) {
        $deletes = fn ($p): bool => str_contains($p->command, 'delete ingress') && str_contains($p->command, "'{$name}'");
        $goes ? Process::assertRan($deletes) : Process::assertNotRan($deletes);
    }
});

/** A package whose one setup step sets something the app reads only when it starts, or not. */
function transferSetupYaml(bool $restart): string
{
    $restart = $restart ? 'true' : 'false';

    return <<<YAML
setup:
  - name: point-at-storage
    method: POST
    path: /settings
    auth:
      scheme: basic
      username: admin
      secret_key: encryption-key
    restart: {$restart}
    skip_when:
      method: GET
      path: /settings
      status: 204

YAML;
}

test('the new copy runs its setup steps again once it holds the old data, and restarts when a step asks for it', function (bool $restart, array $after): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    $new = transferInstall('flow-new', setup: transferSetupYaml($restart));
    transferCommand([transferInstall('flow-old', setup: transferSetupYaml($restart))], [$new], $seen);

    $this->artisan(transferArgs())->assertExitCode(0);

    expect(array_slice($seen->events, -count($after)))->toBe($after);
})->with([
    'the app reads it only at start' => [true, ['fill database flow_new', 'restart new', 'run Job flow-setup-flow-new in larakube-flow', 'restart new']],
    'the app reads it live' => [false, ['fill database flow_new', 'restart new', 'run Job flow-setup-flow-new in larakube-flow']],
]);

test('a move stops with the address still on the old server when the setup steps fail on the new copy', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    $seen->setupWorks = false;
    transferCommand([transferInstall('flow-old', setup: transferSetupYaml(true))], [transferInstall('flow-new', setup: transferSetupYaml(true))], $seen);

    $this->artisan(transferArgs())
        ->expectsOutputToContain('setup steps did not finish')
        ->assertExitCode(1);

    Process::assertNotRan(fn ($p) => str_contains($p->command, 'delete ingress'));
});

test('a second try starts the paused old copy and waits until its files can be read', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    $seen->oldIsPaused = true;
    $seen->volumes = [
        ['name' => 'flow-data', 'namespace' => 'larakube-flow', 'deployment' => 'flow-web'],
        ['name' => 'flow-extra', 'namespace' => 'larakube-flow', 'deployment' => 'flow-web'],
        ['name' => 'other-data', 'namespace' => 'larakube-other', 'deployment' => 'other'],
    ];
    transferCommand([transferInstall('flow')], [transferInstall('flow')], $seen);

    $this->artisan(transferArgs());

    expect($seen->events[0])->toBe('tool:resume on old-box');
    Process::assertRanTimes(fn ($process): bool => str_contains((string) $process->command, "rollout status 'deploy/flow-web'") && str_contains((string) $process->command, 'old-box'), 1);
    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->command, 'deploy/other'));
});

test('the app has to be installed on the new server first, and nothing is paused', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old')], [], $seen);

    $this->artisan(transferArgs())
        ->expectsOutputToContain("isn't installed at flow.example.com on the new server yet")
        ->assertExitCode(1);

    expect($seen->events)->toBe([]);
});

test('nothing is moved when the new install has no place for part of the app', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old')], [transferInstall('flow-new', withDatabase: false)], $seen);

    $this->artisan(transferArgs())
        ->expectsOutputToContain('has no place for: database flow_old')
        ->assertExitCode(1);

    expect($seen->events)->toBe([]);
});

test('the old copy is left running when its data cannot be read', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old')], [transferInstall('flow-new')], $seen, unreadable: ['flow_old']);

    $this->artisan(transferArgs())
        ->expectsOutputToContain('Could not read from the old server: database flow_old')
        ->assertExitCode(1);

    expect($seen->events)->toBe([]);
    Process::assertNotRan(fn ($p) => str_contains($p->command, 'delete ingress'));
});

test('moving to the server the app is already on is refused', function (): void {
    Process::fake(['*' => Process::result(output: '')]);
    $seen = new stdClass;
    transferCommand([transferInstall('flow-old')], [transferInstall('flow-new')], $seen);

    $this->artisan('app:transfer production --app=flow --domain=flow.example.com --from-context=old-box --context=old-box --force --no-interaction')
        ->expectsOutputToContain('already on that server')
        ->assertExitCode(1);
});

test('the limits its owner set on the old copy are set on the new one, and one that does not fit does not stop the move', function (): void {
    Process::fake(transferIngressFakes());
    $seen = new stdClass;
    $seen->resizer = Mockery::mock(AppResources::class);
    $seen->resizer->shouldReceive('change')->once()->withArgs(fn (...$given): bool => $given[5] === ['flow/web' => ['memory' => '9000Mi']])
        ->andThrow(new InvalidArgumentException('more than there is'));
    $seen->resizer->shouldReceive('change')->once()->withArgs(fn (Kubectl $cluster, ...$given): bool => $cluster->context === 'new-box' && $given[2]['instance'] === 'flow-new' && $given[4] === ['flow/worker' => ['cpu' => '500m']]);
    $old = transferInstall('flow-old');
    $old = InstalledApp::fromDataApp($old->appSpec(), $old->registryRow(), [...$old->meta(), 'limits' => ['flow/web' => ['memory' => '9000Mi'], 'flow/worker' => ['cpu' => '500m']]]);
    transferCommand([$old], [transferInstall('flow-new')], $seen);

    $this->artisan(transferArgs())->expectsOutputToContain('flow/web was not carried over')->assertExitCode(0);
});
