<?php

namespace App\Commands\App;

use App\Apps\AppLifecycleManager;
use App\Apps\AppNamespace;
use App\Apps\AppSpecStore;
use App\Apps\AppVersionLabel;
use App\Apps\InputsParser;
use App\Apps\RegistryLogin;
use App\Apps\RenderContext;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use App\Traits\RefusesUnreleasedPackages;
use App\Traits\RequiresFlagsWhenNonInteractive;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use LaraKube\AppSchema\Vocabulary;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

/**
 * Updates an installed data app — or adopts a live legacy install onto `app.yaml`
 * — while preserving inputs/bindings, safely pruning removed stateless resources,
 * and supporting service rebinding (e.g. Commons -> AWS RDS).
 */
class AppUpdateCommand extends Command
{
    use ConfirmsDestructiveAction, DeploysClusterTool, EmitsJsonOutput, LaraKubeOutput, RefusesUnreleasedPackages, RequiresFlagsWhenNonInteractive;

    protected $signature = 'app:update
        {environment=local : Target environment ("local" or cloud environment)}
        {--app= : Installed app slug to update or adopt}
        {--path= : Local app directory containing target app.yaml}
        {--release= : Target release version}
        {--domain= : Host or instance identifying the installed target}
        {--input=* : KEY=VALUE input overrides}
        {--inputs-file= : Path to JSON or YAML overrides (supports inputs and bindings)}
        {--cluster-type= : Cluster kind ("vps" or "managed")}
        {--cloud-provider= : Cloud provider ("do", "gcp", "doks", "eks", "gke", "aks", "hetzner")}
        {--context= : Target a specific kube-context}
        {--allow-undigested : Allow container images without @sha256 digest during local authoring}
        {--approve-critical : Explicitly approve updating a critical platform package without interactive confirmation}
        {--force : Proceed across breaking releases without interactive confirmation}
        {--registry-login-file= : Path to a JSON or YAML file with the registry, username and password its private images are pulled with}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Update or adopt an installed app using a declarative app.yaml release';

    public function handle(AppLifecycleManager $manager, AppSpecStore $specStore): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $slug = trim((string) ($this->option('app') ?? ''));
        if ($slug === '' && trim((string) ($this->option('path') ?? '')) === '') {
            return $this->failOut($json, 'Pass --app=<slug> or --path=<dir>.');
        }

        try {
            $spec = InputsParser::resolveSpec(
                path: (string) ($this->option('path') ?? ''),
                slug: $slug,
                release: ((string) ($this->option('release') ?? '')) ?: null,
            );
            $filePayload = InputsParser::parseFile((string) ($this->option('inputs-file') ?? ''));
            $cliInputs = InputsParser::parseKeyValuePairs(array_map('strval', (array) $this->option('input')), castScalars: true);
        } catch (InvalidArgumentException $e) {
            return $this->failOut($json, $e->getMessage());
        }

        $env = (string) $this->argument('environment');
        $contextName = $this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null);
        $cluster = Kubectl::forContext($contextName);
        $registry = ToolRegistry::on($cluster);
        $entries = $registry->entriesBySlug($spec->slug);
        $fromOwnRecord = false;

        if ($entries === []) {
            // A deploy-only credential (cluster:grant --deployer) can't read the shared registry,
            // by design. The install's own record in its namespace says everything an update needs.
            $own = $this->installRecordInOwnNamespace($cluster, $specStore, $spec, trim((string) ($this->option('domain') ?? '')));
            if ($own === null) {
                return $this->failOut($json, "App '{$spec->slug}' is not registered on this cluster.");
            }
            $entries = [$own];
            $fromOwnRecord = true;
        }

        $domainFilter = trim((string) ($this->option('domain') ?? ''));
        $row = null;
        if ($domainFilter !== '') {
            foreach ($entries as $candidate) {
                if (($candidate['host'] ?? null) === $domainFilter || ($candidate['instance'] ?? null) === $domainFilter) {
                    $row = $candidate;
                    break;
                }
            }
            if ($row === null) {
                return $this->failOut($json, "No installed instance of '{$spec->slug}' matches '{$domainFilter}'.");
            }
        } elseif (count($entries) === 1) {
            $row = $entries[0];
        } else {
            return $this->failOut($json, "Multiple instances of '{$spec->slug}' exist; pass --domain=<host>.");
        }

        $namespace = (string) ($row['namespace'] ?? $spec->defaultNamespace());
        $prior = is_string($row['spec_configmap'] ?? null) && $row['spec_configmap'] !== ''
            ? $specStore->load($cluster, $namespace, (string) $row['spec_configmap'])
            : null;

        $refusal = $this->unreleasedPackageRefusal($env, $contextName, is_array($prior['meta'] ?? null) ? $prior['meta'] : null);
        if ($refusal !== null) {
            return $this->failOut($json, $refusal);
        }

        if ($spec->breaking && ! (bool) $this->option('force')) {
            $note = $spec->upgradeNotes ?: "{$spec->name} ".AppVersionLabel::for($spec).' is marked breaking; take a backup before upgrading.';
            if ($this->cannotPrompt()) {
                return $this->failOut($json, "{$note} Pass --force after backing up.");
            }
            if (! $this->confirmDestructive([$note])) {
                return 0;
            }
        }

        $host = (string) ($row['host'] ?? '');
        $instance = (string) ($row['instance'] ?? ($host !== '' ? AppSpec::instanceSlugFromHost($host) : $spec->slug));

        if ($spec->isPlatformPackage() && ! (bool) $this->option('approve-critical')) {
            $caps = implode(', ', array_keys(array_filter(
                $spec->provides,
                static fn (mixed $_, string $cap): bool => in_array($cap, Vocabulary::PLATFORM_CAPABILITIES, true),
                ARRAY_FILTER_USE_BOTH,
            )));
            $notice = "{$spec->name} ".AppVersionLabel::for($spec)." is a critical platform package ({$caps}); updates require explicit per-cluster approval.";
            if ($this->cannotPrompt()) {
                return $this->failOut($json, "{$notice} Pass --approve-critical after checking cluster health.");
            }
            if (! $this->confirmDestructive([$notice, 'Workload health will be verified before and after the update.'])) {
                return 0;
            }
        }
        $savedInputs = is_array($prior['meta']['inputs'] ?? null) ? $prior['meta']['inputs'] : [];
        $savedBindings = is_array($prior['meta']['bindings'] ?? null) ? $prior['meta']['bindings'] : [];

        // A file without an `inputs:` section is all inputs, except the `bindings` and `oidc` sections.
        $fileInputs = is_array($filePayload['inputs'] ?? null)
            ? $filePayload['inputs']
            : array_diff_key($filePayload, ['bindings' => true, 'oidc' => true]);
        $newBindings = is_array($filePayload['bindings'] ?? null) ? $filePayload['bindings'] : [];

        $mergedInputs = array_merge($spec->defaultInputs(), $savedInputs, $fileInputs, $cliInputs);
        // A service moved to another source (Commons to an external provider, say) starts from the
        // new binding alone: the old one's names and Secrets belong to the old source.
        foreach ($newBindings as $service => $binding) {
            if (is_array($binding) && isset($binding['source'], $savedBindings[$service]) && ($savedBindings[$service]['source'] ?? 'commons') !== $binding['source']) {
                unset($savedBindings[$service]);
            }
        }

        /** @var array<string, array<string, mixed>> $mergedBindings */
        $mergedBindings = array_replace_recursive($savedBindings, $newBindings);

        $explicitType = strtolower(trim((string) ($this->option('cluster-type') ?? '')));
        $priorType = is_string($prior['meta']['clusterType'] ?? null) ? $prior['meta']['clusterType'] : 'vps';
        $clusterType = $explicitType !== '' ? $explicitType : $priorType;

        $explicitProvider = strtolower(trim((string) ($this->option('cloud-provider') ?? '')));
        $priorProvider = is_string($prior['meta']['cloudProvider'] ?? null) && $prior['meta']['cloudProvider'] !== ''
            ? $prior['meta']['cloudProvider']
            : null;
        $cloudProvider = $explicitProvider !== '' ? $explicitProvider : $priorProvider;

        $renderContext = new RenderContext(
            host: $host,
            instance: $instance,
            environment: $env,
            inputs: $mergedInputs,
            bindings: $mergedBindings,
            vpnOnly: (bool) ($mergedInputs['vpn_only'] ?? false),
            proxied: (bool) ($mergedInputs['proxied'] ?? false),
            guestToken: is_string($row['guest'] ?? null) && $row['guest'] !== '' ? (string) $row['guest'] : null,
            includeDigests: ! (bool) $this->option('allow-undigested'),
            clusterType: $clusterType,
            cloudProvider: $cloudProvider,
        );

        $loginFile = trim((string) ($this->option('registry-login-file') ?? ''));
        if ($loginFile !== '') {
            try {
                app(RegistryLogin::class)->save($cluster, AppNamespace::for($spec, $renderContext->guestToken), RegistryLogin::fromFile($loginFile));
            } catch (InvalidArgumentException|RuntimeException $e) {
                return $this->failOut($json, $e->getMessage());
            }
        }

        try {
            $summary = $manager->install(
                kubectl: $cluster,
                spec: $spec,
                context: $renderContext,
                requireDigests: ! (bool) $this->option('allow-undigested'),
                progress: $json ? null : fn (string $step) => $this->line("  {$step}"),
                register: ! $fromOwnRecord,
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failOut($json, $e->getMessage());
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'slug' => $spec->slug] + $summary);

            return 0;
        }

        $targetLabel = $host !== '' ? $host : $instance;
        $this->laraKubeInfo("Updated {$spec->name} to ".AppVersionLabel::for($spec)." ({$targetLabel}).");

        return 0;
    }

    /**
     * The registry row for an install, rebuilt from its spec ConfigMap in its own namespace.
     * Only with --domain=<host>: the host names the instance, and the instance names the record.
     *
     * @return array<string, string>|null
     */
    private function installRecordInOwnNamespace(Kubectl $cluster, AppSpecStore $specStore, AppSpec $spec, string $domain): ?array
    {
        if ($domain === '' || ! str_contains($domain, '.')) {
            return null;
        }

        $host = Vocabulary::normalizeHost($domain);
        $instance = AppSpec::instanceSlugFromHost($host);
        $namespace = AppNamespace::for($spec);
        $configMap = $specStore->configMapName($spec, $instance);

        if ($specStore->load($cluster, $namespace, $configMap) === null) {
            return null;
        }

        return [
            'host' => $host,
            'instance' => $instance,
            'namespace' => $namespace,
            'spec_configmap' => $configMap,
        ];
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
