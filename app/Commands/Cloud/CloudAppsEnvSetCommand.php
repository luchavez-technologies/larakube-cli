<?php

namespace App\Commands\Cloud;

use InvalidArgumentException;
use LaraKube\AppSchema\Env\EnvSecrets;
use RuntimeException;
use Throwable;

/**
 * Saves changes to an installed app's own settings for LaraKube Cloud, then restarts every part of
 * the app so it reads them. The values arrive in a file, never as arguments, and a value whose name
 * or content looks like a credential is stored as a secret whatever it was sent as.
 */
class CloudAppsEnvSetCommand extends AbstractCloudAppEnvCommand
{
    private const string NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,127}$/';

    protected $signature = 'cloud:apps:env:set
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--app= : Installed app slug}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--changes-file= : JSON file with the changes: set, secret and unset}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Save changes to an installed app\'s own settings and restart it, for LaraKube Cloud';

    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'env_changed' => ['saved' => [], 'hidden' => [], 'removed' => []], 'restarted' => [], 'error' => null];

        try {
            [$set, $secret, $unset] = $this->changes();
            $target = $this->target();
            $app = $target['app'];
            $cluster = $target['cluster'];
            $result['host'] = $target['domain'];

            $applied = $this->applyCustomEnvByNames($cluster, $target['namespace'], $app->customEnvConfigMapName(), $app->customEnvSecretName(), $target['labels'], $set, $secret, $unset);
            foreach ($app->deploymentNames() as $deployment) {
                if (! $this->ensureCustomEnvWiredByNames($cluster, $target['namespace'], $deployment, $applied['configMap'], $applied['secret'])) {
                    throw new RuntimeException('The values were saved, but the app could not be told to read them. Save again to retry.');
                }
            }

            // A renter's secrets stay in the renter's space; the server's own apps follow the vault standard.
            if ($target['guest'] === '' && $secret !== [] && $this->secretsBackendAvailable($cluster->prefix())) {
                foreach ($secret as $key => $value) {
                    $this->pushClusterSecret($cluster->prefix(), "CUSTOM_{$app->instance()}_{$key}", $value);
                }
            }

            $result['env_changed'] = ['saved' => array_keys($set), 'hidden' => array_keys($secret), 'removed' => $unset];

            $restart = $this->restartToolParts($cluster, $target['domain'], $target['guest']);
            $result['restarted'] = $restart['restarted'];
            // A paused app has nothing to restart: it reads the new values when it is resumed.
            if (! $restart['success'] && ($restart['failed'] !== [] || $restart['paused'] === [])) {
                throw new RuntimeException('The values were saved, but the app did not restart: '.($restart['error'] ?? 'a part failed to come back.'));
            }
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, string>, 2: list<string>} plain values, secret values, names to remove
     */
    private function changes(): array
    {
        $path = trim((string) ($this->option('changes-file') ?? ''));
        $data = $path !== '' && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data)) {
            throw new InvalidArgumentException('Pass --changes-file=<JSON file with the changes>.');
        }

        $set = [];
        $secret = [];
        foreach (['set', 'secret'] as $side) {
            foreach ((array) ($data[$side] ?? []) as $key => $value) {
                $key = (string) $key;
                if (preg_match(self::NAME, $key) !== 1 || ! is_scalar($value)) {
                    throw new InvalidArgumentException("'{$key}' is not a setting name with a value.");
                }
                $value = (string) $value;
                if ($side === 'secret' || EnvSecrets::nameMatch($key) !== null || EnvSecrets::valueReason($value) !== null) {
                    $secret[$key] = $value;
                } else {
                    $set[$key] = $value;
                }
            }
        }

        $unset = [];
        foreach ((array) ($data['unset'] ?? []) as $key) {
            if (! is_string($key) || preg_match(self::NAME, $key) !== 1) {
                throw new InvalidArgumentException('A name to remove is not a setting name.');
            }
            $unset[] = $key;
        }

        if (array_intersect(array_keys($set), array_keys($secret)) !== [] || array_intersect($unset, [...array_keys($set), ...array_keys($secret)]) !== []) {
            throw new InvalidArgumentException('A setting is changed more than once.');
        }
        if ($set === [] && $secret === [] && $unset === []) {
            throw new InvalidArgumentException('There is nothing to change.');
        }

        return [$set, $secret, array_values(array_unique($unset))];
    }
}
