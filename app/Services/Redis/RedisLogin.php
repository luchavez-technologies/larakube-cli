<?php

namespace App\Services\Redis;

/**
 * One app's Valkey login on the Commons: allowed on its own logical index and nothing else.
 * Delivered to one Secret in the app's namespace, as REDIS_USERNAME and REDIS_PASSWORD for
 * Laravel PHP, or inside REDIS_URL for apps that read only a URL (Laravel Go and Rust).
 *
 * A project owns its namespace, so its pods are the ones that load `laravel-secrets`. A data
 * app shares `larakube-shared` with other apps, so it names its pods with $podSelector, and it
 * gets both forms, with its index in REDIS_URL (with `db=` the login can't use index 0).
 */
final readonly class RedisLogin
{
    public const DELIVERY_SECRET = 'redis-login';

    public function __construct(
        public string $username,
        public int $index,
        public string $namespace,
        public bool $redisUrl = false,
        public string $secret = self::DELIVERY_SECRET,
        public ?string $podSelector = null,
    ) {}
}
