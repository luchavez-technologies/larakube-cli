<?php

use App\Services\PlexService;
use App\Services\Redis\RedisLogin;
use App\Services\Redis\RedisLogins;
use Illuminate\Support\Facades\Process;

/** Each Commons app gets a Valkey login of its own, allowed on its index only (plan phase 5). */
function redisLoginsService(): RedisLogins
{
    return new RedisLogins(new PlexService);
}

/** @return array<string, mixed> */
function redisLoginsFakes(string $ownerPassword = '', string $deliveredUser = 'shop_local', string $deliveredPassword = 'pw', string $checkOutput = "OK\nOK\nOK\n"): array
{
    return [
        '*secret.secretName*' => Process::result(output: 'plex-redis-users'),
        '*get secret plex-redis-users*' => Process::result(output: $ownerPassword === '' ? '' : base64_encode($ownerPassword)),
        '*get secret redis-login*REDIS_USERNAME*' => Process::result(output: base64_encode($deliveredUser)),
        '*get secret redis-login*REDIS_PASSWORD*' => Process::result(output: base64_encode($deliveredPassword)),
        '*get secret redis-login*REDIS_URL*' => Process::result(output: base64_encode("redis://{$deliveredUser}:{$deliveredPassword}@redis.larakube-plex.svc.cluster.local:6379")),
        '*exec -i*deploy/redis*' => Process::sequence()->push(Process::result(output: "OK\n"))->push(Process::result(output: $checkOutput))->dontFailWhenEmpty(),
        '*' => Process::result(),
    ];
}

test('a new app gets a login limited to its index, applied live and recorded for restarts', function (): void {
    Process::fake(redisLoginsFakes());

    expect(redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'))->ok)->toBeTrue();

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-redis-users')
        && str_contains((string) $p->input, 'shop_local.password') && str_contains((string) $p->input, '"shop_local.db":"'.base64_encode('3').'"'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'deploy/redis')
        && preg_match('/^ACL SETUSER shop_local reset on >[0-9a-f]{48} ~\* &\* \+@all -@admin db=3$/m', (string) $p->input) === 1);
    // The password travels on stdin, never on a command line.
    Process::assertDidntRun(fn ($p): bool => preg_match('/[0-9a-f]{48}/', (string) $p->command) === 1);
});

test('Laravel PHP gets a username and password, Go and Rust get them inside REDIS_URL', function (): void {
    Process::fake(redisLoginsFakes(ownerPassword: 'pw'));
    redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, '"name":"redis-login"')
        && str_contains((string) $p->input, '"REDIS_USERNAME":"'.base64_encode('shop_local').'"')
        && ! str_contains((string) $p->input, 'REDIS_URL'));

    Process::fake(redisLoginsFakes(ownerPassword: 'pw'));
    expect(redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local', redisUrl: true))->ok)->toBeTrue();
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, '"name":"redis-login"')
        && str_contains((string) $p->input, '"REDIS_URL":"'.base64_encode('redis://shop_local:pw@redis.larakube-plex.svc.cluster.local:6379').'"'));
});

test('a re-run keeps the password the owner Secret already holds', function (): void {
    Process::fake(redisLoginsFakes(ownerPassword: 'pw'));

    expect(redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'))->ok)->toBeTrue();

    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, 'ACL SETUSER shop_local reset on >pw '));
});

test('the check logs in with the delivered login on its index', function (): void {
    Process::fake(redisLoginsFakes(ownerPassword: 'pw'));

    redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'));

    Process::assertRan(fn ($p): bool => (string) $p->input === "AUTH shop_local pw\nSELECT 3\nSET larakube:login-check 1 EX 30\n");
});

test('a login Valkey refuses on the index is reported, not passed', function (): void {
    Process::fake(redisLoginsFakes(ownerPassword: 'pw', checkOutput: "OK\nNOPERM No permissions to access database\n"));

    $result = redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'));

    expect($result->ok)->toBeFalse()
        ->and($result->failedStep)->toBe('check')
        ->and($result->reason)->toContain('NOPERM');
});

/** @return array<string, mixed> a Commons Valkey from before per-app logins, with $tenants holding an index */
function redisLoginsOldValkeyFakes(array $tenants, bool $rolloutOk = true, array $running = []): array
{
    $registry = ['tenants' => array_map(fn (int $index): array => ['redis_index' => $index], $tenants)];
    $deploys = [];
    foreach ($running as $tenant => $namespace) {
        $registry['tenants'][$tenant]['namespace'] = $namespace;
        $deploys["*get deploy -n {$namespace}*"] = Process::result(output: "deployment.apps/{$namespace}\n");
    }

    return [
        ...$deploys,
        '*secret.secretName*' => Process::result(output: ''),
        '*plex-commons*commons*' => Process::result(output: (string) json_encode(['services' => ['postgres' => ['enabled' => true], 'redis' => ['enabled' => true, 'image' => 'valkey/valkey:8.0-alpine']]])),
        '*plex-registry*' => Process::result(output: (string) json_encode($registry)),
        '*rollout status deployment/redis*' => Process::result(output: '', exitCode: $rolloutOk ? 0 : 1),
        ...redisLoginsFakes(ownerPassword: 'pw'),
        '*secret.secretName*' => Process::result(output: ''),
    ];
}

test('an older Commons Valkey no other app uses is updated in place, then the login is made', function (): void {
    Process::fake(redisLoginsOldValkeyFakes(['shop_local' => 3]));

    expect(redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'))->ok)->toBeTrue();

    // Only Valkey is re-applied, on this build's image, reading the per-app logins.
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'apply')
        && str_contains((string) $p->input, 'plex-redis-users')
        && str_contains((string) $p->input, 'valkey/valkey:9.')
        && ! str_contains((string) $p->input, 'name: postgres'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'rollout status deployment/redis'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, 'ACL SETUSER shop_local reset on >pw '));
});

test('an older Commons Valkey other apps use is left alone, and the apps a restart would affect are named', function (): void {
    Process::fake(redisLoginsOldValkeyFakes(['shop_local' => 3, 'blog_local' => 1], running: ['blog_local' => 'blog-local']));

    $result = redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'));

    expect($result->ok)->toBeFalse()
        ->and($result->reason)->toContain('1 other app using it (blog_local)')->toContain('clears the cached data, sessions and queued jobs')
        ->and($result->fix)->toContain('plex:update --service=redis');
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, ' apply'));
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'redis-login'));
});

test('a Valkey entry left by a removed app does not hold back the update', function (): void {
    // chatwoot_local: no installed app or tool claims it, and no namespace runs it.
    Process::fake(redisLoginsOldValkeyFakes(['shop_local' => 3, 'chatwoot_local' => 0]));

    expect(redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'))->ok)->toBeTrue();

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'rollout status deployment/redis'));
});

test('an app that still claims its Valkey entry holds back the update, even with no namespace recorded', function (): void {
    Tests\Support\FakeToolRegistry::install([
        ['tool' => 'blog', 'instance' => 'blog-example-com', 'host' => 'blog.example.com', 'namespace' => 'larakube-blog', 'spec_configmap' => 'blog-spec'],
    ]);
    Process::fake([
        '*get configmap/blog-spec -n larakube-blog*' => Process::result(output: (string) json_encode(['data' => ['meta.json' => json_encode(['bindings' => ['redis' => ['source' => 'commons', 'user' => 'blog_local', 'db_index' => 1]]])]])),
        ...redisLoginsOldValkeyFakes(['shop_local' => 3, 'blog_local' => 1]),
    ]);

    $result = redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'));

    expect($result->ok)->toBeFalse()->and($result->reason)->toContain('(blog_local)');
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'rollout status deployment/redis'));
});

test('a Valkey that does not come back after its update is reported, with no login handed out', function (): void {
    Process::fake(redisLoginsOldValkeyFakes(['shop_local' => 3], rolloutOk: false));

    $result = redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'));

    expect($result->ok)->toBeFalse()->and($result->reason)->toContain('did not come back');
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'redis-login'));
});

test('revoking deletes the login live and forgets it in the owner Secret', function (): void {
    Process::fake(['*' => Process::result()]);

    redisLoginsService()->revoke('shop_local');

    Process::assertRan(fn ($p): bool => (string) $p->input === "ACL DELUSER shop_local\n");
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-redis-users') && str_contains((string) $p->input, '"shop_local.password":null'));
});

test('the Commons Valkey rebuilds each app login from the owner Secret on start', function (): void {
    Process::fake(['*' => Process::result()]);
    $yaml = (new PlexService)->renderCommonsManifest(['services' => ['redis' => ['enabled' => true, 'image' => 'valkey/valkey:9.2.2-alpine', 'port' => 6379, 'memory' => '256Mi']]], true);

    expect($yaml)->toContain('secretName: '.RedisLogins::OWNER_SECRET)
        ->toContain('- "--aclfile"')
        ->toContain('+@all -@admin db=${DB}');
});

/**
 * One running pod in shop-local: loads its login (or not), started after the login Secret (or not).
 *
 * @return array<string, mixed>
 */
function redisDefaultWorkload(string $name = 'web', array $secrets = ['laravel-secrets', 'redis-login'], bool $rolledOut = true): array
{
    return [
        'kind' => 'Pod',
        'metadata' => ['name' => $name, 'creationTimestamp' => $rolledOut ? '2026-12-11T00:05:00Z' : '2026-12-10T23:00:00Z'],
        'spec' => ['containers' => [['envFrom' => array_map(fn (string $secret): array => ['secretRef' => ['name' => $secret]], $secrets)]]],
        'status' => ['phase' => 'Running'],
    ];
}

/** @return array<string, mixed> */
function redisDefaultFakes(string $admin = 'adminpw', string $execOutput = "OK\nOK\nOK\nOK\n", array $ownerKeys = ['shop_local.password', 'shop_local.db', 'shop_local.namespace'], ?array $workloads = null, bool $loginSecret = true): array
{
    $owner = array_fill_keys($ownerKeys, 'eA==');
    if (isset($owner['shop_local.namespace'])) {
        $owner['shop_local.namespace'] = base64_encode('shop-local');
    }

    return [
        '*get secret plex-admin*REDIS_ADMIN_PASSWORD*' => Process::result(output: $admin === '' ? '' : base64_encode($admin)),
        '*get secret plex-redis-users*-o json*' => Process::result(output: (string) json_encode(['data' => $owner])),
        '*get secret redis-login -n shop-local*creationTimestamp*' => Process::result(output: $loginSecret ? '2026-12-11T00:00:00Z' : ''),
        '*get pods,cronjobs -n shop-local*' => Process::result(output: (string) json_encode(['items' => $workloads ?? [redisDefaultWorkload(), redisDefaultWorkload('node', ['laravel-config-only'])]])),
        '*get configmap plex-registry*' => Process::result(output: '{"tenants":{"shop_local":{"redis_index":3},"cloud_local":{"db":"cloud_local"}}}'),
        '*exec -i*deploy/redis*' => Process::result(output: $execOutput),
        '*' => Process::result(),
    ];
}

test('the open default login goes off once every tenant with an index has its own login', function (): void {
    Process::fake(redisDefaultFakes());

    expect(redisLoginsService()->syncDefault())->toBeEmpty();

    // Admin first (created live, then proven), and only then the default is locked.
    Process::assertRan(fn ($p): bool => (string) $p->input === "AUTH larakube adminpw\nACL SETUSER larakube reset on >adminpw ~* &* +@all\nAUTH larakube adminpw\nACL SETUSER default off\n");
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-redis-users') && str_contains((string) $p->input, '"_default":"'.base64_encode('off').'"'));
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->input, 'default on'));
});

test('a login the app\'s pods do not run with yet keeps the default login open', function (): void {
    // plex:join gives the login; until `larakube up` rolls the pods out with it, they still connect without one.
    Process::fake(redisDefaultFakes(workloads: [redisDefaultWorkload(secrets: ['laravel-secrets'])]));
    expect(redisLoginsService()->syncDefault())->toBe(['shop_local']);

    // A pod older than the login Secret started without it (`larakube down` deleted the Secret).
    Process::fake(redisDefaultFakes(workloads: [redisDefaultWorkload(rolledOut: false)]));
    expect(redisLoginsService()->syncDefault())->toBe(['shop_local']);

    // Found live: pods referenced redis-login, but the Secret was gone, so they ran without a password.
    Process::fake(redisDefaultFakes(loginSecret: false));
    expect(redisLoginsService()->syncDefault())->toBe(['shop_local']);

    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->input, 'default off'));
});

test('a tenant that connects without a login keeps the default login open', function (): void {
    Process::fake(redisDefaultFakes(ownerKeys: []));

    expect(redisLoginsService()->syncDefault())->toBe(['shop_local']);

    Process::assertRan(fn ($p): bool => str_ends_with((string) $p->input, "ACL SETUSER default on nopass ~* &* +@all\n"));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-redis-users') && str_contains((string) $p->input, '"_default":null'));
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->input, 'default off'));
});

test('the default login stays open without an admin login, or when the admin login is refused', function (): void {
    Process::fake(redisDefaultFakes(admin: ''));
    redisLoginsService()->syncDefault();
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->input, 'default off'));
    Process::assertRan(fn ($p): bool => (string) $p->input === "ACL SETUSER default on nopass ~* &* +@all\n");

    Process::fake(redisDefaultFakes(execOutput: "OK\nOK\nWRONGPASS invalid username-password pair\n\nERR\n"));
    redisLoginsService()->syncDefault();
    Process::assertRan(fn ($p): bool => str_ends_with((string) $p->input, "ACL SETUSER default on nopass ~* &* +@all\n"));
});

test('every CLI command logs in as the admin first and leaves that reply out', function (): void {
    Process::fake(redisDefaultFakes(execOutput: "OK\n0\n"));

    $result = redisLoginsService()->run("SELECT 3\nDBSIZE\n");

    expect(trim($result->output))->toBe('0');
    Process::assertRan(fn ($p): bool => (string) $p->input === "AUTH larakube adminpw\nSELECT 3\nDBSIZE\n");
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'adminpw'));
});

test('the Commons Valkey loads the admin login and keeps the default off across restarts', function (): void {
    Process::fake(['*' => Process::result()]);
    $yaml = (new PlexService)->renderCommonsManifest(['services' => ['redis' => ['enabled' => true, 'image' => 'valkey/valkey:9.2.2-alpine', 'port' => 6379, 'memory' => '256Mi']]], true);

    expect($yaml)->toContain('user '.RedisLogins::ADMIN_USER.' on #${HASH} ~* &* +@all')
        ->toContain('/users/'.RedisLogins::DEFAULT_KEY)
        ->toContain('echo "user default off"')
        ->toContain('key: '.RedisLogins::ADMIN_PASSWORD_KEY);
});

/**
 * A data app in larakube-shared: its login names its pods by label, since other apps share the namespace.
 *
 * @param  list<array<string, mixed>>  $pods
 * @return array<string, mixed>
 */
function redisDataAppFakes(array $pods): array
{
    return [
        '*get secret plex-admin*REDIS_ADMIN_PASSWORD*' => Process::result(output: base64_encode('adminpw')),
        '*get secret plex-redis-users*-o json*' => Process::result(output: (string) json_encode(['data' => [
            'photon_gallery_example_com.password' => 'eA==',
            'photon_gallery_example_com.db' => base64_encode('5'),
            'photon_gallery_example_com.namespace' => base64_encode('larakube-shared'),
            'photon_gallery_example_com.secret' => base64_encode('photon-redis-gallery-example-com'),
            'photon_gallery_example_com.selector' => base64_encode('larakube.app/tool=photon,larakube.app/instance=gallery-example-com'),
        ]])),
        '*get secret photon-redis-gallery-example-com -n larakube-shared*creationTimestamp*' => Process::result(output: '2026-12-11T00:00:00Z'),
        '*get pods,cronjobs -n larakube-shared -l larakube.app/tool=photon,larakube.app/instance=gallery-example-com*' => Process::result(output: (string) json_encode(['items' => $pods])),
        '*get configmap plex-registry*' => Process::result(output: '{"tenants":{"photon_gallery_example_com":{"redis_index":5}}}'),
        '*exec -i*deploy/redis*' => Process::result(output: "OK\nOK\nOK\nOK\n"),
        '*' => Process::result(),
    ];
}

/** @return array<string, mixed> */
function redisDataAppPod(bool $usesLogin): array
{
    return [
        'kind' => 'Pod',
        'metadata' => ['name' => 'photon-web', 'creationTimestamp' => '2026-12-11T00:05:00Z'],
        'spec' => ['containers' => [['env' => [['name' => 'REDIS_PASSWORD', 'valueFrom' => ['secretKeyRef' => ['name' => $usesLogin ? 'photon-redis-gallery-example-com' : 'photon-credentials-gallery-example-com', 'key' => 'x']]]]]]],
        'status' => ['phase' => 'Running'],
    ];
}

test('a data app login names its pods by label, and its pods reading the login by env count', function (): void {
    Process::fake(redisDataAppFakes([redisDataAppPod(usesLogin: true)]));
    expect(redisLoginsService()->syncDefault())->toBeEmpty();

    // Its pods don't read the login yet (an older package): the default login stays open.
    Process::fake(redisDataAppFakes([redisDataAppPod(usesLogin: false)]));
    expect(redisLoginsService()->syncDefault())->toBe(['photon_gallery_example_com']);
});

test('a data app login records its Secret and pods, and its REDIS_URL carries its index', function (): void {
    Process::fake(redisLoginsFakes(ownerPassword: 'pw'));

    redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'larakube-shared', redisUrl: true, secret: 'shop-redis', podSelector: 'larakube.app/tool=shop'));

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'patch secret plex-redis-users')
        && str_contains((string) $p->input, '"shop_local.secret":"'.base64_encode('shop-redis').'"')
        && str_contains((string) $p->input, '"shop_local.selector":"'.base64_encode('larakube.app/tool=shop').'"'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, '"name":"shop-redis"')
        && str_contains((string) $p->input, '"REDIS_URL":"'.base64_encode('redis://shop_local:pw@redis.larakube-plex.svc.cluster.local:6379/3').'"'));
});
