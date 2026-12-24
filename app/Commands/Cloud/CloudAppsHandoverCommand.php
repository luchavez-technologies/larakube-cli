<?php

namespace App\Commands\Cloud;

use App\Services\Kubectl;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\HandsInstallsToCi;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\InteractsWithScopedRbac;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * Hands one install to its own CI on behalf of LaraKube Cloud: makes the deploy-only credential
 * for it (cluster:grant --deployer) and records that its CI updates it from now on. Running it
 * again returns the same credential; --rotate issues a new one.
 */
class CloudAppsHandoverCommand extends Command
{
    use EmitsJsonOutput, HandsInstallsToCi, InstallsForLaraKubeCloud, InteractsWithScopedRbac, LaraKubeOutput;

    protected $signature = 'cloud:apps:handover
        {app : App slug}
        {--domain= : Host of the install to hand over}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--rotate : Issue a new credential; the old one stops working}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Hand an install to its own CI with a deploy-only credential';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $app = (string) $this->argument('app');
        $result = ['success' => false, 'app' => $app, 'host' => null, 'namespace' => null, 'context' => null, 'kubeconfig' => null, 'error' => null];
        $folder = TemporaryDirectory::make()->deleteWhenDestroyed();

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

            $name = $install['instance'] !== '' ? $install['instance'] : $app;
            $file = $folder->path('deployer.kubeconfig');
            $output = new MaskedLogOutput($this->output);
            $exit = Artisan::call('cluster:grant', [
                '--deployer' => true,
                '--name' => $name,
                '--namespaces' => $install['namespace'],
                '--context' => $context,
                '--output' => $file,
                '--no-interaction' => true,
                ...($this->option('rotate') ? ['--rotate' => true] : []),
            ], $output);

            $kubeconfig = is_file($file) ? (string) file_get_contents($file) : '';
            if ($exit !== 0 || trim($kubeconfig) === '') {
                throw new RuntimeException('The deploy credential could not be made.');
            }
            $this->registerSecret($kubeconfig);

            $this->recordDeploysFrom($cluster, $app, $install, 'ci');

            $result['context'] = $this->appDeployerName($name);
            $result['kubeconfig'] = $kubeconfig;
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ {$app} at {$result['host']} now deploys from its own CI.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
