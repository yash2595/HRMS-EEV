# Real-time push — WebSocket channel (Group 6, PDF §2 + §6)

ADDITIVE ONLY. The WebSocket server sits ALONGSIDE the SSE feed
(`GET /api/v1/live/updates`) and the polling fallback. SSE stays the
default real-time transport; the WebSocket is opt-in and built-but-not-
default until the demo team enables it. Nothing about SSE or polling was
removed or changed.

## Why a dependency-free server

No composer binary exists in this VM, and this worktree shares the main
tree's `vendor/` with an identical `composer.lock` (see
`~/workspace/spec-gaps/g6/bootstrap-g6.php`): adding `laravel/reverb` or
`cboden/ratchet` would need a `composer require` + full vendor install
inside the worktree (lock divergence) plus, for Reverb, broadcasting/queue
infra. Instead the server implements RFC 6455 directly on PHP
`ext-sockets` (present, with `pcntl` + `openssl`) and the frontend uses
the browser-native `WebSocket` — zero new dependencies on either side.

Honest limit: single-process, single-host push. No horizontal scaling, no
Redis pub-sub. Right-sized for the demo; the production follow-up is
Laravel Reverb. The hub payloads and the frontend hook are transport-
agnostic, so swapping the server later does not change clients.

## What it pushes

The SAME payloads SSE emits, built by the same service:

- `presence` — `LiveUpdatesService::presenceFor()` (presence active/idle/
  offline, today's active/idle/productive seconds, session state).
- `org_snapshot` — `LiveUpdatesService::orgSnapshot()` (admin/HR only).

A WebSocket `presence` message is identical to the SSE `presence` event
for the same moment (proven in `WebSocketLiveHubTest::
test_websocket_payload_matches_sse_payload_at_the_same_moment` and by the
live two-transport comparison in `~/workspace/spec-gaps/g6/`).

Push model: the server re-checks presence every tick (default 5s) and
pushes only when the meaningful state changed (presence, clock-in state,
session, today's stored active/idle totals) or when the last push is over
60s old (heartbeat, so clock-derived fields refresh). `server_time_utc`
and `productive_seconds` move every second and deliberately do NOT trigger
a push on their own.

## Auth

Browsers cannot set an `Authorization` header on a WebSocket upgrade, so
the token travels in the `?token=` query parameter:

1. `POST /api/v1/live/websocket-token` (session/Sanctum auth) mints a
   short-lived token (`live:websocket` ability, 60 min). It answers **503**
   (`realtime_websocket_disabled`) while the channel is disabled.
2. The server validates the token with `PersonalAccessToken::findToken`
   + expiry + ability + active account. Missing/bad/expired token, or a
   token without the ability → **HTTP 401** at handshake, socket closed.

## Running it

```bash
# Enable the channel (default: disabled) and start the server.
REALTIME_WEBSOCKET_ENABLED=true php artisan realtime:websocket --host=127.0.0.1 --port=6001 --interval=5
# Bounded run for verification:
php artisan realtime:websocket --port=6001 --max-seconds=120
```

Frontend: set `VITE_REALTIME_WS_URL=ws://127.0.0.1:6001/live` (dev) — with
it unset, the app behaves exactly as before (SSE default). The
`DesktopPresencePanel` uses `useRealtimeLiveUpdates`, which tries the
socket first and falls back to SSE, then polling; the panel shows which
transport is live (`Live · WebSocket` / `Live · SSE` / `Polling every
15 seconds`).

## Files

- `app/Services/Realtime/WebSocketFrame.php` — RFC 6455 frame encoding
- `app/Services/Realtime/WebSocketFrameParser.php` — streaming client-frame parser
- `app/Services/Realtime/WebSocketAuthenticator.php` — Sanctum token → User
- `app/Services/Realtime/WebSocketLiveHub.php` — subscribers, change-detect push
- `app/Services/Realtime/WebSocketLiveServer.php` — TCP server loop
- `app/Console/Commands/ServeWebSocketLiveCommand.php` — `realtime:websocket`
- `app/Http/Controllers/Api/V1/LiveUpdatesController.php` — `websocketToken()`
- `config/realtime.php`, `routes/api.php` (`POST /live/websocket-token`)
- `frontend/src/liveWebSocket.ts` (+ `liveWebSocket.test.ts`)

## Tests

- `tests/Unit/WebSocketFrameTest.php` (9) — handshake key, framing, parser
- `tests/Unit/WebSocketAuthenticatorTest.php` (7) — token accept/reject
- `tests/Feature/WebSocketLiveHubTest.php` (7) — hub push, idle flip,
  steady-state silence, 60s heartbeat, org gating, SSE parity, token endpoint
- Pre-existing SSE tests (`TrackingProductivityTest`, 9) re-run green.
