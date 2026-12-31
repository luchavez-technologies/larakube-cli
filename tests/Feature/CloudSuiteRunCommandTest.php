<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function cloudSuiteKubeconfig(TemporaryDirectory $directory): string
{
    $path = $directory->path('installer.kubeconfig');
    file_put_contents($path, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return $path;
}

/** @return array<string, mixed> */
function cloudSuiteResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

test('cloud:suite:run rejects unlisted suites and actions', function (string $suite, string $action): void {
    Process::fake();

    expect(Artisan::call('cloud:suite:run', [
        'suite' => $suite,
        '--action' => $action,
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain("cannot run {$suite}:{$action}");

    Process::assertNothingRan();
})->with([
    'unknown suite' => ['billing', 'status'],
    'unknown backups action' => ['backups', 'nuke'],
    'unknown mail action' => ['mail', 'wipe'],
    'unknown sso action' => ['sso', 'nuke'],
    'openbao export stays cli-only' => ['openbao', 'export'],
    'openbao import stays cli-only' => ['openbao', 'import'],
]);

test('cloud:suite:run requires a kubeconfig', function (): void {
    Process::fake();

    expect(Artisan::call('cloud:suite:run', [
        'suite' => 'backups',
        '--action' => 'status',
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain('kubeconfig');

    Process::assertNothingRan();
});

test('backups init scopes secret env vars, captures recovery passphrase into credentials, and restores env', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*.data.bucket*' => Process::result(output: base64_encode('prod-backups')),
        '*.data.endpoint*' => Process::result(output: base64_encode('https://acct.r2.cloudflarestorage.com')),
        '*.data.access-key*' => Process::result(output: base64_encode('key-id-123')),
        '*.data.secret-key*' => Process::result(output: base64_encode('s3cr3t-k3y')),
        '*.data.passphrase*' => Process::result(output: base64_encode('generated-passphrase-42')),
        '*.data.region*' => Process::result(output: base64_encode('auto')),
    ]);

    $seenSecret = null;
    app(Kernel::class)->registerCommand(new class($seenSecret) extends Command
    {
        protected $signature = 'backup:init {environment=local} {--endpoint=} {--bucket=} {--access-key=} {--region=} {--create-bucket} {--context=} {--json}';

        public function __construct(private ?string &$seenSecret)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->seenSecret = getenv('LARAKUBE_BACKUP_SECRET_KEY') ?: null;
            $cardDir = home_path('.larakube');
            @mkdir($cardDir, 0700, true);
            file_put_contents($cardDir.'/backup-recovery.txt', "passphrase  generated-passphrase-42\n");
            $this->line((string) json_encode(['success' => true]));

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'backup:status {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'configured' => true,
                'destination' => ['endpoint' => 'https://acct.r2.cloudflarestorage.com', 'bucket' => 'prod-backups', 'region' => 'auto'],
                'recoveryCard' => ['exists' => true, 'path' => '/home/runner/.larakube/backup-recovery.txt'],
            ]));

            return 0;
        }
    });

    $payloadPath = $directory->path('init.json');
    file_put_contents($payloadPath, json_encode([
        'endpoint' => 'https://acct.r2.cloudflarestorage.com',
        'bucket' => 'prod-backups',
        'access_key' => 'key-id-123',
        'secret_key' => 's3cr3t-k3y',
        'region' => 'auto',
    ]));

    $exit = Artisan::call('cloud:suite:run', [
        'suite' => 'backups',
        '--action' => 'init',
        '--kubeconfig' => cloudSuiteKubeconfig($directory),
        '--payload-file' => $payloadPath,
        '--json' => true,
    ]);

    $rawOutput = Artisan::output();
    $result = cloudSuiteResult($rawOutput);

    expect($exit)->toBe(0)
        ->and($seenSecret)->toBe('s3cr3t-k3y')
        ->and(getenv('LARAKUBE_BACKUP_SECRET_KEY'))->toBeFalse()
        ->and($result['credentials']['recovery_passphrase'])->toBe('generated-passphrase-42')
        ->and($result['snapshot'])->not->toHaveKey('recoveryCard');
});

test('backups restore requires explicit confirm and valid target', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    $payloadPath = $directory->path('restore.json');
    file_put_contents($payloadPath, json_encode([
        'backup_id' => '2026-12-01-031700',
        'database' => 'app',
        'confirm' => false,
    ]));

    expect(Artisan::call('cloud:suite:run', [
        'suite' => 'backups',
        '--action' => 'restore',
        '--kubeconfig' => cloudSuiteKubeconfig($directory),
        '--payload-file' => $payloadPath,
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain('confirmation');
});

test('MaskedLogOutput redact scrubs registered secrets across all log lines', function (): void {
    $buffer = new Symfony\Component\Console\Output\BufferedOutput;
    $masked = new App\Support\Console\MaskedLogOutput($buffer);
    $masked->redact('super-secret-value-99');

    $masked->writeln('User login created with super-secret-value-99 in cluster');

    $captured = $buffer->fetch();

    expect($captured)->not->toContain('super-secret-value-99')
        ->and($captured)->toContain('••••••');
});

test('mail status strips adminPassword and mail create-account masks password from logs while returning credentials', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'stalwart:show {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode([
                'installed' => true,
                'host' => 'mail.example.com',
                'adminUrl' => 'https://mail.example.com/admin',
                'adminLogin' => 'admin',
                'adminPassword' => 'stalwart-admin-pw-never-snapshot',
                'queue' => 2,
                'relay' => ['configured' => false, 'provider' => 'direct', 'api_key' => 'relay-secret-never-snapshot'],
            ]));

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'mail:domains {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['domains' => [['id' => '1', 'name' => 'example.com', 'accounts' => 1]]]));

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'mail:accounts {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['accounts' => [['email' => 'alice@example.com', 'name' => 'Alice', 'role' => 'User', 'quota' => '1 GB', 'used' => '0 MB']], 'queue' => 2]));

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'mail:status {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['success' => true, 'installed' => true, 'wiredTools' => []]));

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'mail:create {environment=local} {--context=} {--email=} {--name=} {--password=} {--quota=1} {--sso} {--no-sso}';

        public function handle(): int
        {
            $this->line('Provisioned mailbox with '.$this->option('password'));

            return 0;
        }
    });

    $kubeconfig = cloudSuiteKubeconfig($directory);
    $statusExit = Artisan::call('cloud:suite:run', [
        'suite' => 'mail',
        '--action' => 'status',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ]);
    $statusResult = cloudSuiteResult(Artisan::output());

    expect($statusExit)->toBe(0)
        ->and($statusResult['snapshot']['installed'])->toBeTrue()
        ->and($statusResult['snapshot']['domains'][0]['name'])->toBe('example.com')
        ->and(json_encode($statusResult['snapshot']))->not->toContain('stalwart-admin-pw-never-snapshot')
        ->and(json_encode($statusResult['snapshot']))->not->toContain('relay-secret-never-snapshot');

    $payloadPath = $directory->path('mail-create.json');
    file_put_contents($payloadPath, json_encode([
        'email' => 'bob@example.com',
        // A backslash before < or > is what the console formatter rewrites.
        'password' => 'q{#5vdMD$\\>U5Tq\\<od&-x',
        'quota' => 5,
        'sso' => true,
    ]));

    $createExit = Artisan::call('cloud:suite:run', [
        'suite' => 'mail',
        '--action' => 'create-account',
        '--kubeconfig' => $kubeconfig,
        '--payload-file' => $payloadPath,
        '--json' => true,
    ]);
    $rawCreateOutput = Artisan::output();
    $lines = preg_split('/\R/', trim($rawCreateOutput)) ?: [];
    $jsonLine = (string) array_pop($lines);
    $logText = implode("\n", $lines);
    $createResult = (array) json_decode($jsonLine, true);

    // A failure names the command's own error and output, instead of an undefined 'credentials' key.
    expect($createResult)->toHaveKey('credentials', message: 'cloud:suite:run output: '.$rawCreateOutput)
        ->and($createExit)->toBe(0)
        ->and($createResult['credentials']['kind'])->toBe('mailbox_created')
        ->and($createResult['credentials']['email'])->toBe('bob@example.com')
        ->and($createResult['credentials']['password'])->toBe('q{#5vdMD$\\>U5Tq\\<od&-x')
        ->and($logText)->not->toContain($createResult['credentials']['password']);
});

test('sso status and create-user capture generated password and prune/delete-org validate inputs', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'sso:status {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'installed' => true,
                'org' => 'example.com',
                'wiredTools' => [['tool' => 'Grafana', 'slug' => 'grafana', 'instance' => '', 'host' => 'monitor.example.com', 'wired' => true]],
                'grants' => [['email' => 'alice@example.com', 'tool' => 'Grafana', 'slug' => 'grafana', 'role' => 'grafana-admin', 'project' => 'grafana-monitor-example-com']],
                'orgs' => [['name' => 'partner.example', 'orgId' => '123', 'domainVerified' => true]],
                'orphanedProjects' => [],
            ]));

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'sso:create {environment=local} {--context=} {--email=} {--name=} {--password=}';

        public function handle(): int
        {
            $this->line('Password: '.$this->option('password'));

            return 0;
        }
    });

    $kubeconfig = cloudSuiteKubeconfig($directory);
    $payload = $directory->path('sso-user.json');
    file_put_contents($payload, json_encode(['email' => 'carol@example.com']));

    $exit = Artisan::call('cloud:suite:run', [
        'suite' => 'sso',
        '--action' => 'create-user',
        '--kubeconfig' => $kubeconfig,
        '--payload-file' => $payload,
        '--json' => true,
    ]);
    $result = cloudSuiteResult(Artisan::output());

    expect($exit)->toBe(0)
        ->and($result['credentials']['kind'])->toBe('sso_user_created')
        ->and($result['credentials']['email'])->toBe('carol@example.com')
        ->and($result['snapshot']['org'])->toBe('example.com');

    $badDelete = $directory->path('sso-delete.json');
    file_put_contents($badDelete, json_encode(['org' => 'partner.example', 'confirm' => false]));

    expect(Artisan::call('cloud:suite:run', [
        'suite' => 'sso',
        '--action' => 'delete-org',
        '--kubeconfig' => $kubeconfig,
        '--payload-file' => $badDelete,
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain('confirmation');
});

test('sso reset-password hands back the new password once, and never prints it', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'sso:status {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['success' => true, 'installed' => true]));

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'sso:password {environment=local} {--context=} {--email=} {--password=}';

        public function handle(): int
        {
            $this->line('Password: '.$this->option('password'));

            return 0;
        }
    });

    $payload = $directory->path('sso-reset.json');
    file_put_contents($payload, json_encode(['email' => 'dave@example.com', 'password' => 'Chosen-Password-42']));

    $exit = Artisan::call('cloud:suite:run', [
        'suite' => 'sso',
        '--action' => 'reset-password',
        '--kubeconfig' => cloudSuiteKubeconfig($directory),
        '--payload-file' => $payload,
        '--json' => true,
    ]);
    $result = cloudSuiteResult(Artisan::output());

    expect($exit)->toBe(0)
        ->and($result['credentials'])->toBe(['kind' => 'sso_password_reset', 'email' => 'dave@example.com', 'password' => 'Chosen-Password-42'])
        ->and(json_encode($result['log'] ?? ''))->not->toContain('Chosen-Password-42');
});

test('openbao seal requires confirm, grant validates role, and status returns snapshot', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'secrets:status {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'installed' => true,
                'bootstrapped' => true,
                'sealed' => false,
                'staticRoles' => [['tool' => 'Ghost', 'slug' => 'ghost', 'instance' => '', 'role' => 'ghost-db', 'rotationPeriod' => '168h', 'lastRotatedAt' => null, 'wired' => true]],
                'customEnv' => [],
            ]));

            return 0;
        }
    });

    $kubeconfig = cloudSuiteKubeconfig($directory);

    $badSeal = $directory->path('seal.json');
    file_put_contents($badSeal, json_encode(['confirm' => false]));
    expect(Artisan::call('cloud:suite:run', [
        'suite' => 'openbao',
        '--action' => 'seal',
        '--kubeconfig' => $kubeconfig,
        '--payload-file' => $badSeal,
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain('confirmation');

    $badGrant = $directory->path('grant.json');
    file_put_contents($badGrant, json_encode(['app' => 'myapp', 'email' => 'alice@example.com', 'role' => 'superadmin']));
    expect(Artisan::call('cloud:suite:run', [
        'suite' => 'openbao',
        '--action' => 'grant',
        '--kubeconfig' => $kubeconfig,
        '--payload-file' => $badGrant,
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain('developer');

    $statusExit = Artisan::call('cloud:suite:run', [
        'suite' => 'openbao',
        '--action' => 'status',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ]);
    $statusResult = cloudSuiteResult(Artisan::output());

    expect($statusExit)->toBe(0)
        ->and($statusResult['snapshot']['bootstrapped'])->toBeTrue()
        ->and($statusResult['snapshot']['sealed'])->toBeFalse()
        ->and($statusResult['snapshot']['staticRoles'][0]['tool'])->toBe('Ghost');
});

test('cloud:suite:run accepts an empty JSON object payload file and rejects a JSON array', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'backup:status {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['success' => true, 'configured' => false]));

            return 0;
        }
    });

    $kubeconfig = cloudSuiteKubeconfig($directory);

    $emptyObject = $directory->path('empty-object.json');
    file_put_contents($emptyObject, '{}');

    expect(Artisan::call('cloud:suite:run', [
        'suite' => 'backups',
        '--action' => 'status',
        '--kubeconfig' => $kubeconfig,
        '--payload-file' => $emptyObject,
        '--json' => true,
    ]))->toBe(0);

    $jsonArray = $directory->path('array.json');
    file_put_contents($jsonArray, '[]');

    expect(Artisan::call('cloud:suite:run', [
        'suite' => 'backups',
        '--action' => 'status',
        '--kubeconfig' => $kubeconfig,
        '--payload-file' => $jsonArray,
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain('JSON object');
});

test('nested subcommand calling enableJsonMode does not clobber outer jsonOutput stream', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        use App\Traits\EmitsJsonOutput;

        protected $signature = 'secrets:status {environment=local} {--context=} {--json}';

        public function handle(): int
        {
            if ($this->option('json')) {
                $this->enableJsonMode();
            }

            $this->jsonOutput([
                'success' => true,
                'installed' => true,
                'bootstrapped' => true,
                'sealed' => false,
                'staticRoles' => [['tool' => 'Stalwart', 'slug' => 'stalwart', 'instance' => 'default', 'role' => 'stalwart', 'rotationPeriod' => '168h', 'lastRotatedAt' => null, 'wired' => true]],
                'customEnv' => [],
            ]);

            return 0;
        }
    });

    $exit = Artisan::call('cloud:suite:run', [
        'suite' => 'openbao',
        '--action' => 'status',
        '--kubeconfig' => cloudSuiteKubeconfig($directory),
        '--json' => true,
    ]);

    $result = cloudSuiteResult(Artisan::output());

    expect($exit)->toBe(0)
        ->and($result['success'])->toBeTrue()
        ->and($result['snapshot']['installed'])->toBeTrue()
        ->and($result['snapshot']['bootstrapped'])->toBeTrue()
        ->and($result['snapshot']['sealed'])->toBeFalse()
        ->and($result['snapshot']['staticRoles'][0]['slug'])->toBe('stalwart');
});

test('backups for a rented space pass --guest and only the renter public key', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*larakube-backup-config*bucket*' => Process::result(output: base64_encode('renter-backups')),
        '*larakube-backup-config*endpoint*' => Process::result(output: base64_encode('https://acct.r2.cloudflarestorage.com')),
        '*larakube-backup-config*recipient*' => Process::result(output: base64_encode('age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7')),
        '*' => Process::result(output: ''),
    ]);

    $seen = [];
    app(Kernel::class)->registerCommand(new class($seen) extends Command
    {
        protected $signature = 'backup:init {environment=local} {--endpoint=} {--bucket=} {--access-key=} {--region=} {--create-bucket} {--context=} {--guest=} {--recipient=} {--json}';

        public function __construct(private array &$seen)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->seen = ['guest' => $this->option('guest'), 'recipient' => $this->option('recipient')];

            return 0;
        }
    });
    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'backup:status {environment=local} {--context=} {--guest=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['success' => true, 'configured' => true, 'guest' => $this->option('guest')]));

            return 0;
        }
    });

    $payloadPath = $directory->path('init.json');
    file_put_contents($payloadPath, json_encode([
        'guest' => 'abc123',
        'endpoint' => 'https://acct.r2.cloudflarestorage.com',
        'bucket' => 'renter-backups',
        'access_key' => 'key-id-123',
        'secret_key' => 's3cr3t-k3y',
        'recipient' => 'age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7',
    ]));

    $exit = Artisan::call('cloud:suite:run', ['suite' => 'backups', '--action' => 'init', '--kubeconfig' => cloudSuiteKubeconfig($directory), '--payload-file' => $payloadPath, '--json' => true]);
    $result = cloudSuiteResult(Artisan::output());

    expect($exit)->toBe(0)
        ->and($seen)->toBe(['guest' => 'abc123', 'recipient' => 'age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7'])
        ->and($result['credentials'])->toMatchArray(['bucket' => 'renter-backups', 'recipient' => 'age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7'])
        ->and($result['credentials'])->not->toHaveKey('recovery_passphrase')
        ->and($result['snapshot']['guest'])->toBe('abc123');
});

test('a rented space backup refuses a missing public key and actions it cannot have', function (string $action, array $payload, string $error): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);
    $payloadPath = $directory->path('payload.json');
    file_put_contents($payloadPath, json_encode(['guest' => 'abc123'] + $payload));

    expect(Artisan::call('cloud:suite:run', ['suite' => 'backups', '--action' => $action, '--kubeconfig' => cloudSuiteKubeconfig($directory), '--payload-file' => $payloadPath, '--json' => true]))->toBe(1)
        ->and(cloudSuiteResult(Artisan::output())['error'])->toContain($error);
})->with([
    'no public key' => ['init', ['endpoint' => 'https://acct.r2.cloudflarestorage.com', 'bucket' => 'b', 'access_key' => 'k', 'secret_key' => 's'], 'public key is required'],
    'not a public key' => ['init', ['endpoint' => 'https://acct.r2.cloudflarestorage.com', 'bucket' => 'b', 'access_key' => 'k', 'secret_key' => 's', 'recipient' => 'age1nope'], 'not an age public key'],
    'restore without a key' => ['restore', ['confirm' => true, 'backup_id' => '2026-12-01-031700', 'targets' => [['kind' => 'database', 'name' => 'app']]], 'secret key is required'],
    'restore of nothing' => ['restore', ['confirm' => true, 'backup_id' => '2026-12-01-031700', 'identity' => 'AGE-SECRET-KEY-1'.str_repeat('Q', 58)], 'Choose what to restore'],
    'restore of an unknown kind' => ['restore', ['confirm' => true, 'backup_id' => '2026-12-01-031700', 'identity' => 'AGE-SECRET-KEY-1'.str_repeat('Q', 58), 'targets' => [['kind' => 'server', 'name' => 'x']]], 'must be a database'],
    'restore unconfirmed' => ['restore', ['backup_id' => '2026-12-01-031700'], 'explicit confirmation'],
    'app restore unconfirmed' => ['restore-app', ['backup_id' => '2026-12-01-031700'], 'explicit confirmation'],
    'app restore without a key' => ['restore-app', ['confirm' => true, 'backup_id' => '2026-12-01-031700', 'app' => 'n8n', 'from' => 'flow-old', 'into' => 'flow-new'], 'secret key is required'],
    'app restore into a bad name' => ['restore-app', ['confirm' => true, 'backup_id' => '2026-12-01-031700', 'app' => 'n8n', 'from' => 'flow-old', 'into' => 'x; rm'], 'Invalid install target name'],
    'prune' => ['prune', [], 'for a rented space'],
]);

test('a rented space restore runs once per part with the key in a file, and leaves no key behind', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*' => Process::result(output: ''),
    ]);
    $key = 'AGE-SECRET-KEY-1'.str_repeat('Q', 58);

    $seen = [];
    app(Kernel::class)->registerCommand(new class($seen) extends Command
    {
        protected $signature = 'backup:restore {environment=local} {--context=} {--guest=} {--identity=} {--backup=} {--database=} {--volume=} {--storage=} {--secret=} {--force}';

        public function __construct(private array &$seen)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $file = (string) $this->option('identity');
            $this->seen[] = array_filter([
                'guest' => $this->option('guest'), 'backup' => $this->option('backup'), 'database' => $this->option('database'), 'secret' => $this->option('secret'),
                'key' => trim((string) file_get_contents($file)), 'mode' => substr(sprintf('%o', fileperms($file)), -3), 'file' => $file,
            ]);
            $this->line('decrypting with '.trim((string) file_get_contents($file)));

            return 0;
        }
    });
    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'backup:status {environment=local} {--context=} {--guest=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['success' => true, 'configured' => true]));

            return 0;
        }
    });

    $payloadPath = $directory->path('restore.json');
    file_put_contents($payloadPath, json_encode([
        'guest' => 'abc123', 'confirm' => true, 'backup_id' => '2026-12-01-031700', 'identity' => $key,
        'targets' => [['kind' => 'database', 'name' => 'app_db'], ['kind' => 'keys', 'name' => 'app']],
    ]));

    $exit = Artisan::call('cloud:suite:run', ['suite' => 'backups', '--action' => 'restore', '--kubeconfig' => cloudSuiteKubeconfig($directory), '--payload-file' => $payloadPath, '--json' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($seen)->toHaveCount(2)
        ->and($seen[0])->toMatchArray(['guest' => 'abc123', 'backup' => '2026-12-01-031700', 'database' => 'app_db', 'key' => $key, 'mode' => '600'])
        ->and($seen[1])->toMatchArray(['secret' => 'app'])
        ->and(file_exists($seen[0]['file']))->toBeFalse()
        ->and($output)->not->toContain($key);
});

test('a rented space app restore passes the app and both installs through, with the key in a file it removes', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*' => Process::result(output: ''),
    ]);
    $key = 'AGE-SECRET-KEY-1'.str_repeat('Q', 58);

    $seen = [];
    app(Kernel::class)->registerCommand(new class($seen) extends Command
    {
        protected $signature = 'backup:restore-app {environment=local} {--context=} {--guest=} {--identity=} {--backup=} {--app=} {--from=} {--into=} {--force}';

        public function __construct(private array &$seen)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $file = (string) $this->option('identity');
            $this->seen[] = [
                'guest' => $this->option('guest'), 'backup' => $this->option('backup'), 'app' => $this->option('app'), 'from' => $this->option('from'), 'into' => $this->option('into'),
                'force' => $this->option('force'), 'key' => trim((string) file_get_contents($file)), 'mode' => substr(sprintf('%o', fileperms($file)), -3), 'file' => $file,
            ];
            $this->line('decrypting with '.trim((string) file_get_contents($file)));

            return 0;
        }
    });
    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'backup:status {environment=local} {--context=} {--guest=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode(['success' => true, 'configured' => true]));

            return 0;
        }
    });

    $payloadPath = $directory->path('restore-app.json');
    file_put_contents($payloadPath, json_encode([
        'guest' => 'abc123', 'confirm' => true, 'backup_id' => '2026-12-01-031700', 'identity' => $key, 'app' => 'n8n', 'from' => 'flow-old', 'into' => 'flow-new',
    ]));

    $exit = Artisan::call('cloud:suite:run', ['suite' => 'backups', '--action' => 'restore-app', '--kubeconfig' => cloudSuiteKubeconfig($directory), '--payload-file' => $payloadPath, '--json' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($seen)->toHaveCount(1)
        ->and($seen[0])->toMatchArray(['guest' => 'abc123', 'backup' => '2026-12-01-031700', 'app' => 'n8n', 'from' => 'flow-old', 'into' => 'flow-new', 'force' => true, 'key' => $key, 'mode' => '600'])
        ->and(file_exists($seen[0]['file']))->toBeFalse()
        ->and($output)->not->toContain($key);
});

/** Registers a command that answers with the given JSON, or with nothing. */
function cloudSuiteAnswers(string $signature, ?array $answer, int $exit = 0): void
{
    app(Kernel::class)->registerCommand(new class($signature, $answer, $exit) extends Command
    {
        public function __construct(string $signature, private readonly ?array $answer, private readonly int $exit)
        {
            $this->signature = $signature;
            parent::__construct();
        }

        public function handle(): int
        {
            if ($this->answer !== null) {
                $this->line((string) json_encode($this->answer, JSON_PRETTY_PRINT));
            }

            return $this->exit;
        }
    });
}

test('a status that could not be read is an error, never an empty list or "not installed"', function (string $suite, array $answers, string $error): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);
    foreach ($answers as $command => $answer) {
        cloudSuiteAnswers("{$command} {environment=local} {--context=} {--json}", $answer, 1);
    }

    $exit = Artisan::call('cloud:suite:run', [
        'suite' => $suite,
        '--action' => 'status',
        '--kubeconfig' => cloudSuiteKubeconfig($directory),
        '--json' => true,
    ]);
    $result = cloudSuiteResult(Artisan::output());

    expect($exit)->toBe(1)
        ->and($result['success'])->toBeFalse()
        ->and($result['error'])->toContain($error)
        ->and($result)->not->toHaveKey('snapshot');
})->with([
    'mail without its password' => ['mail', ['stalwart:show' => ['installed' => true, 'error' => 'Could not read admin password from secrets.']], 'Could not read admin password'],
    'mailboxes unreachable' => ['mail', [
        'stalwart:show' => ['installed' => true, 'host' => 'mail.example.com'],
        'mail:domains' => ['installed' => true, 'domains' => []],
        'mail:accounts' => ['installed' => true, 'error' => 'Could not connect to the Stalwart API.', 'accounts' => []],
    ], 'Could not read the mailboxes. Could not connect'],
    'sign-in service without an answer' => ['sso', ['sso:status' => null], 'Could not read the sign-in service.'],
    'vault without an answer' => ['openbao', ['secrets:status' => null], 'Could not read the secrets vault.'],
]);

test('a new password is handed back even when the figures can not be read after', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);
    cloudSuiteAnswers('sso:create {environment=local} {--context=} {--email=} {--name=} {--password=}', null);
    cloudSuiteAnswers('sso:status {environment=local} {--context=} {--json}', null, 1);

    $payload = $directory->path('sso-user.json');
    file_put_contents($payload, json_encode(['email' => 'carol@example.com']));

    $exit = Artisan::call('cloud:suite:run', [
        'suite' => 'sso',
        '--action' => 'create-user',
        '--kubeconfig' => cloudSuiteKubeconfig($directory),
        '--payload-file' => $payload,
        '--json' => true,
    ]);
    $result = cloudSuiteResult(Artisan::output());

    expect($exit)->toBe(0)
        ->and($result['credentials']['email'])->toBe('carol@example.com')
        ->and($result['snapshot'])->toBeNull();
});
