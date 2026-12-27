<?php

namespace App\Commands\Workspace;

use App\Enums\AppFramework;
use App\Services\Workspace\WorkspaceSpec;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithGlobalConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsCommandOptions;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\TargetsWorkspaceServer;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Opens a workspace's editor in this terminal and tunnels the app's dev ports to this
 * computer, both through the cluster's own connection, so the workspace never needs
 * a public address. Where there is no terminal to hand over (--json, a pipe) it
 * prints the command that opens the editor and keeps the tunnel up until stopped.
 */
class WorkspaceOpenCommand extends Command
{
    use EmitsJsonOutput, InteractsWithGlobalConfig, LaraKubeOutput, ReadsCommandOptions, RequiresFlagsWhenNonInteractive, TargetsWorkspaceServer;

    protected $signature = 'workspace:open
        {--stack= : The server the workspace is on}
        {--context= : A kube-context instead of a server}
        {--name= : The workspace to open}
        {--app-port=* : A local port for one of the app\'s dev ports, as local:remote (for example 8000:8000). Omit to use the app\'s own port numbers when they are free}
        {--json : Print one JSON line with the app addresses and the editor command, then keep the tunnel open}';

    protected $description = 'Open a workspace: its editor in this terminal, its app on this computer';

    public function handle(): int
    {
        if ($this->flag('json')) {
            $this->enableJsonMode();
        }

        try {
            $name = $this->requireWorkspaceName();
            $server = $this->workspaceServer();
        } catch (InvalidArgumentException $e) {
            return $this->failWith($e->getMessage());
        }

        if ($server === null) {
            return $this->failWith('No server to act on.');
        }

        $kubectl = $this->workspaceKubectl($server['context']);

        $found = $this->findWorkspace($kubectl, $name);

        if ($found === null) {
            return $this->failWith("No workspace named '{$name}' on that server.", reported: true);
        }

        $framework = AppFramework::tryFrom((string) ($found['metadata']['annotations'][\App\Support\Labels::WORKSPACE_FRAMEWORK] ?? '')) ?? AppFramework::LARAVEL;

        $namespace = WorkspaceSpec::namespaceFor($name);

        if (! $kubectl->rolloutStatus($namespace, 'workspace', 60)->ok) {
            return $this->failWith("Workspace '{$name}' is not running. Resume it first.");
        }

        $apps = $this->appForwards($framework);
        $editor = $kubectl->prefix()." -n {$namespace} exec -it deploy/workspace -- ".WorkspaceSpec::EDITOR_COMMAND;
        $tunnel = $kubectl->prefix()." -n {$namespace} port-forward svc/workspace ".implode(' ', array_map(fn (array $app): string => "{$app['local']}:{$app['remote']}", $apps));
        $attach = ! $this->flag('json') && $this->input->isInteractive() && SymfonyProcess::isTtySupported();

        foreach ($apps as $app) {
            $this->laraKubeInfo("{$app['name']}: http://127.0.0.1:{$app['local']}/");
        }
        $this->line("  Start the app in the editor's terminal (Alt+`) with: {$framework->devCommand()}");

        if ($this->flag('json')) {
            $this->jsonOutput(['success' => true, 'name' => $name, 'editorCommand' => $editor, 'devCommand' => $framework->devCommand(), 'apps' => array_map(fn (array $app): array => $app + ['url' => "http://127.0.0.1:{$app['local']}/"], $apps)]);
        }

        if (! $attach) {
            $this->line("  Open the editor from a terminal with: {$editor}");
            $this->line('  Press Ctrl+C to close the tunnel.');
            Process::forever()->run($tunnel);

            return 0;
        }

        $this->line('  The editor opens here. Quit it (Ctrl+Q) to close the workspace and the tunnel.');
        $forwarding = Process::forever()->quietly()->start($tunnel);

        try {
            return Process::forever()->tty()->run($editor)->exitCode() ?? 0;
        } finally {
            $forwarding->stop();
        }
    }

    /**
     * The app's dev ports and where each one appears on this computer: as asked with
     * --app-port, else the same number when it is free, else a free one.
     *
     * @return list<array{name: string, local: int, remote: int}>
     */
    private function appForwards(AppFramework $framework): array
    {
        $asked = [];
        foreach ((array) $this->flag('app-port') as $pair) {
            if (preg_match('/^(\d{2,5}):(\d{2,5})$/', (string) $pair, $m) === 1) {
                $asked[(int) $m[2]] = (int) $m[1];
            }
        }

        $taken = [];
        $apps = [];

        foreach ($framework->devPorts() as $dev) {
            $local = $asked[$dev['port']] ?? $dev['port'];
            while (in_array($local, $taken, true) || ! $this->portIsFree($local)) {
                $local++;
            }

            $taken[] = $local;
            $apps[] = ['name' => $dev['name'], 'local' => $local, 'remote' => $dev['port']];
        }

        return $apps;
    }

    private function portIsFree(int $port): bool
    {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

        if (is_resource($connection)) {
            fclose($connection);

            return false;
        }

        return true;
    }

    private function failWith(string $message, bool $reported = false): int
    {
        if (! $reported) {
            $this->laraKubeError($message);
        }

        if ($this->flag('json')) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        }

        return 1;
    }
}
