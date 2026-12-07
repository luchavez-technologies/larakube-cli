<?php

namespace App\Commands\Cloud;

use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;

/**
 * Scales a paused app's Deployments back up for LaraKube Cloud (via tool:resume).
 */
class CloudAppsResumeCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:apps:resume
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when resuming an app in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Resume a paused app for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        return $this->toggleCloudAppPause(pausing: false);
    }
}
