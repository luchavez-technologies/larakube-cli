<?php

namespace App\Support;

use App\Commands\Cloud\CloudAppsInstallCommand;
use App\Enums\ClusterTool;
use App\Services\Kubectl;

/**
 * Discovers already-installed LaraKube apps and their public ingress hosts on an existing
 * cluster from Deployments/StatefulSets and Ingresses (metadata only, zero secrets).
 */
final class ClusterAppDiscovery
{
    /**
     * @return list<array{app: string, host: string|null}>
     */
    public static function discover(Kubectl $kubectl): array
    {
        $workloads = self::decodeItems($kubectl->raw(['get', 'deployments,statefulsets', '-A', '-o', 'json', '--request-timeout=15s'])->output);
        $ingresses = self::decodeItems($kubectl->raw(['get', 'ingresses', '-A', '-o', 'json', '--request-timeout=15s'])->output);

        $hostsByService = [];
        $hostsByNamespaceAndSlug = [];

        foreach ($ingresses as $ingress) {
            $ns = (string) ($ingress['metadata']['namespace'] ?? '');
            $ingName = (string) ($ingress['metadata']['name'] ?? '');
            $labels = is_array($ingress['metadata']['labels'] ?? null) ? $ingress['metadata']['labels'] : [];
            $host = self::firstHost($ingress);
            if ($host === null) {
                continue;
            }

            foreach ((array) ($ingress['spec']['rules'] ?? []) as $rule) {
                foreach ((array) ($rule['http']['paths'] ?? []) as $path) {
                    $serviceName = (string) ($path['backend']['service']['name'] ?? '');
                    if ($serviceName !== '') {
                        $hostsByService["{$ns}/{$serviceName}"] ??= $host;
                    }
                }
            }

            $matched = self::matchTool($ingName, $ns, $labels);
            if ($matched !== null) {
                $hostsByNamespaceAndSlug["{$ns}/{$matched}"] ??= $host;
            }
        }

        $discovered = [];
        $hasPlex = false;

        foreach ($workloads as $workload) {
            $ns = (string) ($workload['metadata']['namespace'] ?? '');
            $name = (string) ($workload['metadata']['name'] ?? '');
            $labels = is_array($workload['metadata']['labels'] ?? null) ? $workload['metadata']['labels'] : [];

            if ($ns === 'larakube-plex') {
                $hasPlex = true;

                continue;
            }

            if (! str_starts_with($ns, 'larakube-')) {
                continue;
            }

            $slug = self::matchTool($name, $ns, $labels);
            if ($slug === null || ! in_array($slug, CloudAppsInstallCommand::APPS, true)) {
                continue;
            }

            $host = $hostsByService["{$ns}/{$name}"]
                ?? $hostsByNamespaceAndSlug["{$ns}/{$slug}"]
                ?? self::matchPrefixHost($hostsByService, $ns, $name);

            $key = "{$slug}|".($host ?? '');
            $discovered[$key] ??= ['app' => $slug, 'host' => $host];
        }

        if ($hasPlex) {
            $discovered['plex|'] ??= ['app' => 'plex', 'host' => null];
        }

        return array_values($discovered);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function decodeItems(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_array($decoded['items'] ?? null)) {
            return [];
        }

        return array_values(array_filter($decoded['items'], 'is_array'));
    }

    private static function firstHost(array $ingress): ?string
    {
        foreach ((array) ($ingress['spec']['rules'] ?? []) as $rule) {
            $host = strtolower(trim((string) ($rule['host'] ?? '')));
            if ($host !== '') {
                return $host;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $labels */
    private static function matchTool(string $name, string $namespace, array $labels): ?string
    {
        $resolved = ClusterTool::forDeployment($name);
        if ($resolved !== null) {
            return $resolved['tool']->value;
        }

        $component = strtolower(trim((string) ($labels['app.kubernetes.io/component'] ?? '')));
        if ($component !== '') {
            $tool = ClusterTool::tryFrom($component);
            if ($tool !== null) {
                return $tool->value;
            }
        }

        return match ($namespace) {
            'larakube-secrets' => ClusterTool::OPENBAO->value,
            'larakube-sso' => ClusterTool::ZITADEL->value,
            'larakube-vault' => ClusterTool::VAULTWARDEN->value,
            'larakube-vpn' => ClusterTool::NETBIRD->value,
            default => null,
        };
    }

    /** @param array<string, string> $hostsByService */
    private static function matchPrefixHost(array $hostsByService, string $namespace, string $name): ?string
    {
        foreach ($hostsByService as $key => $host) {
            if (str_starts_with($key, "{$namespace}/{$name}")) {
                return $host;
            }
        }

        return null;
    }
}
