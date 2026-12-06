<?php

namespace App\Commands\Cloud;

use App\Services\GuestSpace;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Deletes an isolated guest namespace and its Plex Commons tenants for LaraKube Cloud.
 */
class CloudGuestRemoveCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:guest:remove
        {token : Guest team token}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Remove an isolated guest namespace for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'token' => null, 'namespace' => null, 'error' => null];

        try {
            $token = GuestSpace::validateToken((string) $this->argument('token'));
            $result['token'] = $token;
            $result['namespace'] = GuestSpace::namespace($token);

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $output = new MaskedLogOutput($this->output);
            $exit = Artisan::call('guest:remove', [
                '--environment' => 'production',
                'token' => $token,
                '--context' => $context,
                '--force' => true,
                '--no-interaction' => true,
            ], $output);

            $result['success'] = $exit === 0;
            $result['error'] = $exit === 0 ? null : $this->lastLines($output->fetch(), 'Guest removal did not finish.');
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $namespace = (string) ($result['namespace'] ?? 'guest');
        $result['success']
            ? $this->laraKubeInfo("✅ Removed {$namespace}.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
