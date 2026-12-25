<?php

namespace App\Support\WebSocket;

/**
 * The WebSocket wire format (RFC 6455): one frame out, and as many whole frames as a buffer holds in.
 * A client masks what it sends; a server doesn't.
 */
final class Frame
{
    public const CONTINUATION = 0x0;

    public const TEXT = 0x1;

    public const BINARY = 0x2;

    public const CLOSE = 0x8;

    public const PING = 0x9;

    public const PONG = 0xA;

    public function __construct(
        public readonly int $opcode,
        public readonly string $payload,
        public readonly bool $final = true,
    ) {}

    public static function encode(int $opcode, string $payload, bool $masked = true): string
    {
        $length = strlen($payload);
        $head = chr(0x80 | $opcode);
        $mask = $masked ? 0x80 : 0;

        $head .= match (true) {
            $length < 126 => chr($mask | $length),
            $length < 65536 => chr($mask | 126).pack('n', $length),
            default => chr($mask | 127).pack('J', $length),
        };

        if (! $masked) {
            return $head.$payload;
        }

        $key = random_bytes(4);

        return $head.$key.($payload ^ str_pad('', $length, $key));
    }

    /**
     * Takes the whole frames off the front of the buffer and leaves the rest in it.
     *
     * @return list<self>
     */
    public static function decode(string &$buffer): array
    {
        $frames = [];

        while (($available = strlen($buffer)) >= 2) {
            $first = ord($buffer[0]);
            $second = ord($buffer[1]);
            $masked = ($second & 0x80) !== 0;
            $length = $second & 0x7F;
            $offset = 2;

            if ($length === 126) {
                if ($available < 4) {
                    break;
                }
                $length = unpack('n', substr($buffer, 2, 2))[1];
                $offset = 4;
            } elseif ($length === 127) {
                if ($available < 10) {
                    break;
                }
                $length = unpack('J', substr($buffer, 2, 8))[1];
                $offset = 10;
            }

            $keyLength = $masked ? 4 : 0;
            if ($available < $offset + $keyLength + $length) {
                break;
            }

            $payload = substr($buffer, $offset + $keyLength, $length);
            if ($masked) {
                $payload ^= str_pad('', $length, substr($buffer, $offset, 4));
            }

            $frames[] = new self($first & 0x0F, $payload, ($first & 0x80) !== 0);
            $buffer = substr($buffer, $offset + $keyLength + $length);
        }

        return $frames;
    }
}
