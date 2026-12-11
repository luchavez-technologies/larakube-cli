<?php

namespace App\Commands\Tool;

use App\Apps\AppSpecStore;
use App\Apps\InstalledApp;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\Labels;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolHost;
use App\Traits\StreamsProcessOutput;

use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

/**
 * Unified `tool:logs <environment> --tool=<slug>` command replacing per-app
 * `<app>:logs` commands for both built-in ClusterTool apps and data apps (ADR 0048).
 */
class ToolLogsCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, LaraKubeOutput, RequiresFlagsWhenNonInteractive, ResolvesToolHost, StreamsProcessOutput;

    protected $signature = 'tool:logs
        {environment=local : Environment to tail logs from}
        {--tool= : App or tool slug to tail logs for (e.g. grafana, windmill)}
        {--context= : Target a specific kube-context}
        {--domain= : Target a specific registered instance by domain/host}
        {--tail=100 : Number of lines to show from the end of the logs}
        {--f|follow : Stream live logs}
        {--previous : Print the logs for the previous instance of the container}
        {--component= : Component deployment stem or pod component filter}
        {--since= : With --json, only lines newer than this duration (e.g. 5m)}
        {--since-time= : With --json, only lines after this RFC3339 time}
        {--json : Emit machine-readable JSON log lines tagged by component}';

    protected $description = 'Tail logs for an installed Cluster App or built-in tool';

    public function handle(AppSpecStore $specStore): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        try {
            $slug = $this->flagOrPrompt(
                'tool',
                fn () => text(label: 'Which tool or app should tail logs for?', required: true),
                'the tool or app to tail logs for',
                '--tool=grafana',
            );
        } catch (MissingFlagException $e) {
            if ($json) {
                $this->failOut(true, $e->getMessage());

                return 1;
            }

            throw $e;
        }

        $env = (string) $this->argument('environment');
        $context = $this->resolveToolContext($env, (string) $this->option('context') ?: null);
        $cluster = Kubectl::forContext($context);
        $kubectl = $cluster->prefix();

        $resolved = $this->resolveTarget($cluster, $kubectl, $slug, $specStore, $json);
        if ($resolved === null) {
            return 1;
        }

        if ($json) {
            return $this->emitJsonLogs($cluster, $resolved['slug'], $resolved['namespace'], $resolved['instance'], $resolved['deployment'], $resolved['app']);
        }

        $tail = (int) ($this->option('tail') ?: 100);
        $follow = $this->option('follow') ? '-f' : '';
        $previous = $this->option('previous') ? '--previous' : '';
        $ns = $resolved['namespace'];
        $deployment = $resolved['deployment'];

        $this->laraKubeInfo("Tailing logs for {$resolved['label']} ({$deployment}) in namespace '{$ns}'...");

        return $this->runInteractive(trim("{$kubectl} logs deployment/{$deployment} -n {$ns} --tail={$tail} {$follow} {$previous}"));
    }

    /**
     * @return array{slug: string, label: string, instance: string, namespace: string, deployment: string, app: ?InstalledApp}|null
     */
    private function resolveTarget(Kubectl $cluster, string $kubectl, string $slug, AppSpecStore $specStore, bool $json): ?array
    {
        $registry = ToolRegistry::on($kubectl);
        $entries = $registry->entriesBySlug($slug);
        $domain = trim((string) ($this->option('domain') ?: ''));
        $component = trim((string) ($this->option('component') ?: '')) ?: null;
        $builtIn = ClusterTool::tryFrom($slug);

        $row = null;
        if ($entries !== []) {
            if ($domain !== '') {
                $normalized = ToolInstance::normalizeHost($domain);
                foreach ($entries as $candidate) {
                    if (($candidate['host'] ?? null) === $normalized || ($candidate['instance'] ?? null) === $domain) {
                        $row = $candidate;
                        break;
                    }
                }
                if ($row === null) {
                    $this->failOut($json, "No installed instance of '{$slug}' found matching '{$normalized}'.");

                    return null;
                }
            } elseif (count($entries) === 1) {
                $row = $entries[0];
            } else {
                $this->failOut($json, "Multiple instances of '{$slug}' are installed; pass --domain=<host>.");

                return null;
            }
        }

        if ($row !== null) {
            $instance = (string) ($row['instance'] ?? '');
            $specConfigMap = $row['spec_configmap'] ?? null;

            if (is_string($specConfigMap) && $specConfigMap !== '') {
                $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
                $loaded = $specStore->load($cluster, $namespace, $specConfigMap);
                if ($loaded !== null) {
                    $app = InstalledApp::fromDataApp($loaded['spec'], $row, $loaded['meta']);
                    $deployment = $component !== null ? $loaded['spec']->resourceStem($instance, $component) : $app->deploymentName();

                    return [
                        'slug' => $app->slug(),
                        'label' => $app->label(),
                        'instance' => $instance,
                        'namespace' => $app->namespace(),
                        'deployment' => $deployment,
                        'app' => $app,
                    ];
                }
            }

            if ($builtIn !== null) {
                $app = InstalledApp::fromClusterTool($builtIn, $row);
                $deployment = $component !== null && $instance !== ''
                    ? ToolInstance::forInstance($builtIn, $instance, $app->engine())->deployment($component)
                    : $app->deploymentName();

                return [
                    'slug' => $app->slug(),
                    'label' => $app->label(),
                    'instance' => $instance,
                    'namespace' => $app->namespace(),
                    'deployment' => $deployment,
                    'app' => $app,
                ];
            }

            $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
            $base = $component ?? $slug;
            $deployment = $instance === '' ? $base : "{$base}-{$instance}";

            return [
                'slug' => $slug,
                'label' => (string) ($row['name'] ?? $slug),
                'instance' => $instance,
                'namespace' => $namespace,
                'deployment' => $deployment,
                'app' => null,
            ];
        }

        if ($builtIn !== null) {
            $instance = $domain !== '' ? $builtIn->instanceSlugFromHost(ToolInstance::normalizeHost($domain)) : '';
            $app = InstalledApp::fromClusterTool($builtIn, ['instance' => $instance]);

            return [
                'slug' => $builtIn->value,
                'label' => $builtIn->brandName(),
                'instance' => $instance,
                'namespace' => $builtIn->namespace(),
                'deployment' => $builtIn->deploymentName($instance),
                'app' => $app,
            ];
        }

        $this->failOut($json, "App '{$slug}' is not recognized or installed on this cluster.");

        return null;
    }

    private function emitJsonLogs(
        Kubectl $cluster,
        string $slug,
        string $ns,
        string $instance,
        string $deployment,
        ?InstalledApp $app,
    ): int {
        $component = trim((string) ($this->option('component') ?: '')) ?: null;
        $selectors = [];

        if ($instance !== '') {
            $labelSet = array_filter([
                Labels::TOOL => $slug,
                Labels::INSTANCE => $instance,
                Labels::COMPONENT => $component,
            ], static fn (?string $v): bool => $v !== null && $v !== '');
            $selectors[] = Labels::selector($labelSet);
        }

        $components = $this->podComponents($cluster, $ns, $selectors);

        if ($components === [] && $component === null) {
            $selectors = $this->deploymentSelectors($cluster, $ns, $deployment, $app?->deploymentNames() ?? [$deployment]);
            $components = $this->podComponents($cluster, $ns, $selectors);
        }

        $lines = [];
        foreach ($components !== [] ? $selectors : [] as $selector) {
            $args = [
                'logs', '-n', $ns, '-l', $selector, '--prefix', '--all-containers', '--timestamps', '--max-log-requests=20',
                '--tail='.max(1, (int) ($this->option('tail') ?: 100)),
            ];
            if ($this->option('since-time')) {
                $args[] = '--since-time='.$this->option('since-time');
            } elseif ($this->option('since')) {
                $args[] = '--since='.$this->option('since');
            }

            foreach (preg_split('/\R/', $cluster->raw($args, timeoutSeconds: 30)->output) ?: [] as $raw) {
                if (preg_match('/^\[pod\/([^\/\]]+)\/([^\]]+)\] (\S+) ?(.*)$/', $raw, $m) !== 1) {
                    continue;
                }

                $lines[] = [
                    'time' => $m[3],
                    'pod' => $m[1],
                    'container' => $m[2],
                    'component' => $components[$m[1]] ?? '',
                    'line' => $m[4],
                ];
            }
        }

        usort($lines, static fn (array $a, array $b): int => strcmp($a['time'], $b['time']));

        $this->jsonOutput([
            'success' => true,
            'instance' => $instance !== '' ? $instance : null,
            'components' => array_values(array_unique(array_filter(array_values($components)))),
            'lines' => $lines,
        ]);

        return 0;
    }

    /**
     * @param  list<string>  $selectors
     * @return array<string, string>
     */
    private function podComponents(Kubectl $cluster, string $ns, array $selectors): array
    {
        $components = [];
        foreach ($selectors as $selector) {
            foreach ($cluster->raw(['get', 'pods', '-n', $ns, '-l', $selector, '-o', 'json'])->json()['items'] ?? [] as $pod) {
                $components[(string) ($pod['metadata']['name'] ?? '')] = (string) ($pod['metadata']['labels'][Labels::COMPONENT] ?? '');
            }
        }

        return $components;
    }

    /**
     * @param  list<string>  $knownDeployments
     * @return list<string>
     */
    private function deploymentSelectors(Kubectl $cluster, string $ns, string $primaryDeployment, array $knownDeployments): array
    {
        $selectors = [];
        foreach ($cluster->raw(['get', 'deployments', '-n', $ns, '-o', 'json'])->json()['items'] ?? [] as $deployment) {
            $name = (string) ($deployment['metadata']['name'] ?? '');
            $matchLabels = $deployment['spec']['selector']['matchLabels'] ?? [];

            if ((in_array($name, $knownDeployments, true) || $name === $primaryDeployment) && is_array($matchLabels) && $matchLabels !== []) {
                $selectors[] = Labels::selector($matchLabels);
            }
        }

        return $selectors;
    }

    private function failOut(bool $json, string $message): void
    {
        if ($json) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        } else {
            $this->laraKubeError($message);
        }
    }
}
