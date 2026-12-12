<?php

namespace App\Support;

use App\Apps\InstalledDataApps;
use App\Data\GlobalConfigData;
use App\Services\Kubectl;

/**
 * Finds the registry login of an installed app that provides a container registry at a host
 * (`provides.container_registry` in its package, Forgejo's among them). The registry often runs
 * on a different server than the environment that pulls from it, so the environment's own
 * cluster is checked first, then every other server the LaraKube CLI manages.
 */
final class RegistryLogin
{
    /**
     * @param  callable(string $kubectl, string $namespace, string $secret, string $key): ?string  $readKey
     * @return array{username: string, token: string, context: string}|null
     */
    public static function find(string $registryHost, ?string $firstContext, callable $readKey): ?array
    {
        // An empty first context means the current one, so only null is skipped there.
        $others = array_filter(array_map(fn ($stack): ?string => $stack->context, GlobalConfigData::load()->getStacks()));
        $contexts = array_values(array_unique([...($firstContext === null ? [] : [$firstContext]), ...$others]));
        $apps = app(InstalledDataApps::class);

        foreach ($contexts as $context) {
            $kubectl = Kubectl::forContext($context)->prefix();

            foreach ($apps->providing($kubectl, 'container_registry', $registryHost) as $app) {
                $spec = $app->appSpec();
                $declaration = $spec?->provides('container_registry');
                if ($spec === null || $declaration === null) {
                    continue;
                }

                $username = trim((string) ($declaration['username'] ?? ''));
                $key = (string) ($declaration['password_secret']['key'] ?? '');
                $token = trim((string) $readKey($kubectl, $app->namespace(), $spec->tokenName('credentials', $app->instance()), $key));

                if ($username !== '' && $token !== '') {
                    return ['username' => $username, 'token' => $token, 'context' => $context];
                }
            }
        }

        return null;
    }
}
