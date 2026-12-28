<?php

namespace App\Enums;

use App\Contracts\HasDockerImage;
use App\Contracts\HasEnvironmentVariables;
use App\Contracts\HasKubernetesFiles;
use App\Contracts\HasPodName;
use App\Contracts\PlexProvisionable;
use App\Contracts\RemovableWhenManaged;
use App\Data\ConfigData;

/**
 * A headless browser. A store app that renders PDFs asks the Plex Commons for one
 * (`requires.headless_chrome`); a project adds one with `feature:add browser` and runs it as its
 * own pod, or takes the Commons one in an environment that lists it under `plex`.
 */
enum RenderDriver: string implements HasDockerImage, HasEnvironmentVariables, HasKubernetesFiles, HasPodName, PlexProvisionable, RemovableWhenManaged
{
    /** What a project calls it: `feature:add browser`. */
    public const string FEATURE = 'browser';

    /** The size of a project's own browser: enough for one page at a time. */
    public const array OWN_RESOURCES = [
        'requests' => ['cpu' => '50m', 'memory' => '256Mi'],
        'limits' => ['cpu' => '500m', 'memory' => '512Mi'],
    ];

    /** The case a name on the command line means, by its own value or as `browser`. */
    public static function fromFeature(string $name): ?self
    {
        return $name === self::FEATURE ? self::HEADLESS_CHROME : self::tryFrom($name);
    }

    public function getPodName(?ConfigData $config = null): string
    {
        return self::FEATURE;
    }

    public function getEnvironmentVariables(?ConfigData $config = null, string $environment = 'local'): array
    {
        return $this->getPublicEnvironmentVariables($config, $environment);
    }

    /**
     * Chrome's control port answers only requests addressed to an IP address or localhost, so the
     * host written here is replaced by the Service's cluster IP when the project is deployed
     * (ProjectBrowser::withAddress).
     */
    public function getPublicEnvironmentVariables(?ConfigData $config = null, string $environment = 'local'): array
    {
        $host = $config ? $config->getInternalFqdn($this, $environment) : self::FEATURE;

        return self::connection($host, $this->port());
    }

    public function getSecretEnvironmentVariables(?ConfigData $config = null, string $environment = 'local'): array
    {
        return [];
    }

    /**
     * The settings an app reads to reach a browser at this host.
     *
     * @return array{BROWSER_HOST: string, BROWSER_PORT: string, BROWSER_URL: string}
     */
    public static function connection(string $host, int $port): array
    {
        return ['BROWSER_HOST' => $host, 'BROWSER_PORT' => (string) $port, 'BROWSER_URL' => "http://{$host}:{$port}"];
    }

    public function updateK8s(ConfigData $config): void
    {
        $destination = (string) $this->getWorkloadYamlDestination();

        if (! $config->isLocked(".infrastructure/k8s/{$destination}")) {
            file_put_contents(
                $config->getK8sPath()."/{$destination}",
                view((string) $this->getWorkloadViewName(), ['config' => $config, 'driver' => $this])->render(),
            );
        }
    }

    public function getWorkloadViewName(): ?string
    {
        return 'k8s.browser.deployment';
    }

    public function getWorkloadYamlDestination(): ?string
    {
        return 'base/browser-deployment.yaml';
    }

    public function getNetworkViewName(): ?string
    {
        return null;
    }

    public function getNetworkYamlDestination(): ?string
    {
        return null;
    }

    public function getStorageViewName(): ?string
    {
        return null;
    }

    public function getStorageYamlDestination(): ?string
    {
        return null;
    }

    public function getPatchViewName(): ?string
    {
        return null;
    }

    public function getPatchYamlDestination(): ?string
    {
        return null;
    }

    public function getK8sDeploymentArgs(): string
    {
        return '';
    }

    public function getManifestFiles(?ConfigData $config = null): array
    {
        return ['base' => ['browser-deployment.yaml'], 'local' => [], 'cloud' => []];
    }

    public function getManagedResources(ConfigData $config): array
    {
        return [
            ['kind' => 'Deployment', 'name' => $this->getPodName($config)],
            ['kind' => 'Service', 'name' => $this->getPodName($config)],
            ['kind' => 'NetworkPolicy', 'name' => $this->getPodName($config)],
        ];
    }

    public function getLabel(): ?string
    {
        return match ($this) {
            self::HEADLESS_CHROME => 'Headless Chrome (PDF rendering)',
        };
    }

    public function isPlexReady(): bool
    {
        return true;
    }

    public function commonsServiceName(): ?string
    {
        return $this->value;
    }

    public function getDockerImage(?ConfigData $config = null): string
    {
        return match ($this) {
            self::HEADLESS_CHROME => 'docker.io/chromedp/headless-shell:160.0.8195.45',
        };
    }

    public function port(): int
    {
        return match ($this) {
            self::HEADLESS_CHROME => 9222,
        };
    }
    /** Headless Chromium over the DevTools protocol, for PDF rendering. */
    case HEADLESS_CHROME = 'headless-shell';
}
