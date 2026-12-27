<?php

namespace App\Commands\Cloud;

use App\Support\RouterRevision;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * traefik:setup for LaraKube Cloud: applies the router again from this release's template, keeping the
 * address, certificate settings and trusted proxies the running one has. Apps are unreachable for the
 * few seconds the router restarts.
 */
class CloudRouterUpdateCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:router:update
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Update a cluster\'s router for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        if ($this->option('json')) {
            $this->enableJsonMode();
        }

        try {
            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $before = RouterRevision::state($context);
            if (! $before['installed']) {
                // Setting a router up from nothing needs the server's address and belongs to provisioning.
                throw new RuntimeException((string) $before['reason']);
            }
        } catch (Throwable $e) {
            $this->jsonOutput(['success' => false, 'error' => $e->getMessage()]);

            return self::FAILURE;
        }

        $output = new BufferedOutput;
        // The environment only names the cluster in messages here; the context says which one it is.
        $exit = Artisan::call('traefik:setup', ['environment' => 'production', '--context' => $context], $output);
        $after = RouterRevision::state($context);

        if ($exit !== 0 || ! $after['up_to_date']) {
            // Colour codes would clutter the message. Lines are split as UTF-8: byte-wise, a line break
            // matches inside characters such as a check mark and leaves text that is not valid JSON.
            $plain = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', mb_scrub($output->fetch(), 'UTF-8'));
            $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $plain) ?: [])));
            $this->jsonOutput(['success' => false, 'error' => 'The router could not be updated. '.implode(' ', array_slice($lines, -3)), ...$after]);

            return self::FAILURE;
        }

        $this->jsonOutput(['success' => true, 'was_version' => $before['version'], ...$after]);
        if (! $this->option('json')) {
            $this->laraKubeInfo("The router is up to date ({$after['version']}).");
        }

        return self::SUCCESS;
    }
}
