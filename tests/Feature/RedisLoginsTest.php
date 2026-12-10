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
        '*exec -i*deploy/redis*' => Process::sequence()->push(Process::result(output: "OK\n"))->push(Process::result(output: $checkOutput)),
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

test('a Valkey that does not read the logins asks for plex:init instead of handing out a dead login', function (): void {
    Process::fake(['*secret.secretName*' => Process::result(output: ''), '*' => Process::result()]);

    $result = redisLoginsService()->ensure(new RedisLogin('shop_local', 3, 'shop-local'));

    expect($result->ok)->toBeFalse()->and($result->fix)->toContain('plex:init');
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
