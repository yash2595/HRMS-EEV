<?php

namespace App\Services\Realtime;

use App\Models\User;

/** Minimal sink the hub pushes JSON messages to; the socket server wraps a TCP socket, tests use a fake. */
interface WebSocketLiveConnection
{
    public function id(): string;

    public function user(): User;

    public function send(string $json): void;
}
