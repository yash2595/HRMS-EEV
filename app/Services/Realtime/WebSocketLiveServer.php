<?php

namespace App\Services\Realtime;

use App\Models\User;
use RuntimeException;
use Throwable;

/**
 * Single-process RFC 6455 WebSocket server for the live push channel.
 *
 * Listens on tcp://host:port, performs the HTTP Upgrade handshake, rejects
 * unauthenticated handshakes with HTTP 401 (no socket is opened for them),
 * then hands authenticated sockets to WebSocketLiveHub, which pushes the
 * same presence/org_snapshot payloads the SSE feed emits. A tick loop
 * (default 5s) re-computes presence per connection; the hub only sends on
 * change. Ping frames go out every 30s; a missed pong does not kill the
 * socket — the next failed write does.
 *
 * Single-process by design (see docs/realtime-websocket.md): one host, one
 * port, no Redis pub-sub. The loop never dies on one bad client or one
 * failed tick — errors are logged and the connection/tick is skipped.
 * Stop with SIGTERM/SIGINT, or --max-seconds for bounded verification runs.
 */
final class WebSocketLiveServer
{
    /** @var array<int, array{socket: mixed, handshook: bool, buffer: string, parser: WebSocketFrameParser, connection: WebSocketLiveConnection|null, last_ping_at: int}> */
    private array $clients = [];

    private bool $stopping = false;

    /** @var callable(string): void */
    private $log;

    public function __construct(
        private readonly WebSocketLiveHub $hub,
        private readonly WebSocketAuthenticator $authenticator,
        private readonly string $host,
        private readonly int $port,
        private readonly int $tickSeconds = 5,
        private readonly ?int $maxSeconds = null,
        ?callable $logger = null,
    ) {
        $this->log = $logger ?? static function (string $message): void {
            fwrite(STDOUT, '[' . date('c') . '] ' . $message . PHP_EOL);
        };
    }

    public function run(): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->requestStop('SIGTERM'));
            pcntl_signal(SIGINT, fn () => $this->requestStop('SIGINT'));
        }
        $server = @stream_socket_server("tcp://{$this->host}:{$this->port}", $errno, $error);
        if ($server === false) {
            throw new RuntimeException("WebSocket server could not bind tcp://{$this->host}:{$this->port}: {$error} ({$errno})");
        }
        stream_set_blocking($server, false);
        ($this->log)("websocket-live listening on ws://{$this->host}:{$this->port} (tick {$this->tickSeconds}s)");

        $startedAt = time();
        $lastTickAt = time();
        $lastPingAt = time();
        while (! $this->stopping) {
            if ($this->maxSeconds !== null && time() - $startedAt >= $this->maxSeconds) {
                ($this->log)('websocket-live stopping after max-seconds=' . $this->maxSeconds);
                break;
            }
            $read = [$server];
            foreach ($this->clients as $client) {
                $read[] = $client['socket'];
            }
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready === false) {
                break;
            }
            if ($ready > 0) {
                foreach ($read as $socket) {
                    try {
                        if ($socket === $server) {
                            $this->accept($server);
                        } else {
                            $this->readFromClient($socket);
                        }
                    } catch (Throwable $e) {
                        // One bad client must never kill the push server.
                        ($this->log)('websocket-live client error: ' . $e->getMessage());
                        if ($socket !== $server) {
                            $this->dropClient((int) $socket);
                        }
                    }
                }
            }
            $now = time();
            if ($now - $lastTickAt >= $this->tickSeconds) {
                $lastTickAt = $now;
                try {
                    $sent = $this->hub->tick();
                    if ($sent > 0) {
                        ($this->log)("websocket-live tick: pushed {$sent} message(s) to {$this->hub->connectionCount()} connection(s)");
                    }
                } catch (Throwable $e) {
                    ($this->log)('websocket-live tick failed: ' . $e->getMessage());
                }
            }
            if ($now - $lastPingAt >= 30) {
                $lastPingAt = $now;
                foreach (array_keys($this->clients) as $key) {
                    $this->sendRaw($key, WebSocketFrame::encodePing(''));
                }
            }
        }
        foreach (array_keys($this->clients) as $key) {
            $this->dropClient($key);
        }
        fclose($server);
        ($this->log)('websocket-live stopped');
    }

    private function requestStop(string $signal): void
    {
        ($this->log)("websocket-live received {$signal}, stopping");
        $this->stopping = true;
    }

    private function accept(mixed $server): void
    {
        $socket = @stream_socket_accept($server, 0);
        if ($socket === false) {
            return;
        }
        stream_set_blocking($socket, false);
        $key = (int) $socket;
        $this->clients[$key] = [
            'socket' => $socket,
            'handshook' => false,
            'buffer' => '',
            'parser' => new WebSocketFrameParser(),
            'connection' => null,
            'last_ping_at' => time(),
        ];
    }

    private function readFromClient(mixed $socket): void
    {
        $key = (int) $socket;
        $client = $this->clients[$key] ?? null;
        if ($client === null) {
            return;
        }
        $chunk = @fread($socket, 65536);
        if ($chunk === false || ($chunk === '' && feof($socket))) {
            $this->dropClient($key);

            return;
        }
        if ($chunk === '') {
            return;
        }
        if (! $client['handshook']) {
            $this->clients[$key]['buffer'] .= $chunk;
            $this->tryHandshake($key);

            return;
        }
        try {
            $frames = $client['parser']->feed($chunk);
        } catch (Throwable $e) {
            ($this->log)('websocket-live protocol error: ' . $e->getMessage());
            $this->sendRaw($key, WebSocketFrame::encodeClose(1002, 'Protocol error'));
            $this->dropClient($key);

            return;
        }
        foreach ($frames as $frame) {
            match ($frame['opcode']) {
                WebSocketFrame::OPCODE_CLOSE => $this->dropClient($key),
                WebSocketFrame::OPCODE_PING => $this->sendRaw($key, WebSocketFrame::encodePong($frame['payload'])),
                WebSocketFrame::OPCODE_PONG => null,
                WebSocketFrame::OPCODE_TEXT => $this->handleText($key, $frame['payload']),
                default => null,
            };
            if (! isset($this->clients[$key])) {
                return;
            }
        }
    }

    private function tryHandshake(int $key): void
    {
        $client = $this->clients[$key] ?? null;
        if ($client === null) {
            return;
        }
        $buffer = $client['buffer'];
        $end = strpos($buffer, "\r\n\r\n");
        if ($end === false) {
            if (strlen($buffer) > 8192) {
                $this->dropClient($key);
            }

            return;
        }
        $head = substr($buffer, 0, $end);
        $lines = explode("\r\n", $head);
        $requestLine = array_shift($lines);
        $headers = [];
        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        $requestTarget = explode(' ', (string) $requestLine)[1] ?? '/';
        $wsKey = $headers['sec-websocket-key'] ?? null;
        $upgrade = strtolower($headers['upgrade'] ?? '');
        if ($wsKey === null || $wsKey === '' || $upgrade !== 'websocket') {
            $this->sendHttp($key, "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n" . json_encode(['error' => 'websocket_upgrade_required'], JSON_THROW_ON_ERROR));
            $this->dropClient($key);

            return;
        }
        $user = $this->authenticator->resolveUserFromRequestTarget((string) $requestTarget);
        if ($user === null) {
            $this->sendHttp($key, "HTTP/1.1 401 Unauthorized\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n" . json_encode(['error' => 'unauthenticated', 'code' => 'websocket_unauthenticated'], JSON_THROW_ON_ERROR));
            ($this->log)('websocket-live rejected unauthenticated handshake');
            $this->dropClient($key);

            return;
        }
        $accept = WebSocketFrame::acceptKey($wsKey);
        $this->sendHttp($key, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
        $this->clients[$key]['handshook'] = true;
        $this->clients[$key]['buffer'] = substr($buffer, $end + 4);
        $connection = new SocketLiveConnection($key, $user, $client['socket']);
        $this->clients[$key]['connection'] = $connection;
        $this->hub->add($connection);
        ($this->log)("websocket-live client #{$key} connected as user {$user->getKey()}");
        $leftover = $this->clients[$key]['buffer'] ?? '';
        if ($leftover !== '') {
            $this->clients[$key]['buffer'] = '';
            $this->readFromClient($client['socket']);
        }
    }

    private function handleText(int $key, string $payload): void
    {
        $client = $this->clients[$key] ?? null;
        $connection = $client['connection'] ?? null;
        if ($connection === null) {
            return;
        }
        try {
            $this->hub->handleMessage($connection->id(), $payload);
        } catch (Throwable $e) {
            ($this->log)('websocket-live message handling failed: ' . $e->getMessage());
        }
    }

    private function sendRaw(int $key, string $bytes): void
    {
        $client = $this->clients[$key] ?? null;
        if ($client === null) {
            return;
        }
        if (@fwrite($client['socket'], $bytes) === false) {
            $this->dropClient($key);
        }
    }

    private function sendHttp(int $key, string $response): void
    {
        $client = $this->clients[$key] ?? null;
        if ($client === null) {
            return;
        }
        @fwrite($client['socket'], $response);
    }

    private function dropClient(int $key): void
    {
        $client = $this->clients[$key] ?? null;
        if ($client === null) {
            return;
        }
        if ($client['connection'] !== null) {
            $this->hub->remove($client['connection']->id());
        }
        @fclose($client['socket']);
        unset($this->clients[$key]);
    }
}

/** Socket-backed hub connection; `send()` frames the JSON as a server text frame. */
final class SocketLiveConnection implements WebSocketLiveConnection
{
    public function __construct(
        private readonly int $key,
        private readonly User $user,
        private readonly mixed $socket,
    ) {}

    public function id(): string
    {
        return 'ws-' . $this->key;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function send(string $json): void
    {
        @fwrite($this->socket, WebSocketFrame::encodeText($json));
    }
}
