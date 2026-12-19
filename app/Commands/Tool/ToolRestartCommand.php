<?php

namespace App\Commands\Tool;

use App\Traits\DeploysClusterTool;
use App\Traits\LaraKubeOutput;
use App\Traits\RunsKubectlSteps;
use App\Traits\TogglesToolPause;
use LaravelZero\Framework\Commands\Command;

class ToolRestartCommand extends Command
{
    use DeploysClusterTool, LaraKubeOutput, RunsKubectlSteps, TogglesToolPause;

    protected $signature = 'tool:restart
                            {environment : The cloud environment whose cluster runs the tool}
                            {--domain= : The tool\'s host (e.g. flow.example.com); omit to pick one}
                            {--guest= : Guest team token when restarting a guest app}
                            {--context= : Target a specific kube-context}';

    protected $description = 'Restart every part of a Cluster Tool (web, workers, scheduler) with new pods; data is untouched';

    public function handle(): int
    {
        return $this->restartTool();
    }
}
