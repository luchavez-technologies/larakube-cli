<?php

namespace App\Apps;

use App\Data\ResourceRef;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;
use RuntimeException;

/**
 * Per-instance ConfigMap storage (`{component}-app-spec-{instance}`) keeping
 * `larakube-tools-registry` lean (under Kubernetes' 1 MiB Secret limit) while
 * allowing offline CLI commands to inspect schemas, bindings, and safely prune
 * removed stateless resources on upgrades.
 */
final class AppSpecStore
{
    /** The key in an install's saved meta that app:takeover sets to `ci` (ADR 0060). */
    public const string DEPLOYS_FROM = 'deploys_from';

    /** @var list<string> */
    public const array PRUNABLE_KINDS = [
        'Deployment',
        'StatefulSet',
        'Service',
        'Ingress',
        'ConfigMap',
        'Job',
        'Middleware',
    ];

    /** @var list<string> */
    public const array PROTECTED_KINDS = [
        'PersistentVolumeClaim',
        'Secret',
    ];

    public function configMapName(AppSpec $spec, string $instance): string
    {
        return $spec->tokenName('app-spec', $instance);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $labels
     */
    public function save(
        Kubectl $kubectl,
        string $namespace,
        AppSpec $spec,
        string $instance,
        array $meta,
        array $labels = [],
    ): bool {
        $sanitizedMeta = $this->stripSecretInputs($spec, $meta);
        $encodedMeta = json_encode($sanitizedMeta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encodedMeta === false) {
            throw new RuntimeException("Failed to encode app-spec metadata for '{$spec->slug}'.");
        }

        $data = [
            'spec.yaml' => $spec->rawYaml,
            'meta.json' => $encodedMeta,
        ];

        $manifests = $this->collectManifestContents($spec);
        if ($manifests !== []) {
            $encodedManifests = json_encode($manifests, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encodedManifests !== false) {
                $data['manifests.json'] = $encodedManifests;
            }
        }

        return $kubectl->putConfigMap(
            namespace: $namespace,
            name: $this->configMapName($spec, $instance),
            data: $data,
            labels: $labels,
        )->ok;
    }

    /**
     * The package saved with an install, without the parts its answers left out (`when:` on
     * components, backup volumes, `provides:` and `wiring:`).
     *
     * @return array{spec: AppSpec, meta: array<string, mixed>}|null
     */
    public function load(Kubectl $kubectl, string $namespace, string $configMapName): ?array
    {
        $resource = $kubectl->get(new ResourceRef('ConfigMap', $configMapName, $namespace));
        if ($resource === null) {
            return null;
        }

        $data = (array) ($resource['data'] ?? []);
        $yaml = (string) ($data['spec.yaml'] ?? '');
        if ($yaml === '') {
            return null;
        }

        $meta = [];
        if (isset($data['meta.json']) && is_string($data['meta.json'])) {
            $decoded = json_decode($data['meta.json'], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        $manifests = [];
        if (isset($data['manifests.json']) && is_string($data['manifests.json'])) {
            $decodedManifests = json_decode($data['manifests.json'], true);
            if (is_array($decodedManifests)) {
                $manifests = $decodedManifests;
            }
        }

        $spec = $manifests !== []
            ? $this->materializeDirectory($yaml, $manifests)
            : AppSpec::fromYaml($yaml);

        return [
            'spec' => $spec->forInputs([...$spec->defaultInputs(), ...(is_array($meta['inputs'] ?? null) ? $meta['inputs'] : [])]),
            'meta' => $meta,
        ];
    }

    /**
     * Computes resources removed between two releases that are safe to prune.
     * PersistentVolumeClaim and Secret are ALWAYS protected from automatic pruning.
     *
     * @param  list<array{kind: string, name: string, namespace: string}>  $previous
     * @param  list<array{kind: string, name: string, namespace: string}>  $current
     * @return list<ResourceRef>
     */
    public function diffPrunableResources(array $previous, array $current): array
    {
        $currentKeys = [];
        foreach ($current as $item) {
            $currentKeys[strtolower($item['kind']).'/'.$item['namespace'].'/'.$item['name']] = true;
        }

        $prunable = [];
        foreach ($previous as $item) {
            $kind = $item['kind'];
            if (in_array($kind, self::PROTECTED_KINDS, true) || ! in_array($kind, self::PRUNABLE_KINDS, true)) {
                continue;
            }

            $key = strtolower($kind).'/'.$item['namespace'].'/'.$item['name'];
            if (! isset($currentKeys[$key])) {
                $prunable[] = new ResourceRef($kind, $item['name'], $item['namespace']);
            }
        }

        return $prunable;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function stripSecretInputs(AppSpec $spec, array $meta): array
    {
        $secretKeys = $spec->secretInputKeys();
        if ($secretKeys !== [] && isset($meta['inputs']) && is_array($meta['inputs'])) {
            foreach ($secretKeys as $key) {
                unset($meta['inputs'][$key]);
            }
        }

        return $meta;
    }

    /**
     * @return array<string, string>
     */
    private function collectManifestContents(AppSpec $spec): array
    {
        if ($spec->directory === null || ! is_dir($spec->directory)) {
            return [];
        }

        $base = rtrim($spec->directory, '/');
        $collected = [];

        foreach ($spec->manifestFiles() as $entry) {
            $rel = ltrim($entry['file'], '/');
            if ($rel === '' || str_contains($rel, '..')) {
                continue;
            }
            $fullPath = "{$base}/{$rel}";
            if (is_file($fullPath)) {
                $contents = file_get_contents($fullPath);
                if ($contents !== false) {
                    $collected[$rel] = $contents;
                }
            }
        }

        return $collected;
    }

    /**
     * @param  array<mixed, mixed>  $manifests
     */
    private function materializeDirectory(string $specYaml, array $manifests): AppSpec
    {
        $hash = sha1($specYaml.(json_encode($manifests) ?: ''));
        $dir = rtrim(sys_get_temp_dir(), '/')."/larakube-app-spec-{$hash}";

        if (! is_file("{$dir}/app.yaml")) {
            @mkdir($dir, 0755, true);
            file_put_contents("{$dir}/app.yaml", $specYaml);

            foreach ($manifests as $rel => $content) {
                if (! is_string($rel) || ! is_string($content) || $rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) {
                    continue;
                }
                $target = "{$dir}/{$rel}";
                @mkdir(dirname($target), 0755, true);
                file_put_contents($target, $content);
            }
        }

        return AppSpec::fromDirectory($dir);
    }
}
