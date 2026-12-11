<?php

namespace App\Commands\App;

use App\Apps\AppFileSets;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\RequiresFlagsWhenNonInteractive;
use InvalidArgumentException;
use RuntimeException;

class AppFilesRemoveCommand extends AbstractAppFilesCommand
{
    use ConfirmsDestructiveAction, RequiresFlagsWhenNonInteractive;

    protected $signature = 'app:files:remove
        {environment=local : Environment the app is installed in}
        {--app= : Installed app slug}
        {--folder= : The folder to delete}
        {--domain= : Host of the instance; needed when the app is installed more than once}
        {--set= : Folder set from the app\'s files: block; needed when it declares several}
        {--context= : Target a specific kube-context}
        {--force : Delete without asking}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Delete one folder an installed app lets you manage, then restart it';

    public function handle(AppFileSets $files): int
    {
        $json = $this->begin();
        $folder = trim((string) ($this->option('folder') ?? ''));
        if ($folder === '') {
            return $this->failWith('Pass --folder=<name>.');
        }

        try {
            $target = $this->target();
            AppFileSets::assertFolderName($folder, $target['set']['protected']);

            $existing = $files->list($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $target['set']);
            if (! array_key_exists($folder, $existing)) {
                return $this->failWith("There is no folder '{$folder}' in {$target['set']['name']}.");
            }

            if (! (bool) $this->option('force')) {
                if ($json || $this->cannotPrompt()) {
                    return $this->failWith('Pass --force to delete without a prompt.');
                }
                if (! $this->confirmDestructive(["'{$folder}' will be deleted from {$target['spec']->name} ({$target['host']}). This can't be undone."])) {
                    return 0;
                }
            }

            $files->remove($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $target['set'], $folder);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failWith($e->getMessage());
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'set' => $target['set']['name'], 'removed' => $folder]);
        } else {
            $this->laraKubeInfo("Deleted '{$folder}'.");
        }

        return 0;
    }
}
