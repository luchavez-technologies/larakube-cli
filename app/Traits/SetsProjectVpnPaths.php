<?php

namespace App\Traits;

use App\Data\ConfigData;
use App\Data\ResourceRef;
use App\Services\Kubectl;

/**
 * vpn:wire / vpn:unwire --path: restrict part of a project's web app (e.g. /admin) to NetBird
 * VPN peers. The paths are saved on the environment and written into its manifests, for the
 * next deploy to apply, whether that deploy runs here or in the project's CI.
 */
trait SetsProjectVpnPaths
{
    use GeneratesProjectInfrastructure, InteractsWithScopedRbac;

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

        if ($config->framework !== null && ! $config->framework->isPhp()) {
            $this->laraKubeError('--path works for PHP projects only.');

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

        $context = (string) $this->resolveToolContext($env, $this->option('context'));
        $namespace = $config->getNamespace($env);

        // Resolving the context can record it in the project, so the paths go on a fresh read.
        $config = ConfigData::loadFromFile($projectPath);

        if ($restrict && ! $this->deployerMayManageVpnPaths($context, $namespace, $config->getName(), $env)) {
            $this->laraKubeError("Couldn't let {$env}'s deploys manage this rule, so nothing was changed. Check that the cluster answers, then run this again.");

            return 1;
        }

        $config->environments[$env]->vpnOnlyPaths = $paths;
        $config->saveToFile($projectPath);
        if (is_dir($config->getK8sPath()."/overlays/{$env}")) {
            $this->syncVpnPathManifests($config, $env);
        }

        // A deploy never removes what is no longer rendered, so the last path's Ingress goes here.
        if ($paths === []) {
            Kubectl::forContext($context)->delete(
                new ResourceRef('Ingress', $config->getServerVariation()->getPodName($config).'-vpn-paths', $namespace),
                new ResourceRef('Middleware', 'vpn-only-paths', $namespace),
            );
        }

        $this->laraKubeInfo($restrict
            ? "✅ {$path} on {$env} is now for NetBird VPN peers only, from the next deploy."
            : "✅ {$path} on {$env} is public again".($paths === [] ? '.' : ', from the next deploy.'));
        $this->line($paths === []
            ? '  <fg=gray>It is open now. Commit the change, so the next deploy keeps it that way.</>'
            : "  <fg=gray>Deploy {$env} to apply it (Desktop's Deploy, or `larakube cloud:deploy {$env}`). If your CI deploys it, commit and push the change.</>");

        return 0;
    }

    /**
     * A project's deploys use their own login. One made before it could manage this rule would be
     * refused, and the whole deploy with it, so its rights are brought up to date first. A project
     * without that login gets it, with the right rights, on its first deploy.
     */
    private function deployerMayManageVpnPaths(string $context, string $namespace, string $app, string $env): bool
    {
        $role = Kubectl::forContext($context)->raw(['get', 'role', $this->deployerName(), '-n', $namespace, '-o', 'name', '--ignore-not-found']);

        return $role->ok && (trim($role->output) === '' || $this->ensureScopedRbac($context, $namespace, $app, $env));
    }
}
