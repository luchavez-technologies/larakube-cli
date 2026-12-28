<?php

namespace App\Services\Project;

use App\Data\ConfigData;
use App\Data\ResourceRef;
use App\Enums\RenderDriver;
use App\Services\Kubectl;
use RuntimeException;

/**
 * Points a project at its own headless browser. Chrome's control port answers only requests
 * addressed to an IP address or localhost, so the app is given the Service's cluster IP, which is
 * known only once the Service exists on the cluster the project is being deployed to.
 */
final class ProjectBrowser
{
    /**
     * The app's public settings with the browser's address filled in. Applies the browser's
     * Service first, so its address exists before the app starts; a Service keeps its address for
     * as long as it exists. Settings are returned as given when the project has no browser, or
     * takes the Plex Commons one in this environment (joining wrote that address already).
     *
     * @param  array<string, string>  $public
     * @return array<string, string>
     */
    public static function withAddress(Kubectl $kubectl, ConfigData $config, string $namespace, string $environment, array $public): array
    {
        $browser = $config->getBrowser();

        if ($browser === null || in_array($browser->value, $config->getExternallyHosted($environment), true)) {
            return $public;
        }

        $name = $browser->getPodName($config);
        $applied = $kubectl->apply(view('k8s.browser.service', ['config' => $config, 'driver' => $browser])->render(), $namespace);
        if (! $applied->ok) {
            throw new RuntimeException("The project's browser could not be set up: {$applied->error}");
        }

        $ip = (string) ($kubectl->get(new ResourceRef('Service', $name, $namespace))['spec']['clusterIP'] ?? '');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException("The project's browser has no address yet. Run the command again.");
        }

        return RenderDriver::connection($ip, $browser->port()) + $public;
    }
}
