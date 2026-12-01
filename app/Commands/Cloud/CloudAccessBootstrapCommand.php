<?php

namespace App\Commands\Cloud;

use App\Facades\State;
use App\Services\Kubectl;
use App\Support\CloudInstallerAccount;
use App\Support\ClusterAppDiscovery;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsCommandOptions;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Bootstraps ADR 0038 access on an existing Kubernetes cluster from an ephemeral admin/bootstrap
 * kubeconfig inside a disposable runner Job: creates the proven read-only `larakube-cloud`
 * ServiceAccount, optionally creates the OpenBao-only `larakube-cloud-installer` ServiceAccount
 * (Tier 3), discovers installed apps, and leaves the bootstrap kubeconfig behind only for the
 * duration of the Job.
 */
class CloudAccessBootstrapCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput, ReadsCommandOptions;

    public const string INSTALLER_IDENTITY = 'larakube-cloud-installer';

    public const string INSTALLER_SECRET = 'larakube-cloud-installer-token';

    public const string INSTALLER_NAMESPACE = 'larakube-access';

    protected $signature = 'cloud:access:bootstrap
        {--kubeconfig= : Ephemeral bootstrap kubeconfig with cluster-admin permissions}
        {--with-installer : Also create the OpenBao-only larakube-cloud-installer ServiceAccount (ADR 0038 Tier 3)}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Create scoped LaraKube Cloud ServiceAccounts and discover apps from an ephemeral kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->flag('json');
        if ($json) {
            $this->enableJsonMode();
        }
        $stdout = State::stdout();

        $result = [
            'success' => false,
            'access' => null,
            'installerAccess' => null,
            'cluster' => null,
            'installed_apps' => [],
            'error' => null,
        ];

        try {
            $kubeconfigPath = trim((string) $this->option('kubeconfig'));
            $context = $this->useKubeconfig($kubeconfigPath);
            $clusterInfo = $this->parseKubeconfigMeta($kubeconfigPath);
            $kubectl = Kubectl::forContext($context);

            $access = $this->runConnect($context);
            $installerAccess = (bool) $this->flag('with-installer')
                ? $this->createInstallerAccount($kubectl, $clusterInfo['server_url'], $clusterInfo['ca_base64'])
                : null;

            $cluster = $this->collectClusterMeta($kubectl, $clusterInfo);
            $installedApps = ClusterAppDiscovery::discover($kubectl);

            $result = [
                'success' => true,
                'access' => $access,
                'installerAccess' => $installerAccess,
                'cluster' => $cluster,
                'installed_apps' => $installedApps,
                'error' => null,
            ];
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo('✅ Scoped LaraKube Cloud access bootstrapped.')
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /** @return array{server_url: string, api_host: string, ca_base64: string} */
    private function parseKubeconfigMeta(string $kubeconfigPath): array
    {
        $raw = (string) file_get_contents($kubeconfigPath);
        $parsed = Yaml::parse($raw);
        if (! is_array($parsed)) {
            throw new InvalidArgumentException('The bootstrap kubeconfig could not be parsed.');
        }

        $clusters = is_array($parsed['clusters'] ?? null) ? $parsed['clusters'] : [];
        $clusterEntry = is_array($clusters[0]['cluster'] ?? null) ? $clusters[0]['cluster'] : [];
        $serverUrl = trim((string) ($clusterEntry['server'] ?? ''));
        $caBase64 = trim((string) ($clusterEntry['certificate-authority-data'] ?? ''));

        if ($caBase64 === '' && is_string($clusterEntry['certificate-authority'] ?? null) && is_file($clusterEntry['certificate-authority'])) {
            $caBase64 = base64_encode((string) file_get_contents($clusterEntry['certificate-authority']));
        }

        $host = (string) parse_url($serverUrl, PHP_URL_HOST);
        if ($serverUrl === '' || $host === '' || base64_decode($caBase64, true) === false || $caBase64 === '') {
            throw new InvalidArgumentException('The bootstrap kubeconfig must contain a valid HTTPS cluster server and certificate authority.');
        }

        return [
            'server_url' => $serverUrl,
            'api_host' => $host,
            'ca_base64' => $caBase64,
        ];
    }

    /** @return array<string, mixed> */
    private function runConnect(string $context): array
    {
        $application = $this->getApplication();
        if ($application === null || ! $application->has('cloud:access:connect')) {
            throw new RuntimeException('cloud:access:connect is not registered.');
        }

        $buffer = new BufferedOutput;
        $stdout = State::stdout();
        try {
            $exit = $application->find('cloud:access:connect')->run(new ArrayInput([
                '--context' => $context,
                '--json' => true,
            ]), $buffer);
        } finally {
            State::setStdout($stdout);
            $jsonMode = (bool) $this->flag('json');
            State::setJsonMode($jsonMode);
            $out = $this->output->getOutput();
            \Termwind\renderUsing($out instanceof ConsoleOutputInterface && $jsonMode ? $out->getErrorOutput() : $out);
        }

        $raw = trim($buffer->fetch());
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $raw) ?: [])));
        $decoded = $lines !== [] ? json_decode((string) end($lines), true) : null;

        if ($exit !== 0 || ! is_array($decoded) || ($decoded['success'] ?? false) !== true || empty($decoded['kubeconfig'])) {
            $err = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? $decoded['error']
                : 'Could not verify read-only LaraKube Cloud access.';

            throw new RuntimeException($err);
        }

        return $decoded;
    }

    /** @return array{kubeconfig: string, subject: string} */
    private function createInstallerAccount(Kubectl $kubectl, string $serverUrl, string $caBase64): array
    {
        $installer = CloudInstallerAccount::create($kubectl, $serverUrl, $caBase64);
        $this->registerSecret($installer['kubeconfig']);

        return $installer;
    }

    /**
     * @param  array{server_url: string, api_host: string, ca_base64: string}  $clusterInfo
     * @return array<string, mixed>
     */
    private function collectClusterMeta(Kubectl $kubectl, array $clusterInfo): array
    {
        $nodesRaw = trim($kubectl->raw(['get', 'nodes', '-o', 'json', '--request-timeout=10s'])->output);
        $nodesDecoded = $nodesRaw !== '' ? json_decode($nodesRaw, true) : null;
        $nodes = is_array($nodesDecoded['items'] ?? null) ? $nodesDecoded['items'] : [];

        $k8sVersion = null;
        $externalIp = null;
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $k8sVersion ??= $node['status']['nodeInfo']['kubeletVersion'] ?? null;
            foreach ((array) ($node['status']['addresses'] ?? []) as $addr) {
                if (is_array($addr) && ($addr['type'] ?? null) === 'ExternalIP' && is_string($addr['address'] ?? null)) {
                    $externalIp ??= $addr['address'];
                }
            }
        }

        $apiHost = $clusterInfo['api_host'];
        $publicIp = filter_var($apiHost, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            ? $apiHost
            : $externalIp;

        return [
            'server_url' => $clusterInfo['server_url'],
            'api_host' => $apiHost,
            'ip' => $publicIp,
            'k8s_version' => is_string($k8sVersion) ? $k8sVersion : null,
            'node_count' => count($nodes),
        ];
    }
}
