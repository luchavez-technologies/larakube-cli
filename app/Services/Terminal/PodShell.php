<?php

namespace App\Services\Terminal;

use App\Support\WebSocket\Client;
use App\Support\WebSocket\Socket;

/**
 * A shell with a terminal inside one container, over Kubernetes' exec stream. Each message on that
 * stream starts with one byte naming its channel: 0 keys typed, 1 and 2 what the shell prints, 3 how
 * it ended, 4 the terminal's size.
 */
final class PodShell
{
    /**
     * bash when the image has it, otherwise sh. The prompt is the folder and nothing else: an image's own
     * prompt leads with the user and the pod's long generated name, which says nothing to the person and
     * fills a narrow screen. bash gets it through PROMPT_COMMAND, because its startup files set PS1 after us.
     */
    public const COMMAND = ['sh', '-c', 'export TERM=xterm-256color; if command -v bash >/dev/null 2>&1; then PROMPT_COMMAND=\'PS1="\\w \\$ "\' exec bash; else PS1=\'$PWD $ \' exec sh; fi'];

    private const PROTOCOL = 'v4.channel.k8s.io';

    /** @var array{ok: bool, message: string}|null how the shell ended, once it has */
    private ?array $ended = null;

    public function __construct(private readonly Socket $socket) {}

    public static function open(ClusterCredentials $cluster, string $namespace, string $pod, string $container): self
    {
        $query = http_build_query(['container' => $container, 'stdin' => 'true', 'stdout' => 'true', 'stderr' => 'true', 'tty' => 'true']);
        foreach (self::COMMAND as $argument) {
            $query .= '&command='.rawurlencode($argument);
        }
        $url = rtrim($cluster->server, '/').'/api/v1/namespaces/'.rawurlencode($namespace).'/pods/'.rawurlencode($pod)."/exec?{$query}";

        return new self(Client::connect($url, $cluster->headers(), $cluster->ssl(), self::PROTOCOL));
    }

    public function type(string $keys): void
    {
        if ($keys !== '' && $this->socket->isOpen()) {
            $this->socket->sendBinary("\x00".$keys);
        }
    }

    public function resize(int $columns, int $rows): void
    {
        if ($this->socket->isOpen()) {
            $this->socket->sendBinary("\x04".json_encode(['Width' => max(2, min(500, $columns)), 'Height' => max(2, min(300, $rows))]));
        }
    }

    /** What the shell has printed since the last call. Never waits. */
    public function output(): string
    {
        $output = '';
        foreach ($this->socket->read() as $message) {
            $channel = $message->payload === '' ? -1 : ord($message->payload[0]);
            $body = substr($message->payload, 1);

            if ($channel === 1 || $channel === 2) {
                $output .= $body;
            } elseif ($channel === 3 && $body !== '') {
                $status = json_decode($body, true);
                $this->ended = [
                    'ok' => is_array($status) && ($status['status'] ?? '') === 'Success',
                    'message' => is_array($status) ? (string) ($status['message'] ?? '') : $body,
                ];
            }
        }

        if ($this->ended === null && ! $this->socket->isOpen()) {
            $this->ended = ['ok' => true, 'message' => ''];
        }

        return $output;
    }

    /** @return array{ok: bool, message: string}|null */
    public function ended(): ?array
    {
        return $this->ended;
    }

    /** Whether the shell never started because the image has none. */
    public function hadNoShell(): bool
    {
        $message = strtolower($this->ended['message'] ?? '');

        return str_contains($message, 'executable file not found') || str_contains($message, 'no such file or directory');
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
}
