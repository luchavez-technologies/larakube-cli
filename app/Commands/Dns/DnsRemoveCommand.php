<?php

namespace App\Commands\Dns;

use App\Apps\AppLifecycleManager;
use App\Data\ResourceRef;
use App\Enums\DnsProvider;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithClusterIdentity;
use App\Traits\InteractsWithDnsZones;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEnvironment;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\select;

use LaravelZero\Framework\Commands\Command;

/**
 * Remove one GROUP's ExternalDNS instance, or all of them.
 *
 * Per-group rather than all-or-nothing, because a cluster can run several
 * instances and tearing down the wrong one silently stops DNS reconciliation
 * for zones that are still live.
 *
 * Removing the controller stops reconciliation without deleting live DNS records.
 */
class DnsRemoveCommand extends Command
{
    use ConfirmsDestructiveAction, DeploysClusterTool, InteractsWithClusterContext,
        InteractsWithClusterIdentity, InteractsWithDnsZones, LaraKubeOutput,
        RequiresFlagsWhenNonInteractive, ResolvesToolEnvironment;

    protected $signature = 'dns:remove
        {environment? : Environment whose ExternalDNS to remove}
        {--zone=      : A zone to stop managing — refuses if it is one of several zones sharing a group, use --group= for those}
        {--group=     : The named multi-zone instance to remove entirely, e.g. --group=shared}
        {--all        : Remove every instance on this cluster}
        {--context=   : Target a specific kube-context}
        {--force      : Skip the confirmation prompt}';

    protected $description = 'Stop managing one or more DNS zones with ExternalDNS';

    public function handle(): int
    {
        $this->renderHeader();

        $env = $this->resolveToolEnvironment('ExternalDNS');
        $context = $this->resolveToolContext($env, (string) $this->option('context') ?: null);
        $cluster = Kubectl::forContext($context);
        $kubectl = $cluster->prefix();
        $ns = 'larakube-shared';

        $installed = $this->installedDnsZones($kubectl, $ns);

        if ($installed === []) {
            $this->laraKubeInfo('No ExternalDNS instances are running on this cluster.');

            return 0;
        }

        $groups = $this->groupInstalledZones($installed);

        $targets = $this->resolveTargets($groups);
        if ($targets === []) {
            return 1;
        }

        $allZones = array_merge(...array_column($targets, 'zones'));

        if (! $this->confirmDestructive([
            'These ExternalDNS instances will be REMOVED: '.implode(', ', $allZones),
            'DNS reconciliation stops for those zones.',
            'Existing DNS records are NOT deleted — they stay live and unmanaged.',
        ])) {
            return 0;
        }

        $ok = true;
        $registry = ToolRegistry::on($cluster);
        $manager = app(AppLifecycleManager::class);

        foreach ($targets as $target) {
            $slug = $target['slug'];
            $entry = $registry->entryBySlug('external-dns', $slug);
            $specCm = is_array($entry) ? (string) ($entry['spec_configmap'] ?? '') : '';

            $credentialRefs = array_map(
                static fn (DnsProvider $provider): ResourceRef => new ResourceRef('Secret', $provider->credentialSecretName($slug), $ns),
                DnsProvider::cases(),
            );

            if ($specCm !== '') {
                $stepOk = $this->withSpin(
                    'Removing ExternalDNS for '.implode(', ', $target['zones']).'...',
                    function () use ($manager, $cluster, $slug, $ns, $specCm, $credentialRefs): bool {
                        $manager->remove(
                            kubectl: $cluster,
                            slug: 'external-dns',
                            instance: $slug,
                            namespace: $ns,
                            specConfigMap: $specCm,
                        );

                        return $cluster->delete(...$credentialRefs)->ok;
                    },
                );
                $ok = $stepOk && $ok;

                continue;
            }

            $credentialSecrets = implode(' ', array_map(
                static fn (DnsProvider $provider): string => 'secret/'.$provider->credentialSecretName($slug),
                DnsProvider::cases(),
            ));

            $ok = $this->removeResources(
                'Removing ExternalDNS for '.implode(', ', $target['zones']).'...',
                "{$kubectl} delete deployment/external-dns-{$slug} "
                ."serviceaccount/external-dns-{$slug} {$credentialSecrets} "
                ."-n {$ns} --ignore-not-found",
            ) && $ok;

            // Cluster-scoped — not garbage-collected with the namespace objects.
            Process::run("{$kubectl} delete clusterrolebinding/external-dns-{$slug} --ignore-not-found");

            $registry->unregisterSlug('external-dns', $slug);
        }

        // The ClusterRole is shared by every instance, so it only goes when the last one does.
        if ($this->installedDnsZones($kubectl, $ns) === []) {
            Process::run("{$kubectl} delete clusterrole/external-dns --ignore-not-found");
        }

        if (! $ok) {
            $this->laraKubeError('One or more ExternalDNS resources failed to remove.');

            return 1;
        }

        $this->laraKubeInfo('ExternalDNS removed for: '.implode(', ', $allZones));
        $this->newLine();
        $this->line('  <fg=gray>The DNS records it created still exist at your DNS provider. Delete them there</>');
        $this->line('  <fg=gray>if you want them gone, or re-run</> <fg=blue>dns:init</> <fg=gray>to resume management.</>');
        $this->newLine();

        return 0;
    }

    /**
     * @param  list<array{zone: string, slug: string, owner: string, ready: bool}>  $installed
     * @return list<array{slug: string, zones: list<string>}>
     */
    protected function groupInstalledZones(array $installed): array
    {
        $groups = [];
        foreach ($installed as $entry) {
            $groups[$entry['slug']]['slug'] = $entry['slug'];
            $groups[$entry['slug']]['zones'][] = $entry['zone'];
        }

        return array_values($groups);
    }

    /**
     * @param  list<array{slug: string, zones: list<string>}>  $groups
     * @return list<array{slug: string, zones: list<string>}>
     */
    protected function resolveTargets(array $groups): array
    {
        if ($this->option('all')) {
            return $groups;
        }

        $groupName = (string) ($this->option('group') ?? '');
        if ($groupName !== '') {
            foreach ($groups as $group) {
                if ($group['slug'] === $groupName || $group['slug'] === $this->zoneSlug($groupName)) {
                    return [$group];
                }
            }

            $this->laraKubeError("'{$groupName}' is not a managed instance on this cluster.");
            $this->line('  <fg=gray>Managed instances: </>'.implode(', ', array_column($groups, 'slug')));

            return [];
        }

        $zone = (string) ($this->option('zone') ?? '');
        if ($zone !== '') {
            foreach ($groups as $group) {
                if (! in_array($zone, $group['zones'], true)) {
                    continue;
                }

                if (count($group['zones']) > 1) {
                    $others = implode(', ', array_diff($group['zones'], [$zone]));
                    $this->laraKubeError(
                        "'{$zone}' is part of the '{$group['slug']}' instance (also manages: {$others}) — ".
                        "pass --group={$group['slug']} to remove the whole instance, or re-run dns:init ".
                        '--group='.$group['slug'].' with a reduced --zone= list to shrink it.',
                    );

                    return [];
                }

                return [$group];
            }

            $this->laraKubeError("'{$zone}' is not managed by this cluster.");
            $this->line('  <fg=gray>Managed zones: </>'.implode(', ', array_merge(...array_column($groups, 'zones'))));

            return [];
        }

        if ($this->cannotPrompt()) {
            throw new MissingFlagException(
                'zone',
                'which zone (or --group=) to stop managing',
                'larakube dns:remove production --zone='.$groups[0]['zones'][0],
            );
        }

        $options = [];
        foreach ($groups as $group) {
            $options[$group['slug']] = implode(', ', $group['zones']);
        }

        $chosen = select(label: 'Which instance should this cluster stop managing?', options: $options);

        foreach ($groups as $group) {
            if ($group['slug'] === $chosen) {
                return [$group];
            }
        }

        return [];
    }
}
