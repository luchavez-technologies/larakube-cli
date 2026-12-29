<?php

namespace App\Commands\Cloud;

use App\Exceptions\MissingFlagException;
use App\Facades\State;
use App\Services\Kubectl;
use App\Support\CloudInstallerAccount;
use App\Support\CloudInstallerTrust;
use App\Support\ClusterAppDiscovery;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesSshKeys;
use App\Traits\ReadsCommandOptions;
use App\Traits\RequiresFlagsWhenNonInteractive;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use InvalidArgumentException;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Attaches an existing cluster (such as a k3s VPS) to LaraKube Cloud using a short-lived
 * single-use enrollment token: provisions a strictly read-only `larakube-cloud` ServiceAccount,
 * configures k3s OIDC installer trust over SSH (unless `--read-only`), discovers installed apps,
 * and sends only the read-only kubeconfig back to Cloud.
 */
class CloudAttachCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput, ManagesSshKeys, ReadsCommandOptions, RequiresFlagsWhenNonInteractive;

    protected $signature = 'cloud:attach
        {--token= : One-time enrollment token from LaraKube Cloud (or set LARAKUBE_ATTACH_TOKEN)}
        {--cloud-url=https://cloud.larakube.app : LaraKube Cloud base URL}
        {--context= : Kube-context of the existing cluster}
        {--ssh-host= : SSH host or IP for k3s OIDC setup (auto-detected if omitted)}
        {--ssh-user= : SSH user for k3s OIDC setup (auto-detected if omitted)}
        {--ssh-port= : SSH port (auto-detected or 22)}
        {--ssh-key= : SSH private key path (auto-detected if omitted)}
        {--on-this-machine : Run on the server itself (as root): set up install access directly instead of over SSH}
        {--read-only : Connect read-only observability only (skip k3s OIDC installer trust)}
        {--force : Take install access over from the other LaraKube Cloud server this cluster already trusts, without asking}
        {--insecure : Skip TLS certificate verification (local *.test Cloud URLs only)}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Attach an existing cluster to LaraKube Cloud without uploading admin credentials';

    public function handle(): int
    {
        $json = (bool) $this->flag('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $result = ['success' => false, 'server_id' => null, 'name' => null, 'installer_configured' => false, 'error' => null];

        try {
            $cloudUrl = $this->validatedCloudUrl((string) $this->option('cloud-url'));
            $insecure = $this->canUseInsecureTls($cloudUrl, (bool) $this->flag('insecure'));

            // LARAKUBE_ATTACH_TOKEN keeps the code out of process lists and run logs (LaraKube Desktop passes it this way).
            $token = trim((string) getenv('LARAKUBE_ATTACH_TOKEN')) ?: trim($this->flagOrPrompt(
                'token',
                fn (): string => text(label: 'One-time enrollment token from LaraKube Cloud', required: true),
                'the one-time enrollment token from LaraKube Cloud',
                '--token=lkc_attach_...',
            ));

            $context = trim($this->flagOrPrompt(
                'context',
                fn (): string => $this->pickContext(),
                'the Kubernetes context to attach',
                '--context=luctech-vps',
            ));

            $clusterUrl = $this->clusterServerUrl($context);
            $clusterHost = (string) parse_url($clusterUrl, PHP_URL_HOST);
            $kubectl = Kubectl::forContext($context);

            $this->laraKubeStep("Checking cluster reachability ({$clusterHost})...");
            if (! $kubectl->raw(['get', '--raw=/readyz', '--request-timeout=10s'])->ok) {
                throw new RuntimeException("Cluster context '{$context}' ({$clusterUrl}) is not reachable from this machine.");
            }

            $this->laraKubeStep('Exchanging enrollment token with LaraKube Cloud...');
            $exchange = $this->exchange($cloudUrl, $token, $insecure);

            $this->laraKubeStep('Creating read-only ServiceAccount (larakube-cloud)...');
            $readAccess = $this->connectReadOnly($context);

            $installerConfigured = false;
            $installerKubeconfig = null;
            $installerSpec = is_array($exchange['installer'] ?? null) ? $exchange['installer'] : null;
            $readOnly = (bool) $this->flag('read-only') || (bool) ($exchange['read_only'] ?? false);

            if (! $readOnly && $installerSpec !== null) {
                $this->laraKubeStep('Configuring LaraKube Cloud install access...');
                $trust = new CloudInstallerTrust(
                    (string) ($installerSpec['issuer'] ?? ''),
                    (string) ($installerSpec['audience'] ?? ''),
                    (string) ($installerSpec['subject'] ?? ''),
                );

                $mode = $this->configureOidcTrust($kubectl, $context, $clusterHost, $trust);
                if ($mode === 'oidc') {
                    $installerConfigured = true;
                } else {
                    $this->laraKubeWarn('Existing k3s --oidc-* flags detected (e.g. Headlamp/Zitadel SSO) — keeping k3s untouched and falling back to a scoped larakube-cloud-installer ServiceAccount.');
                    $caBase64 = $this->extractCaBase64((string) $readAccess['kubeconfig'], $context);
                    $sa = CloudInstallerAccount::create($kubectl, $clusterUrl, $caBase64);
                    $installerKubeconfig = $sa['kubeconfig'];
                    $this->registerSecret($installerKubeconfig);
                }
            }

            $this->laraKubeStep('Discovering installed apps...');
            $meta = $this->collectClusterMeta($kubectl, $clusterHost);
            $installedApps = ClusterAppDiscovery::discover($kubectl);

            $this->laraKubeStep('Submitting verified cluster access to LaraKube Cloud...');
            $payload = [
                'kubeconfig' => (string) $readAccess['kubeconfig'],
                'api_host' => $clusterHost,
                'ip' => $meta['ip'],
                'k8s_version' => $meta['k8s_version'],
                'node_count' => $meta['node_count'],
                'installer_configured' => $installerConfigured,
                'installed_apps' => $installedApps,
            ];
            if (is_string($installerKubeconfig) && $installerKubeconfig !== '') {
                $payload['installer_kubeconfig'] = $installerKubeconfig;
            }

            $complete = $this->submitAttach($cloudUrl, $token, $insecure, $payload);

            $result = [
                'success' => true,
                'server_id' => $exchange['server_id'] ?? null,
                'name' => $exchange['name'] ?? null,
                'installer_configured' => $installerConfigured,
                'installer_driver' => $installerConfigured ? 'oidc' : ($installerKubeconfig !== null ? 'service_account' : null),
                'installed_apps' => $installedApps,
                'server_url' => $complete['server_url'] ?? null,
                'error' => null,
            ];
        } catch (MissingFlagException $e) {
            throw $e;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($result['success']) {
            $this->laraKubeInfo("✅ Attached '{$result['name']}' to LaraKube Cloud.");
            if (is_string($result['server_url'] ?? null) && $result['server_url'] !== '') {
                $this->laraKubeLine("   Open in Cloud: {$result['server_url']}");
            }
        } else {
            $this->laraKubeError((string) $result['error']);
        }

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
            label: 'Which Kubernetes context should LaraKube Cloud connect to?',
            options: array_combine($contexts, $contexts),
        );
    }

    private function validatedCloudUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme === 'https' && $host !== '') {
            return $url;
        }

        if ($scheme === 'http' && (str_ends_with($host, '.test') || in_array($host, ['localhost', '127.0.0.1'], true))) {
            return $url;
        }

        throw new InvalidArgumentException('--cloud-url must use https:// (http:// is allowed only for local dev URLs).');
    }

    private function canUseInsecureTls(string $cloudUrl, bool $requested): bool
    {
        if (! $requested) {
            return false;
        }

        $host = strtolower((string) parse_url($cloudUrl, PHP_URL_HOST));
        if (! str_ends_with($host, '.test') && ! in_array($host, ['localhost', '127.0.0.1'], true)) {
            throw new InvalidArgumentException('--insecure may only be used with local dev Cloud URLs (*.test or localhost).');
        }

        return true;
    }

    private function httpClient(string $token, bool $insecure): PendingRequest
    {
        $client = Http::withToken($token)->acceptJson()->asJson()->timeout(30);

        return $insecure ? $client->withoutVerifying() : $client;
    }

    /** @return array<string, mixed> */
    private function exchange(string $cloudUrl, string $token, bool $insecure): array
    {
        $response = $this->httpClient($token, $insecure)->post("{$cloudUrl}/api/v1/servers/attach/exchange");
        if (! $response->successful()) {
            $message = (string) ($response->json('message') ?: $response->body() ?: "HTTP {$response->status()}");
            throw new RuntimeException("Could not validate enrollment token with LaraKube Cloud: {$message}");
        }

        $data = $response->json();
        if (! is_array($data) || empty($data['server_id'])) {
            throw new RuntimeException('LaraKube Cloud returned an invalid enrollment payload.');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function submitAttach(string $cloudUrl, string $token, bool $insecure, array $payload): array
    {
        $response = $this->httpClient($token, $insecure)->post("{$cloudUrl}/api/v1/servers/attach/complete", $payload);
        if (! $response->successful()) {
            $message = (string) ($response->json('message') ?: $response->body() ?: "HTTP {$response->status()}");
            throw new RuntimeException("LaraKube Cloud rejected cluster registration: {$message}");
        }

        return is_array($response->json()) ? $response->json() : [];
    }

    private function clusterServerUrl(string $context): string
    {
        $res = Process::run(['kubectl', 'config', 'view', '--minify', '--context', $context, '-o', 'jsonpath={.clusters[0].cluster.server}']);
        $url = trim($res->output());
        if (! $res->successful() || $url === '') {
            throw new RuntimeException("Could not read cluster server URL for context '{$context}'.");
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            throw new RuntimeException("Invalid Kubernetes API server URL for context '{$context}'.");
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new RuntimeException("Cluster API endpoint '{$host}' is private or loopback and cannot be reached by LaraKube Cloud.");
        }

        return $url;
    }

    /** @return array<string, mixed> */
    private function connectReadOnly(string $context): array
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
                : 'Could not verify read-only access on the cluster.';

            throw new RuntimeException($err);
        }

        return $decoded;
    }

    /**
     * @return 'oidc'|'service_account'
     */
    private function configureOidcTrust(Kubectl $kubectl, string $context, string $clusterHost, CloudInstallerTrust $trust): string
    {
        $local = (bool) $this->flag('on-this-machine');
        $detected = $local ? [] : $this->resolveSshDetails($clusterHost, $context);
        $sshHost = trim((string) ($this->option('ssh-host') ?: ($detected['host'] ?? $clusterHost)));
        $sshUser = trim((string) ($this->option('ssh-user') ?: ($detected['user'] ?? 'larakube')));
        $sshPort = (int) ($this->option('ssh-port') ?: ($detected['port'] ?? 22));
        $sshKey = trim((string) ($this->option('ssh-key') ?: ($detected['key'] ?? '')));

        if ($sshHost === '' && ! $local) {
            throw new RuntimeException('Could not determine SSH host for k3s OIDC trust; pass --ssh-host or --read-only.');
        }

        $sshParts = ['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=10', '-p', (string) $sshPort];
        if ($sshKey !== '') {
            $sshParts[] = '-i';
            $sshParts[] = str_replace('~', home_path(), $sshKey);
        }
        $sshParts[] = "{$sshUser}@{$sshHost}";
        $shell = $local ? ['sh', '-s'] : [...$sshParts, 'sh -s'];

        $dropInPath = CloudInstallerTrust::DROP_IN;
        $authFilePath = CloudInstallerTrust::AUTH_FILE;
        $nodeScript = $trust->nodeScript();

        // A cluster trusts one audience. Writing a second one takes install access away from the first.
        $audience = $trust->audience;
        $replace = $this->option('force') ? '1' : '0';

        $remoteScript = <<<BASH
set -e
if [ "{$replace}" != "1" ] && [ -f "{$authFilePath}" ] && ! grep -qF -- "- {$audience}" "{$authFilePath}" 2>/dev/null; then
    echo "LARAKUBE_TRUST_HELD"
    exit 0
fi
oidc_found=0
if [ -f /etc/rancher/k3s/config.yaml ] && grep -qE 'oidc-issuer-url|oidc-client-id' /etc/rancher/k3s/config.yaml 2>/dev/null; then
    oidc_found=1
fi
for f in /etc/rancher/k3s/config.yaml.d/*.yaml; do
    [ -e "\$f" ] || continue
    [ "\$f" = "{$dropInPath}" ] && continue
    if grep -qE 'oidc-issuer-url|oidc-client-id' "\$f" 2>/dev/null; then
        oidc_found=1
        break
    fi
done
if [ "\$oidc_found" -eq 1 ]; then
    echo "LARAKUBE_OIDC_CONFLICT"
    exit 0
fi
{$nodeScript}
if command -v systemctl >/dev/null 2>&1; then
    systemctl restart k3s || systemctl restart k3s-agent || true
fi
BASH;
        $wrappedRemote = "if [ \"\$(id -u)\" -eq 0 ]; then sh -s; else sudo sh -s; fi <<'LARAKUBE_EOF'\n{$remoteScript}\nLARAKUBE_EOF";

        $sshResult = Process::timeout(90)->input($wrappedRemote)->run($shell);
        if (! $sshResult->successful()) {
            throw new RuntimeException('Could not install k3s OIDC trust over SSH: '.trim($sshResult->errorOutput() ?: $sshResult->output()));
        }

        if (str_contains($sshResult->output(), 'LARAKUBE_TRUST_HELD')) {
            throw new RuntimeException('This cluster already gives install access to another server listed in LaraKube Cloud. Attaching it here takes that access away, and installs, updates and restarts from there stop working. Detach it there first, or run this again with --force to take it over.');
        }

        if (str_contains($sshResult->output(), 'LARAKUBE_OIDC_CONFLICT')) {
            return 'service_account';
        }

        $ready = false;
        for ($i = 0; $i < 25; $i++) {
            if ($kubectl->raw(['get', '--raw=/readyz', '--request-timeout=5s'])->ok) {
                $ready = true;
                break;
            }
            Sleep::sleep(2);
        }

        if (! $ready) {
            $rollbackScript = <<<BASH
rm -f {$dropInPath} {$authFilePath}
if command -v systemctl >/dev/null 2>&1; then
    systemctl restart k3s || systemctl restart k3s-agent || true
fi
BASH;
            $wrappedRollback = "if [ \"\$(id -u)\" -eq 0 ]; then sh -s; else sudo sh -s; fi <<'LARAKUBE_EOF'\n{$rollbackScript}\nLARAKUBE_EOF";
            Process::timeout(90)->input($wrappedRollback)->run($shell);

            throw new RuntimeException('k3s did not become ready after reloading OIDC authentication config (rolled back OIDC files automatically).');
        }

        if (! $kubectl->apply(CloudInstallerTrust::bindingManifest())->ok) {
            throw new RuntimeException('Could not apply LaraKube Cloud installer ClusterRoleBinding.');
        }

        return 'oidc';
    }

    private function extractCaBase64(string $readKubeconfigYaml, string $context): string
    {
        try {
            $parsed = Yaml::parse($readKubeconfigYaml);
            if (is_array($parsed)) {
                $ca = trim((string) ($parsed['clusters'][0]['cluster']['certificate-authority-data'] ?? ''));
                if ($ca !== '' && base64_decode($ca, true) !== false) {
                    return $ca;
                }
            }
        } catch (Throwable) {
            // Fall through to kubectl context inspection.
        }

        $ca = trim(Process::run(['kubectl', 'config', 'view', '--raw', '--minify', '--context', $context, '-o', 'jsonpath={.clusters[0].cluster.certificate-authority-data}'])->output());
        if ($ca === '' || base64_decode($ca, true) === false) {
            throw new RuntimeException('Could not read cluster certificate authority data to create the installer ServiceAccount.');
        }

        return $ca;
    }

    /** @return array{ip: string|null, k8s_version: string|null, node_count: int} */
    private function collectClusterMeta(Kubectl $kubectl, string $clusterHost): array
    {
        $raw = trim($kubectl->raw(['get', 'nodes', '-o', 'json', '--request-timeout=10s'])->output);
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        $nodes = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];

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

        $ip = filter_var($clusterHost, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            ? $clusterHost
            : $externalIp;

        return [
            'ip' => $ip,
            'k8s_version' => is_string($k8sVersion) ? $k8sVersion : null,
            'node_count' => count($nodes),
        ];
    }
}
