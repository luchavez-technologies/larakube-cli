<?php

namespace App\Traits;

use App\Facades\State;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Support\Console\MaskedLogOutput;
use App\Support\Labels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** What Cloud app commands share: the runner's short-lived kubeconfig, host checks, and pause/resume flow. */
trait InstallsForLaraKubeCloud
{
    /**
     * Merges the given kubeconfig into the default one and returns its context, so the app's own
     * init command can target it with --context like any other cluster.
     */
    protected function useKubeconfig(string $kubeconfig): string
    {
        if ($kubeconfig === '' || ! is_file($kubeconfig)) {
            throw new InvalidArgumentException('A kubeconfig for the cluster is required.');
        }

        $context = trim(Process::run(['kubectl', 'config', 'view', '--kubeconfig', $kubeconfig, '-o', 'jsonpath={.current-context}'])->output());
        if ($context === '') {
            throw new InvalidArgumentException('The kubeconfig has no current context.');
        }

        $default = home_path('.kube/config');
        File::ensureDirectoryExists(dirname($default), 0700);

        $merged = Process::env(['KUBECONFIG' => file_exists($default) ? "{$kubeconfig}:{$default}" : $kubeconfig])
            ->run(['kubectl', 'config', 'view', '--flatten']);
        if (! $merged->successful() || trim($merged->output()) === '') {
            throw new RuntimeException('The kubeconfig could not be read.');
        }

        File::put($default, $merged->output());
        @chmod($default, 0600);

        return $context;
    }

    protected function validatedCloudDomain(string $raw): string
    {
        $domain = strtolower(trim($raw));
        if ($domain === '') {
            throw new InvalidArgumentException('Pass --domain=<host> to say which app.');
        }

        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
            throw new InvalidArgumentException("{$domain} is not a valid host.");
        }

        return $domain;
    }

    protected function toggleCloudAppPause(bool $pausing): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'host' => null, 'error' => null];

        try {
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $result['host'] = $domain;

            $guestRaw = $this->hasOption('guest') ? trim((string) ($this->option('guest') ?: '')) : '';
            $guestToken = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : null;
            if ($guestToken !== null) {
                $result['namespace'] = GuestSpace::namespace($guestToken);
            }

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $output = new MaskedLogOutput($this->output);
            $arguments = [
                'environment' => 'production',
                '--context' => $context,
                '--domain' => $domain,
                '--no-interaction' => true,
            ];
            if ($guestToken !== null) {
                $arguments['--guest'] = $guestToken;
            }
            $exit = Artisan::call($pausing ? 'tool:pause' : 'tool:resume', $arguments, $output);

            $result['success'] = $exit === 0;
            $result['error'] = $exit === 0
                ? null
                : $this->lastLines($output->fetch(), $pausing ? 'The pause did not finish.' : 'The resume did not finish.');
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $host = (string) ($result['host'] ?? 'app');
        $result['success']
            ? $this->laraKubeInfo($pausing ? "✅ Paused {$host}." : "✅ Resumed {$host}.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    protected function lastLines(string $output, string $fallback = 'The install did not finish.'): string
    {
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', mb_scrub(preg_replace('/\e\[[0-9;]*m/', '', $output) ?? '')) ?: [])));

        return implode("\n", array_slice($lines, -6)) ?: $fallback;
    }

    /**
     * Run a subcommand directly on the Console Application so Artisan::output() on the outer
     * command is preserved and State::stdout() / Termwind sink are restored afterward.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function runCloudSubcommand(string $command, array $arguments, OutputInterface $output): int
    {
        $application = $this->getApplication();
        if ($application === null || ! $application->has($command)) {
            throw new RuntimeException("Subcommand {$command} is not registered.");
        }

        $previousStdout = State::stdout();
        $previousJsonMode = State::isJsonMode();

        try {
            return $application->find($command)->run(new ArrayInput($arguments), $output);
        } finally {
            State::setStdout($previousStdout);
            State::setJsonMode($previousJsonMode);
            $out = $this->output->getOutput();
            \Termwind\renderUsing($out instanceof ConsoleOutputInterface && $previousJsonMode ? $out->getErrorOutput() : $out);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function readCloudJsonPayload(string $path, bool $required = true): array
    {
        $path = trim($path);
        if ($path === '') {
            if ($required) {
                throw new InvalidArgumentException('The DNS payload file could not be read.');
            }

            return [];
        }

        if (! is_file($path)) {
            throw new InvalidArgumentException('The DNS payload file could not be read.');
        }

        $raw = trim((string) file_get_contents($path));
        $parsed = $raw !== '' ? json_decode($raw) : null;
        if (! $parsed instanceof stdClass) {
            throw new InvalidArgumentException('The DNS payload file must contain a JSON object.');
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** The first running part of an install that did not come up in time after a change, or null when all did. */
    protected function partNotStarted(Kubectl $cluster, string $namespace, string $app, string $instance, int $timeoutSeconds): ?string
    {
        $labels = array_filter([Labels::TOOL => $app, Labels::INSTANCE => $instance], static fn (string $value): bool => $value !== '');

        foreach ($cluster->list('deployment', $namespace, $labels) as $deployment) {
            $name = (string) ($deployment['metadata']['name'] ?? '');
            if ($name === '' || (int) ($deployment['spec']['replicas'] ?? 1) === 0) {
                continue;
            }

            if (! $cluster->rolloutStatus($namespace, $name, $timeoutSeconds)->ok) {
                return $name;
            }
        }

        return null;
    }
}
