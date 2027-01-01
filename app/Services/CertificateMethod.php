<?php

namespace App\Services;

use App\Enums\DnsProvider;
use App\Traits\InteractsWithCloudflareApi;
use App\Traits\InteractsWithGoogleCloudDnsApi;
use App\Traits\InteractsWithRoute53Api;
use App\Traits\ManagesTraefikAcmeChallenge;
use RuntimeException;
use Throwable;

/**
 * Which of the router's two ways of getting a Let's Encrypt certificate an address uses (ADR 0077).
 * A cluster connected to a DNS provider proves control of that account's domains through DNS records.
 * Any other domain is proved over HTTP, which only needs the address to point at the server, whoever
 * runs its DNS.
 */
class CertificateMethod
{
    use InteractsWithCloudflareApi, InteractsWithGoogleCloudDnsApi, InteractsWithRoute53Api, ManagesTraefikAcmeChallenge;

    /** Through the DNS provider when the cluster has one, over HTTP when it has none. */
    public const string DEFAULT = 'letsencrypt';

    /** Always over HTTP. */
    public const string HTTP = 'letsencrypt-http';

    /** In a project's namespace, for its deploy workflow to read. */
    public const string PROJECT_CONFIG_MAP = 'larakube-deploy';

    public const string PROJECT_KEY = 'certificate-method';

    private const string ANNOTATION = 'traefik.ingress.kubernetes.io/router.tls.certresolver';

    /**
     * The method for an app that answers on $hosts. One address outside the provider's domains moves
     * the whole app to HTTP, because its addresses share one setting.
     *
     * @param  list<string>  $hosts
     *
     * @throws RuntimeException when the router is too old to have the HTTP method beside the DNS one
     */
    public function for(Kubectl $kubectl, array $hosts, bool $installed = false): string
    {
        $prefix = $kubectl->prefix();
        $provider = $hosts === [] ? null : $this->traefikDnsProvider($prefix);
        if ($provider === null) {
            return self::DEFAULT;
        }

        $zones = $this->zones($prefix, $provider);
        if ($zones === []) {
            return $this->current($prefix, $hosts) ?? self::DEFAULT;
        }

        $outside = $this->outside($hosts, $zones);
        if ($outside === []) {
            return self::DEFAULT;
        }

        if (! $this->routerHasHttpMethod($prefix)) {
            // An app that is already there keeps what it has; only a new one would start without HTTPS.
            return $installed ? self::DEFAULT : throw new RuntimeException(
                "{$outside[0]} is not in the {$provider->label()} account this server uses for HTTPS certificates. Update the server's router, then try again: it can then get a certificate for any domain that points to this server.",
            );
        }

        return self::HTTP;
    }

    /**
     * Gives every address on the cluster, or in one namespace, the method that works for its domain.
     * Changes nothing when the provider's domains can't be read.
     *
     * @return list<string> the addresses whose method changed
     */
    public function settle(Kubectl $kubectl, ?string $namespace = null): array
    {
        $prefix = $kubectl->prefix();
        $provider = $this->traefikDnsProvider($prefix);
        if ($provider === null || ! $this->routerHasHttpMethod($prefix)) {
            return [];
        }

        $zones = $this->zones($prefix, $provider);
        if ($zones === []) {
            return [];
        }

        $changed = [];
        foreach ($this->clusterIngresses($prefix) as $ingress) {
            [$where, $name] = explode('/', $ingress['ingress'], 2);
            if ($ingress['resolver'] === null || $ingress['hosts'] === [] || ($namespace !== null && $where !== $namespace)) {
                continue;
            }

            $wanted = $this->outside($ingress['hosts'], $zones) === [] ? self::DEFAULT : self::HTTP;
            if ($wanted !== $ingress['resolver'] && $kubectl->raw(['annotate', 'ingress', $name, '-n', $where, self::ANNOTATION.'='.$wanted, '--overwrite'])->ok) {
                array_push($changed, ...$ingress['hosts']);
            }
        }

        return $changed;
    }

    /**
     * Records the method for a project's addresses where its deploy workflow can read it: a workflow
     * holds no access to the DNS provider. Records nothing while the router has only one method.
     *
     * @param  list<string>  $hosts
     */
    public function recordForProject(Kubectl $kubectl, string $namespace, array $hosts): void
    {
        if ($hosts === [] || ! $this->routerHasHttpMethod($kubectl->prefix())) {
            return;
        }

        $kubectl->putConfigMap($namespace, self::PROJECT_CONFIG_MAP, [self::PROJECT_KEY => $this->for($kubectl, $hosts, installed: true)]);
    }

    /** The sed rule that gives rendered manifests a method. $method may be a shell variable. */
    public static function rewriteRule(string $method): string
    {
        return 's|router.tls.certresolver: '.self::DEFAULT.'$|router.tls.certresolver: '.$method.'|';
    }

    /**
     * @param  list<string>  $hosts
     * @param  array<array-key, string>  $zones
     * @return list<string>
     */
    private function outside(array $hosts, array $zones): array
    {
        return array_values(array_filter($hosts, fn (string $host): bool => $this->zoneForHost($host, array_values($zones)) === null));
    }

    /**
     * The domains the router's own credential can prove, or none when they can't be read.
     *
     * @return array<array-key, string>
     */
    private function zones(string $prefix, DnsProvider $provider): array
    {
        $credential = [];
        foreach ($provider->credentialSecretKeys() as $key) {
            $credential[$key] = (string) Kubectl::fromPrefix($prefix)->secretValue('traefik', $provider->traefikAcmeSecretName(), $key);
        }

        if (in_array('', $credential, true)) {
            return [];
        }

        try {
            return match ($provider) {
                DnsProvider::CLOUDFLARE => $this->cloudflareListZones($credential['token']),
                DnsProvider::ROUTE53 => $this->route53ListZones($this->route53Env($credential)),
                DnsProvider::GOOGLE => $this->googleCloudDnsListZones($credential),
            };
        } catch (Throwable) {
            return [];
        }
    }

    /** @param  list<string>  $hosts */
    private function current(string $prefix, array $hosts): ?string
    {
        foreach ($this->clusterIngresses($prefix) as $ingress) {
            if (array_intersect($hosts, $ingress['hosts']) !== []) {
                return $ingress['resolver'];
            }
        }

        return null;
    }

    private function routerHasHttpMethod(string $prefix): bool
    {
        return str_contains($this->liveTraefikArgs($prefix), 'certificatesresolvers.'.self::HTTP.'.');
    }
}
