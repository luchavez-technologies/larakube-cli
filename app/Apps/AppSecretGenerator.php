<?php

namespace App\Apps;

use App\Data\ResourceRef;
use App\Services\Kubectl;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Idempotently ensures declared `app.yaml` secrets inside `{name}-credentials`,
 * preserving any existing values whenever `reuse_existing` is true.
 */
final class AppSecretGenerator
{
    public function __construct(
        private readonly ExpressionEvaluator $evaluator = new ExpressionEvaluator,
    ) {}

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $cluster
     * @return array<string, string> Resolved plaintext secret key => value pairs
     */
    public function sync(
        Kubectl $kubectl,
        string $namespace,
        AppSpec $spec,
        string $instance,
        array $labels = [],
        array $inputs = [],
        array $cluster = [],
    ): array {
        $secretName = $spec->tokenName('credentials', $instance);
        $existingResource = $kubectl->get(new ResourceRef('Secret', $secretName, $namespace));
        $existing = [];

        foreach ((array) ($existingResource['data'] ?? []) as $key => $encoded) {
            $decoded = base64_decode((string) $encoded, true);
            if ($decoded !== false) {
                $existing[(string) $key] = $decoded;
            }
        }

        $resolved = $existing;
        $changed = $existingResource === null;

        // First pass: generate independent secret kinds; second pass: derived hashes (argon2id).
        $deferred = [];
        foreach ($spec->secrets as $def) {
            $name = (string) ($def['name'] ?? $def['key'] ?? '');
            $kind = (string) ($def['kind'] ?? 'password');
            $reuse = (bool) ($def['reuse_existing'] ?? true);
            $when = isset($def['when']) && is_string($def['when']) ? $def['when'] : null;

            if ($name === '' || ($when !== null && ! $this->evaluator->evaluate($when, $inputs, $cluster))) {
                continue;
            }

            if ($reuse && isset($resolved[$name]) && $resolved[$name] !== '') {
                continue;
            }

            if ($kind === 'argon2id') {
                $deferred[] = $def;

                continue;
            }

            $length = max(8, (int) ($def['length'] ?? 32));
            $resolved[$name] = $this->generateValue($kind, $length);
            $changed = true;
        }

        foreach ($deferred as $def) {
            $name = (string) ($def['name'] ?? $def['key'] ?? '');
            $hashOf = (string) ($def['hash_of'] ?? '');
            $plain = $resolved[$hashOf] ?? '';

            if ($plain === '') {
                throw new InvalidArgumentException("Secret '{$name}' (argon2id) references missing source key '{$hashOf}'.");
            }

            $resolved[$name] = password_hash($plain, PASSWORD_ARGON2ID);
            $changed = true;
        }

        if ($changed && $resolved !== []) {
            $kubectl->putSecret($namespace, $secretName, $resolved, $labels);
        }

        return $resolved;
    }

    private function generateValue(string $kind, int $length): string
    {
        return match ($kind) {
            'password', 'random_string' => Str::random($length),
            'hex' => bin2hex(random_bytes(max(1, intdiv($length, 2)))),
            'base64' => base64_encode(random_bytes(max(1, $length))),
            'uuid' => (string) Str::uuid(),
            'rsa' => $this->generateRsaPrivateKey(),
            'pkcs12' => $this->generatePkcs12Bundle(),
            default => throw new InvalidArgumentException("Unsupported secret kind '{$kind}'."),
        };
    }

    private function generateRsaPrivateKey(): string
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($key === false) {
            throw new RuntimeException('Failed to generate RSA private key.');
        }

        $pem = '';
        if (! openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('Failed to export RSA private key.');
        }

        return $pem;
    }

    private function generatePkcs12Bundle(): string
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($key === false) {
            throw new RuntimeException('Failed to generate RSA key for PKCS#12.');
        }

        $csr = openssl_csr_new(['commonName' => 'larakube.local'], $key);
        if ($csr === false) {
            throw new RuntimeException('Failed to create CSR for PKCS#12.');
        }

        $cert = openssl_csr_sign($csr, null, $key, 3650);
        if ($cert === false) {
            throw new RuntimeException('Failed to self-sign X.509 certificate for PKCS#12.');
        }

        $p12 = '';
        if (! openssl_pkcs12_export($cert, $p12, $key, '')) {
            throw new RuntimeException('Failed to export PKCS#12 bundle.');
        }

        return base64_encode($p12);
    }
}
