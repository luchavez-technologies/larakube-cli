<?php

namespace App\Commands\Cloud;

use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * cluster:tidy:apply for LaraKube Cloud. The person confirmed in Cloud, so it runs with --force; each namespace is still checked again before removal.
 */
class CloudClusterTidyApplyCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:cluster:tidy:apply
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Remove empty namespaces and finished pods for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        if ($this->option('json')) {
            $this->enableJsonMode();
        }

        try {
            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
        } catch (Throwable $e) {
            $this->jsonOutput(['success' => false, 'error' => $e->getMessage()]);

            return self::FAILURE;
        }

        $output = new BufferedOutput;
        $exit = Artisan::call('cluster:tidy:apply', ['--force' => true, '--context' => $context, '--json' => true], $output);
        // The runner reads only the last line of stdout, so the result goes out as one line.
        $lines = preg_split('/\R/', trim($output->fetch())) ?: [];
        $result = json_decode((string) end($lines), true);
        $this->jsonOutput(is_array($result) ? $result : ['success' => false, 'error' => 'The tidy command produced no result.']);

        return $exit === 0 ? self::SUCCESS : self::FAILURE;
    }
}
