<?php

namespace App\Commands\Cloud;

use App\Enums\DnsProvider;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Enable or switch Traefik's Let's Encrypt DNS-01 challenge for a DNS group on LaraKube Cloud.
 */
class CloudDnsTlsCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    private const string CLOUDFLARE_TOKEN_ENV = 'LARAKUBE_CLOUDFLARE_TOKEN';

    protected $signature = 'cloud:dns:tls
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--group= : The DNS group slug to use for Let\'s Encrypt DNS-01}
        {--payload-file= : Optional JSON file with {provider, token}}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Enable or switch DNS-01 SSL certificates on a server for LaraKube Cloud';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = [
            'success' => false,
            'group' => null,
            'tls_ready' => false,
            'error' => null,
        ];

        $previousToken = getenv(self::CLOUDFLARE_TOKEN_ENV);

        try {
            $group = strtolower(trim((string) ($this->option('group') ?? '')));
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $group) !== 1) {
                throw new InvalidArgumentException('Pass --group=<slug> to say which DNS group to use for SSL.');
            }
            $result['group'] = $group;

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $payload = $this->readCloudJsonPayload((string) ($this->option('payload-file') ?? ''), required: false);

            $providerValue = strtolower(trim((string) ($payload['provider'] ?? DnsProvider::CLOUDFLARE->value)));
            $provider = DnsProvider::tryFrom($providerValue) ?? throw new InvalidArgumentException("Unsupported DNS provider '{$providerValue}'.");
            if ($provider !== DnsProvider::CLOUDFLARE) {
                throw new InvalidArgumentException("LaraKube Cloud currently supports Cloudflare DNS only, got '{$provider->value}'.");
            }

            $token = trim((string) ($payload['token'] ?? ''));
            if ($token !== '') {
                putenv(self::CLOUDFLARE_TOKEN_ENV."={$token}");
            }

            $output = new MaskedLogOutput($this->output);
            $exit = $this->runCloudSubcommand('tls:init', [
                'environment' => 'production',
                '--context' => $context,
                '--provider' => $provider->value,
                '--group' => $group,
                '--force' => true,
                '--no-interaction' => true,
            ], $output);

            $result['success'] = $exit === 0;
            $result['tls_ready'] = $exit === 0;
            $result['error'] = $exit === 0
                ? null
                : $this->lastLines($output->fetch(), 'Could not configure DNS-01 SSL.');
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        } finally {
            $previousToken === false
                ? putenv(self::CLOUDFLARE_TOKEN_ENV)
                : putenv(self::CLOUDFLARE_TOKEN_ENV."={$previousToken}");
        }

        $result['success']
            ? $this->laraKubeInfo('✅ Configured DNS-01 SSL via '.(string) ($result['group'] ?? 'dns').'.')
            : $this->laraKubeError((string) ($result['error'] ?? 'Could not configure DNS-01 SSL.'));

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
