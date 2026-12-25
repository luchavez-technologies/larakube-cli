<?php

namespace App\Services\Terminal;

use App\Support\WebSocket\Client;
use App\Support\WebSocket\Socket;
use Closure;
use RuntimeException;

/**
 * The private channel on LaraKube Cloud's live-updates server (Pusher protocol) that the person's
 * browser is also on. Messages one side sends here reach the other side directly.
 */
final class BrowserChannel
{
    private const KEEP_ALIVE_SECONDS = 20;

    private float $lastSent;

    /** @var list<array{event: string, data: array<string, mixed>}> read off the wire, not yet handed on */
    private array $pending = [];

    private function __construct(private readonly Socket $socket, private readonly string $channel)
    {
        $this->lastSent = microtime(true);
    }

    /**
     * @param  Closure(string $socketId): string  $authorize  asks LaraKube Cloud to sign this connection onto the channel
     *
     * @throws RuntimeException when the channel can't be joined
     */
    public static function join(string $url, string $appKey, string $channel, Closure $authorize, ?Socket $socket = null): self
    {
        $socket ??= Client::connect(rtrim($url, '/').'/app/'.rawurlencode($appKey).'?protocol=7&client=larakube-runner&version=1');
        $self = new self($socket, $channel);

        $established = $self->waitFor('pusher:connection_established');
        $socketId = (string) ($established['socket_id'] ?? '');
        if ($socketId === '') {
            throw new RuntimeException('The live-updates server gave no connection id.');
        }

        $self->push('pusher:subscribe', ['channel' => $channel, 'auth' => $authorize($socketId)], withChannel: false);
        $self->waitFor('pusher_internal:subscription_succeeded');

        return $self;
    }

    /** @param  array<string, mixed>  $data */
    public function send(string $event, array $data = []): void
    {
        $this->push("client-{$event}", $data === [] ? ['ok' => true] : $data);
    }

    /**
     * What the browser has sent since the last call. Never waits.
     *
     * @return list<array{event: string, data: array<string, mixed>}> with the "client-" prefix removed
     */
    public function received(): array
    {
        $events = [];
        foreach ($this->messages() as $message) {
            if ($message['event'] === 'pusher:ping') {
                $this->push('pusher:pong', [], withChannel: false);
            } elseif (str_starts_with($message['event'], 'client-')) {
                $events[] = ['event' => substr($message['event'], 7), 'data' => $message['data']];
            }
        }

        if ($this->socket->isOpen() && microtime(true) - $this->lastSent > self::KEEP_ALIVE_SECONDS) {
            $this->push('pusher:ping', [], withChannel: false);
        }

        return $events;
    }

    public function isOpen(): bool
    {
        return $this->socket->isOpen();
    }

    public function close(): void
    {
        $this->socket->close();
    }

    /** @return resource|null */
    public function stream()
    {
        return $this->socket->stream();
    }

    /** @return list<array{event: string, data: array<string, mixed>}> every message waiting, in the order it arrived */
    private function messages(): array
    {
        $this->fill();
        [$messages, $this->pending] = [$this->pending, []];

        return $messages;
    }

    private function fill(): void
    {
        foreach ($this->socket->read() as $frame) {
            $message = json_decode($frame->payload, true);
            if (! is_array($message) || ! is_string($message['event'] ?? null)) {
                continue;
            }
            // The server's own messages carry their data as a JSON string; a client's carry it as is.
            $data = $message['data'] ?? [];
            if (is_string($data)) {
                $data = json_decode($data, true);
            }
            $this->pending[] = ['event' => $message['event'], 'data' => is_array($data) ? $data : []];
        }
    }

    /** @return array<string, mixed> the data of the awaited message */
    private function waitFor(string $event, int $seconds = 15): array
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline && $this->socket->isOpen()) {
            $this->fill();
            // One at a time: what arrives with the awaited message stays for whoever reads next.
            while (($message = array_shift($this->pending)) !== null) {
                if ($message['event'] === $event) {
                    return $message['data'];
                }
                if ($message['event'] === 'pusher:error') {
                    throw new RuntimeException('The live-updates server refused: '.(string) ($message['data']['message'] ?? 'unknown reason'));
                }
            }
            usleep(20_000);
        }

        throw new RuntimeException('The live-updates server did not answer in time.');
    }

    /** @param  array<string, mixed>  $data */
    private function push(string $event, array $data, bool $withChannel = true): void
    {
        $this->socket->sendText((string) json_encode(array_filter([
            'event' => $event,
            'channel' => $withChannel ? $this->channel : null,
            'data' => $data === [] ? (object) [] : $data,
        ], fn (mixed $value): bool => $value !== null)));
        $this->lastSent = microtime(true);
    }
}
