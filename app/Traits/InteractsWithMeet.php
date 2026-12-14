<?php

namespace App\Traits;

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;

/**
 * Helpers for discovering the cluster's installed LiveKit SFU data app
 * (providing `sfu`) and reading its JWT bridge URL and API credentials.
 */
trait InteractsWithMeet
{
    use ReadsClusterSecrets;

    /** The first installed data app providing the `sfu` capability (or the one at $host). */
    protected function installedSfu(string $kubectl, ?string $host = null): ?InstalledApp
    {
        return app(InstalledDataApps::class)->providing($kubectl, 'sfu', $host)[0] ?? null;
    }

    /** Public URL for the SFU's Matrix JWT bridge (`jwt` subdomain host when declared). */
    protected function sfuJwtUrl(InstalledApp $sfu): string
    {
        $host = (string) ($sfu->host() ?? '');
        $jwtHost = $sfu->appSpec()?->hostNames($host)['jwt'] ?? null;
        if (is_string($jwtHost) && $jwtHost !== '') {
            return "https://{$jwtHost}";
        }

        return "https://jwt.{$host}";
    }

    /**
     * Read the SFU's generated API key and secret from its credentials Secret.
     *
     * @return array{key: string, secret: string}|null
     */
    protected function sfuCredentials(string $kubectl, InstalledApp $sfu): ?array
    {
        $secretName = $sfu->appSpec()?->tokenName('credentials', $sfu->instance())
            ?? "{$sfu->slug()}-credentials-{$sfu->instance()}";

        $key = $this->readClusterSecretKey($kubectl, $sfu->namespace(), $secretName, 'api-key');
        $secret = $this->readClusterSecretKey($kubectl, $sfu->namespace(), $secretName, 'api-secret');

        if ($key === null || $secret === null || $key === '' || $secret === '') {
            return null;
        }

        return ['key' => $key, 'secret' => $secret];
    }
}
