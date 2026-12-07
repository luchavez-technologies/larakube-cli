<?php

namespace App\Commands\App;

use App\Apps\AppLifecycleManager;
use App\Apps\AppSpecStore;
use App\Apps\InputsParser;
use App\Apps\OidcDiscovery;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

/**
 * Wires OIDC (Zitadel or external Okta/Auth0/Keycloak) or SMTP onto a data app.
 */
class AppWireCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, LaraKubeOutput;

    protected $signature = 'app:wire
        {environment=local : Target environment}
        {--app= : Installed data app slug}
        {--capability= : Capability to wire (oidc or smtp)}
        {--provider=external : OIDC provider source (external or zitadel)}
        {--inputs-file= : Path to JSON or YAML credentials file}
        {--domain= : Host or instance to target}
        {--context= : Target a specific kube-context}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Wire OIDC or SMTP capabilities onto an installed declarative app';

    public function handle(AppLifecycleManager $manager, AppSpecStore $specStore, OidcDiscovery $discovery): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $slug = trim((string) ($this->option('app') ?? ''));
        $capability = strtolower(trim((string) ($this->option('capability') ?? '')));
        if ($slug === '' || ! in_array($capability, ['oidc', 'smtp'], true)) {
            return $this->failOut($json, 'Pass --app=<slug> and --capability=oidc|smtp.');
        }

        $env = (string) $this->argument('environment');
        $contextName = $this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null);
        $cluster = Kubectl::forContext($contextName);
        $entries = ToolRegistry::on($cluster)->entriesBySlug($slug);

        if ($entries === []) {
            return $this->failOut($json, "App '{$slug}' is not installed on this cluster.");
        }

        $domain = trim((string) ($this->option('domain') ?? ''));
        $row = $entries[0];
        if ($domain !== '') {
            $row = null;
            foreach ($entries as $candidate) {
                if (($candidate['host'] ?? null) === $domain || ($candidate['instance'] ?? null) === $domain) {
                    $row = $candidate;
                    break;
                }
            }
            if ($row === null) {
                return $this->failOut($json, "No installed instance of '{$slug}' matches '{$domain}'.");
            }
        }

        $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
        $instance = (string) ($row['instance'] ?? '');
        $host = (string) ($row['host'] ?? '');
        $specCm = (string) ($row['spec_configmap'] ?? '');
        $loaded = $specCm !== '' ? $specStore->load($cluster, $namespace, $specCm) : null;

        if ($loaded === null) {
            return $this->failOut($json, "No app-spec ConfigMap found for '{$slug}'.");
        }

        $spec = $loaded['spec'];

        try {
            $credentials = InputsParser::parseFile((string) ($this->option('inputs-file') ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->failOut($json, $e->getMessage());
        }

        try {
            if ($capability === 'oidc') {
                $redirectUri = $discovery->redirectUri($host, $spec);
                if (! $json && $redirectUri !== null) {
                    $this->line("  <fg=gray>Redirect URI:</> <fg=cyan>{$redirectUri}</>");
                }

                $result = $manager->wireOidc(
                    kubectl: $cluster,
                    spec: $spec,
                    instance: $instance,
                    namespace: $namespace,
                    host: $host,
                    provider: (string) ($this->option('provider') ?: 'external'),
                    credentials: $credentials,
                );
            } else {
                $result = $manager->wireSmtp(
                    kubectl: $cluster,
                    spec: $spec,
                    instance: $instance,
                    namespace: $namespace,
                    smtp: $credentials,
                );
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failOut($json, $e->getMessage());
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'capability' => $capability, 'secret' => $result['secret'], 'redirectUri' => $result['redirectUri'] ?? null]);

            return 0;
        }

        $this->laraKubeInfo("Wired {$capability} onto {$spec->name} via secret/{$result['secret']}.");

        return 0;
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
