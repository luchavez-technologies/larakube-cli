<?php

namespace App\Commands\Cloud;

use App\Services\Kubectl;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\HandsInstallsToCi;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Takes one install back from its own CI on behalf of LaraKube Cloud: removes its deploy-only
 * credential, so the CI can no longer deploy, and records that LaraKube Cloud updates it again.
 * Running it again changes nothing.
 */
class CloudAppsHandbackCommand extends Command
{
    use EmitsJsonOutput, HandsInstallsToCi, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:apps:handback
        {app : App slug}
        {--domain= : Host of the install to take back}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Take an install back from its own CI and remove its deploy-only credential';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $app = (string) $this->argument('app');
        $result = ['success' => false, 'app' => $app, 'host' => null, 'namespace' => null, 'error' => null];

        try {
            if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $app) !== 1) {
                throw new InvalidArgumentException("{$app} is not an app.");
            }
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $result['host'] = $domain;

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $cluster = Kubectl::forContext($context);
            $install = $this->installAt($cluster, $app, $domain);
            $result['namespace'] = $install['namespace'];

            $exit = Artisan::call('cluster:revoke', [
                'environment' => $install['namespace'],
                '--deployer' => true,
                '--name' => $install['instance'] !== '' ? $install['instance'] : $app,
                '--context' => $context,
                '--force' => true,
                '--no-interaction' => true,
            ], new MaskedLogOutput($this->output));
            if ($exit !== 0) {
                throw new RuntimeException('The deploy credential could not be removed.');
            }

            $this->recordDeploysFrom($cluster, $app, $install, 'cloud');
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ LaraKube Cloud updates {$app} at {$result['host']} again.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
