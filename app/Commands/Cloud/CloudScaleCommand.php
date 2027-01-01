<?php

namespace App\Commands\Cloud;

use App\Data\ConfigData;
use App\Data\StackData;
use App\Enums\CloudProvider;
use App\Facades\State;
use App\Services\Kubectl;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithAws;
use App\Traits\InteractsWithEnvironments;
use App\Traits\InteractsWithGcp;
use App\Traits\InteractsWithHetzner;
use App\Traits\InteractsWithOpenTofu;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesSshKeys;
use App\Traits\ProvisionsK3sNode;
use App\Traits\ReadsCommandOptions;
use App\Traits\ResolvesEnvironmentContext;
use Illuminate\Support\Sleep;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

class CloudScaleCommand extends Command
{
    use EmitsJsonOutput, InteractsWithAws, InteractsWithEnvironments, InteractsWithGcp, InteractsWithHetzner, InteractsWithOpenTofu, InteractsWithProjectConfig, LaraKubeOutput, ManagesSshKeys, ProvisionsK3sNode, ReadsCommandOptions, ResolvesEnvironmentContext;

    /** The server's address in every GCP stack's OpenTofu files. */
    private const string GCP_SERVER = 'google_compute_instance.larakube';

    protected $signature = 'cloud:scale
        {environment? : Environment bound to a stack (e.g. prod) or direct stack name}
        {--size=            : Target server size slug (e.g. s-4vcpu-8gb, e2-medium, t3.medium)}
        {--storage=         : Scale CSI Block Storage size (e.g. 100Gi, 500Gi)}
        {--disk             : Permanently expand the disk along with CPU and RAM}
        {--no-disk          : Resize CPU and RAM only (reversible, default)}
        {--do-token=        : DigitalOcean API token for this run}
        {--hetzner-token=   : Hetzner Cloud API token}
        {--provider=        : Provider of a stack resized from remote state (gcp)}
        {--gcp-project=     : Google Cloud project ID}
        {--gcp-account=     : Google Cloud account email}
        {--gcp-credentials= : Path to GCP Service Account JSON key or raw JSON}
        {--aws-profile=     : AWS CLI profile name}
        {--aws-region=      : AWS region}
        {--aws-access-key-id= : AWS Access Key ID}
        {--aws-secret-access-key= : AWS Secret Access Key}
        {--force            : Skip confirmation prompt}
        {--json             : Emit machine-readable JSON result}';

    protected $description = 'Scale an existing VPS stack (CPU, RAM, and optional disk size) via OpenTofu';

    private array $result = [];

    public function handle(): int
    {
        if ($this->flag('json') || $this->isAiAgent()) {
            $this->enableJsonMode();
        }

        $exit = getenv('LARAKUBE_TOFU_STATE_ID') ? $this->scaleFromState() : $this->scale();

        if (State::isJsonMode()) {
            $this->jsonOutput($exit === 0
                ? array_merge(['success' => true, 'stackName' => null, 'size' => null, 'resizeDisk' => false], $this->result, ['error' => null])
                : ['success' => false, 'stackName' => $this->result['stackName'] ?? null, 'error' => State::lastError() ?? 'Scaling did not complete.']);
        }

        return $exit;
    }

    protected function ensureDoToken(): bool
    {
        $flag = $this->option('do-token');
        if ($flag) {
            State::setTransientDoToken((string) $flag);

            return true;
        }

        $envToken = getenv('DIGITALOCEAN_TOKEN') ?: getenv('DO_TOKEN');
        if ($envToken) {
            State::setTransientDoToken((string) $envToken);

            return true;
        }

        if ($this->getDoToken()) {
            return true;
        }

        if ($this->flag('no-interaction')) {
            $this->laraKubeError('DigitalOcean token missing — pass --do-token= or set DIGITALOCEAN_TOKEN in environment.');

            return false;
        }

        $token = text(
            label: 'Enter your DigitalOcean Personal Access Token',
            placeholder: 'dop_v1_...',
            required: true,
        );

        $this->setDoToken($token);

        return true;
    }

    /** Ensure we have valid API credentials for the stack provider. */
    protected function ensureProviderToken(string $provider): bool
    {
        return match ($provider) {
            'hetzner' => $this->ensureHetznerToken(),
            'gcp' => $this->ensureGcpCredentials(),
            'aws' => $this->ensureAwsCredentials(),
            default => $this->ensureDoToken(),
        };
    }

    protected function resolveSize(string $provider = 'do'): ?string
    {
        $size = $this->flag('size');
        if ($size) {
            return $size;
        }

        $cloud = CloudProvider::tryFrom($provider) ?? CloudProvider::DO;
        $defaultSize = $cloud->defaultVpsSize();

        if ($this->flag('no-interaction')) {
            $this->laraKubeError("No size specified — pass --size=<slug> (e.g. --size={$defaultSize}) when running non-interactively.");

            return null;
        }

        return select(
            label: 'Select new server size',
            options: $cloud->vpsSizes(),
            default: $defaultSize,
            hint: 'Need a custom size? Pass --size=<slug>.',
        );
    }

    /** The server is back when its Kubernetes API takes connections again. */
    protected function waitForApiServer(string $ip): bool
    {
        for ($attempt = 1; $attempt <= 60; $attempt++) {
            $socket = @fsockopen($ip, 6443, $code, $error, 5);
            if ($socket !== false) {
                fclose($socket);

                return true;
            }
            Sleep::for(5)->seconds();
        }

        return false;
    }

    /**
     * Resize from remote state alone, for a fresh job container with no local registry or main.tf.
     * The server's definition is written again from what state recorded, and the plan is read before
     * it is applied: anything beyond the machine type is refused, so a resize never rebuilds a server.
     */
    private function scaleFromState(): int
    {
        $name = (string) $this->argument('environment');
        $size = (string) $this->option('size');
        $credentials = (string) $this->option('gcp-credentials');
        $signedIn = trim((string) getenv('GOOGLE_OAUTH_ACCESS_TOKEN')) !== '' || ($credentials !== '' && is_file($credentials));

        $missing = match (true) {
            preg_match('/^[a-z0-9][a-z0-9-]*$/', $name) !== 1 => 'a valid stack name',
            preg_match('/^[a-z0-9]+(-[a-z0-9]+)+$/', $size) !== 1 => 'a machine type in --size',
            $this->option('provider') !== 'gcp' => '--provider=gcp',
            ! $this->option('force') => '--force',
            ! $this->option('gcp-project') => '--gcp-project',
            ! $signedIn => '--gcp-credentials pointing at a key file (or GOOGLE_OAUTH_ACCESS_TOKEN)',
            ! getenv('LARAKUBE_TOFU_STATE_BUCKET') || ! getenv('LARAKUBE_TOFU_STATE_ENDPOINT') => 'LARAKUBE_TOFU_STATE_BUCKET and LARAKUBE_TOFU_STATE_ENDPOINT',
            ! getenv('LARAKUBE_TOFU_PASSPHRASE') => 'LARAKUBE_TOFU_PASSPHRASE',
            default => null,
        };

        if ($missing !== null) {
            return $this->resizeFailed("Resizing from remote state needs {$missing}.");
        }

        $bin = $this->resolveTofuBinary();
        if ($bin === null || ! $bin['isOpenTofu']) {
            return $this->resizeFailed('Resizing from remote state needs OpenTofu, because the state is encrypted.');
        }

        State::setTransientGcpProject((string) $this->option('gcp-project'));
        State::setTransientGcpCredentials($credentials !== '' ? $credentials : null);

        // The provider alone reads the state; the server's own values then fill in the full definition.
        $this->writeTofuFiles($name, ['main.tf' => view('tofu.gcp.destroy-from-state')->render()]);
        if (! $this->tofuInit($bin, $name)) {
            return $this->resizeFailed('tofu init failed, so nothing was changed.');
        }

        $recorded = $this->recordedServer($bin, $name);
        if ($recorded === null) {
            return $this->resizeFailed("The remote state holds no server named '{$name}', so nothing was changed.");
        }

        $zone = (string) ($recorded['zone'] ?? '');
        $this->writeTofuFiles($name, ['main.tf' => view('tofu.gcp.vps', [
            'dropletName' => $name,
            'region' => (string) preg_replace('/-[a-z]$/', '', $zone),
            'zone' => $zone,
            'size' => $size,
            'sshPubKey' => '',
            'sshSources' => '"0.0.0.0/0"',
            'sizeOnly' => true,
        ])->render()]);

        $plan = $this->runTofu($bin, $name, 'plan', ['-input=false', '-no-color', '-target='.self::GCP_SERVER, '-out=resize.tfplan'], [], capture: true);
        if ($plan['code'] !== 0) {
            return $this->resizeFailed('OpenTofu could not plan the resize, so nothing was changed. '.$this->firstTofuError($plan['error'] ?? ''));
        }

        $changes = $this->plannedChanges($bin, $name);
        if ($changes === null || array_diff($changes, ['machine_type']) !== []) {
            return $this->resizeFailed('OpenTofu would change more than the size'.($changes === null ? '' : ' ('.implode(', ', array_diff($changes, ['machine_type'])).')').', so nothing was changed.');
        }

        $ip = $recorded['network_interface'][0]['access_config'][0]['nat_ip'] ?? null;

        if ($changes !== []) {
            $this->laraKubeInfo("Resizing '{$name}' from {$recorded['machine_type']} to {$size}. It is off for a few minutes.");

            if ($this->runTofu($bin, $name, 'apply', ['-input=false', '-no-color', 'resize.tfplan'])['code'] !== 0) {
                return $this->resizeFailed('OpenTofu could not finish the resize. The server may be stopped: check it in Google Cloud, or try again.');
            }

            if (is_string($ip) && ! $this->waitForApiServer($ip)) {
                return $this->resizeFailed("'{$name}' is now {$size}, but it has not answered yet. Give it a few minutes.");
            }
        }

        $this->result = ['stackName' => $name, 'size' => $size, 'resizeDisk' => false, 'previousSize' => $recorded['machine_type'] ?? null];
        $this->laraKubeInfo("✅ '{$name}' is {$size}.");

        return 0;
    }

    private function resizeFailed(string $message): int
    {
        $this->laraKubeError($message);
        State::setLastError($message);

        return 1;
    }

    /** @return array<string, mixed>|null the server as state last saw it */
    private function recordedServer(array $bin, string $name): ?array
    {
        $shown = $this->runTofu($bin, $name, 'show', ['-json'], [], capture: true);
        $state = $shown['code'] === 0 ? json_decode($shown['output'], true) : null;

        foreach ((array) ($state['values']['root_module']['resources'] ?? []) as $resource) {
            if (($resource['address'] ?? null) === self::GCP_SERVER && ($resource['values']['name'] ?? null) === $name) {
                return $resource['values'];
            }
        }

        return null;
    }

    /**
     * What the plan changes on the server. Null when it touches anything else, or does more than
     * update the server in place.
     *
     * @return list<string>|null
     */
    private function plannedChanges(array $bin, string $name): ?array
    {
        $shown = $this->runTofu($bin, $name, 'show', ['-json', 'resize.tfplan'], [], capture: true);
        $plan = $shown['code'] === 0 ? json_decode($shown['output'], true) : null;
        if (! is_array($plan) || ! is_array($plan['planned_values'] ?? null)) {
            return null;
        }

        $changed = [];
        foreach ((array) ($plan['resource_changes'] ?? []) as $resource) {
            $actions = $resource['change']['actions'] ?? [];
            if (in_array($actions, [['no-op'], ['read']], true)) {
                continue;
            }
            if (($resource['address'] ?? null) !== self::GCP_SERVER || $actions !== ['update']) {
                return null;
            }

            $before = (array) ($resource['change']['before'] ?? []);
            foreach ((array) ($resource['change']['after'] ?? []) as $key => $value) {
                if (($before[$key] ?? null) !== $value) {
                    $changed[] = (string) $key;
                }
            }
        }

        return $changed;
    }

    private function firstTofuError(string $output): string
    {
        return preg_match('/Error: (.+)/', $output, $found) === 1 ? trim($found[1]) : '';
    }

    private function scale(): int
    {
        $bin = $this->ensureTofu();
        if (! $bin) {
            return 1;
        }

        $stack = $this->resolveTargetStack();
        if (! $stack) {
            return 1;
        }

        $provider = $stack->provider ?? 'do';

        if ($provider === 'do' && ! $this->flag('do-token') && $stack->account) {
            $acc = collect($this->getGlobalConfig()->getCloudAccounts('do'))->firstWhere('id', $stack->account);
            if ($acc) {
                State::setTransientDoToken($acc['token']);
            }
        }

        if ($provider === 'hetzner' && ! $this->flag('hetzner-token') && $stack->account) {
            $acc = collect($this->getGlobalConfig()->getCloudAccounts('hetzner'))->firstWhere('id', $stack->account);
            if ($acc) {
                State::setTransientHetznerToken($acc['token']);
            }
        }

        if ($provider === 'aws' && ! $this->flag('aws-profile') && $stack->account) {
            State::setTransientAwsProfile($stack->account);
        }

        if ($provider === 'gcp') {
            if (! $this->flag('gcp-account') && $stack->account) {
                State::setTransientGcpAccount($stack->account);
            }
            if (! $this->flag('gcp-project') && $stack->projectId) {
                State::setTransientGcpProject($stack->projectId);
            }
        }

        if ($stack->kind !== 'vps') {
            $this->laraKubeError("Only 'vps' stacks can be scaled via cloud:scale currently. Stack '{$stack->name}' is a '{$stack->kind}' stack.");

            return 1;
        }

        $workdir = $this->tofuWorkdir($stack->name);
        $mainTf = $workdir.'/main.tf';
        if (! file_exists($mainTf)) {
            $this->laraKubeError("OpenTofu manifest main.tf not found for stack '{$stack->name}' at {$workdir}.");

            return 1;
        }

        if (! $this->ensureProviderToken($provider)) {
            return 1;
        }

        $newSize = $this->resolveSize($provider);
        if (! $newSize) {
            return 1;
        }

        $resizeDisk = $this->resolveDiskOption();
        $storageArg = $this->option('storage');

        if (! $this->flag('force') && ! $this->flag('no-interaction')) {
            $diskNotice = $resizeDisk
                ? '<fg=yellow>WARNING: Disk expansion is PERMANENT and cannot be reversed!</>'
                : '<fg=gray>CPU & RAM resize only (reversible).</>';

            $this->line("Scaling stack <fg=cyan>{$stack->name}</> to <fg=blue>{$newSize}</>.");
            $this->line("Disk Expansion: {$diskNotice}");
            if ($storageArg) {
                $this->line("Block Storage: <fg=cyan>{$storageArg}</> via CSI external-provisioner.");
            }

            if (! confirm("Proceed with scaling stack '{$stack->name}'?", default: true)) {
                $this->laraKubeInfo('Scaling cancelled.');

                return 0;
            }
        }

        $tfContent = file_get_contents($mainTf);
        if ($tfContent === false) {
            $this->laraKubeError("Failed to read main.tf for stack '{$stack->name}'.");

            return 1;
        }

        // Update size, machine_type, instance_type, or server_type in main.tf
        if ($provider === 'gcp') {
            $tfContent = preg_replace('/machine_type\s*=\s*"[^"]+"/', 'machine_type = "'.$newSize.'"', $tfContent);
        } elseif ($provider === 'aws') {
            $tfContent = preg_replace('/instance_type\s*=\s*"[^"]+"/', 'instance_type = "'.$newSize.'"', $tfContent);
        } elseif ($provider === 'hetzner') {
            $tfContent = preg_replace('/server_type\s*=\s*"[^"]+"/', 'server_type  = "'.$newSize.'"', $tfContent);
        } else {
            $tfContent = preg_replace('/size\s*=\s*"[^"]+"/', 'size     = "'.$newSize.'"', $tfContent);
        }

        // Update or insert resize_disk in main.tf (for DigitalOcean droplets)
        if ($provider === 'do') {
            $diskBoolStr = $resizeDisk ? 'true' : 'false';
            if (preg_match('/resize_disk\s*=/', $tfContent)) {
                $tfContent = preg_replace('/resize_disk\s*=\s*(true|false)/', 'resize_disk = '.$diskBoolStr, $tfContent);
            } else {
                $tfContent = preg_replace('/(size\s*=\s*"[^"]+")/', "$1\n  resize_disk = ".$diskBoolStr, $tfContent);
            }
        }

        // Update storage_size_gb if --storage is provided
        if ($storageArg) {
            $gbVal = (int) preg_replace('/[^0-9]/', '', (string) $storageArg);
            if ($gbVal > 0) {
                if (preg_match('/storage_size_gb\s*=/', $tfContent)) {
                    $tfContent = preg_replace('/storage_size_gb\s*=\s*\d+/', 'storage_size_gb = '.$gbVal, $tfContent);
                } else {
                    $tfContent = preg_replace('/(resize_disk\s*=\s*(?:true|false))/', "$1\n  storage_size_gb = ".$gbVal, $tfContent);
                }
            }
        }

        file_put_contents($mainTf, $tfContent);

        $applied = $this->withSpin("Scaling stack '{$stack->name}' via OpenTofu...", fn (): bool => $this->tofuInit($bin, $stack->name) && $this->tofuApply($bin, $stack->name));

        if (! $applied) {
            $this->laraKubeError("OpenTofu could not resize '{$stack->name}'. Its output above says why.");

            return 1;
        }

        // Terraform returning only means the provider accepted the resize
        // request — many providers reboot the VM to apply it, and nothing
        // above confirms k3s (or even sshd) actually survived that.
        // A resize that stops the VM can bring it back on a new public IP (an ephemeral GCP address,
        // an auto-assigned EC2 one). OpenTofu's output is the truth, not what was stored before.
        $newIp = $this->tofuOutput($bin, $stack->name, 'ip');
        $ipChanged = $newIp !== null && $stack->ip !== null && $newIp !== $stack->ip;
        $previousIp = $stack->ip;
        if ($ipChanged) {
            $stack->ip = $newIp;
        }

        if ($stack->ip !== null && $stack->sshKey !== null && is_file($stack->sshKey)) {
            $this->laraKubeInfo("Waiting for '{$stack->name}' to come back...");

            if (! $this->waitForSsh('larakube', $stack->ip, (string) ($stack->port ?? 22), $stack->sshKey)) {
                $message = "'{$stack->name}' did not come back over SSH after scaling. Check it in your provider's console.";
                $this->laraKubeError($message);
                State::setLastError($message);

                return 1;
            }

            if ($ipChanged && ! $this->followNewIp($stack, (string) $previousIp)) {
                return 1;
            }

            if ($stack->context !== null && ! $this->waitForKubernetes($stack->context)) {
                $message = "'{$stack->name}' is back, but Kubernetes is not answering yet. Give it another minute, then check the server's page.";
                $this->laraKubeWarn($message);
                State::setLastError($message);

                return 1;
            }

            $this->laraKubeInfo("'{$stack->name}' is back and serving again.");
        }

        $this->result = [
            'stackName' => $stack->name,
            'size' => $newSize,
            'resizeDisk' => $resizeDisk,
            'storageSize' => $storageArg,
        ];

        $this->newLine();
        $this->laraKubeInfo("✅ Stack '{$stack->name}' successfully scaled to <fg=cyan>{$newSize}</>.");
        $this->line('  <fg=gray>Disk Expansion:</> '.($resizeDisk ? '<fg=yellow>Enabled (Permanent)</>' : '<fg=green>Disabled (Reversible)</>'));
        if ($storageArg) {
            $this->line("  <fg=gray>CSI Block Storage:</> <fg=cyan>{$storageArg}</>");
        }
        $this->newLine();

        return 0;
    }

    /**
     * Points everything that names the server's public IP at its new one: the stored stack, the k3s
     * API certificate (tls-san), the kubeconfig (same context name, new server URL), Traefik's
     * ingress endpoint (which ExternalDNS publishes as the DNS A records) and the `ssh <name>` alias.
     */
    private function followNewIp(StackData $stack, string $previousIp): bool
    {
        $ip = (string) $stack->ip;
        $port = (string) ($stack->port ?? 22);
        $key = (string) $stack->sshKey;

        $this->laraKubeWarn("'{$stack->name}' came back on a new public IP ({$previousIp} → {$ip}). Updating LaraKube to match...");

        $config = $this->getGlobalConfig();
        $config->putStack($stack);
        $config->save();

        if (! $this->runRemoteCommand('larakube', $ip, $port, $key, $this->ensureK3sTlsSanScript($ip))) {
            $this->laraKubeError("Could not add {$ip} to the k3s API certificate. Run `larakube cloud:harden` against {$ip} to retry.");

            return false;
        }

        if ($stack->context !== null) {
            // Same context, new server URL. The cluster's CA is unchanged, so this is all the kubeconfig needs;
            // re-fetching and merging would keep the old entry, since a merge keeps the first value per name.
            $kubeconfig = Kubectl::current();
            $cluster = trim($kubeconfig->raw(['config', 'view', '-o', "jsonpath={.contexts[?(@.name==\"{$stack->context}\")].context.cluster}"])->output) ?: $stack->context;
            if (! $kubeconfig->raw(['config', 'set-cluster', $cluster, "--server=https://{$ip}:6443"])->ok) {
                $this->laraKubeError("Could not point the '{$stack->context}' kubeconfig context at https://{$ip}:6443.");

                return false;
            }

            if ($this->traefikInstalledOnContext($stack->context) && ! $this->deployTraefik($stack->context, $ip, force: true)) {
                $this->laraKubeWarn("Traefik still advertises {$previousIp}, so DNS records keep the old address. Run `larakube traefik:setup` to retry.");
            }
        }

        $this->upsertSshConfigHost($stack->name, $ip, 'larakube', $port, $key);

        return true;
    }

    private function resolveTargetStack(): ?StackData
    {
        $rawArg = (string) ($this->argument('environment') ?? '');
        $globalConfig = $this->getGlobalConfig();
        $stacks = $globalConfig->getStacks();

        if (empty($stacks)) {
            $this->laraKubeError('No OpenTofu infrastructure stacks found in global config. Create one first using `cloud:create`.');

            return null;
        }

        // Direct stack name match
        if ($rawArg !== '' && isset($stacks[$rawArg])) {
            return $stacks[$rawArg];
        }

        // Project environment match
        $projectPath = getcwd();
        $config = file_exists($projectPath.'/'.ConfigData::CONFIG_FILE)
            ? ConfigData::loadFromFile($projectPath)
            : null;

        if ($config && $rawArg !== '') {
            $targetEnv = $config->getEnvironment($rawArg);
            if ($targetEnv && $targetEnv->cloud) {
                $stackKey = $targetEnv->cloud->context ?? $targetEnv->cloud->ip;
                if ($stackKey && isset($stacks[$stackKey])) {
                    return $stacks[$stackKey];
                }
            }
        }

        // Non-interactive fallback failure
        if ($this->flag('no-interaction')) {
            $this->laraKubeError("Target stack '{$rawArg}' not found — pass a valid environment or stack name.");

            return null;
        }

        // Interactive selection
        $options = [];
        foreach ($stacks as $s) {
            $options[$s->name] = "{$s->name}  ({$s->kind}, region: ".($s->region ?? '?').', ip: '.($s->ip ?? '?').')';
        }

        $selectedName = select(
            label: 'Which infrastructure stack do you want to scale?',
            options: $options,
        );

        return $stacks[$selectedName] ?? null;
    }

    private function resolveDiskOption(): bool
    {
        if ($this->flag('disk')) {
            return true;
        }

        if ($this->flag('no-disk') || $this->flag('no-interaction')) {
            return false;
        }

        return confirm(
            label: 'Permanently expand the disk size as well? (Default: No — CPU & RAM only, which is reversible)',
            default: false,
        );
    }
}
