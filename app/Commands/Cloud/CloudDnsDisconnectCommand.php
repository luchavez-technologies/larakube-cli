<?php

namespace App\Commands\Cloud;

use App\Services\Kubectl;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\InteractsWithDnsZones;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Disconnect one ExternalDNS group from a cluster for LaraKube Cloud using a short-lived kubeconfig.
 */
class CloudDnsDisconnectCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, InteractsWithDnsZones, LaraKubeOutput;

    protected $signature = 'cloud:dns:disconnect
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--group= : The ExternalDNS group slug to remove}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Disconnect an ExternalDNS group from a server for LaraKube Cloud';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = [
            'success' => false,
            'group' => null,
            'removed' => false,
            'error' => null,
        ];

        try {
            $group = strtolower(trim((string) ($this->option('group') ?? '')));
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $group) !== 1) {
                throw new InvalidArgumentException('Pass --group=<slug> to say which DNS group to disconnect.');
            }
            $result['group'] = $group;

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $kubectl = Kubectl::forContext($context)->prefix();

            $installedSlugs = array_unique(array_column($this->installedDnsZones($kubectl), 'slug'));
            if (! in_array($group, $installedSlugs, true)) {
                $result['success'] = true;
                $result['removed'] = false;

                return $this->emitAndReturn($result, $json);
            }

            $output = new MaskedLogOutput($this->output);
            $exit = $this->runCloudSubcommand('dns:remove', [
                'environment' => 'production',
                '--context' => $context,
                '--group' => $group,
                '--force' => true,
                '--no-interaction' => true,
            ], $output);

            $result['success'] = $exit === 0;
            $result['removed'] = $exit === 0;
            $result['error'] = $exit === 0
                ? null
                : $this->lastLines($output->fetch(), "Could not disconnect DNS group '{$group}'.");
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->emitAndReturn($result, $json);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function emitAndReturn(array $result, bool $json): int
    {
        $group = (string) ($result['group'] ?? 'dns');
        $result['success']
            ? $this->laraKubeInfo($result['removed'] ? "✅ Disconnected {$group}." : "ℹ️  {$group} was already disconnected.")
            : $this->laraKubeError((string) ($result['error'] ?? 'Could not disconnect domain.'));

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
