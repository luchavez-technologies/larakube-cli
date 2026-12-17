<?php

namespace App\Commands;

use App\Traits\HasConsoleInteraction;
use App\Traits\InteractsWithEnvironments;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\RemembersAppReplicaCounts;
use LaravelZero\Framework\Commands\Command;

class StopCommand extends Command
{
    use HasConsoleInteraction, InteractsWithEnvironments, InteractsWithProjectConfig, LaraKubeOutput, RemembersAppReplicaCounts;

    /**
     * The name and signature of the console command.
     */
    protected $signature = 'stop {environment=local : The environment to stop}';

    /**
     * The console command description.
     */
    protected $description = 'Pause application services by scaling pods to zero (Data is preserved)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->renderHeader();

        $environment = $this->argument('environment');
        $namespace = $this->getNamespace($environment);
        $config = $this->getProjectConfig();
        if (($cluster = $this->environmentCluster($config, $environment)) === null) {
            return 1;
        }

        $this->laraKubeInfo("Pausing services in '{$environment}'...");

        $stillRunning = [];
        $this->withSpin('Scaling down application pods to zero...', function () use ($cluster, $namespace, &$stillRunning) {
            $this->stopNamespaceDeployments($cluster, $namespace);
            $stillRunning = $this->suspendNamespaceCronJobs($cluster, $namespace);

            return true;
        });

        if ($stillRunning !== []) {
            $this->laraKubeError('Could not fully stop these scheduled jobs: '.implode(', ', $stillRunning).". Run `larakube stop {$environment}` again.");

            return 1;
        }

        if ($config && $config->getId()) {
            $this->logToConsole($config->getId(), 'stop', 'Services paused (scaled to zero)', ['environment' => $environment]);
        }

        $this->laraKubeInfo('All services have been paused. Your data remains safe in the cluster volumes.');
        $this->info('Run larakube start to resume.');

        return 0;
    }
}
