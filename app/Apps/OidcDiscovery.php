<?php

namespace App\Apps;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use RuntimeException;

/**
 * Resolves OIDC Redirect URIs and discovers external provider endpoints
 * (`/.well-known/openid-configuration`) for Okta, Auth0, Keycloak, Authentik,
 * Google Workspace, and cluster Zitadel.
 */
final class OidcDiscovery
{
    public function redirectUri(string $host, AppSpec $spec): ?string
    {
        $path = $spec->oidcRedirectPath();
        if ($path === null) {
            return null;
        }

        return 'https://'.$spec->oidcHost($host).$path;
    }

    /** @return list<string> */
    public function redirectUris(string $host, AppSpec $spec): array
    {
        return array_map(fn (string $path): string => 'https://'.$spec->oidcHost($host).$path, $spec->oidcRedirectPaths());
    }

    /** @return list<string> */
    public function postLogoutRedirectUris(string $host, AppSpec $spec): array
    {
        return array_map(fn (string $path): string => 'https://'.$spec->oidcHost($host).$path, $spec->oidcPostLogoutPaths());
    }

    /**
     * @param  array<string, string>  $overrides  Optional manual auth_url/token_url/userinfo_url/end_session_url
     * @return array{issuer: string, auth_url: string, token_url: string, userinfo_url: string, end_session_url: string}
     */
    public function discover(string $issuerUrl, array $overrides = []): array
    {
        $issuer = rtrim(trim($issuerUrl), '/');
        $manualComplete = ($overrides['auth_url'] ?? '') !== ''
            && ($overrides['token_url'] ?? '') !== ''
            && ($overrides['userinfo_url'] ?? '') !== '';

        if ($manualComplete) {
            return [
                'issuer' => $issuer,
                'auth_url' => (string) $overrides['auth_url'],
                'token_url' => (string) $overrides['token_url'],
                'userinfo_url' => (string) $overrides['userinfo_url'],
                'end_session_url' => (string) ($overrides['end_session_url'] ?? ''),
            ];
        }

        if ($issuer === '' || ! str_starts_with($issuer, 'https://')) {
            throw new InvalidArgumentException("External OIDC issuer_url '{$issuerUrl}' must be an https:// URL.");
        }

        $wellKnownUrl = $issuer.'/.well-known/openid-configuration';
        $response = Http::timeout(10)->acceptJson()->get($wellKnownUrl);

        if (! $response->successful()) {
            throw new RuntimeException("OIDC discovery failed ({$response->status()}) fetching {$wellKnownUrl}.");
        }

        $doc = $response->json();
        if (! is_array($doc)) {
            throw new RuntimeException("OIDC discovery at {$wellKnownUrl} returned invalid JSON.");
        }

        $authUrl = (string) ($overrides['auth_url'] ?? $doc['authorization_endpoint'] ?? '');
        $tokenUrl = (string) ($overrides['token_url'] ?? $doc['token_endpoint'] ?? '');
        $userinfoUrl = (string) ($overrides['userinfo_url'] ?? $doc['userinfo_endpoint'] ?? '');
        $endSessionUrl = (string) ($overrides['end_session_url'] ?? $doc['end_session_endpoint'] ?? '');

        if ($authUrl === '' || $tokenUrl === '' || $userinfoUrl === '') {
            throw new RuntimeException("OIDC discovery at {$wellKnownUrl} is missing authorization_endpoint, token_endpoint, or userinfo_endpoint.");
        }

        return [
            'issuer' => (string) ($doc['issuer'] ?? $issuer),
            'auth_url' => $authUrl,
            'token_url' => $tokenUrl,
            'userinfo_url' => $userinfoUrl,
            'end_session_url' => $endSessionUrl,
        ];
    }
}
