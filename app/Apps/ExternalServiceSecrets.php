<?php

namespace App\Apps;

use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;

/**
 * A service an app reaches outside its server (a managed database, a bucket at a storage provider)
 * arrives at install with its secret values. Each goes into a Secret beside the app, and what is
 * kept about the install names only that Secret, never the values.
 */
final class ExternalServiceSecrets
{
    /**
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, string>  $labels
     * @return array<string, array<string, mixed>> the bindings, with secret values replaced by where they are kept
     */
    public static function sync(Kubectl $kubectl, string $namespace, AppSpec $spec, string $instance, array $bindings, array $labels): array
    {
        $clean = [];
        foreach ($bindings as $service => $binding) {
            $entry = $binding;
            if (($entry['source'] ?? 'commons') !== 'external') {
                $clean[$service] = $entry;

                continue;
            }

            if (is_string($entry['password'] ?? null) && $entry['password'] !== '') {
                $secretName = (string) ($entry['password_secret_name'] ?? $spec->tokenName("external-{$service}", $instance));
                $secretKey = (string) ($entry['password_secret_key'] ?? 'password');
                $kubectl->putSecret($namespace, $secretName, [$secretKey => $entry['password']], $labels);
                $entry['password_secret_name'] = $secretName;
                $entry['password_secret_key'] = $secretKey;
            }

            // A bucket's key pair, under the names the packages read.
            if (is_string($entry['access_key'] ?? null) && $entry['access_key'] !== '' && is_string($entry['secret_key'] ?? null) && $entry['secret_key'] !== '') {
                $secretName = (string) ($entry['credentials_secret'] ?? $spec->tokenName("external-{$service}", $instance));
                $kubectl->putSecret($namespace, $secretName, [
                    (string) ($entry['access_key_key'] ?? 'AWS_ACCESS_KEY_ID') => $entry['access_key'],
                    (string) ($entry['secret_key_key'] ?? 'AWS_SECRET_ACCESS_KEY') => $entry['secret_key'],
                ], $labels);
                $entry['credentials_secret'] = $secretName;
            }

            // A bucket whose key the server already holds: say where, as the first install did.
            if (filled($entry['bucket'] ?? null) && blank($entry['credentials_secret'] ?? null)) {
                $entry['credentials_secret'] = $spec->tokenName("external-{$service}", $instance);
            }

            unset($entry['password'], $entry['access_key'], $entry['secret_key']);
            $clean[$service] = $entry;
        }

        return $clean;
    }
}
