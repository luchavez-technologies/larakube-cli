<?php

namespace App\Apps\Commons;

use App\Data\ResourceRef;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Services\Kubectl;
use App\Services\ToolRegistry;

/**
 * Which Commons tenants something installed still uses: a registered tool instance, or a data
 * app whose saved bindings name the tenant. A registry entry nothing claims was left behind by
 * an app removed before removal released its Commons tenants, so restarting a service it was
 * on disrupts no one.
 */
final class CommonsClaims
{
    /** @return list<string> database, Valkey and bucket tenant names */
    public static function claimed(Kubectl $kube): array
    {
        $claimed = [];

        foreach (ClusterTool::cases() as $tool) {
            foreach (ToolInstance::registered($kube->prefix(), $tool) as $names) {
                array_push($claimed, ...$names->commonsDatabases(), ...$names->commonsBuckets(), ...$names->commonsRedisTenants());
            }
        }

        foreach (ToolRegistry::on($kube)->rows() as $row) {
            $configMap = $row['spec_configmap'] ?? null;
            $namespace = $row['namespace'] ?? null;
            if (! is_string($configMap) || $configMap === '' || ! is_string($namespace) || $namespace === '') {
                continue;
            }

            array_push($claimed, ...self::fromBindings(self::bindings($kube, $namespace, $configMap)));
        }

        return array_values(array_unique($claimed));
    }

    /**
     * The tenant names a data app's Commons bindings hold: its databases, its Valkey login and
     * its buckets. Bindings to an external service hold none.
     *
     * @param  array<string, mixed>  $bindings
     * @return list<string>
     */
    public static function fromBindings(array $bindings): array
    {
        $names = [];

        foreach ($bindings as $binding) {
            if (! is_array($binding) || ($binding['source'] ?? 'commons') !== 'commons') {
                continue;
            }

            // Before the main database: releasing that one drops the login these belong to.
            foreach ((array) ($binding['extra'] ?? []) as $database) {
                if (is_string($database) && $database !== '') {
                    $names[] = $database;
                }
            }

            foreach (['database', 'user', 'bucket'] as $key) {
                if (is_string($binding[$key] ?? null) && $binding[$key] !== '') {
                    $names[] = $binding[$key];
                }
            }

            foreach ((array) ($binding['buckets'] ?? []) as $bucket) {
                if (is_string($bucket) && $bucket !== '') {
                    $names[] = $bucket;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Every database one binding holds, keyed by what each is to the app: the binding's own key
     * for the main one, `<key>.<name>` for each of `requires.database.extra`.
     *
     * @param  array<string, mixed>  $binding
     * @return array<string, string>
     */
    public static function databases(string $key, array $binding): array
    {
        if (! isset($binding['database'], $binding['password_secret_name'])) {
            return [];
        }

        $databases = [$key => (string) $binding['database']];
        foreach ((array) ($binding['extra'] ?? []) as $name => $database) {
            if (is_string($database) && $database !== '') {
                $databases["{$key}.{$name}"] = $database;
            }
        }

        return $databases;
    }

    /**
     * The bindings a data app's spec ConfigMap saved at install. Only meta.json is read, so a
     * spec this build can't parse still counts as claiming its tenants.
     *
     * @return array<string, mixed>
     */
    private static function bindings(Kubectl $kube, string $namespace, string $configMap): array
    {
        $meta = $kube->get(new ResourceRef('ConfigMap', $configMap, $namespace))['data']['meta.json'] ?? null;
        $decoded = is_string($meta) ? json_decode($meta, true) : null;

        return is_array($decoded['bindings'] ?? null) ? $decoded['bindings'] : [];
    }
}
