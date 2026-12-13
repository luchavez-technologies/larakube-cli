<?php

namespace App\Traits;

use App\Apps\InstalledDataApps;
use App\Data\ConfigData;
use App\Services\Kubectl;
use App\Support\RegistryLogin;
use Illuminate\Support\Facades\Process;

/**
 * A project's git forge and container registry, found through installed apps that declare
 * `provides.git_forge` or `provides.container_registry` (Forgejo among them).
 */
trait InteractsWithGitForge
{
    use ReadsClusterSecrets;

    /**
     * The git forge installed on the env's cluster, for display: the one at the env's registry
     * host when there is one, else the first. Null when no installed app provides a forge.
     *
     * @return array{host: ?string, label: string}|null
     */
    protected function gitAccess(string $env, ?ConfigData $config, ?string $context = null): ?array
    {
        $kubectl = Kubectl::forContext($context)->prefix();
        $forges = app(InstalledDataApps::class)->providing($kubectl, 'git_forge');

        if ($forges === []) {
            return null;
        }

        $registryHost = $config?->getRegistry($env)?->host;
        $forge = array_values(array_filter($forges, static fn ($app): bool => $registryHost !== null && $app->host() === $registryHost))[0] ?? $forges[0];

        return [
            'host' => $forge->host(),
            'label' => $forge->label(),
        ];
    }

    /**
     * Copy the registry login of the app that provides the environment's registry host, from
     * whichever managed server runs it, into the project namespace as `forgejo-login`.
     */
    protected function ensureForgejoPullSecret(string $context, string $namespace, string $environment): void
    {
        $config = $this->getProjectConfigObject(getcwd());
        $registryHost = $config->getRegistry($environment)?->host;

        if (! $registryHost) {
            $this->laraKubeWarn("Skipped Forgejo pull secret — the environment's Forgejo registry has no host.");

            return;
        }

        $kubectl = Kubectl::forContext($context)->prefix();
        $login = RegistryLogin::find(
            $registryHost,
            $context,
            fn (string $kubectl, string $namespace, string $secret, string $key): ?string => $this->readClusterSecretKey($kubectl, $namespace, $secret, $key),
        );

        if ($login === null) {
            $this->laraKubeWarn("Skipped Forgejo pull secret — no server the LaraKube CLI manages has an app providing a registry at {$registryHost}.");

            return;
        }

        ['username' => $username, 'token' => $token] = $login;

        $ns = escapeshellarg($namespace);

        // Recreate the secret in the project namespace
        Process::run("{$kubectl} delete secret forgejo-login -n {$ns} --ignore-not-found");
        Process::run(
            "{$kubectl} create secret docker-registry forgejo-login -n {$ns} ".
            '--docker-server='.escapeshellarg($registryHost).' '.
            '--docker-username='.escapeshellarg($username).' '.
            '--docker-password='.escapeshellarg($token).' '.
            '--docker-email=admin@larakube.local',
        );
    }
}
