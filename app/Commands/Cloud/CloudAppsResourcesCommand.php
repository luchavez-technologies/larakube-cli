<?php

namespace App\Commands\Cloud;

use App\Apps\AppResources;
use Throwable;

/**
 * Tells LaraKube Cloud how much memory and processor time each part of an installed app uses and
 * may use. It only reads.
 */
class CloudAppsResourcesCommand extends AbstractCloudAppEnvCommand
{
    protected $signature = 'cloud:apps:resources
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Report what each part of an installed app uses and may use, for LaraKube Cloud';

    public function handle(AppResources $resources): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'resources' => null, 'error' => null];

        try {
            $target = $this->target();
            $result['host'] = $target['domain'];
            $result['resources'] = $resources->read($target['cluster'], $target['spec'], $target['meta'], $target['row'], 'production');
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }
}
