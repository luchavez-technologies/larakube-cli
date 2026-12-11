<?php

namespace App\Commands\Tool;

use App\Apps\AppSpecStore;
use App\Apps\InstalledApp;
use App\Data\ToolInstance;
use App\Data\ToolSetting;
use App\Enums\ClusterTool;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesToolCustomEnv;

use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;

/**
 * Reads a Cluster Tool instance's custom env overlay — the user-added vars
 * `tool:env:set` writes, never the keys a tool's own `:init`/`:wire` logic
 * manages (see ManagesToolCustomEnv's doc).
 */
class ToolEnvCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, InteractsWithToolRegistry, LaraKubeOutput, ManagesToolCustomEnv;

    protected $signature = 'tool:env
        {environment=local : Environment the tool is deployed in}
        {--tool= : The tool to read (e.g. windmill, pocketbase, wordpress)}
        {--domain= : The host identifying which registered instance to target. Omit for the tool\'s sole instance}
        {--context= : Target a specific kube-context}
        {--reveal : Print plaintext secret values (requires secret-read access on your context)}
        {--json : Emit machine-readable JSON output}';

    protected $description = "List a Cluster Tool instance's custom environment variables";

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $env = (string) $this->argument('environment');
        $context = $this->resolveToolContext($env, $this->option('context'));
        $kubectl = Kubectl::forContext($context)->prefix();

        $toolSlug = (string) ($this->option('tool') ?? '');
        $tool = ClusterTool::tryFrom($toolSlug);
        $kc = Kubectl::fromPrefix($kubectl);
        $domainOption = (string) ($this->option('domain') ?: '');

        $app = null;
        if ($tool === null) {
            $app = $this->resolveDataApp($kc, $kubectl, $toolSlug, $domainOption, $json);
            if ($app === false) {
                return 1;
            }
            if ($app === null) {
                return $this->failOut($json, "Unknown tool '{$toolSlug}'. Pass --tool=<name>.");
            }
            $instance = $app->instance();
            $namespace = $app->namespace();
            $configMapName = $app->customEnvConfigMapName();
            $secretName = $app->customEnvSecretName();
            $label = $app->label();
            $settingsDefs = array_map(
                static fn (array $s): ToolSetting => new ToolSetting(
                    key: (string) ($s['key'] ?? ''),
                    label: (string) ($s['label'] ?? $s['key'] ?? ''),
                    help: (string) ($s['help'] ?? ''),
                    type: (string) ($s['type'] ?? 'string'),
                    default: (string) ($s['default'] ?? ''),
                    unit: isset($s['unit']) ? (string) $s['unit'] : null,
                ),
                $app->settings(),
            );
        } else {
            $instancePreference = $this->resolveInstanceForTool($tool, $kubectl, $domainOption);
            if ($instancePreference === false) {
                return 1;
            }

            $entry = $this->findToolInstanceEntry($kubectl, $tool, $instancePreference);
            if ($entry === null) {
                return $this->failOut($json, "'{$tool->value}' is not registered on this cluster.");
            }

            $instance = (string) ($entry['instance'] ?? '');
            $names = ToolInstance::forInstance($tool, $instance, (string) ($entry['engine'] ?? '') ?: null);
            $namespace = $names->namespace();
            $configMapName = $this->customEnvConfigMapName($names);
            $secretName = $this->customEnvSecretName($names);
            $label = $tool->getLabel();
            $settingsDefs = $tool->settings((string) ($entry['engine'] ?? '') ?: null);
        }

        $configMap = $this->readCustomConfigMap($kc, $namespace, $configMapName);
        $secret = $this->readCustomSecret($kc, $namespace, $secretName);
        $vaulted = $this->secretsBackendAvailable($kubectl);

        $reveal = (bool) $this->option('reveal');
        $rows = [];
        foreach ($configMap ?? [] as $key => $value) {
            $rows[] = ['key' => $key, 'secret' => false, 'value' => $value];
        }
        foreach ($secret ?? [] as $key => $value) {
            $rows[] = ['key' => $key, 'secret' => true, 'value' => $reveal ? $value : str_repeat('•', 12)];
        }
        usort($rows, fn (array $a, array $b) => $a['key'] <=> $b['key']);

        if ($json) {
            $this->jsonOutput([
                'success' => true,
                'exists' => $configMap !== null || $secret !== null,
                'instance' => $instance,
                'namespace' => $namespace,
                'vaulted' => $vaulted,
                'items' => $rows,
                // Settings offered in a form, each with its saved value or default.
                'settings' => array_map(
                    fn (ToolSetting $setting): array => $setting->withValue($configMap[$setting->key] ?? $secret[$setting->key] ?? null),
                    $settingsDefs,
                ),
            ]);

            return 0;
        }

        if ($rows === []) {
            $this->laraKubeInfo("{$label} has no custom environment variables yet. Set one with `larakube tool:env:set {$env} --tool={$toolSlug} --set=KEY=value`.");

            return 0;
        }

        table(
            headers: ['Key', 'Type', 'Value'],
            rows: array_map(fn (array $row) => [
                $row['key'],
                $row['secret'] ? 'secret' : 'config',
                $row['value'],
            ], $rows),
        );

        if ($vaulted) {
            $this->line('  <fg=gray>Secret values are also mirrored into OpenBao for backup.</>');
        }

        return 0;
    }

    private function resolveDataApp(Kubectl $kc, string $kubectl, string $slug, string $domain, bool $json): InstalledApp|false|null
    {
        if ($slug === '') {
            return null;
        }

        $entries = ToolRegistry::on($kubectl)->entriesBySlug($slug);
        if ($entries === []) {
            return null;
        }

        $row = null;
        if ($domain !== '') {
            $normalized = ToolInstance::normalizeHost($domain);
            foreach ($entries as $candidate) {
                if (($candidate['host'] ?? null) === $normalized || ($candidate['instance'] ?? null) === $domain) {
                    $row = $candidate;
                    break;
                }
            }
            if ($row === null) {
                $this->failOut($json, "No installed instance of '{$slug}' found for '{$normalized}'.");

                return false;
            }
        } elseif (count($entries) === 1) {
            $row = $entries[0];
        } else {
            $this->failOut($json, "Multiple instances of '{$slug}' found; pass --domain=<host>.");

            return false;
        }

        $specCm = (string) ($row['spec_configmap'] ?? '');
        $ns = (string) ($row['namespace'] ?? "larakube-{$slug}");
        $loaded = $specCm !== '' ? app(AppSpecStore::class)->load($kc, $ns, $specCm) : null;
        if ($loaded === null) {
            $this->failOut($json, "'{$slug}' has no stored app-spec ConfigMap on this cluster.");

            return false;
        }

        return InstalledApp::fromDataApp($loaded['spec'], $row, $loaded['meta']);
    }

    private function failOut(bool $json, string $message): int
    {
        if ($json) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        } else {
            $this->laraKubeError($message);
        }

        return 1;
    }
}
