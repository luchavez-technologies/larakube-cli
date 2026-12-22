<?php

namespace App\Support;

/**
 * The image the backup runs inside the cluster: kubectl, openssl, aws-cli, sqlite3 and
 * GNU tar. Built from docker/backup-tools/ (see its README); the version is that folder's
 * VERSION, and a test keeps the two in step.
 */
final class BackupTools
{
    public const VERSION = '1.0.0';

    public const IMAGE = 'ghcr.io/luchavez-technologies/larakube-backup-tools:'.self::VERSION;
}
