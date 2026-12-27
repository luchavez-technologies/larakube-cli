<?php

namespace App\Commands\Service;

use App\Traits\EmitsJsonOutput;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;

/**
 * Takes an extra service out of the project (ADR 0066) and removes its generated files. A copy
 * already running somewhere keeps running until it is deleted there: applying manifests never
 * removes what they no longer mention.
 */
class ServiceRemoveCommand extends Command
{
    use EmitsJsonOutput, GeneratesProjectInfrastructure, InteractsWithProjectConfig, LaraKubeOutput;

    protected $signature = 'service:remove
        {name : The service to take out of the project}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Take an extra service out of the project';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        $json ? $this->enableJsonMode() : $this->renderHeader();

        if (! $this->isLaraKubeProject(! $json)) {
            if ($json) {
                $this->jsonOutput(['success' => false, 'error' => 'This folder is not a LaraKube project.']);
            }

            return 1;
        }

        $projectPath = (string) getcwd();
        $config = $this->getProjectConfigObject($projectPath);
        $name = (string) $this->argument('name');
        $known = $config->getService($name) !== null;

        if ($known) {
            $config->removeService($name);
            $this->saveProjectConfig($projectPath, $config);
        }

        // The files go even when the project file no longer names the service: a second run finishes the first.
        $removed = [];
        foreach ($config->getEnvironments() as $environment) {
            $relative = ".infrastructure/k8s/overlays/{$environment}/service-{$name}.yaml";
            if (is_file("{$projectPath}/{$relative}") && ! $config->isLocked($relative) && @unlink("{$projectPath}/{$relative}")) {
                $this->removeResourceFromKustomization($config->getK8sPath(), "overlays/{$environment}", "service-{$name}.yaml");
                $removed[] = $relative;
            }
        }

        $leftover = "Delete the Deployment, Service and Ingress named '{$name}' in that environment's namespace.";

        if ($json) {
            $this->jsonOutput(['success' => true, 'changed' => $known || $removed !== [], 'removedFiles' => $removed, 'stillRunning' => $leftover]);

            return 0;
        }

        $this->laraKubeInfo($known || $removed !== [] ? "Service '{$name}' removed from the project." : "There is no service '{$name}' in this project. Nothing changed.");
        if ($known || $removed !== []) {
            $this->laraKubeLine('  A copy that is already running keeps running until it is deleted in that environment:');
            $this->laraKubeLine("  {$leftover}");
        }

        return 0;
    }
}
