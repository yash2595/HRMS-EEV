import { useEffect, useState } from 'react';
import type { QueryClient } from '@tanstack/react-query';

/**
 * Live updates over Server-Sent Events (GET /api/v1/live/updates), with the
 * existing polling behaviour kept as the fallback. SSE is ADDITIVE: every
 * query that polls today keeps polling exactly as before, and an SSE event
 * only triggers an early refetch of the same query keys.
 *
 * No WebSocket is used anywhere — the shipped approach is SSE + polling.
 */

export type LiveUpdateStatus = 'live' | 'polling' | 'unsupported';

export const LIVE_UPDATES_URL = '/api/v1/live/updates';

/** Query-key prefixes invalidated when an event of the given type arrives. */
export function liveUpdateQueryKeys(event: unknown): string[][] {
  const record = event && typeof event === 'object' && !Array.isArray(event)
    ? (event as Record<string, unknown>)
    : {};
  // The backend may name the keys to refresh explicitly; honour that first.
  const explicit = record.invalidate;
  if (Array.isArray(explicit)) {
    const keys = explicit
      .filter((key): key is string => typeof key === 'string' && key.trim().length > 0)
      .map((key) => [key.trim()]);
    if (keys.length > 0) return keys;
  }
  const type = typeof record.type === 'string' ? record.type.toLowerCase() : '';
  const eventName = typeof record.event === 'string' ? record.event.toLowerCase() : '';
  const kind = type || eventName;
  if (kind.includes('org_snapshot') || kind.includes('org-snapshot')) {
    return [
      ['desktop-presence-dashboard'],
      ['desktop-live-presence'],
      ['workspace-dashboard'],
      ['employee-dashboard-days'],
    ];
  }
  if (kind.includes('presence') || kind.includes('desktop')) {
    return [
      ['desktop-presence-dashboard'],
      ['desktop-live-presence'],
      ['employee-dashboard-desktop-presence'],
      ['desktop-readiness-status'],
    ];
  }
  if (kind.includes('activity') || kind.includes('work-mode') || kind.includes('work_mode') || kind.includes('idle')) {
    return [
      ['employee-daily-activity'],
      ['employee-dashboard-days'],
      ['employee-current-work-mode'],
      ['monthly-analytics'],
    ];
  }
  if (kind.includes('dashboard')) {
    return [['workspace-dashboard'], ['employee-daily-activity'], ['employee-dashboard-days']];
  }
  if (kind.includes('monthly') || kind.includes('analytics')) {
    return [['monthly-analytics']];
  }
  if (kind.includes('attendance')) {
    return [['employee-dashboard-days'], ['workspace-dashboard']];
  }
  // Unknown / heartbeat events: refresh the caller's default keys.
  return [];
}

function invalidateKeys(client: QueryClient, keys: string[][]): void {
  keys.forEach((key) => {
    void client.invalidateQueries({ queryKey: key }).catch(() => undefined);
  });
}

/**
 * Subscribe to the SSE live-updates stream. On every event, invalidate the
 * matching react-query keys so the UI refreshes without a page reload. When
 * EventSource is unavailable, or the stream errors, the hook reports
 * 'polling'/'unsupported' and the caller keeps its existing refetchInterval
 * polling — nothing is removed or weakened.
 */
export function useLiveUpdates(
  client: QueryClient,
  defaultKeys: string[][],
  options: { enabled?: boolean; url?: string } = {},
): LiveUpdateStatus {
  const enabled = options.enabled ?? true;
  const url = options.url ?? LIVE_UPDATES_URL;
  const [status, setStatus] = useState<LiveUpdateStatus>(
    () => (typeof EventSource === 'undefined' ? 'unsupported' : 'polling'),
  );

  useEffect(() => {
    if (!enabled) return undefined;
    if (typeof EventSource === 'undefined') {
      setStatus('unsupported');
      return undefined;
    }
    let closed = false;
    let reconnectTimer: number | undefined;
    let reconnectAttempts = 0;
    let source: EventSource | null = null;

    const connect = () => {
      if (closed) return;
      try {
        source = new EventSource(url);
      } catch {
        setStatus('polling');
        return;
      }
      source.onopen = () => {
        reconnectAttempts = 0;
        setStatus('live');
      };
      // The backend emits NAMED events (`event: presence`, `event:
      // org_snapshot`) — named events never fire onmessage, so listen for
      // each by name. Unnamed events still arrive via onmessage.
      const handleEventData = (raw: string) => {
        let payload: unknown = null;
        try {
          payload = JSON.parse(raw) as unknown;
        } catch {
          payload = null;
        }
        const keys = liveUpdateQueryKeys(payload);
        invalidateKeys(client, keys.length > 0 ? keys : defaultKeys);
      };
      const presenceListener = (event: MessageEvent) => handleEventData(event.data);
      const orgListener = (event: MessageEvent) => handleEventData(event.data);
      source.addEventListener('presence', presenceListener);
      source.addEventListener('org_snapshot', orgListener);
      source.onmessage = (message) => handleEventData(message.data);
      source.onerror = () => {
        try { source?.close(); } catch { /* Reconnect below. */ }
        source = null;
        if (closed) return;
        setStatus('polling');
        // One bounded reconnect series: after 5 failed attempts stay on the
        // existing polling behaviour instead of hammering the server.
        if (reconnectAttempts < 5) {
          reconnectAttempts += 1;
          reconnectTimer = window.setTimeout(connect, 15_000);
        }
      };
    };

    connect();
    return () => {
      closed = true;
      if (reconnectTimer !== undefined) window.clearTimeout(reconnectTimer);
      try { source?.close(); } catch { /* Stream already closed. */ }
    };
    // defaultKeys/url are stable per caller (module-level constants / literals
    // passed from the component); re-subscribing on identity change is safe.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [client, enabled, url]);

  return status;
}
