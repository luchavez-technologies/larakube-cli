<?php

namespace App\Commands\App;

use App\Apps\AppResources;
use InvalidArgumentException;

use function Laravel\Prompts\select;

use RuntimeException;

class AppResourcesSetCommand extends AbstractAppResourcesCommand
{
    protected $signature = 'app:resources:set
        {environment=local : Environment the app is installed in}
        {--app= : Installed app slug}
        {--domain= : Host of the instance; needed when the app is installed more than once}
        {--part= : The part to change, as app:resources names it}
        {--memory= : The most memory it may use, such as 512Mi or 2Gi; "default" for the app\'s own}
        {--cpu= : The most processor time it may use, such as 500m or 2 (cores); "default" for the app\'s own}
        {--context= : Target a specific kube-context}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Set how much memory and processor time a part of an installed app may use';

    public function handle(AppResources $resources): int
    {
        $json = $this->begin();

        try {
            $target = $this->target();
            $part = $this->flagOrPrompt('part', fn () => select('Which part?', array_column(
                $resources->read($target['kubectl'], $target['spec'], $target['meta'], $target['row'], $target['environment'])['parts'],
                'id',
            )), 'the part to change', '--part=forgejo/forgejo');

            $change = [];
            foreach (['memory', 'cpu'] as $resource) {
                $value = trim((string) ($this->option($resource) ?? ''));
                if ($value !== '') {
                    $change[$resource] = $value === 'default' ? null : $value;
                }
            }
            if ($change === []) {
                throw new InvalidArgumentException('Pass --memory=<size>, --cpu=<cores>, or both.');
            }

            $done = $resources->change(
                $target['kubectl'], $target['spec'], $target['meta'], $target['row'], $target['environment'], [$part => $change],
                $json ? null : fn (string $step) => $this->line("  {$step}"),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failWith($e->getMessage());
        }

        if ($json) {
            $this->jsonOutput(['success' => true, ...$done]);

            return 0;
        }

        $this->laraKubeInfo("✅ {$target['spec']->name} has its new limits, and keeps them through updates.");

        return 0;
    }
}
