<?php

namespace App\Commands\Windmill;

use App\Commands\Tool\AbstractToolShowCommand;
use App\Enums\ClusterTool;

class WindmillShowCommand extends AbstractToolShowCommand
{
    protected function tool(): ClusterTool
    {
        return ClusterTool::WINDMILL;
    }

    protected function afterTable(?string $host, string $env, string $instance = ''): void
    {
        if ($host === null) {
            return;
        }

        $this->newLine();
        $this->line('  <fg=gray>First run:</> sign in as admin@windmill.dev with password changeme, then');
        $this->line('  <fg=gray>          </> change that password right away: anyone who reaches the URL can use it.');
    }
}
