<?php

namespace App\Apps\Commons;

use App\Services\Databases\LoginResult;
use App\Services\PlexService;
use App\Services\Redis\RedisLogin;
use App\Services\Redis\RedisLogins;
use App\Support\Labels;
use Closure;
use RuntimeException;

/**
 * A numbered index of its own on the Commons Valkey and a login allowed on that index only,
 * through RedisLogins. The login goes to the app's own `<name>-redis` Secret as REDIS_USERNAME,
 * REDIS_PASSWORD and REDIS_URL (with the index). Its pods are named by their tool and instance
 * labels, so RedisLogins knows when they all run with it and the shared login can go off.
 */
final class RedisHandler implements CommonsHandler
{
    /** @var Closure(PlexService, RedisLogin): LoginResult */
    private readonly Closure $ensure;

    /** @param  (Closure(PlexService, RedisLogin): LoginResult)|null  $ensure */
    public function __construct(?Closure $ensure = null)
    {
        $this->ensure = $ensure ?? static fn (PlexService $plex, RedisLogin $login): LoginResult => (new RedisLogins($plex))->ensure($login);
    }

    public function allocate(CommonsRequest $request): array
    {
        $tenant = $request->tenant();

        $index = $request->plex->allocateRedisIndex($tenant);
        if ($index === null) {
            throw new RuntimeException("The Plex Commons has no free Redis index left for '{$tenant}'.");
        }

        $secret = $request->secret('redis');
        $selector = Labels::TOOL.'='.$request->spec->slug.($request->instance !== '' ? ','.Labels::INSTANCE.'='.$request->instance : '');

        $result = ($this->ensure)($request->plex, new RedisLogin($tenant, $index, $request->namespace, redisUrl: true, secret: $secret, podSelector: $selector));
        if (! $result->ok) {
            throw CommonsRequest::failure("The Redis login for '{$tenant}'", $result);
        }

        return [
            'source' => 'commons',
            'db_index' => $index,
            'user' => $tenant,
            'credentials_secret' => $secret,
        ];
    }
}
