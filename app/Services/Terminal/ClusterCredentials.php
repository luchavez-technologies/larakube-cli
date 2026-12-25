<?php

namespace App\Services\Terminal;

use App\Services\Kubectl;
use RuntimeException;

/**
 * What it takes to open a stream to a cluster's API directly: its address, the certificate that
 * proves it is that cluster, and the token or client certificate from the kubeconfig in use.
 */
final class ClusterCredentials
{
    /** @var list<string> files written for this run, removed when it ends */
    private array $files = [];

    private function __construct(
        public readonly string $server,
        private readonly ?string $token,
        private readonly ?string $authorityFile,
        private readonly ?string $clientCertificateFile,
        private readonly ?string $serverName,
    ) {}

    public static function from(Kubectl $cluster): self
    {
        $config = $cluster->raw(['config', 'view', '--raw', '--minify', '-o', 'json'])->json() ?? [];
        $clusterEntry = (array) ($config['clusters'][0]['cluster'] ?? []);
        $user = (array) ($config['users'][0]['user'] ?? []);
        $server = (string) ($clusterEntry['server'] ?? '');
        if ($server === '') {
            throw new RuntimeException('The kubeconfig names no cluster address.');
        }

        $files = [];
        $authority = null;
        if (is_string($clusterEntry['certificate-authority-data'] ?? null)) {
            $authority = $files[] = self::write((string) base64_decode($clusterEntry['certificate-authority-data'], true));
        } elseif (is_string($clusterEntry['certificate-authority'] ?? null)) {
            $authority = $clusterEntry['certificate-authority'];
        }

        $token = is_string($user['token'] ?? null) && $user['token'] !== '' ? $user['token'] : null;
        if ($token === null && is_string($user['tokenFile'] ?? null) && is_file($user['tokenFile'])) {
            $token = trim((string) file_get_contents($user['tokenFile']));
        }

        $certificate = null;
        if ($token === null && is_string($user['client-certificate-data'] ?? null) && is_string($user['client-key-data'] ?? null)) {
            $certificate = $files[] = self::write(base64_decode($user['client-certificate-data'], true)."\n".base64_decode($user['client-key-data'], true));
        }

        if ($token === null && $certificate === null) {
            throw new RuntimeException('The kubeconfig has no token or client certificate to connect with.');
        }

        $credentials = new self($server, $token, $authority, $certificate, is_string($clusterEntry['tls-server-name'] ?? null) ? $clusterEntry['tls-server-name'] : null);
        $credentials->files = $files;

        return $credentials;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->token !== null ? ['Authorization' => "Bearer {$this->token}"] : [];
    }

    /** @return array<string, mixed> */
    public function ssl(): array
    {
        return array_filter([
            'cafile' => $this->authorityFile,
            'local_cert' => $this->clientCertificateFile,
            'peer_name' => $this->serverName,
        ], fn (?string $value): bool => $value !== null) + ['verify_peer' => true, 'verify_peer_name' => true];
    }

    public function __destruct()
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private static function write(string $contents): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'lk-term-');
        chmod($file, 0600);
        file_put_contents($file, $contents);

        return $file;
    }
}
