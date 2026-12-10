<?php

namespace App\Services\Redis;

/**
 * One app's Valkey login on the Commons: allowed on its own logical index and nothing else.
 * Delivered to one Secret in the app's namespace, as REDIS_USERNAME and REDIS_PASSWORD for
 * Laravel PHP, or inside REDIS_URL for apps that read only a URL (Laravel Go and Rust).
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
    ) {}
}
