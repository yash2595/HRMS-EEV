<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Desktop\LiveUpdatesService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Real-time updates over Server-Sent Events (audit #11/#20).
 *
 * GET /api/v1/live/updates — Sanctum auth, text/event-stream. Emits a
 * `presence` event for the caller at least every 15s (default tick), plus an
 * `org_snapshot` event per tick for Admin/HR. The existing polling
 * endpoints (15s presence, 30s sync) stay as the fallback — nothing is
 * removed. No new infra, no Reverb/WebSocket: one short-lived query set
 * per tick, then flush.
 *
 * Query params (both optional): `interval_seconds` (1–60, default 15) and
 * `max_events` (1–100; bounds the stream — used by clients that want a
 * single snapshot and by tests, which cannot read an endless stream).
 */
class LiveUpdatesController extends Controller
{
    /**
     * Mint a short-lived Sanctum token for the WebSocket handshake (Group 6).
     *
     * Browsers cannot set an Authorization header on a WebSocket upgrade,
     * so the token travels in the `?token=` query parameter. The token
     * carries only the `live:websocket` ability and expires after
     * `realtime.token_ttl_minutes` (default 60). 503 while the WebSocket
     * channel is disabled — SSE stays the default transport.
     */
    public function websocketToken(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        if (! (bool) config('realtime.enabled', false)) {
            return response()->json([
                'message' => 'The WebSocket live channel is disabled.',
                'code' => 'realtime_websocket_disabled',
            ], 503);
        }
        $ttlMinutes = max(1, (int) config('realtime.token_ttl_minutes', 60));
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes($ttlMinutes);
        $token = $actor->createToken('live-websocket', ['live:websocket'], $expiresAt);

        return response()->json(['data' => [
            'token' => $token->plainTextToken,
            'expires_at_utc' => $expiresAt->toIso8601String(),
            'token_ttl_minutes' => $ttlMinutes,
        ]]);
    }

    public function stream(Request $request, LiveUpdatesService $live): StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'interval_seconds' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'max_events' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $interval = (int) ($data['interval_seconds'] ?? 15);
        // Bounded by default (2026-12-21 slow-loading fix): an endless
        // stream pinned one shared-hosting PHP worker per open tab
        // forever. Emit a few events, close, and tell EventSource to
        // wait 60s before reconnecting; polling carries the UI meanwhile.
        $maxEvents = isset($data['max_events']) ? (int) $data['max_events'] : 4;
        $canSeeOrg = $live->canSeeOrgSnapshot($actor);
        $actorId = (int) $actor->getKey();

        $response = new StreamedResponse(function () use ($live, $actorId, $interval, $maxEvents, $canSeeOrg): void {
            // Re-resolve the actor inside the stream: the request user may be
            // detached by the time the callback runs under some servers.
            $user = User::query()->whereKey($actorId)->first();
            if ($user === null) {
                echo "event: error\ndata: ".json_encode(['error' => 'unauthenticated'], JSON_THROW_ON_ERROR)."\n\n";
                flush();

                return;
            }
            echo "retry: 60000\n\n";
            flush();
            $emitted = 0;
            while ($maxEvents === null || $emitted < $maxEvents) {
                if (connection_aborted()) {
                    break;
                }
                $presence = $live->presenceFor($user);
                echo 'event: presence'."\n".'data: '.json_encode($presence, JSON_THROW_ON_ERROR)."\n\n";
                $emitted++;
                if ($canSeeOrg) {
                    echo 'event: org_snapshot'."\n".'data: '.json_encode($live->orgSnapshot($user), JSON_THROW_ON_ERROR)."\n\n";
                    $emitted++;
                    if ($maxEvents !== null && $emitted >= $maxEvents) {
                        break;
                    }
                }
                if ($maxEvents !== null && $emitted >= $maxEvents) {
                    break;
                }
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
                if ($maxEvents === null || $emitted < $maxEvents) {
                    sleep($interval);
                }
            }
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        });
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-store');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Connection', 'keep-alive');

        return $response;
    }
}
