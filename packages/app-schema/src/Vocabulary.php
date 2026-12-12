<?php

namespace LaraKube\AppSchema;

/**
 * The fixed words an app package may use. The LaraKube CLI's generators and
 * allocators read these same lists, so what the schema accepts and what the
 * CLI can actually do never drift apart.
 */
final class Vocabulary
{
    /** Secret kinds whose value is made from other secrets. */
    public const array DERIVED_SECRET_KINDS = ['argon2id', 'jwks', 'jwt'];

    public const array SECRET_KINDS = ['password', 'random_string', 'hex', 'base64', 'uuid', 'rsa', 'pkcs12', 'ec_keypair', 'prefixed_token', 'argon2id', 'jwks', 'jwt'];

    /** Folder names in a `files:` block. */
    public const string FILE_SET_FOLDER_PATTERN = '/^[A-Za-z0-9_-]+$/';

    public const array DATABASE_ENGINES = ['postgres', 'mysql', 'mariadb', 'sqlite'];

    /**
     * The secrets a derived secret is made from.
     *
     * @param  array<string, mixed>  $def
     * @return list<string>
     */
    public static function secretSources(array $def): array
    {
        $names = match ((string) ($def['kind'] ?? '')) {
            'argon2id' => [$def['hash_of'] ?? ''],
            'jwt' => [$def['signed_with'] ?? ''],
            'jwks' => [...(array) ($def['keys'] ?? []), ...(array) ($def['symmetric'] ?? [])],
            default => [],
        };

        return array_values(array_filter(array_map('strval', $names), static fn (string $n): bool => $n !== ''));
    }

    /** A bare, lower-case host name: no scheme, port, path or trailing dot. */
    public static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('#^[a-z]+://#', '', $host);
        $host = (string) preg_replace('#[/:].*$#', '', $host);

        return trim($host, ". \t");
    }
}
