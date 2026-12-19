<?php

namespace App\Commands\Cloud;

use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use App\Traits\RunsKubectlSteps;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Restarts every part of an installed app for LaraKube Cloud (via FindsAppDeployments), and reports
 * which Deployments got new pods, which were left paused, and which failed.
 */
class CloudAppsRestartCommand extends Command
{
    use EmitsJsonOutput, FindsAppDeployments, InstallsForLaraKubeCloud, LaraKubeOutput, RunsKubectlSteps;

    protected $signature = 'cloud:apps:restart
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when restarting an app in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Restart every part of an app for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'host' => null, 'restarted' => [], 'paused' => [], 'failed' => [], 'error' => null];

        try {
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $result['host'] = $domain;

            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $result = [...$result, ...$this->restartToolParts(Kubectl::forContext($context), $domain, $guest)];
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
            $this->laraKubeError($e->getMessage());
        }

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
