<?php

namespace App\Commands\Tool;

use App\Apps\AppSpecStore;
use App\Apps\InstalledApp;
use App\Contracts\ClusterToolVendor;
use App\Contracts\HasOidcWiring;
use App\Contracts\HasRotatableDatabasePassword;
use App\Contracts\HasSmtpWiring;
use App\Contracts\UsesForwardAuth;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Enums\ClusterToolComponentRole;
use App\Services\Kubectl;
use App\Support\K8sAnnotations;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\LaraKubeOutput;
use App\Traits\ResolvesStandaloneEnvironment;
use App\Traits\SyncsClusterSecrets;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;

/**
 * Show every shared cluster tool and whether it is installed on this cluster.
 *
 * The cluster registry (the `larakube-tools-registry` Secret) is the single
 * source of truth — deliberately NOT `.larakube.json`. These tools are cluster
 * infrastructure, not properties of any one Laravel app: a cluster can host
 * many projects, and a project can target many clusters, so recording tool
 * state in a project file would be both wrong and unshareable. Asking the
 * cluster means the answer is correct from any machine, in any project, or in
 * no project at all.
 */
class ToolListCommand extends Command
{
    use InteractsWithToolRegistry, LaraKubeOutput, ResolvesStandaloneEnvironment, SyncsClusterSecrets;

    protected $signature = 'tool:list
        {environment? : The environment to inspect}
        {--context=   : Target a specific kube-context}
        {--installed  : Only list tools that are actually installed}
        {--registry-only : Read only the tool registry on the cluster — fast but unverified, with no live Deployment probes, host lookups or wiring checks}
        {--refresh    : Rebuild the cluster registry from Deployments that follow the naming convention}
        {--dry-run    : With --refresh, show what would be written without touching the registry}
        {--json       : Emit one machine-readable JSON array on stdout}';

    protected $description = 'List LaraKube shared cluster tools and which are installed';

    protected $aliases = ['app:list'];

    /** @var list<string>|false|null OpenBao's static roles, listed once; false until listed, null when unknown */
    private array|false|null $staticRoles = false;

    /** @var array<string, array<string, true>> resource names by "kind|namespace", see resourceExists() */
    private array $resourceNames = [];

    public function handle(): int
    {
        if (! $this->option('json')) {
            $this->renderHeader();
        }

        [$env, $kubectl] = $this->resolveStandaloneEnvironmentAndKubectl();

        if ($this->option('refresh')) {
            return $this->refreshRegistry($kubectl);
        }

        $onlyInstalled = (bool) $this->option('installed');
        $registryOnly = (bool) $this->option('registry-only');
        $registered = $this->getRegisteredTools($kubectl);

        if (! $registryOnly) {
            $registered = $this->pruneBogusRegistryEntries($kubectl, $registered);
        }

        // Tools running on the cluster but missing from the registry. When
        // there are any, adopt the convention-named ones into the registry
        // (as --refresh does), so the fast registry-only view sees them too.
        $liveUnregistered = [];
        if (! $registryOnly) {
            foreach (ClusterTool::cases() as $tool) {
                $isRegistered = array_filter(
                    $registered,
                    function ($e) use ($tool): bool {
                        $slug = $e['tool'] ?? null;
                        if ($slug === $tool->value) {
                            return true;
                        }
                        $rowTool = ClusterTool::tryFrom((string) $slug);

                        return $rowTool?->canonicalTool($e['engine'] ?? null) === $tool;
                    },
                ) !== [];

                if (! $isRegistered) {
                    $liveUnregistered[$tool->value] = $this->isToolPresentOnCluster($kubectl, $tool);
                }
            }

            if (in_array(true, $liveUnregistered, true) && $this->adoptDiscoveredTools($kubectl, $this->discoverConventionTools($kubectl)['found'], $registered) > 0) {
                $registered = $this->getRegisteredTools($kubectl);
            }
        }

        $rows = [];
        foreach (ClusterTool::cases() as $tool) {
            $vendor = $tool->vendor();
            $instances = array_values(array_filter(
                $registered,
                function ($e) use ($tool): bool {
                    $slug = $e['tool'] ?? null;
                    if ($slug === $tool->value) {
                        return true;
                    }
                    $rowTool = ClusterTool::tryFrom((string) $slug);

                    return $rowTool?->canonicalTool($e['engine'] ?? null) === $tool;
                },
            ));

            if ($instances === []) {
                $isPresent = $liveUnregistered[$tool->value] ?? false;
                $instances = [['tool' => $tool->value, 'instance' => '', 'installed' => $isPresent]];
            } else {
                foreach ($instances as &$inst) {
                    $inst['installed'] = true;
                }
                unset($inst);
            }

            foreach ($instances as $entry) {
                $instance = $entry['instance'] ?? '';
                $installed = (bool) ($entry['installed'] ?? true);

                if ($onlyInstalled && ! $installed) {
                    continue;
                }

                $host = $entry['host'] ?? null;
                if (! $registryOnly && $installed && ($host === null || $host === '')) {
                    $host = $this->resolveLiveToolHost($kubectl, $tool, $instance);
                    if ($host !== null && $host !== '') {
                        $this->registerTool($kubectl, $tool, ['host' => $host], $instance);
                    }
                }

                $aliasHosts = $entry['aliases'] ?? [];
                $aliasSuffix = $aliasHosts !== [] ? ' (+'.count($aliasHosts).' alias)' : '';

                $serviceLabel = $tool->brandName();
                if ($instance !== '') {
                    $serviceLabel .= " [{$instance}]";
                }

                $rows[] = [
                    ...$tool->toCatalogRow($entry['engine'] ?? null, $env === 'local'),
                    'instance' => $instance,
                    'brand' => $serviceLabel,
                    'installed' => $installed,
                    'removeCommand' => $tool->removeCommand($entry['engine'] ?? null),
                    'namespace' => $tool->namespace(),
                    'host' => $host,
                    'aliases' => $aliasHosts,
                    'url' => $host !== null ? 'https://'.$host.$aliasSuffix : null,
                    'installedAt' => $entry['installedAt'] ?? null,
                    'verified' => ! $registryOnly,
                    // The names this instance holds on the shared Commons, so a GUI can find its
                    // tenants — none of them when this instance bypassed Commons (--no-plex):
                    // these are still just templated names, never confirmed against a live
                    // tenant, so a --no-plex instance must not get one at all.
                    'commons' => $instance === '' || ($entry['noPlex'] ?? false) === true ? ['databases' => [], 'redis' => [], 'buckets' => []] : [
                        'databases' => array_values($tool->commonsDatabases($instance, $entry['engine'] ?? null)),
                        'redis' => array_values($tool->commonsRedisTenants($instance)),
                        'buckets' => array_values($tool->commonsBuckets($instance, $entry['engine'] ?? null)),
                    ],
                    'vendor' => $vendor,
                    'components' => array_map(fn ($c) => [
                        'key' => $c->key,
                        'label' => $c->label(),
                        'role' => $c->role->value,
                        'deployment' => $c->deployment,
                        'container' => $c->container ?? $c->deployment,
                        'description' => $c->description(),
                        'backup' => $c->backupVolume,
                    ], $tool->components($instance)),
                ];
            }
        }

        foreach ($registered as $entry) {
            $slug = (string) ($entry['tool'] ?? '');
            if ($slug === '' || ClusterTool::tryFrom($slug) !== null) {
                continue;
            }

            $instance = (string) ($entry['instance'] ?? '');
            $host = isset($entry['host']) && $entry['host'] !== '' ? (string) $entry['host'] : null;
            $namespace = (string) ($entry['namespace'] ?? "larakube-{$slug}");
            $specCm = is_string($entry['spec_configmap'] ?? null) ? $entry['spec_configmap'] : '';
            $loaded = ! $registryOnly && $specCm !== ''
                ? app(AppSpecStore::class)->load(Kubectl::fromPrefix($kubectl), $namespace, $specCm)
                : null;
            $app = $loaded !== null ? InstalledApp::fromDataApp($loaded['spec'], $entry, $loaded['meta']) : null;
            $label = $app?->label() ?? ucfirst($slug);
            $aliasHosts = $entry['aliases'] ?? [];
            $aliasSuffix = $aliasHosts !== [] ? ' (+'.count($aliasHosts).' alias)' : '';

            $components = [];
            if ($app !== null) {
                foreach ($app->appSpec()?->components ?? [] as $comp) {
                    $compName = (string) ($comp['name'] ?? $slug);
                    $dep = $app->appSpec()?->resourceStem($instance, $compName) ?? ($instance !== '' ? "{$compName}-{$instance}" : $compName);
                    $components[] = [
                        'key' => $compName,
                        'label' => ucfirst($compName),
                        'role' => 'primary',
                        'deployment' => $dep,
                        'container' => $compName,
                        'description' => $label,
                        'backup' => false,
                    ];
                }
            }
            if ($components === []) {
                $dep = $instance !== '' ? "{$slug}-{$instance}" : $slug;
                $components[] = [
                    'key' => $slug,
                    'label' => $label,
                    'role' => 'primary',
                    'deployment' => $dep,
                    'container' => $slug,
                    'description' => $label,
                    'backup' => false,
                ];
            }

            $rows[] = [
                'tool' => $slug,
                'label' => $loaded['spec']->description ?? $label,
                'category' => $loaded['spec']->category ?? 'app',
                'local_safe' => true,
                'instance' => $instance,
                'brand' => $instance !== '' ? "{$label} [{$instance}]" : $label,
                'installed' => true,
                'removeCommand' => "app:remove --app={$slug}",
                'namespace' => $namespace,
                'host' => $host,
                'aliases' => $aliasHosts,
                'url' => $host !== null ? 'https://'.$host.$aliasSuffix : null,
                'installedAt' => $entry['installedAt'] ?? null,
                'verified' => ! $registryOnly,
                'source' => 'data',
                'version' => $entry['version'] ?? ($loaded['spec']->version ?? null),
                'commons' => ['databases' => [], 'redis' => [], 'buckets' => []],
                'vendor' => null,
                'spec' => $loaded['spec'] ?? null,
                'components' => $components,
            ];
        }

        if ($registryOnly) {
            foreach ($rows as &$row) {
                $row = array_merge($row, ['mail' => 'unverified', 'sso' => 'unverified', 'rotation' => 'unverified', 'sync' => 'unverified', 'vpn' => 'unverified', 'meet' => 'unverified', 'db_role' => null, 'paused' => false]);
                unset($row['vendor'], $row['spec']);
            }
            unset($row);

            return $this->renderRows($rows, $env);
        }

        // Readiness checks up front
        $openBaoReady = collect($rows)->contains(fn ($r) => $r['installed'] && $r['vendor'] instanceof HasRotatableDatabasePassword)
            ? $this->isOpenBaoBootstrapped($kubectl, $this->secretsNamespace())
            : false;

        // Paused Deployments are scaled to zero and carry the pause marker
        // (set by `tool:pause`; see K8sAnnotations::isPausedDeployment()). One `get deployment -o json` per DISTINCT
        // namespace among installed tools — not one per tool or per component —
        // covers every row's components in that namespace at once.
        $pausedDeployments = [];
        foreach (array_unique(array_map(fn ($r) => $r['namespace'], array_filter($rows, fn ($r) => $r['installed']))) as $ns) {
            $rawJson = trim(Process::run("{$kubectl} get deployment -n {$ns} -o json --ignore-not-found")->output());
            $decoded = json_decode($rawJson, true);
            foreach (($decoded['items'] ?? []) as $item) {
                $name = (string) ($item['metadata']['name'] ?? '');
                if ($name !== '' && K8sAnnotations::isPausedDeployment($item)) {
                    $pausedDeployments[$name] = true;
                }
            }
        }

        foreach ($rows as &$r) {
            $r['paused'] = $r['installed'] && count(array_filter($r['components'], fn ($c) => isset($pausedDeployments[$c['deployment']]))) > 0;

            if ($r['vendor'] === null) {
                $dataSpec = $r['spec'] ?? null;
                $ns = (string) $r['namespace'];
                $inst = (string) $r['instance'];
                $hasSmtp = $dataSpec !== null && isset($dataSpec->wiring['smtp']);
                $hasOidc = $dataSpec !== null && $dataSpec->hasOidc();
                $hasVpn = $dataSpec !== null && isset($dataSpec->wiring['vpn']);

                $r['mail'] = $hasSmtp
                    ? ($this->resourceExists($kubectl, 'secret', $ns, $dataSpec->tokenName('smtp', $inst)) ? 'wired' : 'unwired')
                    : 'N/A';
                $r['sso'] = $hasOidc
                    ? ($this->resourceExists($kubectl, 'secret', $ns, $dataSpec->tokenName('oidc', $inst)) ? 'wired' : 'unwired')
                    : 'N/A';
                $r['rotation'] = 'N/A';
                $r['sync'] = 'N/A';
                $r['vpn'] = $hasVpn
                    ? ($this->resourceExists($kubectl, 'middleware', $ns, $dataSpec->tokenName('vpn-only', $inst)) ? 'mesh' : 'public')
                    : 'N/A';
                $r['meet'] = 'N/A';
                $r['db_role'] = null;
                unset($r['vendor'], $r['spec']);

                continue;
            }

            /** @var ClusterToolVendor $vendor */
            $vendor = $r['vendor'];
            $installed = $r['installed'];
            $instance = $r['instance'];
            $toolEnum = ClusterTool::from($r['tool']);
            $ns = $toolEnum->namespace();

            // 1. Mail (SMTP)
            // Through ClusterTool, not the vendor: it maps the schema onto the
            // instance's canonical Secret names, which is what the wire commands
            // write; a vendor's own 'secret' is not the instance's name.
            $smtpSchema = $toolEnum->smtpEnv(null, $instance);
            if (! ($vendor instanceof HasSmtpWiring) || $smtpSchema === null) {
                $r['mail'] = 'N/A';
            } elseif (! $installed) {
                $r['mail'] = '—';
            } else {
                $smtpSecret = $smtpSchema['secret'] ?? "{$r['tool']}-smtp";
                $wired = $this->resourceExists($kubectl, 'secret', $ns, $smtpSecret);
                $r['mail'] = $wired ? 'wired' : 'unwired';
            }

            // 2. SSO (OIDC / ForwardAuth)
            $oidcSchema = $toolEnum->oidcEnv(null, $instance);
            $isOidc = $vendor instanceof HasOidcWiring && $oidcSchema !== null;
            $isFwdAuth = $vendor instanceof UsesForwardAuth;
            if (! $isOidc && ! $isFwdAuth) {
                $r['sso'] = 'N/A';
            } elseif (! $installed) {
                $r['sso'] = '—';
            } else {
                if ($isOidc) {
                    $oidcSecret = $oidcSchema['secret'] ?? "{$r['tool']}-oidc";
                    $wired = $this->resourceExists($kubectl, 'secret', $ns, $oidcSecret);
                } else {
                    $wired = $this->resourceExists($kubectl, 'middleware', 'larakube-shared', 'sso-proxy-auth');
                }
                $r['sso'] = $wired ? 'wired' : 'unwired';
            }

            // 3. Rotation (OpenBao DB static role). HasRotatableDatabasePassword,
            // not the broader HasDbSecretRef it extends — the latter can exist
            // on a tool whose password isn't actually rotation-safe (e.g. baked
            // into a composed connection string), which is exactly the
            // distinction supportsDatabasePasswordRotation() enforces elsewhere.
            // Using the wrong one here would show "Rotation" as available for a
            // tool secrets:wire actually refuses to touch.
            $dbRole = ($vendor instanceof HasRotatableDatabasePassword && $vendor->dbSecretRef() !== null) ? ($toolEnum->commonsDatabases($instance)[0] ?? null) : null;
            $r['db_role'] = $dbRole;

            if (! ($vendor instanceof HasRotatableDatabasePassword) || $vendor->dbSecretRef() === null) {
                $r['rotation'] = 'N/A';
            } elseif (! $installed) {
                $r['rotation'] = '—';
            } else {
                $wired = ($dbRole !== null && $openBaoReady) ? $this->listedStaticRole($kubectl, $dbRole) : null;
                $r['rotation'] = $this->rotationCell($openBaoReady, $wired);
            }

            // 4. Secrets (OpenBao KV → ExternalSecret sync). Two different
            // ExternalSecrets can carry this: the bare-named one tool:init --tool=openbao's
            // static KV-mirror sweep maintains, or the dynamic '{secret}-db' one
            // secrets:wire creates — and tool:init --tool=openbao deliberately skips the
            // static one once the dynamic one exists (they'd otherwise race),
            // so a tool that's actually been secrets:wire'd only ever has the
            // '-db' name. Checking just the bare name meant this column showed
            // "unsynced" forever for every properly-rotated tool, right next to
            // Rotation showing the opposite — checking either name reflects
            // "is some form of OpenBao sync active," which is what this column
            // is actually meant to answer.
            $syncConfig = $toolEnum->openbaoSyncConfig($instance);
            if ($syncConfig === null) {
                $r['sync'] = 'N/A';
            } elseif (! $installed) {
                $r['sync'] = '—';
            } else {
                $wired = $this->resourceExists($kubectl, 'externalsecret', $syncConfig['namespace'], $syncConfig['secret'])
                    || $this->resourceExists($kubectl, 'externalsecret', $syncConfig['namespace'], "{$syncConfig['secret']}-db");
                $r['sync'] = $wired ? 'synced' : 'unsynced';
            }

            // 5. VPN (NetBird mesh)
            $vpnTarget = $toolEnum->vpnMiddlewareTarget($instance);
            if ($vpnTarget === null) {
                $r['vpn'] = 'N/A';
            } elseif (! $installed) {
                $r['vpn'] = '—';
            } else {
                $mwName = $vpnTarget['name'];
                $mwNs = $vpnTarget['namespace'];
                $wired = $this->resourceExists($kubectl, 'middleware', $mwNs, $mwName);
                $r['vpn'] = $wired ? 'mesh' : 'public';
            }

            // 6. Meet (LiveKit SFU)
            if ($toolEnum !== ClusterTool::MATRIX) {
                $r['meet'] = 'N/A';
            } elseif (! $installed) {
                $r['meet'] = '—';
            } else {
                $names = $instance !== '' ? ToolInstance::forInstance($toolEnum, $instance) : ToolInstance::first($kubectl, $toolEnum);
                $meetSecret = $names !== null ? $names->name('meet', 'synapse') : 'synapse-meet';
                $wired = $this->resourceExists($kubectl, 'secret', $ns, $meetSecret);
                $r['meet'] = $wired ? 'wired' : 'unwired';
            }

            unset($r['vendor']);
        }
        unset($r);

        return $this->renderRows($rows, $env);
    }

    /**
     * Rebuild the registry from what the cluster actually runs.
     *
     * Discovery is STRICTLY by naming convention: only `{component}-{instance}`
     * Deployments are recognised, because only those carry a recoverable
     * identity. A bare name like `stalwart` or `drive-ocis` is deliberately
     * skipped — the tool it belongs to is still found through any sibling
     * component that IS suffixed (chat via element-web, meet via livekit),
     * so an intentionally-unsuffixed component never hides its tool.
     *
     * This only ADDS or CORRECTS rows. It never deletes: a row whose Deployment
     * is gone may still be the only record of an install this cluster cannot
     * currently see, and quietly dropping it would be worse than a stale row.
     */
    protected function refreshRegistry(string $kubectl): int
    {
        ['found' => $found, 'skipped' => $skipped, 'headless' => $headless] = $this->discoverConventionTools($kubectl);

        if ($found === []) {
            $this->laraKubeError('No convention-following Deployments found on this cluster.');

            return 1;
        }

        $existing = $this->getRegisteredTools($kubectl);
        $known = $this->registryKeys($existing);

        ksort($found);
        $rows = [];
        foreach ($found as $key => $entry) {
            $rows[] = [
                $entry['tool']->value,
                $entry['instance'],
                $entry['host'] ?? '<no ingress>',
                isset($known[$key]) ? 'known' : 'NEW',
            ];
        }

        table(['Tool', 'Instance', 'Host', 'Registry'], $rows);

        if ($headless !== []) {
            $this->laraKubeNewLine();
            $this->laraKubeInfo('Skipped '.count($headless).' headless tool(s) — no host by design: '.implode(', ', array_keys($headless)));
        }

        if ($skipped !== []) {
            sort($skipped);
            $this->laraKubeNewLine();
            $this->laraKubeWarn(count($skipped).' Deployment(s) skipped — no instance suffix, so no recoverable identity:');
            foreach ($skipped as $name) {
                $this->line("  <fg=gray>- {$name}</>");
            }
            $this->line('  <fg=gray>Re-run their {tool}:init to adopt the naming convention, then refresh again.</>');
        }

        $new = array_filter($rows, fn (array $r) => $r[3] === 'NEW');

        if ($new === []) {
            $this->laraKubeNewLine();
            $this->laraKubeInfo('Registry already matches the cluster — nothing to write.');

            return 0;
        }

        $this->laraKubeNewLine();

        if ($this->option('dry-run')) {
            $this->laraKubeInfo('Dry run — '.count($new).' row(s) would be written. Nothing changed.');

            return 0;
        }

        if (! $this->option('no-interaction') && ! confirm('Write '.count($new).' new row(s) into the cluster registry?', true)) {
            $this->laraKubeInfo('Refresh cancelled — nothing written.');

            return 0;
        }

        $written = $this->adoptDiscoveredTools($kubectl, $found, $existing);

        $this->laraKubeNewLine();
        $this->laraKubeInfo("✅ Registry refreshed — {$written} row(s) written.");

        return 0;
    }

    /**
     * Write the discovered tools the registry doesn't know yet. Additive only:
     * existing rows are never touched.
     *
     * @param  array<string, array{tool: ClusterTool, instance: string, host: ?string}>  $found
     * @param  array<int, array<string, mixed>>  $existing
     */
    protected function adoptDiscoveredTools(string $kubectl, array $found, array $existing): int
    {
        $known = $this->registryKeys($existing);
        $written = 0;

        foreach ($found as $key => $entry) {
            if (isset($known[$key])) {
                continue;
            }

            $metadata = $entry['host'] !== null ? ['host' => $entry['host']] : [];

            if ($this->registerTool($kubectl, $entry['tool'], $metadata, $entry['instance'])) {
                $written++;
            }
        }

        return $written;
    }

    /**
     * Tools recoverable from convention-named Deployments: the instance comes
     * from the Deployment name and the host is the ingress host that slugifies
     * back to it. Unsuffixed Deployments carry no identity and are skipped.
     *
     * @return array{found: array<string, array{tool: ClusterTool, instance: string, host: ?string}>, skipped: list<string>, headless: array<string, true>}
     */
    protected function discoverConventionTools(string $kubectl): array
    {
        $namespaces = array_values(array_unique(
            array_map(fn (ClusterTool $t) => $t->namespace(), ClusterTool::cases()),
        ));

        $found = [];
        $skipped = [];
        $headless = [];

        foreach ($namespaces as $namespace) {
            $deployments = $this->clusterDeploymentNames($kubectl, $namespace);

            if ($deployments === []) {
                continue;
            }

            $hosts = $this->clusterIngressHosts($kubectl, $namespace);

            foreach ($deployments as $deployment) {
                $hit = ClusterTool::forInstancedDeployment($deployment);

                if ($hit === null) {
                    $skipped[] = $deployment;

                    continue;
                }

                // Subcomponents (worker, ingress, database, auth, client, relay, signal, runner)
                // belong to a tool instance, but only PRIMARY components represent tool instances.
                if ($hit['component']->role !== ClusterToolComponentRole::PRIMARY) {
                    $skipped[] = $deployment;

                    continue;
                }

                $tool = $hit['tool'];

                // service() is already the codebase's model of "exposes
                // something over HTTP" — null means a background controller
                // like ExternalDNS with no ingress of its own. Reusing it
                // rather than adding a parallel NeedsDomain contract keeps one
                // source of truth; two could disagree.
                if ($tool->service() === null) {
                    $headless[$tool->value] = true;

                    continue;
                }

                $instance = $hit['instance'];

                // The instance was derived FROM a host, so the matching host is
                // the one that slugifies back to it — exact, not guesswork.
                $host = null;
                foreach ($hosts as $candidate) {
                    if ($tool->instanceSlugFromHost($candidate) === $instance) {
                        $host = $candidate;

                        break;
                    }
                }

                // Deployments with HTTP services must have an Ingress whose host slugifies back to them.
                // An arbitrary deployment (e.g. grafana-matrix-forwarder) without a matching ingress host is skipped.
                if ($host === null) {
                    $skipped[] = $deployment;

                    continue;
                }

                $key = $tool->value.'|'.$instance;
                $found[$key] = ['tool' => $tool, 'instance' => $instance, 'host' => $host];
            }
        }

        return ['found' => $found, 'skipped' => $skipped, 'headless' => $headless];
    }

    /**
     * Remove leaked subcomponent instances, ghost duplicate unshipped tools,
     * and invalid single-instance entries from the cluster registry secret.
     *
     * @param  list<array<string, mixed>>  $registered
     * @return list<array<string, mixed>>
     */
    protected function pruneBogusRegistryEntries(string $kubectl, array $registered): array
    {
        $dirty = false;
        $cleaned = [];

        $validInstances = [];
        foreach ($registered as $entry) {
            $toolSlug = $entry['tool'] ?? null;
            $tool = ClusterTool::tryFrom((string) $toolSlug)?->canonicalTool();
            if ($tool !== null) {
                $validInstances[$tool->value][] = (string) ($entry['instance'] ?? '');
            }
        }

        $seenHosts = [];
        foreach ($registered as $entry) {
            $h = $entry['host'] ?? null;
            if ($h !== null && $h !== '') {
                $seenHosts[$h][] = $entry;
            }
        }

        foreach ($registered as $entry) {
            $toolSlug = $entry['tool'] ?? null;
            $instance = (string) ($entry['instance'] ?? '');
            $host = $entry['host'] ?? null;
            $tool = ClusterTool::tryFrom((string) $toolSlug)?->canonicalTool();

            // 1. Tool not recognized as built-in: keep valid data-app rows, prune legacy junk.
            if ($tool === null) {
                if (($entry['source'] ?? null) === 'data') {
                    $cleaned[] = $entry;
                } else {
                    $dirty = true;
                }

                continue;
            }

            // 2. Check if instance is a leaked subcomponent of another registered instance of this tool
            // e.g. 'client-vpn-luchtech-dev', 'signal-vpn-luchtech-dev', 'dashboard-vpn-luchtech-dev', 'relay-vpn-luchtech-dev'
            $isSubcomponentLeak = false;
            foreach ($tool->components() as $component) {
                if ($component->role === ClusterToolComponentRole::PRIMARY) {
                    continue;
                }

                $prefix = $component->key.'-';
                if (str_starts_with($instance, $prefix)) {
                    $baseInstance = substr($instance, strlen($prefix));
                    if (in_array($baseInstance, $validInstances[$tool->value] ?? [], true)) {
                        $isSubcomponentLeak = true;

                        break;
                    }
                }
            }

            if ($isSubcomponentLeak) {
                $dirty = true;

                continue;
            }

            // 3. For single-instance tools, if an entry has no host and is not a valid host-derived slug,
            // while a valid instance exists (e.g. grafana matrix-forwarder vs monitor-luchtech-dev)
            if (! $tool->supportsMultipleInstances()) {
                $otherInstances = array_filter(
                    $validInstances[$tool->value] ?? [],
                    fn ($inst) => $inst !== $instance && $inst !== '',
                );
                $hasHost = ! empty($entry['host']);
                if ($otherInstances !== [] && ! $hasHost) {
                    $dirty = true;

                    continue;
                }
            } else {
                // 3b. For multi-instance tools (e.g. pocketbase, directus, n8n), prune ghost entries
                // that have no host and no named instance, or no live deployment on the cluster.
                $hasHost = ! empty($entry['host']);
                $hasInstance = ! in_array($instance, ['', 'main'], true);
                if (! $hasHost && (! $hasInstance || ! $this->isToolPresentOnCluster($kubectl, $tool, $instance))) {
                    $dirty = true;

                    continue;
                }
            }

            // 4. Duplicate host collision: if multiple different tools share the same host
            // (e.g. n8n and windmill both claiming flow.luchtech.dev, or legacy 'secrets' vs canonical 'openbao')
            if ($host !== null && $host !== '') {
                $rawSlugsOnHost = array_unique(array_map(fn ($e) => (string) ($e['tool'] ?? ''), $seenHosts[$host] ?? []));
                $canonicalToolsOnHost = array_unique(array_filter(array_map(
                    fn ($e) => ClusterTool::tryFrom((string) ($e['tool'] ?? ''))?->canonicalTool()->value,
                    $seenHosts[$host] ?? [],
                )));

                // 4a. Legacy vs canonical on same host: prune legacy category (e.g. secrets vs openbao)
                $rawTool = ClusterTool::tryFrom((string) $toolSlug);
                $isLegacyCategory = $rawTool !== null && $rawTool->canonicalTool()->value !== $rawTool->value;
                if ($isLegacyCategory && in_array($tool->value, $rawSlugsOnHost, true)) {
                    $dirty = true;

                    continue;
                }

                // 4b. Multiple distinct canonical tools claiming the same host (e.g. n8n vs windmill)
                if (count($canonicalToolsOnHost) > 1) {
                    if (! $this->isToolPresentOnCluster($kubectl, $tool, $instance)) {
                        $dirty = true;

                        continue;
                    }
                }
            }

            $cleaned[] = $entry;
        }

        if ($dirty) {
            $this->toolRegistry($kubectl)->save($cleaned);
        }

        return $cleaned;
    }

    /** @return list<string> */
    protected function clusterIngressHosts(string $kubectl, string $namespace): array
    {
        $out = trim(Process::run(
            "{$kubectl} get ingress -n ".escapeshellarg($namespace)
            .' -o jsonpath='.escapeshellarg('{range .items[*]}{.spec.rules[*].host}{"\n"}{end}'),
        )->output());

        if ($out === '') {
            return [];
        }

        $hosts = preg_split('/\s+/', $out) ?: [];

        return array_values(array_unique(array_filter(array_map('trim', $hosts))));
    }

    /** Whether OpenBao has this static role, from one listing for every row (null when unknown). */
    private function listedStaticRole(string $kubectl, string $role): ?bool
    {
        if ($this->staticRoles === false) {
            $this->staticRoles = $this->staticRoleNames($kubectl);
        }

        return $this->staticRoles === null ? null : in_array($role, $this->staticRoles, true);
    }

    /**
     * Whether a resource of this kind and name exists in the namespace. One
     * `get {kind} -n {namespace} -o name` per kind and namespace answers every
     * row's wiring question, instead of one sequential call per row and per
     * feature. `-o name` lists names only, so no Secret data is read. A kind whose CRD isn't
     * installed lists nothing, the same as "not found".
     */
    private function resourceExists(string $kubectl, string $kind, string $namespace, string $name): bool
    {
        $key = "{$kind}|{$namespace}";

        if (! isset($this->resourceNames[$key])) {
            $names = [];

            foreach (preg_split('/\R/', trim(Process::run("{$kubectl} get {$kind} -n {$namespace} -o name --ignore-not-found")->output())) ?: [] as $line) {
                $line = trim($line);

                if ($line !== '') {
                    // "secret/foo", "middleware.traefik.io/foo" → "foo"
                    $names[substr($line, (int) strrpos($line, '/') + (str_contains($line, '/') ? 1 : 0))] = true;
                }
            }

            $this->resourceNames[$key] = $names;
        }

        return isset($this->resourceNames[$key][$name]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, true>
     */
    private function registryKeys(array $rows): array
    {
        $known = [];
        foreach ($rows as $row) {
            $known[($row['tool'] ?? '').'|'.($row['instance'] ?? '')] = true;
        }

        return $known;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function renderRows(array $rows, ?string $env): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        if ($rows === []) {
            $this->laraKubeInfo('No tools installed on this cluster yet.');
            $this->line('  <fg=gray>Install one with</> <fg=blue>larakube tool:add</><fg=gray>.</>');

            return 0;
        }

        $color = fn (string $v) => match ($v) {
            'wired', 'OpenBao', 'mesh', 'synced' => '✅',
            'unwired', 'public', 'manual (.env)', 'unsynced' => '❌',
            'unreachable' => '⚠️',
            'N/A' => '🚫',
            '—' => '<fg=gray>—</>',
            default => $v,
        };

        table(
            ['', 'Service', 'What it is', 'URL', 'Mail', 'SSO', 'Rotation', 'Secrets', 'VPN', 'Meet'],
            array_map(fn (array $r) => [
                $r['installed'] ? '<fg=green>●</>' : '<fg=gray>○</>',
                $r['brand'],
                $r['label'],
                $r['url'] ?? ($r['installed'] ? '<fg=gray>no host recorded</>' : '<fg=gray>—</>'),
                $color((string) $r['mail']),
                $color((string) $r['sso']),
                $color((string) $r['rotation']),
                $color((string) $r['sync']),
                $color((string) $r['vpn']),
                $color((string) ($r['meet'] ?? 'N/A')),
            ], $rows),
        );

        $installedCount = count(array_filter($rows, fn ($r) => $r['installed']));

        $this->newLine();
        $this->line("  <fg=green>●</> installed ({$installedCount})   <fg=gray>○ available</>");
        $this->line("  <fg=gray>Details for one tool:</> <fg=blue>larakube tool:show {$env} --tool=<slug></>");
        $this->newLine();

        return 0;
    }

    private function rotationCell(bool $openBaoReady, ?bool $wired): string
    {
        if (! $openBaoReady) {
            return 'manual (.env)';
        }

        if ($wired === null) {
            return 'unreachable';
        }

        return $wired ? 'OpenBao' : 'manual (.env)';
    }
}
