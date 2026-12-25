<?php

namespace App\Commands\Cloud;

use LaraKube\AppSchema\Env\EnvSecrets;
use Throwable;

/**
 * Reads an installed app's own settings for LaraKube Cloud. A value kept as a secret, or one whose
 * name or content looks like a credential, is named but never sent.
 */
class CloudAppsEnvCommand extends AbstractCloudAppEnvCommand
{
    protected $signature = 'cloud:apps:env
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--app= : Installed app slug}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Read an installed app\'s own settings for LaraKube Cloud, with hidden values left out';

    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'env' => ['items' => [], 'settings' => []], 'error' => null];

        try {
            $target = $this->target();
            $app = $target['app'];
            $result['host'] = $target['domain'];

            $items = [];
            foreach ($this->readCustomConfigMap($target['cluster'], $target['namespace'], $app->customEnvConfigMapName()) ?? [] as $key => $value) {
                $hidden = EnvSecrets::nameMatch((string) $key) !== null || EnvSecrets::valueReason((string) $value) !== null;
                $items[(string) $key] = ['key' => (string) $key, 'hidden' => $hidden, 'value' => $hidden ? null : (string) $value];
            }
            foreach (array_keys($this->readCustomSecret($target['cluster'], $target['namespace'], $app->customEnvSecretName()) ?? []) as $key) {
                $items[(string) $key] = ['key' => (string) $key, 'hidden' => true, 'value' => null];
            }
            ksort($items);

            $result['env'] = [
                'items' => array_values($items),
                'settings' => array_values(array_map(static fn (array $setting): array => [
                    'key' => (string) ($setting['key'] ?? ''),
                    'label' => (string) ($setting['label'] ?? $setting['key'] ?? ''),
                    'help' => (string) ($setting['help'] ?? ''),
                    'default' => (string) ($setting['default'] ?? ''),
                ], $app->settings())),
            ];
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }
}
