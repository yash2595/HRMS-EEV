<?php

/**
 * Real-time WebSocket push channel (Group 6, PDF §2 + §6).
 *
 * ADDITIVE ONLY: the WebSocket server sits ALONGSIDE the SSE feed
 * (GET /api/v1/live/updates) and the polling fallback. SSE stays the
 * default real-time transport; the frontend only dials the WebSocket when
 * VITE_REALTIME_WS_URL is set, and falls back to SSE when the socket is
 * unavailable. `enabled` gates the token endpoint
 * (POST /api/v1/live/websocket-token): while false the endpoint answers
 * 503 and no WebSocket client can mint a token.
 */
return [
    'enabled' => env('REALTIME_WEBSOCKET_ENABLED', false),

    'host' => env('REALTIME_WEBSOCKET_HOST', '127.0.0.1'),

    'port' => (int) env('REALTIME_WEBSOCKET_PORT', 6001),

    /** Presence re-check interval (seconds) for the server tick loop. */
    'tick_seconds' => (int) env('REALTIME_WEBSOCKET_TICK_SECONDS', 5),

    /** Query parameter carrying the Sanctum token on the WS handshake. */
    'token_param' => 'token',

    /** Lifetime (minutes) of tokens minted for WebSocket clients. */
    'token_ttl_minutes' => (int) env('REALTIME_WEBSOCKET_TOKEN_TTL_MINUTES', 60),
];
