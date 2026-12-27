<?php

namespace App\Commands\Cloud;

use App\Support\RouterRevision;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Says for LaraKube Cloud whether a server's router is the one this release would set up. Read-only.
 */
class CloudRouterStatusCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:router:status
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Say whether a cluster\'s router is up to date for LaraKube Cloud with a short-lived kubeconfig (read-only)';

    public function handle(): int
    {
        if ($this->option('json')) {
            $this->enableJsonMode();
        }

        try {
            $state = RouterRevision::state($this->useKubeconfig((string) $this->option('kubeconfig')));
        } catch (Throwable $e) {
            $this->jsonOutput(['success' => false, 'error' => $e->getMessage()]);

            return self::FAILURE;
        }

        $this->jsonOutput(['success' => true, ...$state]);
        if (! $this->option('json')) {
            $this->laraKubeInfo($state['up_to_date'] ? "The router is up to date ({$state['version']})." : (string) $state['reason']);
        }

        return self::SUCCESS;
    }
}
