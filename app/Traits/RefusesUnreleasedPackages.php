<?php

namespace App\Traits;

use App\Apps\AppSpecStore;
use App\Services\Kubectl;

/**
 * A package from `--path` was never released, signed or recorded, so on a cluster that isn't
 * local an app changes only through a published release (ADR 0060). The one exception is an
 * install handed to its own CI by app:takeover: its record says `deploys_from: ci`, and that CI
 * updates it from its own package with `app:update --path`, and nothing else updates it.
 */
trait RefusesUnreleasedPackages
{
    /**
     * The refusal to show when `--path` targets a cluster that isn't local, or null when it may.
     *
     * @param  array<string, mixed>|null  $savedMeta  the install's saved meta, for app:update
     */
    protected function unreleasedPackageRefusal(string $environment, ?string $contextName, ?array $savedMeta = null): ?string
    {
        if (trim((string) ($this->option('path') ?? '')) === '') {
            // Two updaters would undo each other: an install its own CI deploys takes no release from elsewhere.
            return ($savedMeta[AppSpecStore::DEPLOYS_FROM] ?? null) === 'ci'
                ? 'This install deploys from its own CI. Hand it back to LaraKube Cloud to update it from there again.'
                : null;
        }

        // The local environment with no context named is local; a named context is checked by name,
        // so `local --context=<a production cluster>` is still refused.
        $context = $contextName !== null && $contextName !== '' ? $contextName : null;
        if (($context === null && $environment === 'local')
            || ($context !== null && Kubectl::isLocalContextName($context))
            || ($savedMeta[AppSpecStore::DEPLOYS_FROM] ?? null) === 'ci') {
            return null;
        }

        $context ??= trim(Kubectl::forContext(null)->raw(['config', 'current-context'])->output);
        if (Kubectl::isLocalContextName($context)) {
            return null;
        }

        return "--path deploys a package that was never released, so it only goes on a local cluster ('{$context}' isn't one). "
            .'Publish a new release of the app in LaraKube Cloud, then run app:update without --path.';
    }
}
