<?php

namespace App\Commands\Cloud;

use App\Apps\AppFileSets;
use RuntimeException;
use Throwable;

/** Deletes one folder an installed app lets people manage, then restarts it, for LaraKube Cloud. */
class CloudAppsFilesRemoveCommand extends AbstractCloudAppFilesCommand
{
    protected $signature = 'cloud:apps:files:remove
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--app= : Installed app slug}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--set= : Folder set from the app\'s files: block; needed when it declares several}
        {--folder= : The folder to delete}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Delete one folder an installed app lets you manage, for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(AppFileSets $files): int
    {
        $this->begin();
        $folder = trim((string) ($this->option('folder') ?? ''));
        $result = ['success' => false, 'host' => null, 'set' => null, 'removed' => null, 'error' => null];

        try {
            if ($folder === '') {
                throw new RuntimeException('Pass --folder=<name>.');
            }
            $target = $this->target();
            $set = $target['set'];
            $result = [...$result, 'host' => $target['host'], 'set' => $set['name']];
            AppFileSets::assertFolderName($folder, $set['protected']);

            $existing = $files->list($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $set);
            if (! array_key_exists($folder, $existing)) {
                throw new RuntimeException("There is no folder '{$folder}' in {$set['name']}.");
            }

            $files->remove($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $set, $folder);
            $result = [...$result, 'success' => true, 'removed' => $folder];
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }
}
