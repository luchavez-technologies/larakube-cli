<?php

namespace App\Commands\Cloud;

use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Moves an installed app to its install on another server for LaraKube Cloud (via app:transfer),
 * with a short-lived kubeconfig for each of the two servers.
 */
class CloudAppsTransferCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:apps:transfer
        {--kubeconfig= : Kubeconfig with a short-lived token for the server the app moves to}
        {--from-kubeconfig= : Kubeconfig with a short-lived token for the server the app runs on now}
        {--app= : The app, by the name its package uses}
        {--domain= : The app\'s host, the same on both servers}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Move an app to another server for LaraKube Cloud with a short-lived kubeconfig for each';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'app' => null, 'host' => null, 'step' => null, 'error' => null];

        try {
            $app = strtolower(trim((string) $this->option('app')));
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $app) !== 1) {
                throw new InvalidArgumentException('Pass the app to move.');
            }
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $result['app'] = $app;
            $result['host'] = $domain;

            $to = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $from = $this->useKubeconfig($this->renamedKubeconfig((string) $this->option('from-kubeconfig')));

            // Streams to the Job log as it runs, credentials masked.
            $output = new MaskedLogOutput($this->output);
            $exit = Artisan::call('app:transfer', [
                'environment' => 'production',
                '--app' => $app,
                '--domain' => $domain,
                '--from-context' => $from,
                '--context' => $to,
                '--force' => true,
                '--no-interaction' => true,
            ], $output);

            $log = $output->fetch();
            // The last step it began: where it finished, or where it stopped.
            $result['step'] = preg_match_all('/^::step ([a-z]+)$/m', $log, $steps) > 0 ? end($steps[1]) : null;
            $result['success'] = $exit === 0;
            $result['error'] = $exit === 0 ? null : $this->lastLines($log, 'The move did not finish.');
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ Moved {$result['app']}.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /**
     * A copy of the kubeconfig whose context, cluster and user have names of their own.
     *
     * Both servers' kubeconfigs are made the same way and may name their entries alike. Merged as
     * they are, one would hide the other and both ends of the move would be the same server.
     */
    private function renamedKubeconfig(string $path): string
    {
        if ($path === '' || ! is_file($path)) {
            throw new InvalidArgumentException('A kubeconfig for the server the app moves from is required.');
        }

        $config = Yaml::parse((string) file_get_contents($path));
        if (! is_array($config)) {
            throw new InvalidArgumentException('The kubeconfig for the server the app moves from could not be read.');
        }

        $rename = static fn (string $name): string => "{$name}-moving-from";
        foreach (['clusters', 'users', 'contexts'] as $section) {
            foreach ((array) ($config[$section] ?? []) as $i => $entry) {
                $config[$section][$i]['name'] = $rename((string) ($entry['name'] ?? ''));
                if ($section === 'contexts') {
                    $config[$section][$i]['context']['cluster'] = $rename((string) ($entry['context']['cluster'] ?? ''));
                    $config[$section][$i]['context']['user'] = $rename((string) ($entry['context']['user'] ?? ''));
                }
            }
        }
        $config['current-context'] = $rename((string) ($config['current-context'] ?? ''));

        // Beside nothing it was given: the folder a job's files arrive in is read-only.
        $copy = (string) tempnam(sys_get_temp_dir(), 'larakube-moving-from-');
        chmod($copy, 0600);
        file_put_contents($copy, Yaml::dump($config, 6, 2));

        return $copy;
    }
}
