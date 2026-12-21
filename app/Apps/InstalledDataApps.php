<?php

namespace App\Apps;

use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use LaraKube\AppSchema\Vocabulary;
use RuntimeException;

/**
 * Finds data apps installed on a cluster, through the tool registry and each app's stored spec
 * ConfigMap, so commands that act on any app (mail:wire, sso:wire, vpn:wire) need no per-app code.
 */
final class InstalledDataApps
{
    public function __construct(private readonly AppSpecStore $specStore) {}

    /**
     * The installed data app called $slug. Null when $slug is a built-in tool or nothing by that
     * name is installed; throws when $domain matches no instance, several instances need a
     * --domain, or the app's spec ConfigMap is missing.
     */
    public function find(string $kubectl, string $slug, string $domain = ''): ?InstalledApp
    {
        if ($slug === '' || ClusterTool::tryFrom($slug) !== null) {
            return null;
        }

        $entries = array_values(array_filter(
            ToolRegistry::on($kubectl)->entriesBySlug($slug),
            static fn (array $row): bool => (string) ($row['spec_configmap'] ?? '') !== '',
        ));
        if ($entries === []) {
            return null;
        }

        if ($domain !== '') {
            $host = ToolInstance::normalizeHost($domain);
            $matches = array_values(array_filter(
                $entries,
                static fn (array $row): bool => ($row['host'] ?? null) === $host || ($row['instance'] ?? null) === $domain,
            ));
            if ($matches === []) {
                throw new RuntimeException("No installed instance of '{$slug}' matches '{$domain}'.");
            }
            $row = $matches[0];
        } elseif (count($entries) === 1) {
            $row = $entries[0];
        } else {
            throw new RuntimeException("Several instances of '{$slug}' are installed; pass --domain=<host> to pick one.");
        }

        return $this->load($kubectl, $slug, $row)
            ?? throw new RuntimeException("'{$slug}' is in the tool registry but its app-spec ConfigMap is missing. Re-install it from LaraKube Cloud.");
    }

    /**
     * Every installed data app whose spec ConfigMap can be read, guest spaces included.
     *
     * @return list<InstalledApp>
     */
    public function all(string $kubectl): array
    {
        $apps = [];
        foreach (ToolRegistry::on($kubectl)->rows() as $row) {
            $slug = (string) ($row['tool'] ?? '');
            if ($slug === '' || ClusterTool::tryFrom($slug) !== null || (string) ($row['spec_configmap'] ?? '') === '') {
                continue;
            }

            $app = $this->load($kubectl, $slug, $row);
            if ($app !== null) {
                $apps[] = $app;
            }
        }

        return $apps;
    }

    /**
     * Every installed data app whose package declares $capability under `wiring:` (smtp, oidc, vpn).
     *
     * @return list<InstalledApp>
     */
    public function withWiring(string $kubectl, string $capability): array
    {
        $apps = [];
        foreach (ToolRegistry::on($kubectl)->rows() as $row) {
            $slug = (string) ($row['tool'] ?? '');
            if ($slug === '' || ClusterTool::tryFrom($slug) !== null || (string) ($row['spec_configmap'] ?? '') === '') {
                continue;
            }

            $app = $this->load($kubectl, $slug, $row);
            if ($app !== null && isset($app->appSpec()?->wiring[$capability])) {
                $apps[] = $app;
            }
        }

        return $apps;
    }

    /**
     * Every installed data app whose package declares $capability under `provides:`
     * (container_registry, git_forge), only the one at $host when given.
     *
     * @return list<InstalledApp>
     */
    public function providing(string $kubectl, string $capability, ?string $host = null): array
    {
        $host = $host !== null && $host !== '' ? ToolInstance::normalizeHost($host) : null;
        $apps = [];
        foreach (ToolRegistry::on($kubectl)->rows() as $row) {
            $slug = (string) ($row['tool'] ?? '');
            if ($slug === '' || ClusterTool::tryFrom($slug) !== null || (string) ($row['spec_configmap'] ?? '') === '') {
                continue;
            }
            if ($host !== null && ($row['host'] ?? null) !== $host) {
                continue;
            }
            $app = $this->load($kubectl, $slug, $row);
            if ($app?->appSpec()?->provides($capability) !== null) {
                $apps[] = $app;
            }
        }

        return $apps;
    }

    /**
     * Whether any installed app (built-in tool or data package) on the cluster provides $capability.
     */
    public function hasCapability(string $kubectl, string $capability): bool
    {
        $builtins = Vocabulary::builtinProvidersFor($capability);

        foreach (ToolRegistry::on($kubectl)->rows() as $row) {
            $slug = (string) ($row['tool'] ?? '');
            if ($slug === '') {
                continue;
            }

            if (in_array($slug, $builtins, true)) {
                return true;
            }

            if (ClusterTool::tryFrom($slug) !== null || (string) ($row['spec_configmap'] ?? '') === '') {
                continue;
            }

            $app = $this->load($kubectl, $slug, $row);
            if ($app?->appSpec()?->provides($capability) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Whether an installed `monitoring` data app currently has a Prometheus Deployment running. */
    public function hasActiveMonitoringPrometheus(string $kubectl): bool
    {
        $k = Kubectl::fromPrefix($kubectl);
        foreach ($this->providing($kubectl, 'monitoring') as $app) {
            $prom = $app->appSpec()?->resourceStem($app->instance(), 'prometheus') ?? "prometheus-{$app->instance()}";
            if ($k->hasDeployment($app->namespace(), $prom)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $row */
    private function load(string $kubectl, string $slug, array $row): ?InstalledApp
    {
        $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
        $loaded = $this->specStore->load(Kubectl::fromPrefix($kubectl), $namespace, (string) $row['spec_configmap']);

        return $loaded !== null ? InstalledApp::fromDataApp($loaded['spec'], $row, $loaded['meta']) : null;
    }
}
