<?php

namespace App\Traits;

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Data\ConfigData;
use App\Data\GlobalConfigData;
use App\Enums\ClusterTool;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\Labels;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;

/**
 * Helpers for the Stalwart mail server tool.
 */
trait InteractsWithMail
{
    // InteractsWithToolRegistry added for resolveMailInstance()'s
    // resolveLiveToolHost() call — not every class that already composes
    // InteractsWithMail also happens to compose InteractsWithToolRegistry
    // separately (confirmed live: several Mail command test doubles and
    // MailCheckCommand did not), so pull it in here rather than assume it.
    use InteractsWithSso, InteractsWithToolRegistry, ManagesToolFirewallPorts, ReadsClusterSecrets, ResolvesEnvironmentContext, ResolvesToolEngine;

    /** The first (or host-matching) installed mail data app on this cluster. */
    protected function installedMail(string $kubectl, ?string $host = null): ?InstalledApp
    {
        return app(InstalledDataApps::class)->providing($kubectl, 'mail', $host)[0] ?? null;
    }

    /** The namespace the mail stack lives in. */
    protected function mailNamespace(?string $kubectl = null): string
    {
        return ($kubectl !== null ? $this->installedMail($kubectl)?->namespace() : null) ?? 'larakube-shared';
    }

    /**
     * The address of the Bulwark webmail app when one is installed next to
     * Stalwart, else null. It ships from Cloud as an app package, so it is
     * found by its tool label rather than through a built-in tool.
     */
    protected function webmailUrl(string $kubectl, string $ns): ?string
    {
        $host = trim(Process::run(
            "{$kubectl} get ingress -n {$ns} -l ".Labels::TOOL."=bulwark -o jsonpath='{.items[0].spec.rules[0].host}' --ignore-not-found",
        )->output());

        return $host !== '' ? "https://{$host}" : null;
    }

    /**
     * Stalwart Deployment present? Checks data-app discovery first, then falls back
     * to its identity label for clusters or tests without a synced app-spec ConfigMap.
     */
    protected function isMailInstalled(string $kubectl, string $ns): bool
    {
        return $this->installedMail($kubectl) !== null
            || Kubectl::fromPrefix($kubectl)->hasDeploymentLabelled($ns, Labels::TOOL.'=stalwart');
    }

    /**
     * Mail's own resource-naming instance slug, resolved from the installed mail
     * data app first, falling back to any 'stalwart' registry entry.
     */
    protected function resolveMailInstance(string $kubectl): string
    {
        $app = $this->installedMail($kubectl);
        if ($app !== null) {
            if ($app->instance() !== '') {
                return $app->instance();
            }

            $host = $app->host();

            return ($host !== null && $host !== '') ? AppSpec::instanceSlugFromHost($host) : '';
        }

        $entry = ToolRegistry::on($kubectl)->entriesBySlug('stalwart')[0] ?? null;
        if ($entry !== null) {
            $inst = (string) ($entry['instance'] ?? '');
            if ($inst !== '') {
                return $inst;
            }

            $host = $entry['host'] ?? null;

            return (is_string($host) && $host !== '') ? AppSpec::instanceSlugFromHost($host) : '';
        }

        return '';
    }

    protected function mailDeploymentName(string $kubectl, ?string $instance = null): string
    {
        $app = $this->installedMail($kubectl);
        $spec = $app?->appSpec();
        if ($app !== null && $spec !== null) {
            return $spec->resourceStem($instance ?? $app->instance());
        }

        $inst = $instance ?? $this->resolveMailInstance($kubectl);

        return $inst !== '' ? "stalwart-{$inst}" : 'stalwart';
    }

    protected function mailTokenName(string $kubectl, string $token, ?string $instance = null): string
    {
        $app = $this->installedMail($kubectl);
        $spec = $app?->appSpec();
        if ($app !== null && $spec !== null) {
            return $spec->tokenName($token, $instance ?? $app->instance());
        }

        $inst = $instance ?? $this->resolveMailInstance($kubectl);

        return $inst !== '' ? "stalwart-{$token}-{$inst}" : "stalwart-{$token}";
    }

    /**
     * @return array<string, string>
     */
    protected function mailLabels(string $kubectl, ?string $instance = null): array
    {
        $app = $this->installedMail($kubectl);
        $inst = $instance ?? $this->resolveMailInstance($kubectl);

        if ($inst === '') {
            return [];
        }

        return [
            Labels::MANAGED_BY => 'larakube',
            Labels::TOOL => $app?->slug() ?? 'stalwart',
            Labels::COMPONENT => 'stalwart',
            Labels::INSTANCE => $inst,
        ];
    }

    /** Stalwart's ConfigMap name for local wizard-skip state. */
    protected function mailConfigMapName(string $kubectl, ?string $instance = null): string
    {
        return $this->mailTokenName($kubectl, 'config', $instance);
    }

    /** Stalwart's credentials Secret, or the bare stem when no instance is registered yet. */
    protected function mailSecretsName(string $kubectl, ?string $instance = null): string
    {
        $app = $this->installedMail($kubectl);
        $spec = $app?->appSpec();
        if ($app !== null && $spec !== null) {
            return $spec->credentialsSecretName($instance ?? $app->instance());
        }

        return $this->mailTokenName($kubectl, 'secrets', $instance);
    }

    /** The cached relay credentials Secret (mail:relay). */
    protected function mailRelaySecretName(string $kubectl): string
    {
        return $this->mailTokenName($kubectl, 'relay');
    }

    /** The cached sender credentials Secret (mail:wire). */
    protected function mailSenderSecretName(string $kubectl): string
    {
        return $this->mailTokenName($kubectl, 'sender');
    }

    /** Read a key from Stalwart's credentials Secret. */
    protected function readMailSecret(string $kubectl, string $ns, string $key, ?string $instance = null): ?string
    {
        return $this->readClusterSecretKey($kubectl, $ns, $this->mailSecretsName($kubectl, $instance), $key);
    }

    /** Read a key from the cached relay credentials Secret (mail:relay). */
    protected function readMailRelay(string $kubectl, string $ns, string $key): ?string
    {
        return $this->readClusterSecretKey($kubectl, $ns, $this->mailRelaySecretName($kubectl), $key);
    }

    /** Read a key from the cached sender credentials Secret (mail:wire). */
    protected function readMailSender(string $kubectl, string $ns, string $key): ?string
    {
        return $this->readClusterSecretKey($kubectl, $ns, $this->mailSenderSecretName($kubectl), $key);
    }

    /**
     * Write (or overwrite) a key on Stalwart's credentials Secret — a
     * plain k8s Secret patch. That Secret holds the mail server's OWN
     * credentials (recovery admin, admin password, automation api-key), which
     * are deliberately k8s-only and never synced to the secrets backend: the
     * mail server is foundational infrastructure that other tools depend on,
     * so its break-glass and automation credentials must stay self-contained
     * rather than gaining a dependency on the secrets manager. (Shared
     * secrets that OTHER systems consume — the Plex Commons store/S3 creds,
     * the mail:wire SMTP creds — do legitimately go to the secrets backend;
     * those are handled elsewhere.)
     */
    protected function storeMailSecret(string $kubectl, string $ns, string $key, string $value, ?string $instance = null): bool
    {
        return Kubectl::fromPrefix($kubectl)->patchSecret($ns, $this->mailSecretsName($kubectl, $instance), [$key => $value])->ok;
    }

    /** Read-only Stalwart host for the given environment. */
    protected function resolveMailHostReadOnly(string $env, ?ConfigData $config, ?string $kubectl = null): ?string
    {
        if ($kubectl !== null) {
            $appHost = $this->installedMail($kubectl)?->host();
            if ($appHost !== null && $appHost !== '') {
                return $appHost;
            }

            $entryHost = ToolRegistry::on($kubectl)->entriesBySlug('stalwart')[0]['host'] ?? null;
            if (is_string($entryHost) && $entryHost !== '') {
                return $entryHost;
            }
        }

        if ($env === 'local') {
            return 'send.'.GlobalConfigData::load()->getLocalTld();
        }

        $envData = $config?->getEnvironment($env);
        if ($envData === null) {
            return null;
        }

        return $envData->hosts['mail'] ?? ($envData->domain ? "send.{$envData->domain}" : null);
    }

    /**
     * The SMTP submission endpoint tools should send through. Uses the public
     * mail host (not the in-cluster Service name) so Stalwart's TLS certificate
     * matches, on port 465 with implicit TLS — Stalwart's default submission
     * listener (it does not bind 587/STARTTLS out of the box), and the modern
     * recommended submission port (RFC 8314).
     *
     * @return array{host: string, port: string}
     */
    protected function mailSmtpEndpoint(string $host): array
    {
        return ['host' => $host, 'port' => '465'];
    }

    /** Resolve Stalwart's access details for status output. */
    protected function mailAccess(string $env, ?ConfigData $config, ?string $context = null): ?array
    {
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = $this->mailNamespace();

        if (! $this->isMailInstalled($kubectl, $ns)) {
            return null;
        }

        return [
            'host' => $this->resolveMailHostReadOnly($env, $config, $kubectl),
            'label' => 'Stalwart',
        ];
    }

    /**
     * Whether a tool is installed on the cluster and capable of receiving
     * Stalwart outbound SMTP configuration.
     */
    protected function isToolInstalledForMail(string $kubectl, ClusterTool $tool, ?string $instance = null): bool
    {
        $instance ??= $this->resolveWireInstance($kubectl, $tool);

        // Resolve the live engine BEFORE checking existence — a tool whose
        // smtpEnv() shape depends on $engine would otherwise always
        // be checked against its DEFAULT engine's Deployment name, so a
        // PocketBase-only install (data-directus doesn't exist) was
        // silently invisible to --all/the tool-selection prompt.
        $engineFlag = method_exists($this, 'hasOption') && $this->hasOption('engine')
            ? ((string) ($this->option('engine') ?: '') ?: null)
            : null;

        $engine = $tool->engines() !== [] ? $this->resolveInstanceEngine($kubectl, $tool, $instance, $engineFlag) : null;
        $schema = $tool->smtpEnv($engine, $instance);
        if ($schema === null) {
            return false;
        }

        return Kubectl::fromPrefix($kubectl)->hasDeployment($schema['namespace'], $schema['deployment']);
    }

    /**
     * Which instance a tool's SMTP wiring targets. --domain= always wins.
     */
    protected function resolveWireInstance(string $kubectl, ClusterTool $tool): string
    {
        $explicit = method_exists($this, 'hasOption') && $this->hasOption('domain')
            ? (string) ($this->option('domain') ?: '')
            : '';
        if ($explicit !== '') {
            return $this->resolveInstanceForDomain($kubectl, $tool, $this->normalizeTargetHost($explicit));
        }

        $pickedHost = property_exists($this, 'pickedHost') ? $this->pickedHost : null;
        if (is_string($pickedHost) && $pickedHost !== '') {
            return $this->resolveInstanceForDomain($kubectl, $tool, $pickedHost);
        }

        $registered = $this->getToolInstances($kubectl, $tool);

        return count($registered) === 1 ? $registered[0] : '';
    }
}
