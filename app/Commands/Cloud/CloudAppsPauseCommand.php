<?php

namespace App\Commands\Cloud;

use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;

/**
 * Scales an installed app's Deployments to zero for LaraKube Cloud (via tool:pause), keeping PVCs
 * and Secrets intact so it can be resumed later.
 */
class CloudAppsPauseCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:apps:pause
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when pausing an app in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Pause an app for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        return $this->toggleCloudAppPause(pausing: true);
    }
}
