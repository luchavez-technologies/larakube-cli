<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;

/**
 * The image the backup runs inside the cluster: kubectl, openssl, aws-cli, sqlite3 and
 * GNU tar. Built and published by github.com/luchavez-technologies/larakube-backup-tools;
 * pin an exact release tag, never :latest or :main.
 */
final class BackupTools
{
    public const VERSION = 'v1.1.0';

    public const IMAGE = 'ghcr.io/luchavez-technologies/larakube-backup-tools:'.self::VERSION;

    /**
     * The backup Job already going in a namespace, if there is one. It runs on the server, so it
     * goes on when the command that started it is stopped; asking again follows it instead of
     * reading every volume twice.
     */
    public static function runningJob(string $kubectl, string $namespace): ?string
    {
        $jobs = json_decode(Process::timeout(60)->run("{$kubectl} get jobs -n ".escapeshellarg($namespace).' -o json')->output(), true);

        $name = collect(is_array($jobs) ? (array) ($jobs['items'] ?? []) : [])
            ->filter(fn (mixed $job): bool => is_array($job) && str_starts_with((string) ($job['metadata']['name'] ?? ''), 'larakube-backup-') && (int) ($job['status']['active'] ?? 0) > 0)
            ->sortBy(fn (array $job): string => (string) ($job['metadata']['creationTimestamp'] ?? ''))
            ->value('metadata.name');

        return is_string($name) ? $name : null;
    }
}
