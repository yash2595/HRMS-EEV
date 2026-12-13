<?php

namespace App\Services\Realtime;

use App\Models\User;
use App\Services\Desktop\LiveUpdatesService;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * In-memory hub for the WebSocket push channel (Group 6).
 *
 * The payloads are the SAME arrays the SSE feed emits: every push goes
 * through LiveUpdatesService::presenceFor() / orgSnapshot(), so a WebSocket
 * `presence` message is identical to the SSE `presence` event for the same
 * moment (proven by WebSocketLiveHubTest::test_websocket_payload_matches_sse_payload
 * and by the live two-transport comparison in ~/workspace/spec-gaps/g6/).
 *
 * Push model: each connection subscribes to `presence` on connect (its own
 * presence) and may subscribe to `org` (admin org snapshot, permission
 * gated). On every tick the hub re-computes the payloads and pushes only
 * when the MEANINGFUL state changed — presence, clock-in state, session,
 * or today's stored active/idle totals — or when the last push is over 60s
 * old (heartbeat, so clock-derived fields like productive_seconds refresh).
 * The full JSON is never compared: `server_time_utc` and
 * `productive_seconds` move every second, so a naive comparison would
 * re-push on every tick and the socket would just be polling.
 *
 * The hub is transport-agnostic: it only knows WebSocketLiveConnection
 * sinks, so the socket server and the tests share the exact push path.
 */
final class WebSocketLiveHub
{
    /** @var array<string, WebSocketLiveConnection> */
    private array $connections = [];

    /** @var array<string, list<string>> connection id => subscribed channels */
    private array $subscriptions = [];

    /** @var array<string, array<string, string>> connection id => channel => last change-signature sent */
    private array $lastSent = [];

    /** @var array<string, array<string, int>> connection id => channel => unix time of last send */
    private array $lastSentAt = [];

    /** Heartbeat: re-send the snapshot even without a change after this many seconds. */
    private const HEARTBEAT_SECONDS = 60;

    public function __construct(
        private readonly LiveUpdatesService $live,
        private readonly WorkspaceContext $workspace,
    ) {}

    public function connectionCount(): int
    {
        return count($this->connections);
    }

    public function add(WebSocketLiveConnection $connection): void
    {
        $this->connections[$connection->id()] = $connection;
        $this->subscriptions[$connection->id()] = ['presence'];
        $this->lastSent[$connection->id()] = [];
        $connection->send(json_encode([
            'type' => 'welcome',
            'transport' => 'websocket',
            'channels' => ['presence'],
            'server_time_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        // Initial snapshot immediately, so a client never waits a tick.
        $this->publishPresenceFor($connection->user(), true);
    }

    public function remove(string $connectionId): void
    {
        unset($this->connections[$connectionId], $this->subscriptions[$connectionId], $this->lastSent[$connectionId], $this->lastSentAt[$connectionId]);
    }

    public function isSubscribed(string $connectionId, string $channel): bool
    {
        return in_array($channel, $this->subscriptions[$connectionId] ?? [], true);
    }

    /**
     * Handle one decoded text message from a client.
     *
     * Supported: {"action":"subscribe","channel":"org"|"presence"},
     * {"action":"unsubscribe","channel":"..."}, {"action":"ping"}.
     * Unknown / malformed messages get a typed error reply; the connection
     * stays open.
     */
    public function handleMessage(string $connectionId, string $raw): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if ($connection === null) {
            return;
        }
        try {
            $message = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $connection->send(json_encode(['type' => 'error', 'error' => 'invalid_json'], JSON_THROW_ON_ERROR));

            return;
        }
        if (! is_array($message) || ! isset($message['action']) || ! is_string($message['action'])) {
            $connection->send(json_encode(['type' => 'error', 'error' => 'unknown_action'], JSON_THROW_ON_ERROR));

            return;
        }
        $user = $this->freshUser($connection->user());
        if ($user === null) {
            $connection->send(json_encode(['type' => 'error', 'error' => 'unauthenticated'], JSON_THROW_ON_ERROR));

            return;
        }
        match ($message['action']) {
            'subscribe' => $this->subscribe($connection, $user, is_string($message['channel'] ?? null) ? (string) $message['channel'] : ''),
            'unsubscribe' => $this->unsubscribe($connection, is_string($message['channel'] ?? null) ? (string) $message['channel'] : ''),
            'ping' => $connection->send(json_encode([
                'type' => 'pong',
                'server_time_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
            ], JSON_THROW_ON_ERROR)),
            default => $connection->send(json_encode(['type' => 'error', 'error' => 'unknown_action'], JSON_THROW_ON_ERROR)),
        };
    }

    private function subscribe(WebSocketLiveConnection $connection, User $user, string $channel): void
    {
        if (! in_array($channel, ['presence', 'org'], true)) {
            $connection->send(json_encode(['type' => 'error', 'error' => 'unknown_channel'], JSON_THROW_ON_ERROR));

            return;
        }
        if ($channel === 'org' && ! $this->canSeeOrgSnapshot($user)) {
            $connection->send(json_encode(['type' => 'error', 'error' => 'forbidden_channel'], JSON_THROW_ON_ERROR));

            return;
        }
        $id = $connection->id();
        if (! in_array($channel, $this->subscriptions[$id], true)) {
            $this->subscriptions[$id][] = $channel;
        }
        $connection->send(json_encode([
            'type' => 'subscribed',
            'channel' => $channel,
            'server_time_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        if ($channel === 'org') {
            $this->publishOrgSnapshotFor($user, true);
        } else {
            $this->publishPresenceFor($user, true);
        }
    }

    private function unsubscribe(WebSocketLiveConnection $connection, string $channel): void
    {
        $id = $connection->id();
        $this->subscriptions[$id] = array_values(array_filter(
            $this->subscriptions[$id] ?? [],
            static fn (string $subscribed): bool => $subscribed !== $channel,
        ));
        unset($this->lastSent[$id][$channel], $this->lastSentAt[$id][$channel]);
    }

    /**
     * Recompute and push changed payloads for every connection.
     * Returns the number of messages sent this tick.
     */
    public function tick(): int
    {
        $sent = 0;
        foreach (array_keys($this->connections) as $id) {
            $connection = $this->connections[$id] ?? null;
            if ($connection === null) {
                continue;
            }
            $user = $this->freshUser($connection->user());
            if ($user === null) {
                $this->remove($id);

                continue;
            }
            try {
                $sent += $this->publishPresenceFor($user, false, $connection);
                if ($this->isSubscribed($id, 'org')) {
                    $sent += $this->publishOrgSnapshotFor($user, false, $connection);
                }
            } catch (Throwable $e) {
                // One failing connection must never wedge the push loop.
                Log::warning('websocket-live.tick.failed', ['connection' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /**
     * Push the caller's presence payload to all of their connections.
     * With $force=false only a payload whose change-signature differs (or
     * whose last push is over 60s old) is pushed; returns messages sent.
     */
    public function publishPresenceFor(User $user, bool $force = false, ?WebSocketLiveConnection $only = null): int
    {
        $payload = $this->live->presenceFor($user);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = $this->presenceSignature($payload);
        $sent = 0;
        foreach ($this->connectionsForUser($user, $only) as $connection) {
            $id = $connection->id();
            if (! $force && ! $this->shouldSend($id, 'presence', $signature)) {
                continue;
            }
            $connection->send($json);
            $this->lastSent[$id]['presence'] = $signature;
            $this->lastSentAt[$id]['presence'] = CarbonImmutable::now('UTC')->getTimestamp();
            $sent++;
        }

        return $sent;
    }

    public function publishOrgSnapshotFor(User $user, bool $force = false, ?WebSocketLiveConnection $only = null): int
    {
        $payload = $this->live->orgSnapshot($user);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = $this->orgSignature($payload);
        $sent = 0;
        foreach ($this->connectionsForUser($user, $only) as $connection) {
            $id = $connection->id();
            if (! $this->isSubscribed($id, 'org')) {
                continue;
            }
            if (! $force && ! $this->shouldSend($id, 'org', $signature)) {
                continue;
            }
            $connection->send($json);
            $this->lastSent[$id]['org'] = $signature;
            $this->lastSentAt[$id]['org'] = CarbonImmutable::now('UTC')->getTimestamp();
            $sent++;
        }

        return $sent;
    }

    private function shouldSend(string $connectionId, string $channel, string $signature): bool
    {
        if (($this->lastSent[$connectionId][$channel] ?? null) !== $signature) {
            return true;
        }
        $lastAt = $this->lastSentAt[$connectionId][$channel] ?? null;

        return $lastAt === null
            || CarbonImmutable::now('UTC')->getTimestamp() - $lastAt >= self::HEARTBEAT_SECONDS;
    }

    /**
     * Clock-driven fields (server_time_utc, productive_seconds,
     * productivity_percent) are deliberately excluded: they move every
     * second and must not trigger a push on their own.
     *
     * @param array<string, mixed> $payload
     */
    private function presenceSignature(array $payload): string
    {
        return json_encode([
            $payload['presence'] ?? null,
            $payload['last_activity_state'] ?? null,
            $payload['clocked_in'] ?? null,
            $payload['session_id'] ?? null,
            $payload['today']['active_seconds'] ?? null,
            $payload['today']['idle_seconds'] ?? null,
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $payload */
    private function orgSignature(array $payload): string
    {
        return json_encode([
            $payload['counts'] ?? null,
            array_map(
                static fn (array $row): array => [$row['employee_id'] ?? null, $row['idle_since_utc'] ?? null],
                $payload['latest_idle_employees'] ?? [],
            ),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Org-snapshot visibility for a socket connection.
     *
     * The permission check (LiveUpdatesService::canSeeOrgSnapshot) reads the
     * workspace context off the current HTTP request — but the socket server
     * has no HTTP request (and no session to take an active workspace from).
     * So the hub installs each of the user's assigned workspace roles in
     * turn on the shared request attributes, evaluates the check, and
     * restores the previous attributes: the user may see the org snapshot
     * if ANY of their roles grants it. The attributes are request-scoped
     * scratch state; restoring them keeps one connection's context from
     * leaking into the next connection's checks.
     */
    private function canSeeOrgSnapshot(User $user): bool
    {
        $request = app('request');
        $attributes = $request->attributes;
        $keys = ['workspace.user_id', 'workspace.role_id', 'workspace.role_name', 'workspace.invalidated'];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = $attributes->get($key);
        }
        try {
            foreach ($this->workspace->workspacesFor($user) as $workspace) {
                $attributes->set('workspace.user_id', (int) $user->getKey());
                $attributes->set('workspace.role_id', (int) $workspace['id']);
                $attributes->set('workspace.role_name', (string) $workspace['name']);
                $attributes->set('workspace.invalidated', false);
                if ($this->live->canSeeOrgSnapshot($user)) {
                    return true;
                }
            }

            return false;
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    $attributes->remove($key);
                } else {
                    $attributes->set($key, $value);
                }
            }
        }
    }

    /** @return list<WebSocketLiveConnection> */
    private function connectionsForUser(User $user, ?WebSocketLiveConnection $only): array
    {
        if ($only !== null) {
            return [$only];
        }
        $userId = (int) $user->getKey();

        return array_values(array_filter(
            $this->connections,
            static fn (WebSocketLiveConnection $connection): bool => (int) $connection->user()->getKey() === $userId,
        ));
    }

    private function freshUser(User $user): ?User
    {
        return User::query()->whereKey($user->getKey())->first();
    }
}
