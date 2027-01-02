<?php

namespace App\Commands\App;

use App\Apps\AppLifecycleManager;
use App\Apps\AppNamespace;
use App\Apps\AppVersionLabel;
use App\Apps\InputsParser;
use App\Apps\RegistryLogin;
use App\Apps\RenderContext;
use App\Data\ConfigData;
use App\Data\ResourceRef;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesToolFirewallPorts;
use App\Traits\RefusesUnreleasedPackages;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\SyncsClusterSecrets;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use LaraKube\AppSchema\Vocabulary;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use RuntimeException;

/**
 * Installs a declarative `app.yaml` release from `--path=` or local cache.
 */
class AppInstallCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, InteractsWithClusterContext, LaraKubeOutput, ManagesToolFirewallPorts, RefusesUnreleasedPackages, RequiresFlagsWhenNonInteractive, SyncsClusterSecrets;

    protected $signature = 'app:install
        {environment=local : Target environment ("local" or cloud environment)}
        {--app= : App slug to install}
        {--path= : Local app directory containing app.yaml}
        {--release= : Release version to install}
        {--domain= : Hostname to expose the app under}
        {--instance= : Explicit instance slug (defaults to host-derived slug)}
        {--input=* : KEY=VALUE input overrides}
        {--inputs-file= : Path to JSON or YAML inputs/bindings/oidc file}
        {--custom-env=* : Plain custom KEY=VALUE environment variables}
        {--custom-env-secret=* : Secret custom KEY=VALUE environment variables}
        {--vpn-only : Attach VPN-only Traefik middleware}
        {--proxied : Add Cloudflare proxied DNS annotation on non-local environments}
        {--cluster-type= : Cluster kind ("vps" or "managed")}
        {--cloud-provider= : Cloud provider ("do", "gcp", "doks", "eks", "gke", "aks", "hetzner")}
        {--skip-firewall : Skip opening VPS firewall ports over provider API / SSH}
        {--guest= : Isolated ADR 0047 guest token}
        {--registry-login-file= : Path to a JSON or YAML file with the registry, username and password its private images are pulled with}
        {--context= : Target a specific kube-context}
        {--allow-undigested : Allow container images without @sha256 digest during local authoring}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Install a declarative app.yaml release onto the cluster';

    public function handle(AppLifecycleManager $manager): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $env = (string) $this->argument('environment');
        $contextName = $this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null);
        $cluster = Kubectl::forContext($contextName);
        $kubectlPrefix = $cluster->prefix();

        $refusal = $this->unreleasedPackageRefusal($env, $contextName);
        if ($refusal !== null) {
            return $this->failOut($json, $refusal);
        }

        try {
            $spec = InputsParser::resolveSpec(
                path: (string) ($this->option('path') ?? ''),
                slug: (string) ($this->option('app') ?? ''),
                release: ((string) ($this->option('release') ?? '')) ?: null,
            );
            $filePayload = InputsParser::parseFile((string) ($this->option('inputs-file') ?? ''));
            $cliInputs = InputsParser::parseKeyValuePairs(array_map('strval', (array) $this->option('input')), castScalars: true);
            /** @var array<string, string> $customEnv */
            $customEnv = InputsParser::parseKeyValuePairs(array_map('strval', (array) $this->option('custom-env')));
            /** @var array<string, string> $customEnvSecrets */
            $customEnvSecrets = InputsParser::parseKeyValuePairs(array_map('strval', (array) $this->option('custom-env-secret')));
        } catch (InvalidArgumentException $e) {
            return $this->failOut($json, $e->getMessage());
        }

        // A file without an `inputs:` section is all inputs, except the `bindings` and `oidc` sections.
        $fileInputs = is_array($filePayload['inputs'] ?? null)
            ? $filePayload['inputs']
            : array_diff_key($filePayload, ['bindings' => true, 'oidc' => true]);
        $inputs = array_merge($spec->defaultInputs(), $fileInputs, $cliInputs);
        $inputs = $this->resolveRequiredInputs($spec, $inputs);
        [$inputs, $customEnv, $customEnvSecrets] = $this->moveEnvInputs($spec, $inputs, $customEnv, $customEnvSecrets);
        // The flags are saved as inputs, so app:update and vpn:wire see what the install chose.
        if ((bool) $this->option('vpn-only')) {
            $inputs['vpn_only'] = true;
        }
        if ((bool) $this->option('proxied')) {
            $inputs['proxied'] = true;
        }

        $host = trim((string) ($this->option('domain') ?: ($inputs['host'] ?? '')));
        if ($host === '' && $spec->hosts !== []) {
            $prefix = (string) ($spec->hosts[0]['prefix'] ?? $spec->slug);
            $host = $env === 'local' ? "{$prefix}.dev.test" : $this->promptOrFailHost($prefix);
        }

        $instanceOption = trim((string) ($this->option('instance') ?? ''));
        $instance = $instanceOption !== ''
            ? $instanceOption
            : ($host !== '' ? AppSpec::instanceSlugFromHost($host) : $spec->slug);

        [$clusterType, $cloudProvider] = $this->resolveClusterTopology($env, $spec);

        /** @var array<string, array<string, mixed>> $bindings */
        $bindings = is_array($filePayload['bindings'] ?? null) ? $filePayload['bindings'] : [];
        /** @var array<string, mixed> $oidcCredentials */
        $oidcCredentials = is_array($filePayload['oidc'] ?? null) ? $filePayload['oidc'] : [];

        $context = new RenderContext(
            host: $host,
            instance: $instance,
            environment: $env,
            inputs: $inputs,
            bindings: $bindings,
            vpnOnly: (bool) ($inputs['vpn_only'] ?? false),
            proxied: (bool) ($inputs['proxied'] ?? false),
            guestToken: ((string) ($this->option('guest') ?? '')) ?: null,
            includeDigests: ! (bool) $this->option('allow-undigested'),
            clusterType: $clusterType,
            cloudProvider: $cloudProvider,
        );

        [$customEnv, $customEnvSecrets] = $this->requireEnvInputs($spec, $cluster, AppNamespace::for($spec, $context->guestToken), $instance, $inputs, $customEnv, $customEnvSecrets);

        $loginFile = trim((string) ($this->option('registry-login-file') ?? ''));
        if ($loginFile !== '') {
            try {
                app(RegistryLogin::class)->save($cluster, AppNamespace::for($spec, $context->guestToken), RegistryLogin::fromFile($loginFile));
            } catch (InvalidArgumentException|RuntimeException $e) {
                return $this->failOut($json, $e->getMessage());
            }
        }

        try {
            $summary = $manager->install(
                kubectl: $cluster,
                spec: $spec,
                context: $context,
                customEnv: $customEnv,
                customEnvSecrets: $customEnvSecrets,
                oidcCredentials: $oidcCredentials,
                requireDigests: ! (bool) $this->option('allow-undigested'),
                progress: $json ? null : fn (string $step) => $this->line("  {$step}"),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failOut($json, $e->getMessage());
        }

        if ($clusterType === 'vps' && ! (bool) $this->option('skip-firewall') && $summary['ports'] !== []) {
            $this->openCustomToolPorts($spec->slug, $spec->name, $summary['ports'], $env);
        }

        if ($customEnvSecrets !== [] && $this->secretsBackendAvailable($kubectlPrefix)) {
            foreach ($customEnvSecrets as $key => $value) {
                $this->pushClusterSecret($kubectlPrefix, "CUSTOM_{$instance}_{$key}", $value, $env);
            }
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'slug' => $spec->slug] + $summary);

            return 0;
        }

        $where = $host !== '' ? "at https://{$host} ({$summary['namespace']})" : "({$summary['namespace']})";
        $this->laraKubeInfo("Installed {$spec->name} ".AppVersionLabel::for($spec)." {$where}.");

        return 0;
    }

    /**
     * An input that names an `env` key is the app's own setting, not an install option: its answer goes
     * into the app's custom env (a Secret for a `secret` input, mirrored to OpenBao) and is never kept
     * with the saved inputs or written into a manifest.
     *
     * @param  array<string, mixed>  $inputs
     * @param  array<string, string>  $customEnv
     * @param  array<string, string>  $customEnvSecrets
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, string>}
     */
    private function moveEnvInputs(AppSpec $spec, array $inputs, array $customEnv, array $customEnvSecrets): array
    {
        foreach ($spec->inputs as $def) {
            $key = (string) ($def['key'] ?? '');
            $env = (string) ($def['env'] ?? '');
            if ($key === '' || $env === '' || ! array_key_exists($key, $inputs)) {
                continue;
            }

            $value = $inputs[$key];
            unset($inputs[$key]);
            if ($value === null || $value === '') {
                continue;
            }

            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) (is_scalar($value) ? $value : '');
            if (($def['type'] ?? 'text') === 'secret') {
                $customEnvSecrets[$env] ??= $value;
            } else {
                $customEnv[$env] ??= $value;
            }
        }

        return [$inputs, $customEnv, $customEnvSecrets];
    }

    /**
     * A required env input is satisfied by this run's answer or by the value an earlier install left in
     * the app's custom env, so reinstalling never asks for a secret again.
     *
     * @param  array<string, mixed>  $inputs
     * @param  array<string, string>  $customEnv
     * @param  array<string, string>  $customEnvSecrets
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function requireEnvInputs(AppSpec $spec, Kubectl $cluster, string $namespace, string $instance, array $inputs, array $customEnv, array $customEnvSecrets): array
    {
        $existing = null;
        foreach ($spec->inputs as $def) {
            $env = (string) ($def['env'] ?? '');
            if ($env === '' || ! (bool) ($def['required'] ?? false) || isset($customEnv[$env]) || isset($customEnvSecrets[$env]) || ! AppSpec::inputApplies($def, $inputs)) {
                continue;
            }

            $name = $spec->tokenName('custom', $instance);
            $existing ??= [
                ...array_keys((array) ($cluster->get(new ResourceRef('ConfigMap', $name, $namespace))['data'] ?? [])),
                ...array_keys((array) ($cluster->get(new ResourceRef('Secret', $name, $namespace))['data'] ?? [])),
            ];
            if (in_array($env, $existing, true)) {
                continue;
            }

            $key = (string) ($def['key'] ?? strtolower($env));
            if ($this->cannotPrompt()) {
                throw new MissingFlagException(flag: 'input', purpose: "required input '{$key}' for {$spec->slug}", example: "--input={$key}=...");
            }

            $label = (string) ($def['label'] ?? $key);
            if (($def['type'] ?? 'text') === 'secret') {
                $customEnvSecrets[$env] = password(label: $label, required: true);
            } else {
                $customEnv[$env] = text(label: $label, required: true);
            }
        }

        return [$customEnv, $customEnvSecrets];
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @return array<string, mixed>
     */
    private function resolveRequiredInputs(AppSpec $spec, array $inputs): array
    {
        foreach ($spec->inputs as $def) {
            $key = (string) ($def['key'] ?? '');
            $required = (bool) ($def['required'] ?? false);
            // An env input may already be on the cluster from an earlier install; requireEnvInputs() checks it there.
            if ($key === '' || ! $required || (string) ($def['env'] ?? '') !== '' || ! AppSpec::inputApplies($def, $inputs)) {
                continue;
            }

            $present = array_key_exists($key, $inputs) && $inputs[$key] !== null && $inputs[$key] !== '';
            if ($present) {
                continue;
            }

            if ($this->cannotPrompt()) {
                throw new MissingFlagException(
                    flag: 'input',
                    purpose: "required input '{$key}' for {$spec->slug}",
                    example: "--input={$key}=...",
                );
            }

            $label = (string) ($def['label'] ?? $key);
            if (($def['type'] ?? 'text') === 'select' && is_array($def['options'] ?? null) && $def['options'] !== []) {
                $inputs[$key] = select(label: $label, options: $def['options']);
            } else {
                $inputs[$key] = text(label: $label, required: true);
            }
        }

        return $inputs;
    }

    private function promptOrFailHost(string $prefix): string
    {
        return $this->flagOrPrompt(
            'domain',
            fn () => text(label: "Hostname for {$prefix}", required: true),
            'the domain to serve this app under',
            "--domain={$prefix}.example.com",
        );
    }

    /**
     * Resolves the cluster topology (`vps` or `managed`) and optional cloud provider from flags,
     * `.larakube.json`, or interactive prompt when `ports:` / `vps_only` makes it matter.
     *
     * @return array{0: string, 1: ?string}
     */
    private function resolveClusterTopology(string $env, AppSpec $spec): array
    {
        $explicitType = strtolower(trim((string) ($this->option('cluster-type') ?? '')));
        $explicitProvider = strtolower(trim((string) ($this->option('cloud-provider') ?? '')));
        $provider = $explicitProvider !== '' ? $explicitProvider : null;

        if ($explicitType !== '') {
            if (! in_array($explicitType, Vocabulary::CLUSTER_TYPES, true)) {
                throw new InvalidArgumentException("Unknown --cluster-type '{$explicitType}'. Use one of: ".implode(', ', Vocabulary::CLUSTER_TYPES).'.');
            }

            return [$explicitType, $provider];
        }

        if ($env === 'local') {
            return ['vps', $provider];
        }

        $cloud = $this->toolFirewallCloud($env);
        if ($cloud !== null) {
            return [$cloud->isManaged() ? 'managed' : 'vps', $provider ?? ($cloud->provider ?: null)];
        }

        $projectPath = getcwd();
        if (is_string($projectPath) && file_exists($projectPath.'/'.ConfigData::CONFIG_FILE)) {
            $envCloud = ConfigData::loadFromFile($projectPath)->getCloud($env);
            if ($envCloud !== null && $envCloud->isManaged()) {
                return ['managed', $provider ?? ($envCloud->provider ?: null)];
            }
        }

        if ($spec->declaredPorts() === [] && ! $spec->requiresVps()) {
            return ['vps', $provider];
        }

        $clusterType = $this->flagOrPrompt(
            'cluster-type',
            fn (): string => (string) select(
                label: 'Target cluster type (needed to expose declared ports)',
                options: [
                    'vps' => 'Single VPS (hostPort + firewall)',
                    'managed' => 'Managed Kubernetes (EKS / GKE / DOKS / AKS)',
                ],
                default: 'vps',
            ),
            'the cluster type (vps or managed) when exposing declared ports',
            '--cluster-type=vps',
        );

        if ($clusterType === 'managed' && $provider === null && ! $this->cannotPrompt()) {
            $provider = (string) select(
                label: 'Managed Kubernetes provider',
                options: [
                    'doks' => 'DigitalOcean Kubernetes (DOKS)',
                    'eks' => 'Amazon EKS',
                    'gke' => 'Google GKE',
                    'aks' => 'Azure AKS',
                    'custom' => 'Other / Generic',
                ],
                default: 'doks',
            );
        }

        return [$clusterType, $provider];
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
