<?php

namespace App\Apps;

use App\Data\ResourceRef;
use App\Services\Kubectl;
use App\Support\Jose;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use LaraKube\AppSchema\ExpressionEvaluator;
use LaraKube\AppSchema\Vocabulary;
use RuntimeException;

/**
 * Idempotently ensures declared `app.yaml` secrets inside `{name}-credentials`,
 * preserving any existing values whenever `reuse_existing` is true.
 */
final class AppSecretGenerator
{
    /** Kinds computed from other secrets of the same app, generated after the independent ones. */
    public const array DERIVED_KINDS = Vocabulary::DERIVED_SECRET_KINDS;

    /** Every kind a package may declare. */
    public const array KINDS = Vocabulary::SECRET_KINDS;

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

        // First pass: independent kinds. Second pass: kinds derived from other secrets of the
        // app (argon2id, jwks, jwt), in declaration order. A derived value is regenerated when a
        // secret it comes from was regenerated in this run, so a new signing key never leaves
        // tokens signed with the old one behind.
        $deferred = [];
        $regenerated = [];
        foreach ($spec->secrets as $def) {
            $name = (string) ($def['name'] ?? $def['key'] ?? '');
            $kind = (string) ($def['kind'] ?? 'password');
            $when = isset($def['when']) && is_string($def['when']) ? $def['when'] : null;

            if ($name === '' || ($when !== null && ! $this->evaluator->evaluate($when, $inputs, $cluster))) {
                continue;
            }

            if (in_array($kind, self::DERIVED_KINDS, true)) {
                $deferred[] = $def;

                continue;
            }

            $requiresComplex = $kind === 'password' && (bool) ($def['complex'] ?? false);
            $reusable = (bool) ($def['reuse_existing'] ?? true) && isset($resolved[$name]) && $resolved[$name] !== '';
            if ($reusable && (! $requiresComplex || self::isComplexPassword($resolved[$name]))) {
                continue;
            }

            $resolved[$name] = $this->generateValue($kind, $def);
            $regenerated[$name] = true;
            $changed = true;
        }

        foreach ($deferred as $def) {
            $name = (string) ($def['name'] ?? $def['key'] ?? '');
            $sources = self::sourcesOf($def);
            $stale = array_intersect_key($regenerated, array_flip($sources)) !== [];

            if (! $stale && (bool) ($def['reuse_existing'] ?? true) && isset($resolved[$name]) && $resolved[$name] !== '') {
                continue;
            }

            foreach ($sources as $source) {
                if (($resolved[$source] ?? '') === '') {
                    throw new InvalidArgumentException("Secret '{$name}' ({$def['kind']}) references missing source key '{$source}'.");
                }
            }

            $resolved[$name] = $this->deriveValue($def, $resolved);
            $regenerated[$name] = true;
            $changed = true;
        }

        if ($changed && $resolved !== []) {
            $kubectl->putSecret($namespace, $secretName, $resolved, $labels);
        }

        return $resolved;
    }

    /**
     * The secrets a derived kind is computed from.
     *
     * @param  array<string, mixed>  $def
     * @return list<string>
     */
    public static function sourcesOf(array $def): array
    {
        return Vocabulary::secretSources($def);
    }

    public static function isComplexPassword(string $password): bool
    {
        return strlen($password) >= 8
            && preg_match('/[A-Z]/', $password) === 1
            && preg_match('/[a-z]/', $password) === 1
            && preg_match('/[0-9]/', $password) === 1
            && preg_match('/[^A-Za-z0-9]/', $password) === 1;
    }

    public static function generateComplexPassword(int $length = 20): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '!@#%^&*+-'];
        $chars = '';
        foreach ($sets as $set) {
            $chars .= $set[random_int(0, strlen($set) - 1)];
        }
        $chars .= Str::random(max(4, $length - 4));

        return str_shuffle($chars);
    }

    /** @param  array<string, mixed>  $def */
    private function generateValue(string $kind, array $def): string
    {
        $length = max(8, (int) ($def['length'] ?? 32));

        return match ($kind) {
            'password' => (bool) ($def['complex'] ?? false)
                ? self::generateComplexPassword($length)
                : Str::random($length),
            'random_string' => Str::random($length),
            'hex' => bin2hex(random_bytes(max(1, intdiv($length, 2)))),
            'base64' => base64_encode(random_bytes(max(1, $length))),
            'uuid' => (string) Str::uuid(),
            'rsa' => $this->generateRsaPrivateKey(),
            'pkcs12' => $this->generatePkcs12Bundle(),
            'ec_keypair' => json_encode(Jose::ecKeyPair(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'prefixed_token' => $this->prefixedToken($def),
            default => throw new InvalidArgumentException("Unsupported secret kind '{$kind}'."),
        };
    }

    /**
     * @param  array<string, mixed>  $def
     * @param  array<string, string>  $resolved
     */
    private function deriveValue(array $def, array $resolved): string
    {
        $kind = (string) $def['kind'];
        if ($kind === 'argon2id') {
            return password_hash($resolved[(string) $def['hash_of']], PASSWORD_ARGON2ID);
        }

        if ($kind === 'jwks') {
            $keys = Jose::keySet(
                array_map(fn (string $n): array => $this->jwk($resolved[$n], $n), array_map('strval', (array) ($def['keys'] ?? []))),
                array_map(fn (string $n): string => $resolved[$n], array_map('strval', (array) ($def['symmetric'] ?? []))),
                private: (bool) ($def['private'] ?? false),
            );

            return json_encode(($def['shape'] ?? 'set') === 'list' ? $keys : ['keys' => $keys], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        // jwt: the package's claims plus iat/exp, signed with an ec_keypair (ES256) or a plain secret (HS256).
        $iat = time();
        $claims = [...(array) ($def['claims'] ?? []), 'iat' => $iat, 'exp' => $iat + (int) ($def['ttl_days'] ?? 1825) * 86400];
        $signer = $resolved[(string) $def['signed_with']];

        return strtoupper((string) ($def['alg'] ?? 'HS256')) === 'ES256'
            ? Jose::signEs256($claims, $this->jwk($signer, (string) $def['signed_with']))
            : Jose::signHs256($claims, $signer);
    }

    /** @return array<string, string> */
    private function jwk(string $json, string $name): array
    {
        $jwk = json_decode($json, true);
        if (! is_array($jwk) || ($jwk['kty'] ?? null) !== 'EC' || ! isset($jwk['d'])) {
            throw new InvalidArgumentException("Secret '{$name}' is not an ec_keypair.");
        }

        return array_map('strval', $jwk);
    }

    /**
     * A prefix, random base64url characters and, with a salt, an underscore and a checksum:
     * base64url(sha256("<salt>|<prefix><random>")) cut to checksum_length.
     *
     * @param  array<string, mixed>  $def
     */
    private function prefixedToken(array $def): string
    {
        $length = max(8, (int) ($def['length'] ?? 22));
        $value = (string) ($def['prefix'] ?? '').substr(Jose::base64UrlEncode(random_bytes((int) ceil($length * 3 / 4) + 1)), 0, $length);

        $salt = $def['checksum_salt'] ?? null;
        if (! is_string($salt) || $salt === '') {
            return $value;
        }

        return $value.'_'.substr(Jose::base64UrlEncode(hash('sha256', "{$salt}|{$value}", true)), 0, max(4, (int) ($def['checksum_length'] ?? 8)));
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
