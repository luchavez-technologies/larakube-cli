<?php

namespace App\Commands\Cloud;

use App\Data\GuestQuota;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Sets a guest namespace's resource limits on behalf of LaraKube Cloud, when a shared server's owner
 * changes what one renter may use. Applying again with the same limits changes nothing.
 */
class CloudGuestQuotaCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:guest:quota
        {token : Guest team token}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--memory= : Memory the guest\'s apps may request (e.g. 2Gi)}
        {--cpu= : CPU the guest\'s apps may request (e.g. 1.5)}
        {--storage= : Storage the guest\'s apps may claim (e.g. 10Gi)}
        {--pods= : How many pods the guest may run}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Set the resource limits of a guest namespace with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'token' => null, 'namespace' => null, 'quota' => null, 'error' => null];

        try {
            $token = GuestSpace::validateToken((string) $this->argument('token'));
            $result['token'] = $token;
            $result['namespace'] = GuestSpace::namespace($token);

            $quota = GuestQuota::fromOptions(
                memory: $this->option('memory') ?: null,
                cpu: $this->option('cpu') ?: null,
                storage: $this->option('storage') ?: null,
                pods: $this->option('pods') ?: null,
            );

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            if (! app(GuestSpace::class)->ensure(Kubectl::forContext($context), $token, $quota)) {
                throw new RuntimeException('The cluster refused the new limits.');
            }

            $result['quota'] = ['memory' => $quota->memory, 'cpu' => $quota->cpu, 'storage' => $quota->storage, 'pods' => $quota->pods];
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($json) {
            $this->jsonOutput($result);
        } elseif ($result['success']) {
            $this->laraKubeInfo("Set the limits of {$result['namespace']}.");
        } else {
            $this->laraKubeError((string) $result['error']);
        }

        return $result['success'] ? 0 : 1;
    }
}
