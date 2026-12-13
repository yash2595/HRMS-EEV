<?php

namespace App\Console\Commands;

use App\Services\Desktop\LiveUpdatesService;
use App\Services\Employees\WorkspaceContext;
use App\Services\Realtime\WebSocketAuthenticator;
use App\Services\Realtime\WebSocketLiveHub;
use App\Services\Realtime\WebSocketLiveServer;
use Illuminate\Console\Command;

/**
 * Run the real-time WebSocket push server (Group 6).
 *
 * php artisan realtime:websocket --host=127.0.0.1 --port=6001 --interval=5
 *
 * Additive only: this server sits ALONGSIDE the SSE feed
 * (GET /api/v1/live/updates) and the polling fallback; SSE stays the
 * default transport and the frontend only dials this server when
 * VITE_REALTIME_WS_URL is set. Stop with Ctrl-C / SIGTERM, or bound a
 * verification run with --max-seconds.
 */
class ServeWebSocketLiveCommand extends Command
{
    protected $signature = 'realtime:websocket
        {--host= : Bind host (default: config realtime.host)}
        {--port= : Bind port (default: config realtime.port)}
        {--interval= : Presence re-check seconds (default: config realtime.tick_seconds)}
        {--max-seconds=0 : Stop after N seconds (0 = run forever)}';

    protected $description = 'Serve live presence/org updates over WebSocket (alongside SSE)';

    public function handle(WebSocketAuthenticator $authenticator, LiveUpdatesService $live, WorkspaceContext $workspace): int
    {
        $host = (string) ($this->option('host') ?: config('realtime.host', '127.0.0.1'));
        $port = (int) ($this->option('port') ?: config('realtime.port', 6001));
        $interval = (int) ($this->option('interval') ?: config('realtime.tick_seconds', 5));
        $maxSeconds = (int) $this->option('max-seconds');
        $hub = new WebSocketLiveHub($live, $workspace);
        $server = new WebSocketLiveServer(
            $hub,
            $authenticator,
            $host,
            $port,
            max(1, $interval),
            $maxSeconds > 0 ? $maxSeconds : null,
            function (string $message): void {
                $this->line($message);
            },
        );
        $this->info("Starting WebSocket live server on ws://{$host}:{$port} (tick {$interval}s). SSE remains the default transport.");
        $server->run();

        return self::SUCCESS;
    }
}
