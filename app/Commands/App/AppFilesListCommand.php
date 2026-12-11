<?php

namespace App\Commands\App;

use App\Apps\AppFileSets;
use InvalidArgumentException;

use function Laravel\Prompts\table;

use RuntimeException;

class AppFilesListCommand extends AbstractAppFilesCommand
{
    protected $signature = 'app:files:list
        {environment=local : Environment the app is installed in}
        {--app= : Installed app slug}
        {--domain= : Host of the instance; needed when the app is installed more than once}
        {--set= : Folder set from the app\'s files: block; needed when it declares several}
        {--context= : Target a specific kube-context}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'List the folders an installed app lets you manage (Edge Functions, say)';

    public function handle(AppFileSets $files): int
    {
        $json = $this->begin();

        try {
            $target = $this->target();
            $folders = $files->list($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $target['set']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failWith($e->getMessage());
        }

        $rows = [];
        foreach ($folders as $folder => $modified) {
            $rows[] = [
                'name' => $folder,
                'modified_at' => $modified !== null ? date(DATE_ATOM, $modified) : null,
                'url' => AppFileSets::url($target['set']['url'], $target['host'], $folder),
            ];
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'set' => $target['set']['name'], 'max_size_mb' => $target['set']['max_size_mb'], 'folders' => $rows]);

            return 0;
        }

        if ($rows === []) {
            $this->laraKubeInfo("No folders in {$target['set']['name']} yet.");

            return 0;
        }

        table(headers: ['Folder', 'Changed', 'Address'], rows: array_map(fn (array $r): array => [$r['name'], $r['modified_at'] ?? '-', $r['url'] ?? '-'], $rows));

        return 0;
    }
}
