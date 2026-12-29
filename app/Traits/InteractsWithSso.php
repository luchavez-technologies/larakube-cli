<?php

namespace App\Traits;

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Data\ConfigData;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Enums\SecretKind;
use App\Services\Kubectl;

/**
 * Helpers for the installed sign-on app (Zitadel, a store package that
 * `provides: oidc_provider`). It has its own `larakube-sso` namespace: if it
 * is compromised, everything federated to it is, so it doesn't share
 * larakube-shared.
 */
trait InteractsWithSso
{
    use InteractsWithToolRegistry, ReadsClusterSecrets, ResolvesEnvironmentContext;

    public const string SSO_NAMESPACE = 'larakube-sso';

    /** @var array<string, InstalledApp|false> */
    private array $installedSsoMemo = [];

    /**
     * The Secret holding a tool's Zitadel client credentials. It lives in the
     * SSO namespace but is one of the tool's own resources, so it is named
     * like the rest of them (ADR 0021) — `outline-sso-notes-luchtech-dev`.
     *
     * $component names the second OIDC client of a tool that has two (chat's
     * Synapse and MAS).
     */
    protected function ssoAppSecretName(ClusterTool $tool, string $instance, ?string $component = null): string
    {
        return ToolInstance::forInstance($tool, $instance)->secret(SecretKind::SSO_APP, $component);
    }

    /**
     * The installed app that provides sign-on (`provides: oidc_provider`) on this
     * cluster. Null when none is installed, so a caller can never read a Secret
     * or exec into a Deployment nothing deploys.
     */
    protected function installedSso(string $kubectl): ?InstalledApp
    {
        $found = $this->installedSsoMemo[$kubectl] ??= app(InstalledDataApps::class)->providing($kubectl, 'oidc_provider')[0] ?? false;

        return $found === false ? null : $found;
    }

    /** The namespace the SSO stack lives in — dedicated, not larakube-shared. */
    protected function ssoNamespace(): string
    {
        return self::SSO_NAMESPACE;
    }

    /** Zitadel Deployment present? */
    protected function isSsoInstalled(string $kubectl, string $ns): bool
    {
        $sso = $this->installedSso($kubectl);

        return $sso !== null && Kubectl::fromPrefix($kubectl)->hasDeployment($ns, $sso->deploymentName());
    }

    /** Read a key from the sign-on app's credentials Secret. */
    protected function readSsoSecret(string $kubectl, string $ns, string $key): ?string
    {
        $sso = $this->installedSso($kubectl);
        $spec = $sso?->appSpec();
        if ($sso === null || $spec === null) {
            return null;
        }

        return $this->readClusterSecretKey($kubectl, $ns, $spec->tokenName('credentials', $sso->instance()), $key);
    }

    /**
     * Read-only Zitadel host for the given environment.
     *
     * $config is optional: several callers (the mail:* SSO-sync helpers) only
     * carry an $env, and passing null used to mean "no host" for every cloud
     * environment — which surfaced as a bogus "could not reach Zitadel's
     * automation credentials" even though the PAT was perfectly readable. Fall
     * back to the project config on disk so the answer depends on the
     * environment, not on which caller happened to thread the config through.
     */
    protected function resolveSsoHostReadOnly(string $env, ?ConfigData $config, ?string $kubectl = null): ?string
    {
        if ($kubectl !== null) {
            $registered = $this->installedSso($kubectl)?->host();
            if ($registered !== null && $registered !== '') {
                return $registered;
            }
        }

        $config ??= file_exists(getcwd().'/'.ConfigData::CONFIG_FILE)
            ? ConfigData::loadFromFile(getcwd())
            : null;

        return $config?->getEnvironment($env)?->hosts['sso'] ?? null;
    }

    /** Resolve Zitadel's access details for status output. */
    protected function ssoAccess(string $env, ?ConfigData $config, ?string $context = null): ?array
    {
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = $this->ssoNamespace();

        if (! $this->isSsoInstalled($kubectl, $ns)) {
            return null;
        }

        return [
            'host' => $this->resolveSsoHostReadOnly($env, $config, $kubectl),
            'label' => 'Zitadel',
        ];
    }
}
