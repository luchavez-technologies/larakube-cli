<?php

namespace App\Services\Storage;

use App\Enums\StorageDriver;

/**
 * One app's S3 key on a Commons storage backend: allowed on its own bucket, plus any further
 * buckets the same app owns, and nothing else. Delivered as AWS_ACCESS_KEY_ID and
 * AWS_SECRET_ACCESS_KEY to one Secret in the app's namespace. The key is filed under the first
 * bucket's name.
 */
final readonly class StorageLogin
{
    public const DELIVERY_SECRET = 'storage-login';

    public function __construct(
        public StorageDriver $driver,
        public string $bucket,
        public string $namespace,
        public string $secret = self::DELIVERY_SECRET,
        /** @var list<string> */
        public array $extraBuckets = [],
    ) {}

    /** @return list<string> */
    public function buckets(): array
    {
        return [$this->bucket, ...$this->extraBuckets];
    }
}
