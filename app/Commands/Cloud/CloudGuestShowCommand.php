<?php

namespace App\Commands\Cloud;

use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Reports ResourceQuota consumption for an isolated guest namespace on behalf of LaraKube Cloud.
 */
class CloudGuestShowCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:guest:show
        {token : Guest team token}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Inspect live resource quota usage for a guest namespace with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'token' => null, 'namespace' => null, 'usage' => null, 'error' => null];

        try {
            $token = GuestSpace::validateToken((string) $this->argument('token'));
            $result['token'] = $token;
            $result['namespace'] = GuestSpace::namespace($token);

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $result['usage'] = app(GuestSpace::class)->usage(Kubectl::forContext($context), $token);
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($json) {
            $this->jsonOutput($result);
        } elseif ($result['success']) {
            $this->laraKubeInfo("Loaded quota usage for {$result['namespace']}.");
        } else {
            $this->laraKubeError((string) $result['error']);
        }

        return $result['success'] ? 0 : 1;
    }
}
