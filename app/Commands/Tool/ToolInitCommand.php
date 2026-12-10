<?php

namespace App\Commands\Tool;

use App\Enums\ClusterTool;
use App\Services\Tools\InitOption;
use App\Services\Tools\ToolInitCommands;
use App\Services\Tools\ToolInitOptions;
use App\Services\Tools\ToolInitSpec;
use App\Traits\LaraKubeOutput;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Input\ArrayInput;

/**
 * Deploys one Cluster Tool: `larakube tool:init <environment> --tool=<slug>`.
 * It takes the options of every tool, runs the tool's own deploy with the ones
 * given, and refuses an option the chosen tool does not have, so a typo does
 * not silently do nothing.
 */
class ToolInitCommand extends Command
{
    use LaraKubeOutput;

    protected $signature = 'tool:init
        {environment? : Environment this install targets — "local" (default) or cloud.}
        {--tool= : The tool to deploy (e.g. outline, vaultwarden, zitadel)}
        {--confirm-commons-restart : Confirm restarting a running Commons service (e.g. Valkey), without an interactive prompt}
        {--ignore-capacity : Proceed even when cluster capacity is insufficient}
        {--guest= : Guest team token for isolated shared-server deployment}
        {--guest-memory= : Guest namespace memory request limit (e.g. 1Gi)}
        {--guest-cpu= : Guest namespace CPU request limit (e.g. 1)}
        {--guest-storage= : Guest namespace storage request limit (e.g. 5Gi)}
        {--guest-pods= : Guest namespace pod limit (e.g. 20)}
        {--path= : Local app directory containing app.yaml (for data apps)}';

    protected $description = 'Deploy a LaraKube cluster tool into the shared cluster';

    protected $aliases = ['app:init'];

    public function __construct()
    {
        parent::__construct();

        foreach (ToolInitOptions::union() as $option) {
            $this->getDefinition()->addOption(ToolInitOptions::inputOption($option));
        }
    }

    public function handle(): int
    {
        $rawSlug = strtolower(trim((string) $this->option('tool')));
        if ($rawSlug !== '' && ClusterTool::tryFrom($rawSlug) === null && ($this->hasDataAppSource($rawSlug))) {
            $forward = ['environment' => (string) ($this->argument('environment') ?: 'local'), '--app' => $rawSlug];
            foreach (['path', 'domain', 'context', 'guest'] as $opt) {
                if ($this->option($opt)) {
                    $forward['--'.$opt] = $this->option($opt);
                }
            }
            foreach (['vpn-only', 'proxied'] as $flag) {
                if ($this->getDefinition()->hasOption($flag) && $this->option($flag)) {
                    $forward['--'.$flag] = true;
                }
            }
            if ($this->option('no-interaction')) {
                $forward['--no-interaction'] = true;
            }

            return $this->call('app:install', $forward);
        }

        $tool = $this->resolveTool((string) $this->option('tool'));

        if ($tool === null) {
            return 1;
        }

        $allowed = array_map(fn (InitOption $option): string => $option->name, ToolInitSpec::for($tool));
        $params = $this->input->getArgument('environment') !== null ? ['environment' => $this->input->getArgument('environment')] : [];

        foreach (ToolInitOptions::union() as $option) {
            if (! $this->input->hasParameterOption('--'.$option->name)) {
                continue;
            }

            if (! in_array($option->name, $allowed, true)) {
                $this->laraKubeError("{$tool->brandName()} has no --{$option->name} option.");
                $this->line('  <fg=gray>It takes:</> '.implode(' ', array_map(fn (string $name): string => "--{$name}", $allowed)));

                return 1;
            }

            $params['--'.$option->name] = ToolInitOptions::forwardedValue($this->input, $option);
        }

        $command = ToolInitCommands::for($tool);
        $command->setLaravel($this->laravel);
        // The application's own options (--no-interaction and the rest) are part of what the deploy reads.
        $command->setApplication($this->getApplication());

        if ($this->option('no-interaction')) {
            $params['--no-interaction'] = true;
        }
        if ($this->option('confirm-commons-restart')) {
            $params['--confirm-commons-restart'] = true;
        }
        if ($this->option('ignore-capacity')) {
            $params['--ignore-capacity'] = true;
        }
        foreach (['guest', 'guest-memory', 'guest-cpu', 'guest-storage', 'guest-pods'] as $guestOption) {
            if ($this->input->hasParameterOption('--'.$guestOption)) {
                $params['--'.$guestOption] = $this->option($guestOption);
            }
        }

        $input = new ArrayInput($params);
        $input->setInteractive(! $this->option('no-interaction'));

        return $command->run($input, $this->output);
    }

    private function resolveTool(string $slug): ?ClusterTool
    {
        $tool = ClusterTool::tryFrom(strtolower(trim($slug)));
        $available = array_values(array_filter(ClusterTool::cases(), fn (ClusterTool $case): bool => ToolInitCommands::has($case)));

        if ($tool === null || ! ToolInitCommands::has($tool)) {
            $this->laraKubeError($slug === '' ? 'Say which tool to deploy with --tool=.' : "Unknown tool '{$slug}'.");
            $this->line('  <fg=gray>One of:</> '.implode(', ', array_map(fn (ClusterTool $case): string => $case->value, $available)));

            return null;
        }

        return $tool;
    }

    private function hasDataAppSource(string $slug): bool
    {
        if (trim((string) ($this->option('path') ?? '')) !== '') {
            return true;
        }

        return is_dir(home_path(".larakube/apps/{$slug}"));
    }
}
