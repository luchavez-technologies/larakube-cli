<?php

namespace App\Commands\Tool;

use App\Apps\AppSpecStore;
use App\Apps\InstalledApp;
use App\Enums\ClusterTool;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesStandaloneEnvironment;
use LaravelZero\Framework\Commands\Command;

/**
 * Proxy to `{tool}:show`, so `tool:show --tool=windmill` and `windmill:show` are the
 * same thing. Two ways in, one implementation: the per-tool command is where
 * tool-specific detail lives, and this is the discoverable entry point for
 * someone who knows they have "some tool" but not its command name.
 *
 * Which tools exist and which are installed comes from the cluster registry,
 * never from a project file — see ToolListCommand for why.
 */
class ToolShowCommand extends Command
{
    use InteractsWithToolRegistry, LaraKubeOutput, RequiresFlagsWhenNonInteractive, ResolvesStandaloneEnvironment;

    protected $signature = 'tool:show
        {environment? : The environment to inspect}
        {--tool=      : Tool slug to show (e.g. flow, passwords)}
        {--domain=    : Forwarded to the underlying {tool}:show, to target one instance (or "all")}
        {--context=   : Target a specific kube-context}
        {--json       : Forwarded to the underlying {tool}:show}';

    protected $description = 'Show how to reach one shared cluster tool (proxies {tool}:show)';

    protected $aliases = ['app:show'];

    public function handle(AppSpecStore $specStore): int
    {
        [$env, $kubectl] = $this->resolveStandaloneEnvironmentAndKubectl();

        $explicitSlug = trim((string) ($this->option('tool') ?? ''));
        if ($explicitSlug !== '' && ClusterTool::tryFrom($explicitSlug) === null) {
            return $this->showDataApp($kubectl, $explicitSlug, $specStore);
        }

        $resolved = $this->resolveTool($kubectl);
        if ($resolved === null) {
            return 1;
        }

        if (is_string($resolved)) {
            return $this->showDataApp($kubectl, $resolved, $specStore);
        }

        $tool = $resolved;

        if ($tool->service() === null) {
            $this->laraKubeError("{$tool->getLabel()} has no web interface, so there is nothing to show.");

            return 1;
        }

        $params = ['environment' => $env ?: 'local'];

        if ($this->option('context')) {
            $params['--context'] = $this->option('context');
        }
        if ($this->option('domain')) {
            $params['--domain'] = $this->option('domain');
        }
        if ($this->option('json')) {
            $params['--json'] = true;
        }

        return $this->call($tool->showCommand(), $params);
    }

    /**
     * The tool to show: --tool when given, otherwise a pick from what is
     * ACTUALLY installed on this cluster (not the full catalogue — offering an
     * uninstalled tool would only ever produce "not installed").
     */
    protected function resolveTool(string $kubectl): ClusterTool|string|null
    {
        $slug = (string) ($this->option('tool') ?? '');

        if ($slug !== '') {
            $tool = ClusterTool::tryFrom($slug);
            if ($tool === null) {
                $this->laraKubeError("Unknown tool '{$slug}'.");
                $this->line('  <fg=gray>Available: </>'.implode(', ', array_column(ClusterTool::cases(), 'value')));

                return null;
            }

            return $tool;
        }

        $installedOptions = [];
        foreach ($this->getRegisteredTools($kubectl) as $entry) {
            $entrySlug = (string) ($entry['tool'] ?? '');
            if ($entrySlug === '') {
                continue;
            }
            $tool = ClusterTool::tryFrom($entrySlug);
            if ($tool !== null) {
                $canonical = $tool->canonicalTool($entry['engine'] ?? null);
                $installedOptions[$canonical->value] = $canonical->getLabel();
            } else {
                $installedOptions[$entrySlug] = ucfirst($entrySlug).' (data app)';
            }
        }

        if ($installedOptions === []) {
            $this->laraKubeInfo('No tools are installed on this cluster.');
            $this->line('  <fg=gray>Install one with</> <fg=blue>larakube tool:add</><fg=gray>.</>');

            return null;
        }

        if ($this->cannotPrompt()) {
            $firstSlug = (string) array_key_first($installedOptions);
            throw new MissingFlagException(
                'tool',
                'which tool to show',
                'larakube tool:show production --tool='.$firstSlug,
            );
        }

        asort($installedOptions);

        $chosen = \Laravel\Prompts\select(
            label: 'Which tool would you like to see?',
            options: $installedOptions,
            scroll: max(5, count($installedOptions)),
        );

        return ClusterTool::tryFrom($chosen) ?? $chosen;
    }

    private function showDataApp(string $kubectl, string $slug, AppSpecStore $specStore): int
    {
        $registry = ToolRegistry::on($kubectl);
        $entries = $registry->entriesBySlug($slug);
        if ($entries === []) {
            $this->laraKubeError("Unknown tool '{$slug}'.");

            return 1;
        }

        $domain = trim((string) ($this->option('domain') ?? ''));
        $row = null;
        if ($domain !== '') {
            foreach ($entries as $candidate) {
                if (($candidate['host'] ?? null) === $domain || ($candidate['instance'] ?? null) === $domain) {
                    $row = $candidate;
                    break;
                }
            }
        } elseif (count($entries) === 1) {
            $row = $entries[0];
        } else {
            $this->laraKubeError("Multiple instances of '{$slug}' found; pass --domain=<host>.");

            return 1;
        }

        if ($row === null) {
            $this->laraKubeError("No installed instance of '{$slug}' matches '{$domain}'.");

            return 1;
        }

        $cluster = Kubectl::fromPrefix($kubectl);
        $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
        $specCm = (string) ($row['spec_configmap'] ?? '');
        $loaded = $specCm !== '' ? $specStore->load($cluster, $namespace, $specCm) : null;
        $app = $loaded !== null ? InstalledApp::fromDataApp($loaded['spec'], $row, $loaded['meta']) : null;
        $host = (string) ($row['host'] ?? '');
        $instance = (string) ($row['instance'] ?? '');
        $aliases = (array) ($row['aliases'] ?? []);
        $payload = [
            'tool' => $slug,
            'name' => $app?->label() ?? ucfirst($slug),
            'instance' => $instance,
            'namespace' => $namespace,
            'host' => $host,
            'url' => $host !== '' ? "https://{$host}" : null,
            'aliases' => $aliases,
            'version' => $app?->version() ?? ($row['version'] ?? null),
            'appVersion' => $app?->appVersion() ?? ($row['app_version'] ?? null),
            'source' => 'data',
            'deployment' => $app?->deploymentName() ?? ($instance !== '' ? "{$slug}-{$instance}" : $slug),
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

            return 0;
        }

        $this->renderHeader();
        $this->laraKubeInfo("{$payload['name']} ({$slug})");
        if ($payload['url'] !== null) {
            $this->line("  <fg=gray>Access URL:</>  <fg=blue>{$payload['url']}</>");
        }
        $this->line("  <fg=gray>Namespace:</>   {$namespace}");
        $this->line("  <fg=gray>Deployment:</>  {$payload['deployment']}");
        if ($payload['version'] !== null) {
            $this->line("  <fg=gray>Version:</>     v{$payload['version']}");
        }

        return 0;
    }
}
