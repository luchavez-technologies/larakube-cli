<?php

namespace App\Apps;

use App\Services\Kubectl;
use App\Support\Labels;
use RuntimeException;
use LaraKube\AppSchema\AppSpec;

/**
 * Which hosts are already served on the cluster, and by whom. Two Ingresses for one host make
 * Traefik route to either at random, so an install refuses a host another app or project holds.
 * The same app re-installing on its own host is not a clash.
 */
final class HostClaims
{
    /**
     * @param  list<string>  $hosts
     *
     * @throws RuntimeException when any host is served by something else
     */
    public function assertFree(Kubectl $kubectl, AppSpec $spec, string $instance, array $hosts): void
    {
        $hosts = array_values(array_unique(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            $hosts,
        ), static fn (string $host): bool => $host !== '')));
        if ($hosts === []) {
            return;
        }

        $result = $kubectl->raw(['get', 'ingress', '--all-namespaces', '-o', 'json']);
        if (! $result->ok) {
            // Not knowing is no reason to block an install: kubectl apply reports real trouble.
            return;
        }

        $items = (array) ($result->json()['items'] ?? []);
        $clashes = [];
        foreach ($items as $ingress) {
            if (! is_array($ingress)) {
                continue;
            }
            $labels = (array) ($ingress['metadata']['labels'] ?? []);
            if (($labels[Labels::TOOL] ?? null) === $spec->slug && ($labels[Labels::INSTANCE] ?? null) === $instance) {
                continue;
            }

            foreach ((array) ($ingress['spec']['rules'] ?? []) as $rule) {
                $host = strtolower((string) ($rule['host'] ?? ''));
                if (in_array($host, $hosts, true)) {
                    $clashes[$host] = $this->owner($ingress, $labels);
                }
            }
        }

        if ($clashes === []) {
            return;
        }

        $lines = array_map(
            static fn (string $host, string $owner): string => "{$host} is already used by {$owner}",
            array_keys($clashes),
            $clashes,
        );

        throw new RuntimeException("{$spec->name} can't use that address: ".implode('; ', $lines).'. Pick another address, or remove that one first.');
    }

    /**
     * @param  array<string, mixed>  $ingress
     * @param  array<string, mixed>  $labels
     */
    private function owner(array $ingress, array $labels): string
    {
        $tool = (string) ($labels[Labels::TOOL] ?? '');
        $instance = (string) ($labels[Labels::INSTANCE] ?? '');
        if ($tool !== '') {
            return $instance !== '' ? "{$tool} ({$instance})" : $tool;
        }

        $namespace = (string) ($ingress['metadata']['namespace'] ?? '');
        $name = (string) ($ingress['metadata']['name'] ?? '');

        return "Ingress {$namespace}/{$name}";
    }
}
