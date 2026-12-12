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
 * The buckets an app declares (`requires.s3.buckets`, one named `storage` by default) on the
 * Commons object storage (SeaweedFS or Garage), and one S3 key allowed on those buckets only,
 * through StorageLogins. Never the Commons admin key. The key goes to the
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
        $declared = $request->spec->s3Buckets();
        $buckets = [];
        foreach (array_keys($declared) as $name) {
            $buckets[$name] = $request->spec->commonsBucket($request->instance, $name);
        }

        foreach ($buckets as $bucket) {
            $created = $request->plex->createBucket($driver, $bucket);
            if (! $created->successful()) {
                $lines = explode("\n", trim($created->errorOutput().$created->output()));

                throw new RuntimeException("Could not create the storage bucket '{$bucket}' on the Plex Commons: ".end($lines));
            }

            $request->plex->registerTenantStorage($bucket, $driver);
        }

        $primary = (string) reset($buckets);
        $extra = array_values(array_slice($buckets, 1));

        $secret = $request->secret('storage');
        $result = ($this->ensure)($request->plex, new StorageLogin($driver, $primary, $request->namespace, $secret, $extra));
        if (! $result->ok) {
            throw CommonsRequest::failure("The storage key for '{$primary}'", $result);
        }

        foreach ($declared as $name => $options) {
            if ($options['public']) {
                $this->allowPublicReads($request, $driver, $buckets[$name]);
            }
        }

        $endpoints = $request->plex->s3Endpoints($driver);

        return [
            'source' => 'commons',
            'engine' => $driver->value,
            'bucket' => $primary,
            'buckets' => $buckets,
            'host' => $driver->value.'.'.PlexService::NAMESPACE.'.svc.cluster.local',
            'port' => (string) $driver->port(),
            'internal_url' => $endpoints['internal'],
            'public_url' => $endpoints['public'],
            'credentials_secret' => $secret,
        ];
    }

    /**
     * A bucket the package marks `public`: anyone may read its objects, so the app's direct file
     * links load. Listing and writing still need the app's key.
     */
    private function allowPublicReads(CommonsRequest $request, StorageDriver $driver, string $bucket): void
    {
        if ($driver !== StorageDriver::SEAWEEDFS) {
            throw new RuntimeException("{$request->spec->name} needs '{$bucket}' to be publicly readable, which the Commons {$driver->getLabel()} can't serve yet. Use a Commons with SeaweedFS.");
        }

        if (! $request->plex->servesPublicBuckets()) {
            throw new RuntimeException("This Commons predates public buckets, so '{$bucket}' can't be made publicly readable. Run `larakube plex:init` (it keeps existing data), then install again.");
        }

        $error = $request->plex->makeBucketPublic($bucket);
        if ($error !== null) {
            throw new RuntimeException("Could not make '{$bucket}' publicly readable: {$error}");
        }
    }
}
