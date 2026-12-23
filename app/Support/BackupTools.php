<?php

namespace App\Support;

/**
 * The image the backup runs inside the cluster: kubectl, openssl, aws-cli, sqlite3 and
 * GNU tar. Built and published by github.com/luchavez-technologies/larakube-backup-tools;
 * pin an exact release tag, never :latest or :main.
 */
final class BackupTools
{
    public const VERSION = 'v1.1.0';

    public const IMAGE = 'ghcr.io/luchavez-technologies/larakube-backup-tools:'.self::VERSION;
}
