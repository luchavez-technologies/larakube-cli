<?php

namespace App\Services\Storage;

use App\Enums\StorageDriver;

/**
 * One app's S3 key on a Commons storage backend: allowed on its own bucket and nothing else,
 * delivered as AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY to one Secret in the app's namespace.
 */
final readonly class StorageLogin
{
    public const DELIVERY_SECRET = 'storage-login';

    public function __construct(
        public StorageDriver $driver,
        public string $bucket,
        public string $namespace,
        public string $secret = self::DELIVERY_SECRET,
    ) {}
}
