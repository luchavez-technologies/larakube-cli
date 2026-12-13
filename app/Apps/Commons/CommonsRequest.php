<?php

namespace App\Apps\Commons;

use App\Services\Databases\LoginResult;
use App\Services\PlexService;
use LaraKube\AppSchema\AppSpec;
use RuntimeException;

/** One `requires.<key>` of one data app, and the Commons service chosen to meet it. */
final readonly class CommonsRequest
{
    public function __construct(
        public PlexService $plex,
        public AppSpec $spec,
        /** The key as the app wrote it: `database`, `postgres`, `redis`, `s3`, … */
        public string $key,
        /** The Commons service chosen: `postgres`, `mysql`, `mariadb`, `redis`, `seaweedfs`, `garage`, … */
        public string $service,
        public string $namespace,
        public string $instance,
        public bool $localCluster,
    ) {}

    /** The `<slug>_<instance>` name of the app's database, logins and Redis tenant. */
    public function tenant(): string
    {
        return $this->spec->commonsTenant($this->instance);
    }

    /** The app's own Secret for this kind's login: `<name>-<token>`. */
    public function secret(string $token): string
    {
        return $this->spec->tokenName($token, $this->instance);
    }

    /** Stops the install with the failed step and its fix. */
    public static function failure(string $what, LoginResult $result): RuntimeException
    {
        $fix = $result->fix !== null ? " Fix: {$result->fix}" : '';

        return new RuntimeException("{$what} isn't working ({$result->failedStep}): {$result->reason}{$fix}");
    }
}
