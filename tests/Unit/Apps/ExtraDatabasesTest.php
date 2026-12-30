<?php

use App\Apps\Commons\CommonsClaims;
use App\Apps\Commons\DatabaseHandler;
use App\Apps\CommonsAllocator;
use App\Apps\InstalledApp;
use App\Apps\ManifestRenderer;
use App\Apps\OidcDiscovery;
use App\Apps\RenderContext;
use App\Commands\Backup\BackupRestoreCommand;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\GuestBackup;
use App\Services\Kubectl;
use App\Traits\InteractsWithBackup;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function extraDatabasesSpec(string $extra = '[auth]'): AppSpec
{
    static $keep = [];
    $keep[] = $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($dir->path('manifests/shared.yaml'), "apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: \${name}\n  namespace: \${namespace}\ndata:\n  main: \${requires.database.database}\n  auth: \${requires.database.extra.auth}\n");
    file_put_contents($dir->path('app.yaml'), <<<YAML
schema: 1
name: Chat
slug: chat
version: 1.0.0
category: communication
description: Two databases
namespace: larakube-shared
images:
  chat:
    repository: example/chat
    tag: 1.0.0
requires:
  database:
    engines: [postgres]
    extra: {$extra}
components:
  - name: chat
hosts:
  - prefix: chat
    port: 80
  - prefix: signin
    port: 80
    subdomain: true
wiring:
  oidc:
    host: signin
    redirect_path: /callback
manifests:
  - file: manifests/shared.yaml
YAML);

    return AppSpec::fromDirectory($dir->path());
}

/** @return array<string, mixed> */
function extraDatabasesBinding(): array
{
    return ['source' => 'commons', 'engine' => 'postgres', 'database' => 'chat_talk', 'user' => 'chat_talk', 'extra' => ['auth' => 'chat_auth_talk'], 'password_secret_name' => 'chat-database-talk', 'password_secret_key' => 'DB_PASSWORD', 'host' => 'postgres', 'port' => '5432'];
}

function extraDatabasesAllocate(array $bindings = []): array
{
    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['services' => ['postgres' => ['enabled' => true]]])),
        '*' => Process::result(),
    ]);

    return (new CommonsAllocator(handlers: ['database' => new DatabaseHandler(fn (): LoginResult => LoginResult::ok(LoginOwner::CLUSTER))]))
        ->allocate(Kubectl::forContext('larakube-test'), extraDatabasesSpec(), 'larakube-shared', 'talk', $bindings, false);
}

test('an extra database is created for the app\'s own login and saved with its bindings', function (): void {
    expect(extraDatabasesAllocate()['database'])->toMatchArray(['database' => 'chat_talk', 'user' => 'chat_talk', 'extra' => ['auth' => 'chat_auth_talk']]);

    Process::assertRan(fn (PendingProcess $process): bool => str_contains((string) $process->command, 'plex-registry'));
});

test('a database a newer package added is created for an install that has only the main one', function (): void {
    $bound = array_diff_key(extraDatabasesBinding(), ['extra' => true]);

    expect(extraDatabasesAllocate(['database' => $bound])['database']['extra'])->toBe(['auth' => 'chat_auth_talk'])
        ->and(fn () => extraDatabasesAllocate(['database' => ['database' => 'someone_elses'] + $bound]))->toThrow(RuntimeException::class, "can't get one beside 'someone_elses'");
});

test('an install that already has its databases is left as it is', function (): void {
    $bindings = ['database' => ['database' => 'old_chat', 'extra' => ['auth' => 'old_signin']] + extraDatabasesBinding()];

    expect(extraDatabasesAllocate($bindings))->toBe($bindings);
});

test('a manifest reads the extra database by name, as the install recorded it', function (array $bindings, string $expected): void {
    $rendered = (new ManifestRenderer)->render(extraDatabasesSpec(), new RenderContext(host: 'talk.example.com', instance: 'talk', environment: 'production', bindings: $bindings));

    expect(collect($rendered->documents)->firstWhere('kind', 'ConfigMap')['data']['auth'])->toBe($expected);
})->with([
    'its Commons name' => [['database' => ['source' => 'commons']], 'chat_auth_talk'],
    'a recorded name' => [['database' => ['source' => 'commons', 'database' => 'old_chat', 'extra' => ['auth' => 'old_signin']]], 'old_signin'],
]);

test('removing the app releases the extra databases before the login that owns them', function (): void {
    expect(CommonsClaims::fromBindings(['database' => extraDatabasesBinding()]))->toBe(['chat_auth_talk', 'chat_talk']);
});

test('people signing in on a subdomain are sent back to it', function (): void {
    expect((new OidcDiscovery)->redirectUri('talk.example.com', extraDatabasesSpec()))->toBe('https://signin.talk.example.com/callback')
        ->and((new OidcDiscovery)->redirectUris('talk.example.com', extraDatabasesSpec()))->toBe(['https://signin.talk.example.com/callback']);
});

test('backups own each database by what it is to the app, and a restore gives the extra one its login', function (): void {
    $app = InstalledApp::fromDataApp(extraDatabasesSpec(), ['tool' => 'chat', 'instance' => 'talk', 'namespace' => 'larakube-guest-abc123', 'source' => 'data'], ['bindings' => ['database' => extraDatabasesBinding()]]);
    $reader = new class($app)
    {
        use InteractsWithBackup;

        public function __construct(private readonly InstalledApp $installed) {}

        public function owners(): array
        {
            return $this->backupItemOwners('kubectl');
        }

        protected function installedDataAppsForBackup(string $kubectl): array
        {
            return [$this->installed];
        }
    };
    $restore = new class($app) extends BackupRestoreCommand
    {
        public function __construct(private readonly InstalledApp $installed)
        {
            parent::__construct();
        }

        public function loginOf(string $database): ?string
        {
            return $this->extraDatabaseLogin('kubectl', $database);
        }

        protected function installedDataAppsForBackup(string $kubectl): array
        {
            return [$this->installed];
        }
    };

    expect(collect($reader->owners())->map(fn (array $owner): string => $owner['role'])->only(['database:chat_talk', 'database:chat_auth_talk'])->all())
        ->toBe(['database:chat_talk' => 'database', 'database:chat_auth_talk' => 'database.auth'])
        ->and($restore->loginOf('chat_auth_talk'))->toBe('chat_talk')
        ->and($restore->loginOf('chat_talk'))->toBeNull();
});

test('a renter\'s backup covers every database of the app', function (): void {
    Process::fake(['*' => Process::result(output: 'postgres:17-alpine')]);
    $app = InstalledApp::fromDataApp(extraDatabasesSpec(), ['tool' => 'chat', 'instance' => 'talk', 'namespace' => 'larakube-guest-abc123', 'source' => 'data'], ['bindings' => ['database' => extraDatabasesBinding()]]);
    $backup = new class($app) extends GuestBackup
    {
        public function __construct(private readonly InstalledApp $installed) {}

        protected function installedDataAppsForBackup(string $kubectl): array
        {
            return [$this->installed];
        }
    };

    $databases = $backup->plan('kubectl', 'abc123')['databases'];

    expect(array_column($databases, 'database'))->toBe(['chat_talk', 'chat_auth_talk'])
        ->and(array_column($databases, 'user'))->toBe(['chat_talk', 'chat_talk']);
});
