<?php

namespace App\Support;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * The few JOSE pieces app secrets need: EC P-256 keys as JWKs, JWK sets, and HS256 / ES256 JSON Web
 * Tokens in the compact form. ES256 signatures are raw r||s (RFC 7518 §3.4), not DER.
 */
final class Jose
{
    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $text): string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/').str_repeat('=', (4 - strlen($text) % 4) % 4), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Not base64url.');
        }

        return $decoded;
    }

    /**
     * A new EC P-256 private key as a JWK, with a random `kid`.
     *
     * @return array{kty: string, crv: string, x: string, y: string, d: string, kid: string}
     */
    public static function ecKeyPair(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('Could not generate an EC P-256 key.');
        }

        $ec = openssl_pkey_get_details($key)['ec'] ?? null;
        if (! is_array($ec)) {
            throw new RuntimeException('Could not read the EC P-256 key.');
        }

        return [
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => self::base64UrlEncode(str_pad((string) $ec['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => self::base64UrlEncode(str_pad((string) $ec['y'], 32, "\0", STR_PAD_LEFT)),
            'd' => self::base64UrlEncode(str_pad((string) $ec['d'], 32, "\0", STR_PAD_LEFT)),
            'kid' => self::uuid(),
        ];
    }

    /**
     * A JWK set built from EC private JWKs and optional symmetric secrets.
     *
     * Private sets carry `d` and may sign; public sets only verify. A symmetric secret is added as
     * an `oct` HS256 key whose `k` is the secret's own bytes, base64url-encoded.
     *
     * @param  list<array<string, string>>  $ecKeys
     * @param  list<string>  $symmetricSecrets
     * @return list<array<string, mixed>>
     */
    public static function keySet(array $ecKeys, array $symmetricSecrets, bool $private): array
    {
        $keys = [];
        foreach ($ecKeys as $jwk) {
            $key = [
                'kty' => 'EC',
                'kid' => $jwk['kid'] ?? '',
                'use' => 'sig',
                'key_ops' => $private ? ['sign', 'verify'] : ['verify'],
                'alg' => 'ES256',
                'ext' => true,
                'crv' => $jwk['crv'] ?? 'P-256',
                'x' => $jwk['x'] ?? '',
                'y' => $jwk['y'] ?? '',
            ];
            if ($private) {
                $key['d'] = $jwk['d'] ?? '';
            }
            $keys[] = $key;
        }

        foreach ($symmetricSecrets as $secret) {
            $keys[] = ['kty' => 'oct', 'k' => self::base64UrlEncode($secret), 'alg' => 'HS256'];
        }

        return $keys;
    }

    /** @param  array<string, mixed>  $claims */
    public static function signHs256(array $claims, string $secret): string
    {
        $input = self::segment(['alg' => 'HS256', 'typ' => 'JWT']).'.'.self::segment($claims);

        return $input.'.'.self::base64UrlEncode(hash_hmac('sha256', $input, $secret, true));
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, string>  $jwk  An EC P-256 private JWK (from ecKeyPair()).
     */
    public static function signEs256(array $claims, array $jwk): string
    {
        $input = self::segment(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $jwk['kid'] ?? '']).'.'.self::segment($claims);

        $der = '';
        if (! openssl_sign($input, $der, self::privateKey($jwk), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the token with ES256.');
        }

        return $input.'.'.self::base64UrlEncode(self::derToRaw($der));
    }

    /** @param  array<string, string>  $jwk */
    public static function verifyEs256(string $token, array $jwk): bool
    {
        [$header, $payload, $signature] = array_pad(explode('.', $token), 3, '');
        $raw = self::base64UrlDecode($signature);
        if (strlen($raw) !== 64) {
            return false;
        }

        $public = openssl_pkey_new(['ec' => [
            'curve_name' => 'prime256v1',
            'x' => self::base64UrlDecode($jwk['x'] ?? ''),
            'y' => self::base64UrlDecode($jwk['y'] ?? ''),
        ]]);

        return $public !== false && openssl_verify("{$header}.{$payload}", self::rawToDer($raw), $public, OPENSSL_ALGO_SHA256) === 1;
    }

    /** @param  array<string, string>  $jwk */
    private static function privateKey(array $jwk): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['ec' => [
            'curve_name' => 'prime256v1',
            'x' => self::base64UrlDecode($jwk['x'] ?? ''),
            'y' => self::base64UrlDecode($jwk['y'] ?? ''),
            'd' => self::base64UrlDecode($jwk['d'] ?? ''),
        ]]);
        if ($key === false) {
            throw new InvalidArgumentException('Not an EC P-256 private JWK.');
        }

        return $key;
    }

    /** @param  array<string, mixed>  $data */
    private static function segment(array $data): string
    {
        return self::base64UrlEncode(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** An ECDSA DER signature (SEQUENCE of two INTEGERs) as raw 32-byte r || s. */
    private static function derToRaw(string $der): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7F : 0);
        $parts = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $int = ltrim(substr($der, $offset + 2, $length), "\0");
            $parts .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $parts;
    }

    private static function rawToDer(string $raw): string
    {
        $int = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\0");
            if ($bytes === '' || ord($bytes[0]) & 0x80) {
                $bytes = "\0".$bytes;
            }

            return "\x02".chr(strlen($bytes)).$bytes;
        };
        $body = $int(substr($raw, 0, 32)).$int(substr($raw, 32, 32));

        return "\x30".chr(strlen($body)).$body;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
