<?php

use App\Services\Terminal\BrowserChannel;
use App\Services\Terminal\PodShell;
use App\Services\Terminal\TerminalBridge;
use App\Support\WebSocket\Frame;
use App\Support\WebSocket\Socket;
use Illuminate\Support\Facades\Artisan;

/** A WebSocket that plays back what the other side "sent" and records what it was sent. */
function terminalFakeSocket(): Socket
{
    return new class implements Socket
    {
        /** @var list<Frame> */
        public array $incoming = [];

        /** @var list<string> */
        public array $sent = [];

        public bool $open = true;

        public function sendText(string $payload): void
        {
            $this->sent[] = $payload;
        }

        public function sendBinary(string $payload): void
        {
            $this->sent[] = $payload;
        }

        public function read(): array
        {
            [$frames, $this->incoming] = [$this->incoming, []];

            return $frames;
        }

        public function isOpen(): bool
        {
            return $this->open;
        }

        public function close(): void
        {
            $this->open = false;
        }

        public function stream()
        {
            return null;
        }

        /** @param  array<string, mixed>  $data */
        public function receive(string $event, array $data = [], bool $encoded = false): void
        {
            $this->incoming[] = new Frame(Frame::TEXT, (string) json_encode(['event' => $event, 'data' => $encoded ? json_encode($data) : $data]));
        }

        /** @return list<array{event: string, data: array<string, mixed>}> what was sent on the channel, decoded */
        public function events(): array
        {
            return array_map(fn (string $payload): array => json_decode($payload, true), $this->sent);
        }
    };
}

/** @return array{0: BrowserChannel, 1: Socket} a channel already joined */
function terminalJoinedChannel(): array
{
    $socket = terminalFakeSocket();
    $socket->receive('pusher:connection_established', ['socket_id' => '12.34'], encoded: true);
    $socket->receive('pusher_internal:subscription_succeeded');
    $channel = BrowserChannel::join('ws://reverb:8080', 'app-key', 'private-terminal.abc', fn (string $socketId): string => "app-key:signed-{$socketId}", $socket);

    return [$channel, $socket];
}

test('a frame survives being written and read back, at every length encoding and split across reads', function (int $length): void {
    $payload = str_repeat('é~', intdiv($length, 3)).str_repeat('x', $length % 3);
    $wire = Frame::encode(Frame::BINARY, $payload).Frame::encode(Frame::TEXT, 'next', masked: false);

    $buffer = substr($wire, 0, 5);
    expect(Frame::decode($buffer))->toBeEmpty();

    $buffer .= substr($wire, 5);
    $frames = Frame::decode($buffer);

    expect($frames)->toHaveCount(2)
        ->and($frames[0]->opcode)->toBe(Frame::BINARY)
        ->and($frames[0]->payload)->toBe($payload)
        ->and($frames[1]->payload)->toBe('next')
        ->and($buffer)->toBeEmpty();
})->with([60, 300, 70000]);

test('the runner joins the browser\'s private channel with the signature LaraKube Cloud gave it', function (): void {
    [, $socket] = terminalJoinedChannel();

    expect($socket->events()[0])->toBe(['event' => 'pusher:subscribe', 'data' => ['channel' => 'private-terminal.abc', 'auth' => 'app-key:signed-12.34']]);
});

test('a channel the live-updates server refuses fails with its reason', function (): void {
    $socket = terminalFakeSocket();
    $socket->receive('pusher:connection_established', ['socket_id' => '1.2'], encoded: true);
    $socket->receive('pusher:error', ['message' => 'Invalid signature', 'code' => 4009]);

    BrowserChannel::join('ws://reverb:8080', 'app-key', 'private-terminal.abc', fn (): string => 'bad', $socket);
})->throws(RuntimeException::class, 'Invalid signature');

test('keys typed reach the shell, what it prints reaches the browser in small pieces, and its exit ends the session', function (): void {
    [$channel, $browser] = terminalJoinedChannel();
    $pod = terminalFakeSocket();

    $browser->receive('client-hello', ['cols' => 120, 'rows' => 40]);
    $browser->receive('client-in', ['d' => base64_encode("php artisan about\n")]);
    $pod->incoming[] = new Frame(Frame::BINARY, "\x01".str_repeat('a', 6000).'tail');
    $pod->incoming[] = new Frame(Frame::BINARY, "\x03".json_encode(['status' => 'Success']));

    $result = (new TerminalBridge)->run($channel, new PodShell($pod));

    $events = array_values(array_filter($browser->events(), fn (array $event): bool => str_starts_with($event['event'], 'client-')));
    $printed = implode('', array_map(fn (array $event): string => base64_decode($event['data']['d']), array_values(array_filter($events, fn (array $event): bool => $event['event'] === 'client-out'))));

    expect($result['reason'])->toBe('exit')
        ->and($pod->sent)->toBe(["\x04".json_encode(['Width' => 120, 'Height' => 40]), "\x00php artisan about\n"])
        ->and(array_column($events, 'event'))->toBe(['client-ready', 'client-ready', 'client-out', 'client-out', 'client-end'])
        ->and($printed)->toBe(str_repeat('a', 6000).'tail')
        ->and(max(array_map('strlen', $browser->sent)))->toBeLessThan(10_000)
        ->and(end($events)['data'])->toBe(['reason' => 'exit', 'message' => ''])
        ->and($browser->open)->toBeFalse()
        ->and($pod->open)->toBeFalse();
});

test('a session says why it ended', function (Closure $arrange, string $reason): void {
    [$channel, $browser] = terminalJoinedChannel();
    $pod = terminalFakeSocket();
    $arrange($browser, $pod);

    expect((new TerminalBridge(idleSeconds: 0))->run($channel, new PodShell($pod))['reason'])->toBe($reason);
})->with([
    'the person closed it' => [fn ($browser) => $browser->receive('client-bye'), 'closed'],
    'the image has no shell' => [fn ($browser, $pod) => $pod->incoming[] = new Frame(Frame::BINARY, "\x03".json_encode(['status' => 'Failure', 'message' => 'exec: "sh": executable file not found in $PATH'])), 'no_shell'],
    'the last command failed before exit' => [fn ($browser, $pod) => $pod->incoming[] = new Frame(Frame::BINARY, "\x03".json_encode(['status' => 'Failure', 'message' => 'command terminated with non-zero exit code: 130'])), 'exit'],
    'the pod went away' => [fn ($browser, $pod) => $pod->open = false, 'exit'],
    'the browser went away' => [fn ($browser) => $browser->open = false, 'disconnected'],
    'nothing typed for too long' => [fn () => null, 'idle'],
]);

test('cloud:apps:terminal refuses to start without its session details', function (): void {
    $exit = Artisan::call('cloud:apps:terminal', ['--domain' => 'blog.example.com', '--kubeconfig' => '/nowhere', '--session-file' => '/nowhere.json', '--json' => true]);
    $lines = preg_split('/\R/', trim(Artisan::output())) ?: [];
    $result = (array) json_decode((string) end($lines), true);

    expect($exit)->toBe(1)
        ->and($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('session file is missing');
});

test('the shell shows a prompt of the folder alone, not the pod\'s generated name', function (): void {
    $script = PodShell::COMMAND[2];

    expect($script)->toContain('PROMPT_COMMAND=\'PS1="\w \$ "\' exec bash')
        ->and($script)->toContain('PS1=\'$PWD $ \' exec sh')
        ->and($script)->not->toContain('\h')
        ->and($script)->not->toContain('\u');
});
