<?php

use App\Enums\DatabaseDriver;
use App\Http\Integrations\OpenBao\Requests\DynamicNoBodyRequest;
use App\Http\Integrations\OpenBao\Requests\DynamicRequest;
use App\Services\Databases\DatabaseLogin;
use App\Services\Databases\DatabaseLogins;
use App\Services\Databases\LoginDelivery;
use App\Services\Databases\LoginOwner;
use App\Services\PlexService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

beforeEach(fn () => MockClient::destroyGlobal());

function databaseLoginsGoApp(): DatabaseLogin
{
    return new DatabaseLogin(
        driver: DatabaseDriver::POSTGRESQL,
        database: 'go_high_local',
        role: 'go_high_local',
        deliveries: [new LoginDelivery(namespace: 'go-high-local', databaseUrl: true)],
    );
}

function databaseLoginsUrl(string $password): string
{
    return base64_encode('postgresql://go_high_local:'.$password.'@postgres.larakube-plex.svc.cluster.local:5432/go_high_local');
}

/**
 * A cluster without OpenBao, whose owner Secret already holds 'known-pw'.
 *
 * @param  array<string, mixed>  $overrides
 */
function databaseLoginsClusterFakes(array $overrides = []): void
{
    Process::fake(array_merge([
        '*get configmap larakube-database-logins*' => '',
        '*get secret login-postgres-go-high-local*' => base64_encode('known-pw'),
        '*read -r PGPASSWORD*' => Process::result(output: "1\n"),
        '*get secret database-login*--ignore-not-found*' => 'secret/database-login',
        '*get secret database-login*DB_PASSWORD*' => base64_encode('known-pw'),
        '*get secret database-login*DATABASE_URL*' => databaseLoginsUrl('known-pw'),
        '*patch secret database-login*' => 'patched',
        '*patch configmap larakube-database-logins*' => 'patched',
        '*' => '',
    ], $overrides));
}

test('without OpenBao, the cluster owns the login, delivers it and proves it logs in', function (): void {
    databaseLoginsClusterFakes();

    $result = (new DatabaseLogins(new PlexService, localCluster: true))->ensure(databaseLoginsGoApp());

    expect($result->ok)->toBeTrue()
        ->and($result->owner)->toBe(LoginOwner::CLUSTER);

    Process::assertRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'patch secret database-login')
        && str_contains((string) $p->input, base64_encode('known-pw'))
        && str_contains((string) $p->input, databaseLoginsUrl('known-pw')));
    Process::assertRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'sh -c')
        && str_contains((string) $p->command, 'read -r PGPASSWORD')
        && $p->input === "known-pw\n");
    Process::assertRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'patch configmap larakube-database-logins')
        && str_contains((string) $p->input, '\"owner\":\"cluster\"'));
});

test('a password that does not log in fails the login and records nothing', function (): void {
    databaseLoginsClusterFakes([
        '*read -r PGPASSWORD*' => Process::result(errorOutput: 'FATAL: password authentication failed', exitCode: 2),
    ]);

    $result = (new DatabaseLogins(new PlexService, localCluster: true))->ensure(databaseLoginsGoApp());

    expect($result->ok)->toBeFalse()
        ->and($result->failedStep)->toBe('check')
        ->and($result->reason)->toContain('password authentication failed');

    Process::assertNotRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'larakube-database-logins')
        && ! str_contains((string) $p->command, 'get configmap'));
});

test('a DATABASE_URL carrying a different password than DB_PASSWORD fails the check', function (): void {
    databaseLoginsClusterFakes([
        '*get secret database-login*DATABASE_URL*' => databaseLoginsUrl('stale-pw'),
    ]);

    $result = (new DatabaseLogins(new PlexService, localCluster: true))->check(databaseLoginsGoApp());

    // No record yet: check() is read-only and says so instead of guessing an owner.
    expect($result->ok)->toBeFalse()->and($result->failedStep)->toBe('record');

    databaseLoginsClusterFakes([
        '*get configmap larakube-database-logins*' => json_encode(['data' => ['postgres.go_high_local' => json_encode(['owner' => 'cluster'])]]),
        '*get secret database-login*DATABASE_URL*' => databaseLoginsUrl('stale-pw'),
    ]);

    $result = (new DatabaseLogins(new PlexService, localCluster: true))->check(databaseLoginsGoApp());

    expect($result->ok)->toBeFalse()
        ->and($result->reason)->toContain("DATABASE_URL whose password doesn't match");
});

test('a login that cannot reach OpenBao says to wait, not to set the login up again', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get configmap larakube-database-logins*' => json_encode(['data' => ['postgres.go_high_local' => json_encode(['owner' => 'openbao'])]]),
        '*get secret openbao-secrets-secrets-example-com*--no-headers*' => 'openbao-secrets-secrets-example-com',
        '*get secret openbao-secrets-secrets-example-com*root-token*' => base64_encode('s.test-token'),
        '*port-forward*' => '',
        '*' => '',
    ]);
    Saloon::fake([DynamicNoBodyRequest::class => MockResponse::make([], 502)]);

    $result = (new DatabaseLogins(new PlexService, localCluster: true))->ensure(databaseLoginsGoApp());

    expect($result->ok)->toBeFalse()
        ->and($result->reason)->toStartWith("OpenBao isn't answering: HTTP 502")
        ->and($result->fix)->toContain('Wait a minute')->not->toContain('plex:join');
});

test('an OpenBao-owned login stops when OpenBao is sealed, and never writes a password itself', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get configmap larakube-database-logins*' => json_encode(['data' => ['postgres.go_high_local' => json_encode(['owner' => 'openbao'])]]),
        '*get secret openbao-secrets-secrets-example-com*--no-headers*' => 'openbao-secrets-secrets-example-com',
        '*get secret openbao-secrets-secrets-example-com*root-token*' => base64_encode('s.test-token'),
        '*get secret openbao-secrets-secrets-example-com*unseal-key*' => '',
        '*port-forward*' => '',
        '*' => '',
    ]);
    Saloon::fake([
        DynamicNoBodyRequest::class => openBaoFake(['*/v1/sys/seal-status' => ['sealed' => true]]),
        DynamicRequest::class => MockResponse::make([], 500),
    ]);

    $result = (new DatabaseLogins(new PlexService, localCluster: true))->ensure(databaseLoginsGoApp());

    expect($result->ok)->toBeFalse()
        ->and($result->owner)->toBe(LoginOwner::OPENBAO)
        ->and($result->failedStep)->toBe('openbao')
        ->and($result->fix)->toBe('larakube secrets:unseal');

    Process::assertNotRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'deploy/postgres'));
    Process::assertNotRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'secret database-login'));
});

test('with OpenBao, a new login is handed to a static role and delivered through an ExternalSecret', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get configmap larakube-database-logins*' => '',
        '*get deployment openbao-secrets-example-com*' => 'openbao-secrets-example-com 1/1',
        '*get secret openbao-secrets-secrets-example-com*--no-headers*' => 'openbao-secrets-secrets-example-com',
        '*get secret openbao-secrets-secrets-example-com*root-token*' => base64_encode('s.test-token'),
        '*port-forward*' => '',
        '*cat /var/run/secrets/kubernetes.io/serviceaccount/ca.crt*' => 'CA',
        '*read -r PGPASSWORD*' => Process::result(output: "1\n"),
        '*get externalsecret database-login-db*refreshTime*' => Process::sequence()->push('')->push('2026-12-10T10:00:00Z')->dontFailWhenEmpty(),
        '*get externalsecret database-login-db*status}*' => 'True',
        '*get externalsecret database-login-db*reason}*' => 'SecretSynced',
        '*get secret database-login*--ignore-not-found*' => '',
        '*get secret database-login*DB_PASSWORD*' => base64_encode('bao-pw'),
        '*get secret database-login*DATABASE_URL*' => databaseLoginsUrl('bao-pw'),
        '*' => '',
    ]);
    Saloon::fake([
        DynamicNoBodyRequest::class => openBaoFake([
            '*/v1/sys/seal-status' => ['sealed' => false],
            '*/v1/sys/mounts' => ['data' => ['database/' => ['type' => 'database']]],
            '*/v1/database/config/plex-postgres' => ['data' => ['plugin_name' => 'postgresql-database-plugin']],
            '*/v1/sys/auth' => ['data' => ['kubernetes/' => ['type' => 'kubernetes']]],
            '*/v1/database/static-roles/*' => MockResponse::make([], 404),
        ]),
        DynamicRequest::class => MockResponse::make([], 204),
    ]);

    $result = (new DatabaseLogins(new PlexService, localCluster: true))->ensure(databaseLoginsGoApp());

    expect($result->reason)->toBeNull()->and($result->ok)->toBeTrue()->and($result->owner)->toBe(LoginOwner::OPENBAO);

    Saloon::assertSent(fn ($request) => $request instanceof DynamicRequest
        && $request->resolveEndpoint() === '/v1/database/static-roles/tenant-go_high_local'
        && $request->body()->get('username') === 'go_high_local'
        && $request->body()->get('rotation_period') === DatabaseLogins::LOCAL_ROTATION);
    Process::assertRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'apply')
        && str_contains((string) $p->input, 'database/static-creds/tenant-go_high_local')
        && str_contains((string) $p->input, 'name: database-login'));
    Process::assertNotRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'patch secret database-login'));
});

test('a login owned by OpenBao gets tenant SQL that never sets its password', function (): void {
    $postgres = DatabaseDriver::POSTGRESQL->commonsTenantSql('app', 'app', null);
    $mysql = DatabaseDriver::MYSQL->commonsTenantSql('app', 'app', null);

    expect($postgres)->toContain('CREATE ROLE "app" LOGIN;')
        ->not->toContain('PASSWORD')
        ->and($mysql)->toContain("CREATE USER IF NOT EXISTS 'app'@'%' IDENTIFIED BY")
        ->not->toContain('ALTER USER');
});

test('a recorded login is rebuilt from its record, and rotating a cluster-owned one replaces the owner password', function (): void {
    $record = json_encode(['data' => ['postgres.go_high_local' => json_encode([
        'owner' => 'cluster',
        'database' => 'go_high_local',
        'deliveries' => [['namespace' => 'go-high-local', 'secret' => 'database-login', 'password_key' => 'DB_PASSWORD', 'database_url' => true]],
    ])]]);
    databaseLoginsClusterFakes(['*get configmap larakube-database-logins*' => $record]);

    $logins = new DatabaseLogins(new PlexService, localCluster: true);
    $login = $logins->recorded(DatabaseDriver::POSTGRESQL, 'go_high_local');

    expect($login)->not->toBeNull()
        ->and($login->deliveries[0]->namespace)->toBe('go-high-local')
        ->and($login->deliveries[0]->databaseUrl)->toBeTrue()
        ->and($logins->recorded(DatabaseDriver::POSTGRESQL, 'someone_else'))->toBeNull();

    $result = $logins->rotate($login);

    expect($result->ok)->toBeTrue()->and($result->owner)->toBe(LoginOwner::CLUSTER);
    Process::assertRan(fn (PendingProcess $p) => str_contains((string) $p->command, 'apply')
        && str_contains((string) $p->input, 'login-postgres-go-high-local'));
});
