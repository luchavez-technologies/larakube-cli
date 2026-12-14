<?php

namespace App\Apps;

use LaraKube\AppSchema\AppSpec;

/**
 * Runtime inputs and cluster bindings supplied when rendering an AppSpec.
 */
final readonly class RenderContext
{
    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $cluster
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, string>  $volumeSizes
     * @param  array<string, string>  $hosts
     * @param  list<string>  $aliasHosts
     */
    public function __construct(
        public string $host,
        public string $instance,
        public string $environment = 'local',
        public array $inputs = [],
        public array $cluster = [],
        public array $bindings = [],
        public array $volumeSizes = [],
        public array $hosts = [],
        public array $aliasHosts = [],
        public bool $vpnOnly = false,
        public bool $proxied = false,
        public ?string $guestToken = null,
        public string $plexNamespace = 'larakube-plex',
        public ?string $vpnMiddleware = null,
        public ?string $forwardAuthMiddleware = null,
        public bool $includeDigests = true,
        public string $clusterType = 'vps',
        public ?string $cloudProvider = null,
    ) {}

    public function isLocal(): bool
    {
        return $this->environment === 'local';
    }
}
