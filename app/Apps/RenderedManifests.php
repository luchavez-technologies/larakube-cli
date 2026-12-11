<?php

namespace App\Apps;

/**
 * Rendered Kubernetes manifest bundle produced by ManifestRenderer.
 */
final readonly class RenderedManifests
{
    /**
     * @param  list<array<string, mixed>>  $documents
     */
    public function __construct(
        public array $documents,
        public string $yaml,
    ) {}

    /**
     * @return list<array{kind: string, name: string, namespace: string}>
     */
    public function appliedResourceRefs(string $defaultNamespace): array
    {
        $refs = [];

        foreach ($this->documents as $doc) {
            $kind = (string) ($doc['kind'] ?? '');
            $name = (string) ($doc['metadata']['name'] ?? '');
            $namespace = (string) ($doc['metadata']['namespace'] ?? $defaultNamespace);

            if ($kind !== '' && $name !== '') {
                $refs[] = [
                    'kind' => $kind,
                    'name' => $name,
                    'namespace' => $namespace,
                ];
            }
        }

        return $refs;
    }
}
