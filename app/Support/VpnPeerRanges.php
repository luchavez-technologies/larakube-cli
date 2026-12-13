<?php

namespace App\Support;

/**
 * Source ranges a VPN-only route accepts: NetBird's peer overlay plus the cluster's own pod and
 * service networks, so in-cluster gateway traffic reaching Traefik is allowed too.
 */
final class VpnPeerRanges
{
    /** @return list<string> */
    public static function all(): array
    {
        return ['100.64.0.0/10', '10.42.0.0/16', '10.43.0.0/16', '10.0.0.0/8', '127.0.0.1/32'];
    }

    /**
     * The Traefik Middleware that admits only those ranges.
     *
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    public static function middleware(string $name, string $namespace, array $labels = []): array
    {
        return [
            'apiVersion' => 'traefik.io/v1alpha1',
            'kind' => 'Middleware',
            'metadata' => array_filter(['name' => $name, 'namespace' => $namespace, 'labels' => $labels]),
            'spec' => ['ipAllowList' => ['sourceRange' => self::all()]],
        ];
    }
}
