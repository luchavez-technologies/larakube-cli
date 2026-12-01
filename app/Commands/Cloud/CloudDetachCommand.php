<?php

namespace App\Commands\Cloud;

use App\Exceptions\MissingFlagException;
use App\Facades\State;
use App\Support\CloudInstallerTrust;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesSshKeys;
use App\Traits\ReadsCommandOptions;
use App\Traits\RequiresFlagsWhenNonInteractive;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Cleanly detaches an existing cluster from LaraKube Cloud by removing both the Kubernetes
 * ServiceAccounts/ClusterRoleBindings and (unless `--skip-ssh`) the k3s OIDC drop-in files.
 * Safe and idempotent to re-run.
 */
class CloudDetachCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput, ManagesSshKeys, ReadsCommandOptions, RequiresFlagsWhenNonInteractive;

    protected $signature = 'cloud:detach
        {--context= : Kube-context of the cluster to detach}
        {--ssh-host= : SSH host or IP for removing k3s OIDC trust (auto-detected if omitted)}
        {--ssh-user= : SSH user (auto-detected if omitted)}
        {--ssh-port= : SSH port (auto-detected or 22)}
        {--ssh-key= : SSH private key path (auto-detected if omitted)}
        {--skip-ssh : Only remove Kubernetes ServiceAccounts/bindings without SSH}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Remove LaraKube Cloud read, installer, and k3s OIDC trust from a cluster';

    public function handle(): int
    {
        $json = (bool) $this->flag('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $result = ['success' => false, 'error' => null];

        try {
            $context = trim($this->flagOrPrompt(
                'context',
                fn (): string => $this->pickContext(),
                'the Kubernetes context to detach',
                '--context=luctech-vps',
            ));

            $application = $this->getApplication();
            if ($application !== null && $application->has('cloud:access:disconnect')) {
                $stdout = State::stdout();
                $exit = $application->find('cloud:access:disconnect')->run(new ArrayInput([
                    '--context' => $context,
                    '--reader' => true,
                    '--installer' => true,
                    '--json' => true,
                ]), new BufferedOutput);
                State::setStdout($stdout);
                State::setJsonMode($json);

                if ($exit !== 0) {
                    throw new RuntimeException('Could not confirm Kubernetes access removal from the cluster.');
                }
            }

            if (! (bool) $this->flag('skip-ssh')) {
                $this->removeOidcTrustOverSsh($context);
            }

            $result = ['success' => true, 'error' => null];
        } catch (MissingFlagException $e) {
            throw $e;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo('✅ LaraKube Cloud trust removed from cluster.')
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    private function pickContext(): string
    {
        $raw = trim(Process::run(['kubectl', 'config', 'get-contexts', '-o', 'name'])->output());
        $contexts = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $raw) ?: [])));

        if ($contexts === []) {
            return text(label: 'Kube-context name', required: true);
        }

        return (string) select(
            label: 'Which Kubernetes context should be detached?',
            options: array_combine($contexts, $contexts),
        );
    }

    private function removeOidcTrustOverSsh(string $context): void
    {
        $serverUrl = trim(Process::run(['kubectl', 'config', 'view', '--minify', '--context', $context, '-o', 'jsonpath={.clusters[0].cluster.server}'])->output());
        $clusterHost = (string) parse_url($serverUrl, PHP_URL_HOST);

        $detected = $this->resolveSshDetails($clusterHost !== '' ? $clusterHost : $context, $context);
        $sshHost = trim((string) ($this->option('ssh-host') ?: ($detected['host'] ?? $clusterHost)));
        $sshUser = trim((string) ($this->option('ssh-user') ?: ($detected['user'] ?? 'root')));
        $sshPort = (int) ($this->option('ssh-port') ?: ($detected['port'] ?? 22));
        $sshKey = trim((string) ($this->option('ssh-key') ?: ($detected['key'] ?? '')));

        if ($sshHost === '') {
            return;
        }

        $sshParts = ['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=10', '-p', (string) $sshPort];
        if ($sshKey !== '') {
            $sshParts[] = '-i';
            $sshParts[] = str_replace('~', home_path(), $sshKey);
        }
        $sshParts[] = "{$sshUser}@{$sshHost}";

        $authFile = CloudInstallerTrust::AUTH_FILE;
        $dropIn = CloudInstallerTrust::DROP_IN;
        $script = <<<BASH
if [ -f {$authFile} ] || [ -f {$dropIn} ]; then
    rm -f {$authFile} {$dropIn}
    if command -v systemctl >/dev/null 2>&1; then
        systemctl restart k3s || systemctl restart k3s-agent || true
    fi
fi
BASH;
        $wrapped = "if [ \"\$(id -u)\" -eq 0 ]; then sh -s; else sudo sh -s; fi <<'LARAKUBE_EOF'\n{$script}\nLARAKUBE_EOF";

        $res = Process::timeout(60)->input($wrapped)->run([...$sshParts, 'sh -s']);
        if (! $res->successful()) {
            throw new RuntimeException('Removed Kubernetes RBAC bindings, but could not clean k3s OIDC drop-in over SSH: '.trim($res->errorOutput() ?: $res->output()));
        }
    }
}
