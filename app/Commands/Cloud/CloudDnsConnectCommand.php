<?php

namespace App\Commands\Cloud;

use App\Enums\DnsProvider;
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
 * Connect a DNS provider credential (ExternalDNS) and optionally enable Let's Encrypt DNS-01 SSL
 * on an existing server for LaraKube Cloud, using a short-lived kubeconfig and an in-memory payload file.
 */
class CloudDnsConnectCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, InteractsWithDnsZones, LaraKubeOutput;

    private const string CLOUDFLARE_TOKEN_ENV = 'LARAKUBE_CLOUDFLARE_TOKEN';

    protected $signature = 'cloud:dns:connect
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--payload-file= : Path to JSON file with {provider, group, token, enable_tls, zones}}
        {--release= : Pin a specific external-dns package release version}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Connect ExternalDNS and optional DNS-01 SSL to an existing server for LaraKube Cloud';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = [
            'success' => false,
            'group' => null,
            'zones' => [],
            'records_ready' => false,
            'tls_ready' => null,
            'tls_error' => null,
            'error' => null,
        ];

        $previousToken = getenv(self::CLOUDFLARE_TOKEN_ENV);

        try {
            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $payload = $this->readCloudJsonPayload((string) $this->option('payload-file'));

            $providerValue = strtolower(trim((string) ($payload['provider'] ?? DnsProvider::CLOUDFLARE->value)));
            $provider = DnsProvider::tryFrom($providerValue) ?? throw new InvalidArgumentException("Unsupported DNS provider '{$providerValue}'.");
            if ($provider !== DnsProvider::CLOUDFLARE) {
                throw new InvalidArgumentException("LaraKube Cloud currently supports Cloudflare DNS only, got '{$provider->value}'.");
            }

            $group = strtolower(trim((string) ($payload['group'] ?? '')));
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $group) !== 1) {
                throw new InvalidArgumentException('Pass a valid DNS group slug in the payload.');
            }
            $result['group'] = $group;

            $token = trim((string) ($payload['token'] ?? ''));
            if ($token === '') {
                throw new InvalidArgumentException('A DNS provider token is required in the payload.');
            }

            $enableTls = (bool) ($payload['enable_tls'] ?? false);

            putenv(self::CLOUDFLARE_TOKEN_ENV."={$token}");

            $dnsArgs = [
                'environment' => 'production',
                '--context' => $context,
                '--provider' => $provider->value,
                '--group' => $group,
                '--force' => true,
                '--no-interaction' => true,
            ];

            $release = trim((string) ($this->option('release') ?? ''));
            if ($release !== '') {
                $dnsArgs['--release'] = $release;
            }

            // No zones named means every zone the token can see, as dns:init itself does.
            $zones = $this->zonesFrom($payload['zones'] ?? []);
            if ($zones !== []) {
                $dnsArgs['--zone'] = $zones;
            }

            $dnsOutput = new MaskedLogOutput($this->output);
            $dnsExit = $this->runCloudSubcommand('dns:init', $dnsArgs, $dnsOutput);

            if ($dnsExit !== 0) {
                $result['error'] = $this->lastLines($dnsOutput->fetch(), 'Could not connect ExternalDNS.');

                return $this->emitAndReturn($result, $json);
            }

            $result['records_ready'] = true;
            $result['zones'] = $this->zonesForGroup(Kubectl::forContext($context)->prefix(), $group);

            if (! $enableTls) {
                $result['success'] = true;

                return $this->emitAndReturn($result, $json);
            }

            $tlsOutput = new MaskedLogOutput($this->output);
            $tlsExit = $this->runCloudSubcommand('tls:init', [
                'environment' => 'production',
                '--context' => $context,
                '--provider' => $provider->value,
                '--group' => $group,
                '--force' => true,
                '--no-interaction' => true,
            ], $tlsOutput);

            $result['tls_ready'] = $tlsExit === 0;
            if ($tlsExit !== 0) {
                $tlsError = $this->lastLines($tlsOutput->fetch(), 'Could not configure DNS-01 SSL.');
                $result['tls_error'] = $tlsError;
                $result['error'] = $tlsError;

                return $this->emitAndReturn($result, $json);
            }

            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        } finally {
            $previousToken === false
                ? putenv(self::CLOUDFLARE_TOKEN_ENV)
                : putenv(self::CLOUDFLARE_TOKEN_ENV."={$previousToken}");
        }

        return $this->emitAndReturn($result, $json);
    }

    /**
     * The zones the payload narrows this connection to.
     *
     * @return list<string>
     */
    private function zonesFrom(mixed $given): array
    {
        if (! is_array($given)) {
            throw new InvalidArgumentException('Pass the zones in the payload as a list of domain names.');
        }

        $zones = [];
        foreach ($given as $zone) {
            $zone = is_string($zone) ? strtolower(rtrim(trim($zone), '.')) : '';
            if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $zone) !== 1) {
                throw new InvalidArgumentException('Pass the zones in the payload as a list of domain names.');
            }
            $zones[] = $zone;
        }

        return array_values(array_unique($zones));
    }

    /**
     * @return list<string>
     */
    private function zonesForGroup(string $kubectl, string $group): array
    {
        $zones = [];
        foreach ($this->installedDnsZones($kubectl) as $entry) {
            if ($entry['slug'] === $group) {
                $zones[] = $entry['zone'];
            }
        }

        return $zones;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function emitAndReturn(array $result, bool $json): int
    {
        $result['success']
            ? $this->laraKubeInfo('✅ Connected domain group '.(string) ($result['group'] ?? 'dns').'.')
            : $this->laraKubeError((string) ($result['error'] ?? 'Could not connect domain.'));

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
