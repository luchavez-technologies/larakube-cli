<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Key pairs in the format of `age` (https://age-encryption.org/v1), the tool a renter's backups
 * are encrypted with. The server keeps only the recipient (public key), so it can lock backups
 * but never unlock them; the identity (secret key) is shown to the person once and never stored.
 *
 * An identity is 32 random bytes; its recipient is their X25519 public key. Both are written in
 * Bech32 (BIP 173), as `age-keygen` writes them. Making a pair needs no `age` binary; decrypting
 * does, on the operator's machine.
 */
final class AgeKeys
{
    private const string CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    private const string IDENTITY_HRP = 'age-secret-key-';

    private const string RECIPIENT_HRP = 'age';

    /** @return array{identity: string, recipient: string} */
    public static function generate(): array
    {
        $secret = random_bytes(SODIUM_CRYPTO_SCALARMULT_SCALARBYTES);

        try {
            return [
                'identity' => self::identityFromSecret($secret),
                'recipient' => self::recipientFromSecret($secret),
            ];
        } finally {
            sodium_memzero($secret);
        }
    }

    /** The recipient an identity locks for, as `age-keygen -y` prints it. */
    public static function recipientFor(string $identity): string
    {
        $decoded = self::decode(strtolower(trim($identity)));
        if ($decoded === null || $decoded['hrp'] !== self::IDENTITY_HRP || strlen($decoded['bytes']) !== SODIUM_CRYPTO_SCALARMULT_SCALARBYTES) {
            throw new InvalidArgumentException('Not an age identity (AGE-SECRET-KEY-1…).');
        }

        return self::recipientFromSecret($decoded['bytes']);
    }

    public static function isRecipient(string $value): bool
    {
        $decoded = self::decode(trim($value));

        return $decoded !== null
            && $decoded['hrp'] === self::RECIPIENT_HRP
            && strlen($decoded['bytes']) === SODIUM_CRYPTO_SCALARMULT_BYTES;
    }

    public static function identityFromSecret(string $secret): string
    {
        return strtoupper(self::encode(self::IDENTITY_HRP, $secret));
    }

    public static function recipientFromSecret(string $secret): string
    {
        return self::encode(self::RECIPIENT_HRP, sodium_crypto_scalarmult_base($secret));
    }

    private static function encode(string $hrp, string $bytes): string
    {
        $data = self::convertBits(array_values(unpack('C*', $bytes) ?: []), 8, 5, true);
        $checksum = self::checksum($hrp, $data);

        $out = $hrp.'1';
        foreach ([...$data, ...$checksum] as $value) {
            $out .= self::CHARSET[$value];
        }

        return $out;
    }

    /** @return array{hrp: string, bytes: string}|null */
    private static function decode(string $value): ?array
    {
        // Bech32 is all one case; age writes identities upper case and recipients lower case.
        if ($value !== strtolower($value) && $value !== strtoupper($value)) {
            return null;
        }

        $value = strtolower($value);
        $separator = strrpos($value, '1');
        if ($separator === false || $separator < 1 || strlen($value) - $separator - 1 < 6) {
            return null;
        }

        $hrp = substr($value, 0, $separator);
        $data = [];
        foreach (str_split(substr($value, $separator + 1)) as $char) {
            $index = strpos(self::CHARSET, $char);
            if ($index === false) {
                return null;
            }
            $data[] = $index;
        }

        if (self::polymod([...self::expandHrp($hrp), ...$data]) !== 1) {
            return null;
        }

        $bytes = self::convertBits(array_slice($data, 0, -6), 5, 8, false);
        if ($bytes === null) {
            return null;
        }

        return ['hrp' => $hrp, 'bytes' => pack('C*', ...$bytes)];
    }

    /**
     * @param  list<int>  $data
     * @return list<int>
     */
    private static function checksum(string $hrp, array $data): array
    {
        $polymod = self::polymod([...self::expandHrp($hrp), ...$data, 0, 0, 0, 0, 0, 0]) ^ 1;

        $checksum = [];
        for ($i = 0; $i < 6; $i++) {
            $checksum[] = ($polymod >> (5 * (5 - $i))) & 31;
        }

        return $checksum;
    }

    /** @param list<int> $values */
    private static function polymod(array $values): int
    {
        $generator = [0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3];
        $checksum = 1;

        foreach ($values as $value) {
            $top = $checksum >> 25;
            $checksum = (($checksum & 0x1FFFFFF) << 5) ^ $value;
            for ($i = 0; $i < 5; $i++) {
                if ((($top >> $i) & 1) === 1) {
                    $checksum ^= $generator[$i];
                }
            }
        }

        return $checksum;
    }

    /** @return list<int> */
    private static function expandHrp(string $hrp): array
    {
        $chars = array_values(unpack('C*', $hrp) ?: []);

        return [
            ...array_map(fn (int $c): int => $c >> 5, $chars),
            0,
            ...array_map(fn (int $c): int => $c & 31, $chars),
        ];
    }

    /**
     * @param  list<int>  $data
     * @return ($pad is true ? list<int> : list<int>|null)
     */
    private static function convertBits(array $data, int $from, int $to, bool $pad): ?array
    {
        $accumulator = 0;
        $bits = 0;
        $out = [];
        $max = (1 << $to) - 1;

        foreach ($data as $value) {
            $accumulator = ($accumulator << $from) | $value;
            $bits += $from;
            while ($bits >= $to) {
                $bits -= $to;
                $out[] = ($accumulator >> $bits) & $max;
            }
        }

        if ($pad) {
            if ($bits > 0) {
                $out[] = ($accumulator << ($to - $bits)) & $max;
            }
        } elseif ($bits >= $from || (($accumulator << ($to - $bits)) & $max) !== 0) {
            return null;
        }

        return $out;
    }
}
