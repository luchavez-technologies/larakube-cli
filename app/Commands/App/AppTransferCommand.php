<?php

namespace App\Commands\App;

use App\Apps\InstalledApp;
use App\Commands\Backup\BackupRestoreCommand;
use App\Services\Kubectl;
use App\Traits\CollectsBackupItems;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\text;

use Throwable;

/**
 * Moves an installed app from one server to another: its database, files, keys and connections
 * are read from the old server and put straight into the install on the new one.
 *
 * It is the collecting half of a backup and the filling half of a restore with nothing stored in
 * between, so no backup destination has to exist on either server. Items are matched by what
 * each is to the app (ADR 0071), never by name. ADR 0072. The app must already be installed on the new
 * server: this fills it, it doesn't create it.
 *
 * The old copy is paused and gives up its address, and is never deleted here.
 */
class AppTransferCommand extends BackupRestoreCommand
{
    use CollectsBackupItems, EmitsJsonOutput, FindsAppDeployments;

    /** Names the ConfigMap that keeps the Ingresses the old copy gave up. */
    public const string RELEASED_ADDRESS_SUFFIX = 'released-address';

    private const array FILES = [
        'secret' => ['sec-', '.json'],
        'database' => ['db-', '.sql.gz'],
        'volume' => ['vol-', '.tar.gz'],
    ];

    protected $signature = 'app:transfer
        {environment=production : Environment both servers belong to}
        {--app=          : The app, by the name its package uses (e.g. vaultwarden)}
        {--domain=       : The app\'s address, the same on both servers}
        {--from-context= : kube-context of the server the app runs on now}
        {--context=      : kube-context of the server it moves to}
        {--keep          : Leave the copied files on disk instead of deleting them}
        {--force         : Skip the confirmation prompt}
        {--json          : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Move an installed app, with its data and connections, to its install on another server';

    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $this->renderHeader();

        $result = ['success' => false, 'app' => null, 'host' => null, 'step' => 'checking', 'moved' => [], 'old_paused' => false, 'address_released' => false, 'error' => null];
        $work = null;

        try {
            $app = $this->flagOrPrompt('app', fn () => text('Which app?'), 'the app to move', 'vaultwarden');
            $domain = strtolower($this->flagOrPrompt('domain', fn () => text("What is {$app}'s address?"), 'the app\'s address', 'vault.example.com'));
            $fromContext = $this->flagOrPrompt('from-context', fn () => text('kube-context of the server it runs on now?'), 'the server the app runs on now');
            $toContext = $this->flagOrPrompt('context', fn () => text('kube-context of the server it moves to?'), 'the server the app moves to');
            $result['app'] = $app;
            $result['host'] = $domain;

            if ($fromContext === $toContext) {
                return $this->stop($result, 'The app is already on that server. Pick the server it should move to.');
            }

            $old = Kubectl::forContext($fromContext)->prefix();
            $new = Kubectl::forContext($toContext)->prefix();

            // 1. Both ends, and a place on the new one for everything the old one has.
            $this->step('checking', 'Checking both servers...');
            $source = $this->installAt($old, $app, $domain);
            $target = $this->installAt($new, $app, $domain);
            if ($source === null) {
                return $this->stop($result, "{$app} isn't installed at {$domain} on the server it should move from.");
            }
            if ($target === null) {
                return $this->stop($result, "{$app} isn't installed at {$domain} on the new server yet. Install it there first, then move it.");
            }

            $items = $this->itemsOf($old, $source);
            $places = [];
            foreach ($this->itemsOf($new, $target) as $item) {
                $places["{$item['kind']}:{$item['role']}"] = $item['name'];
            }

            $shared = array_values(array_filter($items, fn (array $i): bool => $i['kind'] === 'bucket'));
            if ($shared !== []) {
                return $this->stop($result, "{$app} keeps files in shared storage, which a move doesn't carry yet. Nothing was changed.");
            }
            $homeless = array_values(array_filter($items, fn (array $i): bool => ! isset($places["{$i['kind']}:{$i['role']}"])));
            if ($homeless !== []) {
                return $this->stop($result, 'The install on the new server has no place for: '.implode(', ', array_map(fn (array $i): string => "{$i['kind']} {$i['name']}", $homeless)).'. Install the same version there, then move it. Nothing was changed.');
            }

            if (! $this->confirmDestructive([
                "Move {$app} at {$domain} to the new server.",
                'Its copy on the new server is overwritten with what the old one holds.',
                'The old copy is paused and gives up its address. Its data stays where it is.',
            ])) {
                return $this->stop($result, 'Nothing was changed.');
            }

            // A second try finds the old copy paused by the first: its files can only be read while it runs.
            if ($this->isPaused($old, $source)) {
                $this->line('  <fg=gray>The old copy is paused, so it is started again to read its files.</>');
                $this->toggle('tool:resume', $fromContext, $domain);
            }

            // 2. Read everything off the old server. Nothing has changed yet if this fails.
            $this->step('copying', 'Copying its data from the old server...');
            $work = $this->workDir();
            $failures = [];
            $names = fn (string $kind): array => array_values(array_map(fn (array $i): string => $i['name'], array_filter($items, fn (array $i): bool => $i['kind'] === $kind)));

            if ($names('database') !== []) {
                $driver = $this->commonsDatabaseDriver($old);
                if ($driver === null) {
                    return $this->stop($result, 'The shared database on the old server could not be reached. Nothing was changed.', $work);
                }
                $this->collectDatabases($old, $driver, $names('database'), $work, $failures);
            }

            $volumes = array_values(array_filter($this->backupVolumeTargets($old), fn (array $t): bool => in_array($t['name'], $names('volume'), true)));
            foreach ($this->collectVolumes($old, $volumes, $work, $failures) as $unread) {
                $failures[] = "volume {$unread}";
            }

            $secrets = array_values(array_filter($this->backupSecretTargets($old), fn (array $t): bool => in_array($t['name'], $names('secret'), true)));
            $this->collectSecrets($old, $secrets, $work, $failures);

            if ($failures !== []) {
                return $this->stop($result, 'Could not read from the old server: '.implode(', ', $failures).'. Nothing was changed.', $work);
            }

            // 3. Nothing new may be written to the old copy from here on.
            $this->step('pausing', 'Pausing the old copy...');
            $result['step'] = 'pausing';
            if (! $this->toggle('tool:pause', $fromContext, $domain)) {
                return $this->stop($result, 'The old copy could not be paused, so nothing was moved.', $work);
            }
            $result['old_paused'] = true;

            // 4. Fill the new copy, keys first: data written with the old keys is unreadable under new ones.
            $this->step('filling', 'Filling the copy on the new server...');
            $result['step'] = 'filling';
            $picked = $this->renameForTarget($work, $items, $places);
            if (! $this->keepNewLogins($new, $target, $work, $picked)) {
                return $this->stop($result, 'Could not read the new copy\'s own database login, so nothing was filled. The old copy is paused with its data intact; run the move again, or resume it.', $work);
            }
            foreach ($picked as $item) {
                $ok = match ($item['kind']) {
                    'secret' => $this->restoreSecret($new, $work, $item['name']),
                    'database' => $this->restoreDatabase($new, $work, $item['name']),
                    default => $this->restoreVolume($new, $work, $item['name']),
                };
                if (! $ok) {
                    return $this->stop($result, "Could not fill {$item['kind']} {$item['name']} on the new server. The old copy is paused with its data intact; run the move again, or resume the old copy.", $work);
                }
                $result['moved'][] = "{$item['kind']} {$item['name']}";
            }
            $this->restartToolParts(Kubectl::forContext($toContext), $domain);

            // 5. The old copy stops claiming the address, so the new server's DNS can take it.
            $this->step('address', 'Moving the address...');
            $result['step'] = 'address';
            $result['address_released'] = $this->releaseAddress($old, $source, $domain);
            if (! $result['address_released']) {
                return $this->stop($result, "The data is on the new server, but the old copy still holds {$domain}. Run the move again to finish.", $work);
            }

            $result['success'] = true;
            $result['step'] = 'done';
            $this->laraKubeNewLine();
            $this->laraKubeInfo("✅ Moved {$app} to the new server.");
            $this->line("  <fg=gray>{$domain} reaches it once DNS has caught up. The old copy is paused with its data; remove it when you are happy.</>");
            $this->newLine();
        } catch (Throwable $e) {
            return $this->stop($result, $e->getMessage(), $work);
        }

        $this->cleanUp($work);
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return 0;
    }

    protected function isPaused(string $kubectl, InstalledApp $install): bool
    {
        foreach ($this->backupVolumeTargets($kubectl) as $target) {
            if ($target['namespace'] === $install->namespace() && str_contains((string) $target['name'], $install->instance())
                && $this->workloadPaused($kubectl, $target['namespace'], $target['deployment'], (string) ($target['kind'] ?? 'deploy'))) {
                return true;
            }
        }

        return false;
    }

    protected function toggle(string $command, string $context, string $domain): bool
    {
        return Artisan::call($command, [
            'environment' => (string) $this->argument('environment'),
            '--context' => $context,
            '--domain' => $domain,
            '--no-interaction' => true,
        ], $this->output) === 0;
    }

    /**
     * A Secret's data as the cluster holds it, still encoded. Never printed.
     *
     * @return array<string, string>
     */
    protected function secretData(string $kubectl, string $namespace, string $name): array
    {
        $result = Process::timeout(60)->run("{$kubectl} get secret ".escapeshellarg($name).' -n '.escapeshellarg($namespace).' -o json');
        $data = $result->successful() ? (json_decode($result->output(), true)['data'] ?? null) : null;

        return is_array($data) ? array_filter($data, is_string(...)) : [];
    }

    /** A step line for people, and a marked one a caller can follow the move by. */
    private function step(string $key, string $message): void
    {
        $this->line("::step {$key}");
        $this->line("  {$message}");
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function stop(array $result, string $error, ?string $work = null): int
    {
        if ($work !== null) {
            $this->cleanUp($work);
        }
        $result['error'] = $error;
        $this->laraKubeError($error);
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return 1;
    }

    private function installAt(string $kubectl, string $app, string $domain): ?InstalledApp
    {
        foreach ($this->installedDataAppsForBackup($kubectl) as $installed) {
            if ($installed->slug() === $app && $installed->host() === $domain) {
                return $installed;
            }
        }

        return null;
    }

    /**
     * What a backup would keep of this install, each with what it is to the app.
     *
     * @return list<array{kind: string, name: string, role: string}>
     */
    private function itemsOf(string $kubectl, InstalledApp $install): array
    {
        $items = [];
        foreach ($this->backupItemOwners($kubectl) as $item => $owner) {
            if ($owner['app'] === $install->slug() && $owner['instance'] === $install->instance() && $owner['namespace'] === $install->namespace()) {
                [$kind, $name] = explode(':', $item, 2);
                $items[] = ['kind' => $kind, 'name' => $name, 'role' => $owner['role']];
            }
        }

        return $items;
    }

    /**
     * Gives each copied file the name its place on the new server has, and lists what there is to
     * fill, keys first. An optional item the old copy never had has no file and is left out.
     *
     * @param  list<array{kind: string, name: string, role: string}>  $items
     * @param  array<string, string>  $places
     * @return list<array{kind: string, name: string}>
     */
    private function renameForTarget(string $work, array $items, array $places): array
    {
        $present = array_values(array_filter($items, function (array $item) use ($work): bool {
            [$prefix, $suffix] = self::FILES[$item['kind']];

            return is_file("{$work}/{$prefix}{$item['name']}{$suffix}");
        }));

        // Two passes, so one item's new name can never be another's old one.
        foreach ($present as $item) {
            [$prefix, $suffix] = self::FILES[$item['kind']];
            rename("{$work}/{$prefix}{$item['name']}{$suffix}", "{$work}/moving-{$prefix}{$item['name']}{$suffix}");
        }
        $picked = [];
        foreach ($present as $item) {
            [$prefix, $suffix] = self::FILES[$item['kind']];
            $target = $places["{$item['kind']}:{$item['role']}"];
            rename("{$work}/moving-{$prefix}{$item['name']}{$suffix}", "{$work}/{$prefix}{$target}{$suffix}");
            $picked[] = ['kind' => $item['kind'], 'name' => $target];
        }

        $order = array_flip(array_keys(self::FILES));
        usort($picked, fn (array $a, array $b): int => $order[$a['kind']] <=> $order[$b['kind']]);

        return $picked;
    }

    /**
     * A login the new server's shared database gave the new copy stays the new copy's: the old
     * server's password for it means nothing here. Where such a password sits in a Secret that is
     * about to be filled from the old copy, the new copy's value is written into what is filled.
     *
     * @param  list<array{kind: string, name: string}>  $picked
     */
    private function keepNewLogins(string $kubectl, InstalledApp $target, string $work, array $picked): bool
    {
        $filled = array_column(array_filter($picked, fn (array $item): bool => $item['kind'] === 'secret'), 'name');

        $keep = [];
        foreach ($target->bindings() as $binding) {
            $secret = is_array($binding) ? (string) ($binding['password_secret_name'] ?? '') : '';
            if ($secret !== '' && in_array($secret, $filled, true)) {
                $keep[$secret][] = (string) ($binding['password_secret_key'] ?? 'db-password');
            }
        }

        foreach ($keep as $secret => $keys) {
            $path = "{$work}/sec-{$secret}.json";
            $saved = json_decode((string) file_get_contents($path), true);
            $current = $this->secretData($kubectl, $target->namespace(), $secret);
            if (! is_array($saved) || ! is_array($saved['data'] ?? null) || array_diff($keys, array_keys($current)) !== []) {
                return false;
            }

            foreach ($keys as $key) {
                $saved['data'][$key] = $current[$key];
            }
            file_put_contents($path, json_encode($saved, JSON_THROW_ON_ERROR));
            chmod($path, 0600);
        }

        return true;
    }

    /**
     * Removes the old copy's Ingresses for the address, so its server stops claiming the DNS
     * record. They are kept in a ConfigMap beside the app first, so the address can be given back.
     * With none left to remove, the address is already released.
     */
    private function releaseAddress(string $kubectl, InstalledApp $install, string $domain): bool
    {
        $namespace = $install->namespace();
        $listed = Process::timeout(60)->run("{$kubectl} get ingress -n ".escapeshellarg($namespace).' -o json');
        $decoded = $listed->successful() ? json_decode($listed->output(), true) : null;
        if (! is_array($decoded)) {
            return false;
        }

        $holding = array_values(array_filter((array) ($decoded['items'] ?? []), fn (array $ingress): bool => in_array(
            $domain,
            array_map(fn (array $rule): string => strtolower((string) ($rule['host'] ?? '')), (array) ($ingress['spec']['rules'] ?? [])),
            true,
        )));
        if ($holding === []) {
            return true;
        }

        $kept = array_map(fn (array $ingress): array => [
            'apiVersion' => $ingress['apiVersion'] ?? 'networking.k8s.io/v1',
            'kind' => 'Ingress',
            'metadata' => array_filter([
                'name' => $ingress['metadata']['name'],
                'namespace' => $namespace,
                'labels' => $ingress['metadata']['labels'] ?? null,
                'annotations' => array_diff_key((array) ($ingress['metadata']['annotations'] ?? []), ['kubectl.kubernetes.io/last-applied-configuration' => true]) ?: null,
            ]),
            'spec' => $ingress['spec'],
        ], $holding);

        $saved = Process::timeout(60)->input((string) json_encode([
            'apiVersion' => 'v1',
            'kind' => 'ConfigMap',
            'metadata' => ['name' => $install->slug().'-'.self::RELEASED_ADDRESS_SUFFIX.'-'.$install->instance(), 'namespace' => $namespace],
            'data' => ['ingresses.json' => (string) json_encode($kept)],
        ]))->run("{$kubectl} apply -f -");
        if (! $saved->successful()) {
            return false;
        }

        foreach ($holding as $ingress) {
            $removed = Process::timeout(60)->run("{$kubectl} delete ingress ".escapeshellarg((string) $ingress['metadata']['name']).' -n '.escapeshellarg($namespace).' --ignore-not-found');
            if (! $removed->successful()) {
                return false;
            }
        }

        return true;
    }
}
