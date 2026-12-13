import { useEffect, useRef, useState } from 'react';
import type { QueryClient } from '@tanstack/react-query';
import { api } from './api';
import { liveUpdateQueryKeys, useLiveUpdates, type LiveUpdateStatus } from './liveUpdates';

/**
 * Live updates over WebSocket (Group 6, PDF §2 + §6), ADDITIVE to the SSE
 * feed in liveUpdates.ts.
 *
 * Transport order: WebSocket (opt-in, only when VITE_REALTIME_WS_URL is
 * set) → SSE (default, GET /api/v1/live/updates) → the existing polling
 * refetchIntervals. The WebSocket carries the SAME presence / org_snapshot
 * payloads SSE emits, so an event invalidates the same react-query keys
 * either way. Nothing about SSE or polling is removed or changed here.
 *
 * Auth: browsers cannot set an Authorization header on a WebSocket
 * upgrade, so the client mints a short-lived Sanctum token
 * (POST /api/v1/live/websocket-token, `live:websocket` ability, 1h) and
 * passes it as `?token=`. The server rejects handshakes without a valid
 * token with HTTP 401, and the hook falls back to SSE.
 */

export type RealtimeTransport = 'websocket' | 'sse' | 'polling' | 'unsupported';

export type LiveWebSocketStatus = 'websocket' | 'connecting' | 'unavailable';

/** Human-readable transport indicator for the panels. */
export function realtimeTransportLabel(transport: RealtimeTransport): string {
  switch (transport) {
    case 'websocket':
      return 'Live · WebSocket';
    case 'sse':
      return 'Live · SSE';
    case 'polling':
      return 'Polling every 15 seconds';
    case 'unsupported':
      return 'Live updates unavailable';
  }
}

/** Append the handshake token to the WebSocket URL. */
export function buildLiveWebSocketUrl(baseUrl: string, token: string): string {
  const separator = baseUrl.includes('?') ? '&' : '?';
  return `${baseUrl}${separator}token=${encodeURIComponent(token)}`;
}

/** Mint a short-lived WebSocket token; null when the channel is disabled or the call fails. */
export async function fetchLiveWebSocketToken(): Promise<string | null> {
  try {
    const payload = await api<{ data?: { token?: string } }>('/api/v1/live/websocket-token', { method: 'POST' });
    const token = payload?.data?.token;
    return typeof token === 'string' && token.length > 0 ? token : null;
  } catch {
    return null;
  }
}

function invalidateKeys(client: QueryClient, keys: string[][]): void {
  keys.forEach((key) => {
    void client.invalidateQueries({ queryKey: key }).catch(() => undefined);
  });
}

/**
 * Try the WebSocket push channel. Returns 'websocket' while the socket is
 * open, 'connecting' while the token/socket is being established, and
 * 'unavailable' when no URL is configured, the token cannot be minted, or
 * the socket errors/closes — the caller then falls back to SSE.
 */
export function useLiveWebSocket(
  client: QueryClient,
  defaultKeys: string[][],
  options: { enabled?: boolean; url?: string; getToken?: () => Promise<string | null> } = {},
): LiveWebSocketStatus {
  const enabled = options.enabled ?? true;
  const url = options.url;
  // Start in 'connecting' when a socket will be attempted, so the combined
  // hook does not mount SSE for the first render only to tear it down.
  const [status, setStatus] = useState<LiveWebSocketStatus>(() =>
    enabled && url && typeof WebSocket !== 'undefined' ? 'connecting' : 'unavailable',
  );
  const getTokenRef = useRef(options.getToken);
  getTokenRef.current = options.getToken;

  useEffect(() => {
    if (!enabled || !url || typeof WebSocket === 'undefined') {
      setStatus('unavailable');
      return undefined;
    }
    let closed = false;
    let socket: WebSocket | null = null;
    setStatus('connecting');

    const connect = async () => {
      const token = getTokenRef.current ? await getTokenRef.current() : null;
      if (closed) return;
      if (!token) {
        setStatus('unavailable');
        return;
      }
      try {
        socket = new WebSocket(buildLiveWebSocketUrl(url, token));
      } catch {
        setStatus('unavailable');
        return;
      }
      socket.onopen = () => {
        if (!closed) setStatus('websocket');
      };
      socket.onmessage = (event) => {
        let payload: unknown = null;
        try {
          payload = JSON.parse(typeof event.data === 'string' ? event.data : '') as unknown;
        } catch {
          payload = null;
        }
        if (payload && typeof payload === 'object' && !Array.isArray(payload)) {
          const type = (payload as Record<string, unknown>).type;
          // Control frames (welcome / subscribed / pong) are not data.
          if (type === 'welcome' || type === 'subscribed' || type === 'pong') return;
        }
        const keys = liveUpdateQueryKeys(payload);
        invalidateKeys(client, keys.length > 0 ? keys : defaultKeys);
      };
      socket.onerror = () => {
        if (!closed) setStatus('unavailable');
      };
      socket.onclose = () => {
        if (!closed) setStatus('unavailable');
      };
    };

    void connect();
    return () => {
      closed = true;
      try {
        socket?.close();
      } catch {
        /* Socket already closed. */
      }
    };
    // getToken is read through a ref so a new callback identity does not
    // re-dial; defaultKeys/url are stable per caller (see liveUpdates.ts).
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [client, enabled, url]);

  return status;
}

/**
 * Combined real-time hook: WebSocket first (when configured), SSE once the
 * socket is definitively unavailable, polling when neither is available.
 * The SSE hook is mounted with `enabled` tied to the socket state, so
 * exactly one push transport is live at a time and the SSE path is
 * untouched when no WS URL is configured.
 */
export function useRealtimeLiveUpdates(
  client: QueryClient,
  defaultKeys: string[][],
  options: { enabled?: boolean; wsUrl?: string; getToken?: () => Promise<string | null> } = {},
): { transport: RealtimeTransport; sseStatus: LiveUpdateStatus; wsStatus: LiveWebSocketStatus } {
  const enabled = options.enabled ?? true;
  const wsStatus = useLiveWebSocket(client, defaultKeys, {
    enabled,
    url: options.wsUrl,
    getToken: options.getToken,
  });
  const wsLive = wsStatus === 'websocket';
  // SSE mounts only once the socket is definitively unavailable (never
  // configured, token refused, or errored/closed) — not while it is still
  // connecting — so exactly one push transport is ever live at a time.
  const sseStatus = useLiveUpdates(client, defaultKeys, { enabled: enabled && wsStatus === 'unavailable' });

  let transport: RealtimeTransport;
  if (!enabled) {
    transport = 'unsupported';
  } else if (wsLive) {
    transport = 'websocket';
  } else if (sseStatus === 'live') {
    transport = 'sse';
  } else {
    transport = sseStatus;
  }

  return { transport, sseStatus, wsStatus };
}
