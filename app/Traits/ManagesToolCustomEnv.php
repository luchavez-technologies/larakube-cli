<?php

namespace App\Traits;

use App\Data\ResourceRef;
use App\Data\ToolInstance;
use App\Enums\SecretKind;
use App\Services\Kubectl;

/**
 * The custom-env overlay `tool:env`/`tool:env:set` share: one ConfigMap +
 * one Secret per tool instance, named via SecretKind::CUSTOM, holding ONLY
 * vars a person added themselves — never a key a tool's own `:init`/`:wire`
 * logic manages. Wired into the Deployment's envFrom lazily, the first time
 * a var is set (Kubectl::ensureDeploymentEnvFrom()), so a tool nobody has
 * customized yet carries no extra resources at all.
 */
trait ManagesToolCustomEnv
{
    use SyncsClusterSecrets;

    protected function customEnvConfigMapName(ToolInstance $names): string
    {
        return $names->configMap('custom');
    }

    protected function customEnvSecretName(ToolInstance $names): string
    {
        return $names->secret(SecretKind::CUSTOM);
    }

    /** Null when the ConfigMap doesn't exist yet. @return array<string, string>|null */
    protected function readCustomConfigMap(Kubectl $kubectl, string $namespace, string $name): ?array
    {
        $resource = $kubectl->get(new ResourceRef('ConfigMap', $name, $namespace));

        return $resource === null ? null : (array) ($resource['data'] ?? []);
    }

    /** Null when the Secret doesn't exist yet. @return array<string, string>|null */
    protected function readCustomSecret(Kubectl $kubectl, string $namespace, string $name): ?array
    {
        $resource = $kubectl->get(new ResourceRef('Secret', $name, $namespace));
        if ($resource === null) {
            return null;
        }

        $data = (array) ($resource['data'] ?? []);

        return array_map(fn (string $value): string => (string) base64_decode($value, true), $data);
    }

    /**
     * Apply a batch of changes to the custom env overlay: upserts, secret
     * upserts, and removals. A key moved between $set and $setSecret (or
     * removed) is dropped from whichever side it previously lived on, so it
     * never lingers readable on the wrong side.
     *
     * Creates the ConfigMap/Secret on first use (`putConfigMap`/`putSecret`);
     * every later call only patches the delta (`patchConfigMap`/
     * `patchSecret`), leaving keys this call doesn't mention untouched.
     *
     * @param  array<string, string>  $set
     * @param  array<string, string>  $setSecret
     * @param  list<string>  $unset
     * @return array{configMap: string, secret: string, changed: bool}
     */
    protected function applyCustomEnvChanges(
        Kubectl $kubectl,
        ToolInstance $names,
        array $set,
        array $setSecret,
        array $unset,
    ): array {
        return $this->applyCustomEnvByNames(
            kubectl: $kubectl,
            namespace: $names->namespace(),
            configMapName: $this->customEnvConfigMapName($names),
            secretName: $this->customEnvSecretName($names),
            labels: $names->labels(),
            set: $set,
            setSecret: $setSecret,
            unset: $unset,
        );
    }

    /**
     * Applies custom env overlay changes directly by namespace + resource names
     * so built-in tools and data apps share the exact same update/secret-move logic.
     *
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $set
     * @param  array<string, string>  $setSecret
     * @param  list<string>  $unset
     * @return array{configMap: string, secret: string, changed: bool}
     */
    protected function applyCustomEnvByNames(
        Kubectl $kubectl,
        string $namespace,
        string $configMapName,
        string $secretName,
        array $labels,
        array $set,
        array $setSecret,
        array $unset,
    ): array {
        $existingConfigMap = $kubectl->get(new ResourceRef('ConfigMap', $configMapName, $namespace));
        $existingSecret = $kubectl->get(new ResourceRef('Secret', $secretName, $namespace));
        $existingConfigMapKeys = $existingConfigMap !== null ? array_keys((array) ($existingConfigMap['data'] ?? [])) : [];
        $existingSecretKeys = $existingSecret !== null ? array_keys((array) ($existingSecret['data'] ?? [])) : [];

        // Moving a key to the other side, or removing it outright, deletes
        // it from wherever it currently lives — a key only ever lives on one
        // side at a time.
        $configMapRemovals = array_unique([...array_keys($setSecret), ...$unset]);
        $secretRemovals = array_unique([...array_keys($set), ...$unset]);

        $configMapPatch = [
            ...$set,
            ...array_fill_keys(array_intersect($configMapRemovals, $existingConfigMapKeys), null),
        ];
        $secretPatch = [
            ...$setSecret,
            ...array_fill_keys(array_intersect($secretRemovals, $existingSecretKeys), null),
        ];

        if ($configMapPatch !== []) {
            if ($existingConfigMap === null) {
                $kubectl->putConfigMap($namespace, $configMapName, array_filter($configMapPatch, fn (?string $v) => $v !== null), $labels);
            } else {
                $kubectl->patchConfigMap($namespace, $configMapName, $configMapPatch);
            }
        }

        if ($secretPatch !== []) {
            if ($existingSecret === null) {
                $kubectl->putSecret($namespace, $secretName, array_filter($secretPatch, fn (?string $v) => $v !== null), $labels);
            } else {
                $kubectl->patchSecret($namespace, $secretName, $secretPatch);
            }
        }

        return [
            'configMap' => $configMapName,
            'secret' => $secretName,
            'changed' => $configMapPatch !== [] || $secretPatch !== [],
        ];
    }

    /**
     * Idempotently wire the custom ConfigMap/Secret into the instance's
     * Deployment envFrom — a no-op once they're already referenced. The
     * post-deploy path (`tool:env:set` against a tool that predates
     * seedCustomEnvAtInit(), or one that hasn't adopted it yet).
     */
    protected function ensureCustomEnvWired(Kubectl $kubectl, ToolInstance $names, string $configMapName, string $secretName): bool
    {
        return $this->ensureCustomEnvWiredByNames($kubectl, $names->namespace(), $names->deployment(), $configMapName, $secretName);
    }

    protected function ensureCustomEnvWiredByNames(Kubectl $kubectl, string $namespace, string $deployment, string $configMapName, string $secretName): bool
    {
        return $kubectl->ensureDeploymentEnvFrom(
            $namespace,
            $deployment,
            [
                ['kind' => 'configMapRef', 'name' => $configMapName],
                ['kind' => 'secretRef', 'name' => $secretName],
            ],
        )->ok;
    }

    /**
     * Seed the custom env overlay BEFORE the Deployment is first applied,
     * from a tool's own `--env=`/`--env-secret=` init options, so a var a
     * person needs can be present at the pod's very first boot — unlike
     * applyCustomEnvChanges()/ensureCustomEnvWired(), which patch an
     * ALREADY-applied Deployment after the fact. Always creates the
     * ConfigMap + Secret, even with no entries, so the Deployment template's
     * `envFrom` reference is never dangling — the same "always wired, never
     * conditional" treatment every Project's `laravel-config`/
     * `laravel-secrets` pair already gets.
     *
     * @param  array<string, string>  $set
     * @param  array<string, string>  $setSecret
     * @return array{configMap: string, secret: string}
     */
    protected function seedCustomEnvAtInit(Kubectl $kubectl, ToolInstance $names, string $kubectlPrefix, string $environment, array $set, array $setSecret): array
    {
        $namespace = $names->namespace();
        $labels = $names->labels();
        $configMapName = $this->customEnvConfigMapName($names);
        $secretName = $this->customEnvSecretName($names);

        $kubectl->putConfigMap($namespace, $configMapName, $set, $labels);
        $kubectl->putSecret($namespace, $secretName, $setSecret, $labels);

        if ($setSecret !== [] && $this->secretsBackendAvailable($kubectlPrefix)) {
            foreach ($setSecret as $key => $value) {
                $this->pushClusterSecret($kubectlPrefix, "CUSTOM_{$names->instance}_{$key}", $value, $environment);
            }
        }

        return ['configMap' => $configMapName, 'secret' => $secretName];
    }

    /**
     * Parse `KEY=VALUE` strings (as `--set=`/`--env=`-style repeatable
     * options collect them) into a map, reporting any entry with no `=` (or
     * an empty key) as malformed rather than silently dropping or
     * misparsing it.
     *
     * @param  list<string>  $raw
     * @return array{0: array<string, string>, 1: list<string>}
     */
    protected function parseEnvPairs(array $raw): array
    {
        $pairs = [];
        $malformed = [];

        foreach ($raw as $entry) {
            $pos = strpos($entry, '=');
            if ($pos === false || $pos === 0) {
                $malformed[] = $entry;

                continue;
            }

            $key = substr($entry, 0, $pos);
            $pairs[$key] = substr($entry, $pos + 1);
        }

        return [$pairs, $malformed];
    }
}
