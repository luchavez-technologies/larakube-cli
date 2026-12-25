<?php

namespace App\Commands\Cloud;

use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\FindsAppFileSets;
use App\Traits\InstallsForLaraKubeCloud;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

/**
 * Shared by `cloud:apps:files:list`, `cloud:apps:files:push` and `cloud:apps:files:remove`: the
 * `app:files:*` commands for LaraKube Cloud, on the cluster a short-lived kubeconfig names.
 */
abstract class AbstractCloudAppFilesCommand extends Command
{
    use FindsAppFileSets, InstallsForLaraKubeCloud;

    /**
     * @return array{kubectl: Kubectl, spec: AppSpec, namespace: string, instance: string, host: string, set: array{name: string, component: string, container: string, path: string, restart: ?string, max_size_mb: int, protected: list<string>, url: ?string}}
     */
    protected function target(): array
    {
        $slug = trim((string) ($this->option('app') ?? ''));
        if ($slug === '') {
            throw new InvalidArgumentException('Pass --app=<slug>.');
        }
        $domain = $this->validatedCloudDomain((string) $this->option('domain'));

        $guestRaw = trim((string) ($this->option('guest') ?: ''));
        $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

        $target = $this->targetOn(Kubectl::forContext($this->useKubeconfig((string) $this->option('kubeconfig'))), $slug, $domain);

        // A renter's request may only ever reach the renter's own space.
        if ($guest !== '' && $target['namespace'] !== GuestSpace::namespace($guest)) {
            throw new RuntimeException("The app at {$domain} is not in this rented space.");
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function finish(array $result): int
    {
        if ($result['error'] !== null) {
            $this->laraKubeError((string) $result['error']);
        }
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
