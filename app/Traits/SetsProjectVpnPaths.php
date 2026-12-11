<?php

namespace App\Traits;

use App\Data\ConfigData;
use App\Data\ResourceRef;
use App\Services\Kubectl;

/**
 * vpn:wire / vpn:unwire --path: restrict part of a project's web app (e.g. /admin) to NetBird
 * VPN peers. The paths are saved on the environment; the next deploy renders them.
 */
trait SetsProjectVpnPaths
{
    /** Null when --path wasn't given, so the caller carries on with the tool path. */
    protected function setProjectVpnPath(string $env, bool $restrict): ?int
    {
        $path = trim((string) ($this->option('path') ?: ''));
        if ($path === '') {
            return null;
        }

        if ((string) ($this->option('tool') ?: '') !== '') {
            $this->laraKubeError('Pass either --tool (an app) or --path (part of this project), not both.');

            return 1;
        }

        $path = '/'.trim($path, '/');
        if ($path === '/' || preg_match('#^/[A-Za-z0-9._~/-]+$#', $path) !== 1) {
            $this->laraKubeError("'{$path}' isn't a path this can restrict. Pass one like --path=/admin.");

            return 1;
        }

        $projectPath = (string) getcwd();
        $config = file_exists($projectPath.'/'.ConfigData::CONFIG_FILE) ? ConfigData::loadFromFile($projectPath) : null;
        if ($config === null) {
            $this->laraKubeError('--path restricts part of a project: run it inside the project folder.');

            return 1;
        }

        $environment = $config->environments[$env] ?? null;
        if ($env === 'local' || $environment === null) {
            $this->laraKubeError("'{$env}' isn't a cloud environment of {$config->getName()}.");

            return 1;
        }

        $paths = $environment->vpnOnlyPaths;
        $paths = $restrict
            ? array_values(array_unique([...$paths, $path]))
            : array_values(array_filter($paths, static fn (string $p): bool => $p !== $path));
        sort($paths);

        if ($paths === $environment->vpnOnlyPaths) {
            $this->laraKubeInfo($restrict ? "{$path} is already VPN-only on {$env}." : "{$path} wasn't VPN-only on {$env}.");

            return 0;
        }

        $environment->vpnOnlyPaths = $paths;
        $config->saveToFile($projectPath);

        // A deploy only applies what's rendered, so the last path's Ingress is removed here.
        if ($paths === []) {
            $namespace = $config->getNamespace($env);
            Kubectl::forContext($this->resolveToolContext($env, $this->option('context')))->delete(
                new ResourceRef('Ingress', $config->getServerVariation()->getPodName($config).'-vpn-paths', $namespace),
                new ResourceRef('Middleware', 'vpn-only-paths', $namespace),
            );
        }

        $this->laraKubeInfo($restrict
            ? "✅ {$path} on {$env} is now for NetBird VPN peers only, from the next deploy."
            : "✅ {$path} on {$env} is public again".($paths === [] ? '.' : ', from the next deploy.'));
        $this->line("  <fg=gray>Deploy {$env} to apply it (Desktop's Deploy, or `larakube cloud:deploy {$env}`).</>");

        return 0;
    }
}
