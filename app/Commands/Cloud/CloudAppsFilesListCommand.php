<?php

namespace App\Commands\Cloud;

use App\Apps\AppFileSets;
use Throwable;

/** Lists the folders an installed app lets people manage (Edge Functions, say) for LaraKube Cloud. */
class CloudAppsFilesListCommand extends AbstractCloudAppFilesCommand
{
    protected $signature = 'cloud:apps:files:list
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--app= : Installed app slug}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--set= : Folder set from the app\'s files: block; needed when it declares several}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'List the folders an installed app lets you manage, for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(AppFileSets $files): int
    {
        $this->begin();
        $result = ['success' => false, 'host' => null, 'set' => null, 'max_size_mb' => null, 'folders' => [], 'error' => null];

        try {
            $target = $this->target();
            $set = $target['set'];
            $result = [...$result, 'host' => $target['host'], 'set' => $set['name'], 'max_size_mb' => $set['max_size_mb']];

            foreach ($files->list($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $set) as $folder => $modified) {
                $result['folders'][] = [
                    'name' => $folder,
                    'modified_at' => $modified !== null ? date(DATE_ATOM, $modified) : null,
                    'url' => AppFileSets::url($set['url'], $target['host'], $folder),
                ];
            }
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }
}
