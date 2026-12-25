<?php

namespace App\Support\WebSocket;

/** One side of a WebSocket conversation: send a message, and take what has arrived without waiting. */
interface Socket
{
    public function sendText(string $payload): void;

    public function sendBinary(string $payload): void;

    /**
     * The messages that have arrived since the last call. Never waits.
     *
     * @return list<Frame> text and binary messages only, each whole
     */
    public function read(): array;

    public function isOpen(): bool;

    public function close(): void;

    /** @return resource|null the stream to wait on, when there is one */
    public function stream();
}
