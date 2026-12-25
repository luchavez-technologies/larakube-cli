<?php

namespace App\Commands\Cloud;

use App\Http\Integrations\CloudTerminal\CloudTerminalConnector;
use App\Http\Integrations\CloudTerminal\Requests\JoinChannelRequest;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\Terminal\BrowserChannel;
use App\Services\Terminal\ClusterCredentials;
use App\Services\Terminal\PodShell;
use App\Services\Terminal\TerminalBridge;
use App\Services\ToolRegistry;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use App\Traits\PicksAppPart;
use App\Traits\RunsKubectlSteps;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Carries a terminal for LaraKube Cloud: a shell in a running pod of one part of an installed app on
 * one side, the person's browser on the other, joined through LaraKube Cloud's live-updates server.
 * Nothing typed or printed is written to the Job's log or kept anywhere.
 */
class CloudAppsTerminalCommand extends Command
{
    use EmitsJsonOutput, FindsAppDeployments, InstallsForLaraKubeCloud, LaraKubeOutput, PicksAppPart, RunsKubectlSteps;

    /** Why a session ended, and whether that counts as having worked. */
    private const ENDINGS = [
        'exit' => true, 'closed' => true, 'idle' => true, 'limit' => true, 'unattended' => true, 'disconnected' => true,
        'no_shell' => false, 'error' => false,
    ];

    protected $signature = 'cloud:apps:terminal
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--part=web : Where the shell opens: web, worker or scheduler}
        {--session-file= : A JSON file from LaraKube Cloud naming the channel to join and how long the session may last}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Carry a terminal between an installed app and LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'host' => null, 'part' => null, 'reason' => null, 'seconds' => 0, 'error' => null];
        $browser = null;

        try {
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $result['host'] = $domain;
            $session = $this->session();
            $wanted = trim((string) $this->option('part')) ?: 'web';
            if (! in_array($wanted, self::PARTS, true)) {
                throw new InvalidArgumentException('--part is one of: '.implode(', ', self::PARTS).'.');
            }

            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

            // The browser is told first, so anything that goes wrong after this reaches the person.
            $browser = BrowserChannel::join(
                $session['ws_url'],
                $session['app_key'],
                $session['channel'],
                fn (string $socketId): string => $this->channelAuth($session, $socketId),
            );

            $cluster = Kubectl::forContext($this->useKubeconfig((string) $this->option('kubeconfig')));
            $row = $this->pickPausableToolRow(ToolRegistry::on($cluster), $domain);
            if ($row === null) {
                throw new RuntimeException("No app is registered at {$domain}.");
            }

            ['namespace' => $namespace, 'deployments' => $deployments] = $this->resolveToolTarget($cluster, $row, $guest, stopping: false);
            $part = $this->runningPart($cluster, $namespace, $deployments, $wanted);
            $result['part'] = $part;
            [$pod, $container] = $this->runningPod($cluster, $namespace, $part);

            $shell = PodShell::open(ClusterCredentials::from($cluster), $namespace, $pod, $container);
            $ended = (new TerminalBridge($session['idle_seconds'], $session['max_seconds']))->run($browser, $shell);

            $result['reason'] = $ended['reason'];
            $result['seconds'] = $ended['seconds'];
            $result['success'] = self::ENDINGS[$ended['reason']] ?? false;
            $result['error'] = match (true) {
                $result['success'] => null,
                $ended['reason'] === 'no_shell' => 'This app\'s image has no shell, so a terminal can\'t open in it.',
                default => $ended['message'] !== '' ? $ended['message'] : 'The terminal ended unexpectedly.',
            };
        } catch (Throwable $e) {
            $result['reason'] = 'error';
            $result['error'] = $e->getMessage();
            if ($browser?->isOpen()) {
                try {
                    $browser->send('end', ['reason' => 'error', 'message' => $e->getMessage()]);
                } catch (Throwable) {
                    // The browser left; the result still says what happened.
                }
                $browser->close();
            }
        }

        $result['success']
            ? $this->laraKubeInfo("✅ The terminal closed ({$result['reason']}).")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /**
     * @return array{ws_url: string, app_key: string, channel: string, auth_url: string, auth_token: string, idle_seconds: int, max_seconds: int}
     */
    private function session(): array
    {
        $path = trim((string) $this->option('session-file'));
        $payload = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $payload = is_array($payload) ? $payload : [];

        foreach (['ws_url', 'app_key', 'channel', 'auth_url', 'auth_token'] as $key) {
            if (! is_string($payload[$key] ?? null) || $payload[$key] === '') {
                throw new InvalidArgumentException("The session file is missing {$key}.");
            }
        }

        return [
            'ws_url' => $payload['ws_url'],
            'app_key' => $payload['app_key'],
            'channel' => $payload['channel'],
            'auth_url' => $payload['auth_url'],
            'auth_token' => $payload['auth_token'],
            'idle_seconds' => max(60, min(3600, (int) ($payload['idle_seconds'] ?? 600))),
            'max_seconds' => max(60, min(3600, (int) ($payload['max_seconds'] ?? 1800))),
        ];
    }

    /** @param  array{auth_url: string, auth_token: string}  $session */
    private function channelAuth(array $session, string $socketId): string
    {
        $response = (new CloudTerminalConnector($session['auth_url']))->send(new JoinChannelRequest($session['auth_token'], $socketId));
        $auth = $response->successful() ? $response->json('auth') : null;
        if (! is_string($auth) || $auth === '') {
            throw new RuntimeException('LaraKube Cloud did not let this terminal join its session.');
        }

        return $auth;
    }

    /**
     * A running pod of the Deployment, and its first container.
     *
     * @return array{0: string, 1: string}
     */
    private function runningPod(Kubectl $cluster, string $namespace, string $deployment): array
    {
        $spec = $cluster->raw(['get', "deployment/{$deployment}", '-n', $namespace, '-o', 'json'])->json() ?? [];
        $labels = (array) ($spec['spec']['selector']['matchLabels'] ?? []);
        $container = (string) ($spec['spec']['template']['spec']['containers'][0]['name'] ?? '');
        if ($labels === [] || $container === '') {
            throw new RuntimeException('The app\'s pods could not be found.');
        }

        foreach ($cluster->list('pods', $namespace, $labels) as $pod) {
            $ready = collect((array) ($pod['status']['containerStatuses'] ?? []))->firstWhere('name', $container)['ready'] ?? false;
            if (($pod['status']['phase'] ?? '') === 'Running' && $ready === true && ! isset($pod['metadata']['deletionTimestamp'])) {
                return [(string) $pod['metadata']['name'], $container];
            }
        }

        throw new RuntimeException('The app is starting or restarting, so no terminal can open yet. Try again in a minute.');
    }
}
