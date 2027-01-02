<?php

namespace App\Apps;

use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Services\GuestSpace;
use LaraKube\AppSchema\AppSpec;

/**
 * Uniform view over an installed Cluster App regardless of whether it is
 * backed by a built-in ClusterTool enum case or a data-driven app.yaml release.
 */
final readonly class InstalledApp
{
    /**
     * @param  array<string, mixed>  $registryRow
     * @param  array<string, mixed>  $meta
     */
    private function __construct(
        private ?ClusterTool $tool,
        private ?AppSpec $spec,
        private array $registryRow,
        private array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $registryRow
     */
    public static function fromClusterTool(ClusterTool $tool, array $registryRow = []): self
    {
        return new self($tool, null, $registryRow);
    }

    /**
     * @param  array<string, mixed>  $registryRow
     * @param  array<string, mixed>  $meta
     */
    public static function fromDataApp(AppSpec $spec, array $registryRow = [], array $meta = []): self
    {
        return new self(null, $spec, $registryRow, $meta);
    }

    public function isDataApp(): bool
    {
        return $this->spec !== null;
    }

    public function isBuiltIn(): bool
    {
        return $this->tool !== null;
    }

    public function clusterTool(): ?ClusterTool
    {
        return $this->tool;
    }

    public function appSpec(): ?AppSpec
    {
        return $this->spec;
    }

    /** @return array<string, mixed> what its install saved about it */
    public function meta(): array
    {
        return $this->meta;
    }

    /**
     * Whether its install generated any passwords or keys: a package may generate some only for
     * certain answers. A condition on the cluster can't be read back, so it counts as met.
     */
    public function hasGeneratedSecrets(): bool
    {
        $inputs = [...($this->spec?->defaultInputs() ?? []), ...(is_array($this->meta['inputs'] ?? null) ? $this->meta['inputs'] : [])];

        foreach ($this->spec->secrets ?? [] as $secret) {
            if (preg_match('/\b(cluster|requires)\./', (string) ($secret['when'] ?? '')) === 1 || AppSpec::inputApplies($secret, $inputs)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function registryRow(): array
    {
        return $this->registryRow;
    }

    public function slug(): string
    {
        return $this->spec !== null
            ? $this->spec->slug
            : (string) ($this->registryRow['tool'] ?? $this->tool?->value ?? '');
    }

    public function label(): string
    {
        if ($this->spec !== null) {
            return $this->spec->name;
        }

        $engine = $this->engine();

        return $this->tool?->productName($engine) ?? $this->slug();
    }

    public function instance(): string
    {
        return (string) ($this->registryRow['instance'] ?? '');
    }

    public function host(): ?string
    {
        $host = $this->registryRow['host'] ?? null;

        return is_string($host) && $host !== '' ? $host : null;
    }

    public function engine(): ?string
    {
        $engine = $this->registryRow['engine'] ?? null;

        return is_string($engine) && $engine !== '' ? $engine : null;
    }

    public function version(): ?string
    {
        $version = $this->registryRow['version'] ?? $this->meta['version'] ?? $this->spec?->version;

        return is_string($version) && $version !== '' ? $version : null;
    }

    /** The version of the app it runs, when its package names one; version() is the package's. */
    public function appVersion(): ?string
    {
        $version = $this->registryRow['app_version'] ?? $this->spec?->appVersion;

        return is_string($version) && $version !== '' ? $version : null;
    }

    public function namespace(): string
    {
        $recorded = $this->registryRow['namespace'] ?? null;
        if (is_string($recorded) && $recorded !== '') {
            return $recorded;
        }

        $guest = $this->registryRow['guest'] ?? null;
        if (is_string($guest) && $guest !== '') {
            return GuestSpace::namespace($guest);
        }

        if ($this->spec !== null) {
            return AppNamespace::for($this->spec);
        }

        return $this->tool?->namespace() ?? 'larakube-shared';
    }

    public function deploymentName(): string
    {
        $instance = $this->instance();
        if ($this->spec !== null) {
            return $this->spec->resourceStem($instance);
        }

        return $this->tool?->deploymentName($instance, $this->engine()) ?? $this->slug();
    }

    /**
     * @return list<string>
     */
    public function deploymentNames(): array
    {
        $instance = $this->instance();

        if ($this->spec !== null) {
            // The Deployments the install applied. A component can be a container in another
            // component's pod (n8n's runners), so components alone don't name Deployments.
            $applied = [];
            foreach ((array) ($this->meta['appliedResources'] ?? []) as $ref) {
                if (is_array($ref) && ($ref['kind'] ?? null) === 'Deployment' && is_string($ref['name'] ?? null) && $ref['name'] !== '') {
                    $applied[] = $ref['name'];
                }
            }
            if ($applied !== []) {
                return array_values(array_unique($applied));
            }

            $names = [];
            foreach ($this->spec->components as $component) {
                $compName = (string) ($component['name'] ?? '');
                if ($compName !== '') {
                    $names[] = $this->spec->resourceStem($instance, $compName);
                }
            }

            return $names !== [] ? $names : [$this->deploymentName()];
        }

        if ($this->tool === null) {
            return [];
        }

        return array_map(
            static fn ($component): string => $component->deployment,
            $this->tool->components($instance, $this->engine()),
        );
    }

    public function customEnvConfigMapName(): string
    {
        $instance = $this->instance();
        if ($this->spec !== null) {
            return $this->spec->tokenName('custom', $instance);
        }

        if ($this->tool !== null && $instance !== '') {
            return ToolInstance::forInstance($this->tool, $instance, $this->engine())->configMap('custom');
        }

        return $this->slug().'-custom';
    }

    public function customEnvSecretName(): string
    {
        return $this->customEnvConfigMapName();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function settings(): array
    {
        if ($this->spec !== null) {
            return $this->spec->settings;
        }

        return array_map(
            static fn ($setting): array => [
                'key' => $setting->key,
                'label' => $setting->label,
                'help' => $setting->help,
                'type' => $setting->type,
                'default' => $setting->default,
                'unit' => $setting->unit,
            ],
            $this->tool?->settings($this->engine()) ?? [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function backupDeclaration(): array
    {
        return $this->spec !== null ? $this->spec->backup : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bindings(): array
    {
        $bindings = $this->meta['bindings'] ?? [];

        return is_array($bindings) ? $bindings : [];
    }
}
