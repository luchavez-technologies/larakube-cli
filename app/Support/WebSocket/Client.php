<?php

namespace App\Support\WebSocket;

use RuntimeException;

/**
 * A small WebSocket client over a plain PHP stream, for talking to two servers at once from one
 * loop: it never waits in read(), answers pings itself, and joins split messages.
 */
final class Client implements Socket
{
    private string $buffer = '';

    private ?int $partialOpcode = null;

    private string $partial = '';

    private bool $open = true;

    /** @param  resource  $stream */
    private function __construct(private $stream, string $leftover)
    {
        $this->buffer = $leftover;
        stream_set_blocking($this->stream, false);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $ssl  PHP ssl context options, such as cafile or peer_name
     *
     * @throws RuntimeException when the server can't be reached or refuses the upgrade
     */
    public static function connect(string $url, array $headers = [], array $ssl = [], ?string $subprotocol = null, int $timeoutSeconds = 15): self
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if ($host === '' || ! in_array($scheme, ['ws', 'wss', 'http', 'https'], true)) {
            throw new RuntimeException('The address to connect to is not valid.');
        }

        $secure = in_array($scheme, ['wss', 'https'], true);
        $port = (int) ($parts['port'] ?? ($secure ? 443 : 80));
        $target = ($parts['path'] ?? '/').(isset($parts['query']) ? "?{$parts['query']}" : '');
        // An IPv6 host comes bracketed from parse_url, which is what both the socket and Host want.
        $context = stream_context_create($secure ? ['ssl' => ['SNI_enabled' => true, 'peer_name' => trim($host, '[]'), ...$ssl]] : []);

        $stream = @stream_socket_client(($secure ? 'tls' : 'tcp')."://{$host}:{$port}", $errorCode, $error, $timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            throw new RuntimeException("Could not connect to {$host}: ".($error !== '' ? $error : 'no answer'));
        }
        stream_set_timeout($stream, $timeoutSeconds);

        $key = base64_encode(random_bytes(16));
        $request = ["GET {$target} HTTP/1.1", "Host: {$host}".(in_array($port, [80, 443], true) ? '' : ":{$port}"), 'Upgrade: websocket', 'Connection: Upgrade', "Sec-WebSocket-Key: {$key}", 'Sec-WebSocket-Version: 13'];
        if ($subprotocol !== null) {
            $request[] = "Sec-WebSocket-Protocol: {$subprotocol}";
        }
        foreach ($headers as $name => $value) {
            $request[] = "{$name}: {$value}";
        }
        fwrite($stream, implode("\r\n", $request)."\r\n\r\n");

        $response = '';
        while (! str_contains($response, "\r\n\r\n")) {
            $chunk = fread($stream, 4096);
            if ($chunk === false || $chunk === '') {
                fclose($stream);
                throw new RuntimeException("{$host} did not answer the connection request.");
            }
            $response .= $chunk;
        }

        [$head, $leftover] = explode("\r\n\r\n", $response, 2);
        $status = (int) (explode(' ', strtok($head, "\r\n") ?: '')[1] ?? 0);
        $accept = base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if ($status !== 101 || ! str_contains(strtolower($head), strtolower("sec-websocket-accept: {$accept}"))) {
            // A refusal carries its reason in the body, which may not have all arrived yet.
            $body = trim($leftover.(string) @fread($stream, 2048));
            fclose($stream);
            throw new RuntimeException("{$host} refused the connection (HTTP {$status})".($body !== '' ? ': '.substr($body, 0, 400) : '.'));
        }

        return new self($stream, $leftover);
    }

    public function sendText(string $payload): void
    {
        $this->write(Frame::encode(Frame::TEXT, $payload));
    }

    public function sendBinary(string $payload): void
    {
        $this->write(Frame::encode(Frame::BINARY, $payload));
    }

    public function read(): array
    {
        if (! $this->open) {
            return [];
        }

        // Read until the stream is empty: a TLS stream can hold decrypted bytes a select() never reports.
        while (true) {
            $chunk = @fread($this->stream, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->buffer .= $chunk;
        }
        $ended = feof($this->stream);

        $messages = [];
        foreach (Frame::decode($this->buffer) as $frame) {
            switch ($frame->opcode) {
                case Frame::PING:
                    $this->write(Frame::encode(Frame::PONG, $frame->payload));
                    break;
                case Frame::PONG:
                    break;
                case Frame::CLOSE:
                    $this->close();

                    return $messages;
                case Frame::CONTINUATION:
                    $this->partial .= $frame->payload;
                    if ($frame->final && $this->partialOpcode !== null) {
                        $messages[] = new Frame($this->partialOpcode, $this->partial);
                        $this->partialOpcode = null;
                        $this->partial = '';
                    }
                    break;
                default:
                    if ($frame->final) {
                        $messages[] = $frame;
                    } else {
                        $this->partialOpcode = $frame->opcode;
                        $this->partial = $frame->payload;
                    }
            }
        }

        if ($ended) {
            $this->drop();
        }

        return $messages;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function close(): void
    {
        if (! $this->open) {
            return;
        }

        try {
            $this->write(Frame::encode(Frame::CLOSE, pack('n', 1000)));
        } catch (RuntimeException) {
            // Already gone.
        }
        $this->drop();
    }

    public function stream()
    {
        return $this->open ? $this->stream : null;
    }

    private function drop(): void
    {
        if ($this->open) {
            $this->open = false;
            @fclose($this->stream);
        }
    }

    /** Writes all of it, waiting for the socket when it is full. */
    private function write(string $bytes): void
    {
        if (! $this->open) {
            throw new RuntimeException('The connection is closed.');
        }

        $deadline = microtime(true) + 15;
        while ($bytes !== '') {
            $written = @fwrite($this->stream, $bytes);
            if ($written === false || (($written === 0) && (feof($this->stream) || microtime(true) > $deadline))) {
                $this->drop();
                throw new RuntimeException('The connection was lost.');
            }
            $bytes = substr($bytes, $written);
            if ($bytes !== '') {
                $read = null;
                $write = [$this->stream];
                $except = null;
                @stream_select($read, $write, $except, 1);
            }
        }
    }
}
