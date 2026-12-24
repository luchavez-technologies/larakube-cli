<?php

declare(strict_types=1);

namespace App\Apps;

use App\Data\KubectlResult;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * The sign-in a namespace pulls private images with. It lives in one Secret that the namespace's
 * default ServiceAccount names, so every pod there pulls with it and no manifest has to mention it.
 * A deploy from the repo's own CI needs no registry password for the same reason.
 */
final class RegistryLogin
{
    public const SECRET = 'larakube-registry';

    private const KEY = '.dockerconfigjson';

    /**
     * Reads `registry`, `username` and `password` from a JSON or YAML file.
     *
     * @return array{registry: string, username: string, password: string}
     */
    public static function fromFile(string $path): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new InvalidArgumentException("The registry sign-in file {$path} can't be read.");
        }

        $data = Yaml::parse($raw);
        $login = [];
        foreach (['registry', 'username', 'password'] as $field) {
            $value = is_array($data) ? trim((string) ($data[$field] ?? '')) : '';
            if ($value === '') {
                throw new InvalidArgumentException("The registry sign-in file has no {$field}.");
            }
            $login[$field] = $value;
        }

        if (preg_match('#^[a-z0-9.-]+(:\d+)?(/[a-z0-9._/-]+)?$#i', $login['registry']) !== 1) {
            throw new InvalidArgumentException("{$login['registry']} is not a registry address.");
        }

        return $login;
    }

    /**
     * Saves the sign-in beside any the namespace already has, and points the default ServiceAccount at it.
     *
     * @param  array{registry: string, username: string, password: string}  $login
     */
    public function save(Kubectl $kubectl, string $namespace, array $login): void
    {
        $this->ok($kubectl->apply((string) json_encode(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $namespace]])), 'create the namespace');

        $saved = json_decode((string) $kubectl->secretValue($namespace, self::SECRET, self::KEY), true);
        $auths = is_array($saved) && is_array($saved['auths'] ?? null) ? $saved['auths'] : [];
        $auths[$login['registry']] = [
            'username' => $login['username'],
            'password' => $login['password'],
            'auth' => base64_encode("{$login['username']}:{$login['password']}"),
        ];

        $this->ok($kubectl->apply((string) json_encode([
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'metadata' => ['name' => self::SECRET, 'namespace' => $namespace, 'labels' => ['app.kubernetes.io/managed-by' => 'larakube']],
            'type' => 'kubernetes.io/dockerconfigjson',
            'data' => [self::KEY => base64_encode((string) json_encode(['auths' => $auths], JSON_UNESCAPED_SLASHES))],
        ])), 'save the registry sign-in');

        $account = $kubectl->get(new ResourceRef('ServiceAccount', 'default', $namespace));
        $names = array_column(is_array($account['imagePullSecrets'] ?? null) ? $account['imagePullSecrets'] : [], 'name');
        if (in_array(self::SECRET, $names, true)) {
            return;
        }

        $this->ok($kubectl->apply((string) json_encode([
            'apiVersion' => 'v1',
            'kind' => 'ServiceAccount',
            'metadata' => ['name' => 'default', 'namespace' => $namespace],
            'imagePullSecrets' => array_map(fn (string $name): array => ['name' => $name], [...$names, self::SECRET]),
        ])), 'use the registry sign-in');
    }

    private function ok(KubectlResult $result, string $step): void
    {
        if (! $result->ok) {
            throw new RuntimeException("Could not {$step}: {$result->error}");
        }
    }
}
