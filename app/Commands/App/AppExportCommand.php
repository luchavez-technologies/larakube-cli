<?php

namespace App\Commands\App;

use App\Contracts\HasCommonsBuckets;
use App\Contracts\HasCommonsDatabases;
use App\Contracts\HasCommonsRedisKeys;
use App\Contracts\HasImages;
use App\Contracts\HasOidcWiring;
use App\Contracts\HasSmtpWiring;
use App\Contracts\HasToolSettings;
use App\Contracts\HasVpnWiring;
use App\Contracts\HasWhiteLabel;
use App\Enums\ClusterTool;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Yaml\Yaml;

/**
 * Generates a starter `app.yaml` + `manifests/shared.yaml` scaffold from an
 * existing built-in ClusterTool so pilots/batches can migrate cleanly.
 */
class AppExportCommand extends Command
{
    use LaraKubeOutput;

    protected $signature = 'app:export
        {tool : Built-in ClusterTool slug to export (e.g. kuma, umami, kutt, yopass, n8n)}
        {--output= : Destination directory (defaults to exported-apps/<slug>)}';

    protected $description = 'Export an existing built-in ClusterTool into a starter app.yaml release directory';

    public function handle(): int
    {
        $this->renderHeader();

        $slug = strtolower(trim((string) $this->argument('tool')));
        $tool = ClusterTool::tryFrom($slug);
        if ($tool === null) {
            $this->laraKubeError("Unknown built-in tool '{$slug}'.");

            return 1;
        }

        $vendor = $tool->vendor();
        $images = [];
        $version = '1.0.0';

        if ($vendor instanceof HasImages) {
            foreach ($vendor->images() as $key => $ref) {
                [$repo, $tag] = str_contains($ref, ':') ? explode(':', $ref, 2) : [$ref, 'latest'];
                $images[$key] = ['repository' => $repo, 'tag' => $tag];
                if ($key === array_key_first($vendor->images())) {
                    $cleaned = ltrim($tag, 'v');
                    if (preg_match('/^\d+\.\d+\.\d+/', $cleaned, $m) === 1) {
                        $version = $m[0];
                    }
                }
            }
        }

        $settings = [];
        if ($vendor instanceof HasToolSettings) {
            foreach ($vendor->settings() as $setting) {
                $settings[] = array_filter([
                    'key' => $setting->key,
                    'label' => $setting->label,
                    'help' => $setting->help,
                    'type' => $setting->type,
                    'default' => $setting->default,
                    'unit' => $setting->unit,
                ], static fn ($v): bool => $v !== null);
            }
        }

        $requires = [];
        if ($vendor instanceof HasCommonsDatabases && $vendor->commonsDatabaseList() !== []) {
            $requires['postgres'] = ['source' => 'commons', 'databases' => $vendor->commonsDatabaseList()];
        }
        if ($vendor instanceof HasCommonsRedisKeys && $vendor->commonsRedisKeyList() !== []) {
            $requires['redis'] = ['source' => 'commons'];
        }
        if ($vendor instanceof HasCommonsBuckets && $vendor->commonsBucketList() !== []) {
            $requires['s3'] = ['source' => 'commons', 'buckets' => $vendor->commonsBucketList()];
        }

        $wiring = [];
        if ($vendor instanceof HasSmtpWiring) {
            $smtp = $vendor->smtpEnv();
            if ($smtp !== null) {
                $wiring['smtp'] = $smtp;
            }
        }
        if ($vendor instanceof HasOidcWiring) {
            $oidc = $vendor->oidcEnv();
            if ($oidc !== null) {
                $wiring['oidc'] = $oidc;
            }
        }
        if ($vendor instanceof HasVpnWiring) {
            $wiring['vpn'] = ['middleware_name' => "{$slug}-vpn-only-\${instance}"];
        }

        $service = $tool->service();
        $hosts = $service !== null ? [[
            'prefix' => $service->hostPrefix(),
            'port' => 80,
            'paths' => ['/'],
            'promptable' => true,
        ]] : [];

        $components = [];
        foreach ($tool->components() as $component) {
            $components[] = [
                'name' => $component->deployment,
                'resources' => [
                    'requests' => ['cpu' => '100m', 'memory' => '256Mi'],
                ],
            ];
        }

        $catalogRow = $tool->toCatalogRow();
        $app = array_filter([
            'schema' => 1,
            'name' => $tool->productName(),
            'slug' => $tool->value,
            'version' => $version,
            'category' => (string) ($catalogRow['category'] ?? 'utility'),
            'description' => (string) ($catalogRow['label'] ?? $tool->getLabel()),
            'namespace' => $tool->namespace(),
            'images' => $images,
            'settings' => $settings,
            'requires' => $requires,
            'components' => $components,
            'hosts' => $hosts,
            'wiring' => $wiring,
            'white_label' => $vendor instanceof HasWhiteLabel ? ['enabled' => true] : null,
            'manifests' => [['file' => 'manifests/shared.yaml']],
        ], static fn ($v): bool => $v !== null && $v !== []);

        $outputDir = rtrim((string) ($this->option('output') ?: getcwd()."/exported-apps/{$slug}"), '/');
        if (! is_dir("{$outputDir}/manifests") && ! mkdir("{$outputDir}/manifests", 0755, true) && ! is_dir("{$outputDir}/manifests")) {
            $this->laraKubeError("Unable to create '{$outputDir}/manifests'.");

            return 1;
        }

        $firstImageKey = (string) (array_key_first($images) ?? 'app');
        $starterManifest = <<<YAML
apiVersion: apps/v1
kind: Deployment
metadata:
  name: \${name}
  namespace: \${namespace}
  labels:
    \${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: \${name}
  template:
    metadata:
      labels:
        app: \${name}
    spec:
      containers:
        - name: {$slug}
          image: \${image:{$firstImageKey}}
          envFrom:
            - configMapRef:
                name: \${custom_env_configmap}
            - secretRef:
                name: \${custom_env_secret}
YAML;

        file_put_contents("{$outputDir}/app.yaml", Yaml::dump($app, 6, 2));
        file_put_contents("{$outputDir}/manifests/shared.yaml", $starterManifest."\n");

        $this->laraKubeInfo("Exported '{$slug}' starter release to {$outputDir}.");

        return 0;
    }
}
