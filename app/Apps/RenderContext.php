<?php

namespace App\Apps;

use App\Services\CertificateMethod;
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
     * @param  array<string, string>  $secretChecksums  a hash of each Commons login Secret's contents, by name
     * @param  array<string, array{memory?: string, cpu?: string}>  $partLimits  the owner's own limits, by part (ADR 0074)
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
        public array $secretChecksums = [],
        public array $partLimits = [],
        public string $certResolver = CertificateMethod::DEFAULT,
    ) {}

    /**
     * The context an install was last applied with, rebuilt from its registry row and saved record.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $meta
     */
    public static function forInstall(AppSpec $spec, array $row, array $meta, string $environment, ?string $host = null): self
    {
        $inputs = array_merge($spec->defaultInputs(), is_array($meta['inputs'] ?? null) ? $meta['inputs'] : []);

        return new self(
            host: $host ?? (string) ($row['host'] ?? ''),
            instance: (string) ($row['instance'] ?? ''),
            environment: $environment,
            inputs: $inputs,
            bindings: is_array($meta['bindings'] ?? null) ? $meta['bindings'] : [],
            aliasHosts: self::savedAliasHosts($row, $meta),
            vpnOnly: (bool) ($inputs['vpn_only'] ?? false),
            proxied: (bool) ($inputs['proxied'] ?? false),
            guestToken: is_string($row['guest'] ?? null) && $row['guest'] !== '' ? (string) $row['guest'] : null,
            clusterType: is_string($meta['clusterType'] ?? null) && $meta['clusterType'] !== '' ? $meta['clusterType'] : 'vps',
            cloudProvider: is_string($meta['cloudProvider'] ?? null) && $meta['cloudProvider'] !== '' ? $meta['cloudProvider'] : null,
            partLimits: PartLimits::saved($meta),
        );
    }

    /**
     * An install's extra addresses: from its own record, else from the registry.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    public static function savedAliasHosts(array $row, array $meta): array
    {
        $saved = is_array($meta['aliasHosts'] ?? null) ? $meta['aliasHosts'] : ($row['aliases'] ?? []);

        return array_values(array_filter((array) $saved, static fn (mixed $host): bool => is_string($host) && $host !== ''));
    }

    /** @param  list<string>  $aliasHosts */
    public function withAliasHosts(array $aliasHosts): self
    {
        return new self(...[...get_object_vars($this), 'aliasHosts' => $aliasHosts]);
    }

    /** @param  array<string, array{memory?: string, cpu?: string}>  $partLimits */
    public function withPartLimits(array $partLimits): self
    {
        return new self(...[...get_object_vars($this), 'partLimits' => $partLimits]);
    }

    public function withCertResolver(string $certResolver): self
    {
        return new self(...[...get_object_vars($this), 'certResolver' => $certResolver]);
    }

    /** @return list<string> every address the app answers on */
    public function allHosts(): array
    {
        return array_values(array_unique(array_filter([$this->host, ...array_values($this->hosts), ...$this->aliasHosts], static fn (string $host): bool => $host !== '')));
    }

    public function isLocal(): bool
    {
        return $this->environment === 'local';
    }
}
