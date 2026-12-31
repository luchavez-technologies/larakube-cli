<?php

namespace App\Support;

/**
 * Reads the sizes Kubernetes writes for memory, disk and processor time.
 */
final class Quantity
{
    private const array MULTIPLIERS = [
        '' => 1,
        'k' => 1000, 'M' => 1000 ** 2, 'G' => 1000 ** 3, 'T' => 1000 ** 4, 'P' => 1000 ** 5, 'E' => 1000 ** 6,
        'Ki' => 1024, 'Mi' => 1024 ** 2, 'Gi' => 1024 ** 3, 'Ti' => 1024 ** 4, 'Pi' => 1024 ** 5, 'Ei' => 1024 ** 6,
    ];

    /** A memory or disk size as bytes. An unreadable value is 0. */
    public static function bytes(string $quantity): int
    {
        if (preg_match('/^(\d+(?:\.\d+)?)\s*([EPTGM]i?|Ki|k)?$/', trim($quantity), $m) !== 1) {
            return 0;
        }

        return (int) ((float) $m[1] * (self::MULTIPLIERS[$m[2] ?? ''] ?? 1));
    }

    /** Processor time as thousandths of a core: "250m" is 250, "1.5" is 1500. An unreadable value is 0. */
    public static function millicores(string $quantity): int
    {
        if (preg_match('/^(\d+(?:\.\d+)?)(m?)$/', trim($quantity), $m) !== 1) {
            return 0;
        }

        return (int) round((float) $m[1] * ($m[2] === 'm' ? 1 : 1000));
    }

    /** Bytes as whole mebibytes, rounded up, the way a limit is written. */
    public static function mebibytes(int $bytes): string
    {
        return ((int) ceil($bytes / 1024 ** 2)).'Mi';
    }
}
