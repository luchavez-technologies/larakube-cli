<?php

namespace App\Apps\Commons;

use App\Enums\StorageDriver;
use App\Services\Databases\LoginResult;
use App\Services\PlexService;
use App\Services\Storage\StorageLogin;
use App\Services\Storage\StorageLogins;
use Closure;
use RuntimeException;

/**
 * A bucket of its own on the Commons object storage (SeaweedFS or Garage) and an S3 key allowed
 * on that bucket only, through StorageLogins. Never the Commons admin key. The key goes to the
 * app's own `<name>-storage` Secret as AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY; StorageLogins
 * writes the whole Secret, so it never shares one with other keys.
 */
final class StorageHandler implements CommonsHandler
{
    /** @var Closure(PlexService, StorageLogin): LoginResult */
    private readonly Closure $ensure;

    /** @param  (Closure(PlexService, StorageLogin): LoginResult)|null  $ensure */
    public function __construct(?Closure $ensure = null)
    {
        $this->ensure = $ensure ?? static fn (PlexService $plex, StorageLogin $login): LoginResult => (new StorageLogins($plex))->ensure($login);
    }

    public function allocate(CommonsRequest $request): array
    {
        $driver = StorageDriver::from($request->service);
        $bucket = $request->spec->commonsBucket($request->instance);

        $created = $request->plex->createBucket($driver, $bucket);
        if (! $created->successful()) {
            $lines = explode("\n", trim($created->errorOutput().$created->output()));

            throw new RuntimeException("Could not create the storage bucket '{$bucket}' on the Plex Commons: ".end($lines));
        }

        $request->plex->registerTenantStorage($bucket, $driver);

        $secret = $request->secret('storage');
        $result = ($this->ensure)($request->plex, new StorageLogin($driver, $bucket, $request->namespace, $secret));
        if (! $result->ok) {
            throw CommonsRequest::failure("The storage key for '{$bucket}'", $result);
        }

        $endpoints = $request->plex->s3Endpoints($driver);

        return [
            'source' => 'commons',
            'engine' => $driver->value,
            'bucket' => $bucket,
            'host' => $driver->value.'.'.PlexService::NAMESPACE.'.svc.cluster.local',
            'port' => (string) $driver->port(),
            'internal_url' => $endpoints['internal'],
            'public_url' => $endpoints['public'],
            'credentials_secret' => $secret,
        ];
    }
}
