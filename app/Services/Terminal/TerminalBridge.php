<?php

namespace App\Services\Terminal;

/**
 * Carries a terminal between a person's browser and a shell in their app until one side ends it:
 * keys typed go to the shell, what it prints goes back, and nothing of either is kept or logged.
 */
final class TerminalBridge
{
    /** Bytes of output per message, kept under the live-updates server's 10 KB message limit once encoded. */
    private const CHUNK = 6000;

    /** Seconds the shell waits for a browser to say hello before giving up. */
    private const UNATTENDED_SECONDS = 90;

    public function __construct(
        private readonly int $idleSeconds = 600,
        private readonly int $maxSeconds = 1800,
    ) {}

    /**
     * @return array{reason: string, message: string, seconds: int} reason is one of: exit, closed, idle, limit,
     *                                                              unattended, disconnected, no_shell, error
     */
    public function run(BrowserChannel $browser, PodShell $shell): array
    {
        $started = $lastTyped = microtime(true);
        $greeted = false;
        $end = null;

        $browser->send('ready');

        while ($end === null) {
            $busy = false;

            foreach ($browser->received() as ['event' => $event, 'data' => $data]) {
                $busy = true;
                if ($event === 'hello' || $event === 'size') {
                    $greeted = true;
                    if ($event === 'hello') {
                        $browser->send('ready');
                    }
                    $shell->resize((int) ($data['cols'] ?? 80), (int) ($data['rows'] ?? 24));
                } elseif ($event === 'in') {
                    $greeted = true;
                    $lastTyped = microtime(true);
                    $shell->type((string) base64_decode((string) ($data['d'] ?? ''), true));
                } elseif ($event === 'bye') {
                    $end = ['closed', ''];
                }
            }

            $output = $shell->output();
            foreach ($output === '' ? [] : str_split($output, self::CHUNK) as $chunk) {
                $busy = true;
                if ($browser->isOpen()) {
                    $browser->send('out', ['d' => base64_encode($chunk)]);
                }
            }

            $now = microtime(true);
            $end ??= match (true) {
                $shell->ended() !== null => $this->shellEnd($shell),
                ! $browser->isOpen() => ['disconnected', ''],
                ! $greeted && $now - $started > self::UNATTENDED_SECONDS => ['unattended', ''],
                $now - $lastTyped > $this->idleSeconds => ['idle', ''],
                $now - $started > $this->maxSeconds => ['limit', ''],
                default => null,
            };

            if ($end === null && ! $busy) {
                $this->wait($browser, $shell);
            }
        }

        if ($browser->isOpen()) {
            $browser->send('end', ['reason' => $end[0], 'message' => $end[1]]);
        }
        $shell->close();
        $browser->close();

        return ['reason' => $end[0], 'message' => $end[1], 'seconds' => (int) round(microtime(true) - $started)];
    }

    /** @return array{0: string, 1: string} */
    private function shellEnd(PodShell $shell): array
    {
        $ended = $shell->ended() ?? ['ok' => true, 'message' => ''];

        return match (true) {
            $ended['ok'] => ['exit', ''],
            $shell->hadNoShell() => ['no_shell', $ended['message']],
            // A shell that ends after its last command failed reports that command's exit code.
            str_contains(strtolower($ended['message']), 'exit code') => ['exit', ''],
            default => ['error', $ended['message']],
        };
    }

    /** Sleeps until either side has something, or a twentieth of a second at most. */
    private function wait(BrowserChannel $browser, PodShell $shell): void
    {
        $read = array_values(array_filter([$browser->stream(), $shell->stream()]));
        if ($read === []) {
            usleep(50_000);

            return;
        }

        $write = $except = null;
        @stream_select($read, $write, $except, 0, 50_000);
    }
}
