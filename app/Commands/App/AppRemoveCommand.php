<?php

namespace App\Commands\App;

use App\Apps\AppLifecycleManager;
use App\Apps\Commons\CommonsRelease;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Services\ToolRegistry;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesToolFirewallPorts;
use LaraKube\AppSchema\AppSpec;
use LaravelZero\Framework\Commands\Command;

/**
 * Removes an installed declarative data app, preserving external backing services
 * and (when `--keep-data` is passed) cluster PVCs/Secrets and its Plex Commons resources.
 */
class AppRemoveCommand extends Command
{
    use ConfirmsDestructiveAction, DeploysClusterTool, EmitsJsonOutput, LaraKubeOutput, ManagesToolFirewallPorts;

    protected $signature = 'app:remove
        {environment=local : Environment whose cluster hosts the app}
        {--app= : Installed data app slug to remove}
        {--domain= : Host or instance identifying which install to remove}
        {--keep-data : Keep PersistentVolumeClaims, Secrets and the app\'s Plex Commons database, Valkey index and buckets}
        {--skip-firewall : Skip closing VPS firewall ports over provider API / SSH}
        {--context= : Target a specific kube-context}
        {--force : Skip destructive confirmation prompt}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Remove an installed declarative app release from the cluster';

    public function handle(AppLifecycleManager $manager): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $slug = trim((string) ($this->option('app') ?? ''));
        if ($slug === '') {
            return $this->failOut($json, 'Pass --app=<slug>.');
        }

        $env = (string) $this->argument('environment');
        $contextName = $this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null);
        $cluster = Kubectl::forContext($contextName);
        $entries = ToolRegistry::on($cluster)->entriesBySlug($slug);

        $domain = trim((string) ($this->option('domain') ?? ''));

        if ($entries === []) {
            return $this->removeUnrecorded($json, $slug, $domain, $contextName);
        }

        $row = null;
        if ($domain !== '') {
            foreach ($entries as $candidate) {
                if (($candidate['host'] ?? null) === $domain || ($candidate['instance'] ?? null) === $domain) {
                    $row = $candidate;
                    break;
                }
            }
            if ($row === null) {
                return $this->failOut($json, "No installed instance of '{$slug}' matches '{$domain}'.");
            }
        } elseif (count($entries) === 1) {
            $row = $entries[0];
        } else {
            return $this->failOut($json, "Multiple instances of '{$slug}' exist; pass --domain=<host>.");
        }

        $host = (string) ($row['host'] ?? '');
        $instance = (string) ($row['instance'] ?? '');
        $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
        $specConfigMap = is_string($row['spec_configmap'] ?? null) ? $row['spec_configmap'] : null;
        $keepData = (bool) $this->option('keep-data');

        if (! (bool) $this->option('force') && ! $this->confirmDestructive([
            "Remove {$slug} ({$host}) from {$namespace}".($keepData ? ' (keeping PVCs, Secrets and its Plex Commons data)' : ' (deleting PVCs, Secrets and its Plex Commons data)').'.',
        ])) {
            return 0;
        }

        $summary = $manager->remove($cluster, $slug, $instance, $namespace, $specConfigMap, $keepData);

        // Its database, Valkey index and buckets on the Commons go with it, unless the data is kept.
        $commons = ['released' => [], 'failed' => []];
        if (! $keepData && $summary['commonsTenants'] !== []) {
            $commons = (new CommonsRelease(new PlexService($contextName)))->release($summary['commonsTenants']);
        }

        if (! (bool) $this->option('skip-firewall') && $summary['ports'] !== [] && ToolRegistry::on($cluster)->entriesBySlug($slug) === []) {
            $this->closeCustomToolPorts($slug, $summary['ports'], $env);
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'slug' => $slug, 'instance' => $instance, 'commonsReleased' => $commons['released'], 'commonsNotReleased' => $commons['failed']] + $summary);

            return 0;
        }

        $this->laraKubeInfo("Removed {$slug} ({$host}).");
        if ($commons['released'] !== []) {
            $this->line('  <fg=gray>Released from the Plex Commons:</> '.implode(', ', $commons['released']));
        }
        foreach ($commons['failed'] as $tenant => $reason) {
            $this->laraKubeWarn("{$tenant} is still on the Plex Commons: {$reason}");
            $this->line("  <fg=gray>Free it with</> <fg=cyan>larakube plex:evict --tenant={$tenant}</>");
        }
        if ($summary['skippedExternalServices'] !== []) {
            $this->line('  <fg=gray>External service(s) untouched:</> '.implode(', ', $summary['skippedExternalServices']));
        }

        return 0;
    }

    /**
     * An app the cluster has no record of: an install that failed before it was recorded, or one
     * already removed. There is nothing to delete, so removing it succeeds, as a re-run should.
     * Its Commons database and Valkey index may still exist from the failed install: unless the
     * data is kept, they are released by the tenant name the install gives them.
     */
    private function removeUnrecorded(bool $json, string $slug, string $domain, ?string $contextName): int
    {
        $commons = ['released' => [], 'failed' => []];

        if (! (bool) $this->option('keep-data') && $domain !== '') {
            // AppSpec::commonsTenant(): `<slug>_<instance>`, dashes as underscores.
            $tenant = str_replace('-', '_', $slug).'_'.str_replace('-', '_', AppSpec::instanceSlugFromHost($domain));

            if ((bool) $this->option('force') || $this->confirmDestructive(["Release {$tenant}'s Plex Commons database and Valkey index, left by an install of {$slug} that never finished."])) {
                $commons = (new CommonsRelease(new PlexService($contextName)))->release([$tenant]);
            }
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'slug' => $slug, 'installed' => false, 'commonsReleased' => $commons['released'], 'commonsNotReleased' => $commons['failed']]);

            return 0;
        }

        $this->laraKubeInfo("{$slug} isn't installed on this cluster, so there is nothing to remove.");
        if ($commons['released'] !== []) {
            $this->line('  <fg=gray>Released from the Plex Commons:</> '.implode(', ', $commons['released']));
        }
        foreach ($commons['failed'] as $tenant => $reason) {
            $this->laraKubeWarn("{$tenant} is still on the Plex Commons: {$reason}");
            $this->line("  <fg=gray>Free it with</> <fg=cyan>larakube plex:evict --tenant={$tenant}</>");
        }

        return 0;
    }

    private function failOut(bool $json, string $message): int
    {
        if ($json) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        } else {
            $this->laraKubeError($message);
        }

        return 1;
    }
}
