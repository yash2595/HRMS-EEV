// @vitest-environment jsdom
import { QueryClient } from '@tanstack/react-query';
import { act, renderHook, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  buildLiveWebSocketUrl,
  realtimeTransportLabel,
  useLiveWebSocket,
  useRealtimeLiveUpdates,
} from './liveWebSocket';

/**
 * WebSocket push channel (Group 6): URL building, transport labels, the
 * socket hook, and the WS → SSE fallback of the combined hook. The SSE
 * side itself is covered by liveUpdates.test.ts; here a fake EventSource
 * proves the combined hook only mounts SSE while the socket is down.
 */

type FakeSocket = {
  url: string;
  onopen: ((event: Event) => void) | null;
  onmessage: ((event: MessageEvent) => void) | null;
  onerror: ((event: Event) => void) | null;
  onclose: ((event: CloseEvent) => void) | null;
  close: () => void;
};

const sockets: FakeSocket[] = [];

class FakeWebSocket {
  url: string;

  onopen: ((event: Event) => void) | null = null;

  onmessage: ((event: MessageEvent) => void) | null = null;

  onerror: ((event: Event) => void) | null = null;

  onclose: ((event: CloseEvent) => void) | null = null;

  constructor(url: string) {
    this.url = url;
    sockets.push(this as unknown as FakeSocket);
  }

  close(): void {
    this.onclose?.(new Event('close') as CloseEvent);
  }
}

type FakeSource = {
  url: string;
  onopen: ((event: Event) => void) | null;
  onmessage: ((event: MessageEvent) => void) | null;
  onerror: ((event: Event) => void) | null;
  listeners: Record<string, Array<(event: MessageEvent) => void>>;
  addEventListener: (type: string, fn: (event: MessageEvent) => void) => void;
  close: () => void;
};

const sources: FakeSource[] = [];

class FakeEventSource {
  url: string;

  onopen: ((event: Event) => void) | null = null;

  onmessage: ((event: MessageEvent) => void) | null = null;

  onerror: ((event: Event) => void) | null = null;

  listeners: Record<string, Array<(event: MessageEvent) => void>> = {};

  constructor(url: string) {
    this.url = url;
    sources.push(this as unknown as FakeSource);
  }

  addEventListener(type: string, fn: (event: MessageEvent) => void): void {
    (this.listeners[type] ??= []).push(fn);
  }

  close(): void {
    /* No-op: the hook only needs close() to exist. */
  }
}

afterEach(() => {
  sockets.length = 0;
  sources.length = 0;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function installFakes(): void {
  vi.stubGlobal('WebSocket', FakeWebSocket);
  vi.stubGlobal('EventSource', FakeEventSource);
}

function makeClient(): QueryClient {
  const client = new QueryClient();
  vi.spyOn(client, 'invalidateQueries').mockResolvedValue(undefined);
  return client;
}

const presenceMessage = JSON.stringify({
  type: 'presence',
  employee_id: 7,
  presence: 'idle',
  today: { active_seconds: 1800, idle_seconds: 361 },
});

describe('live WebSocket URL + transport label', () => {
  it('appends the token and URL-encodes it', () => {
    expect(buildLiveWebSocketUrl('ws://127.0.0.1:6001/live', 'tok|abc/def+ghi='))
      .toBe('ws://127.0.0.1:6001/live?token=tok%7Cabc%2Fdef%2Bghi%3D');
    expect(buildLiveWebSocketUrl('ws://127.0.0.1:6001/live?x=1', 'tok'))
      .toBe('ws://127.0.0.1:6001/live?x=1&token=tok');
  });

  it('labels each transport distinctly', () => {
    expect(realtimeTransportLabel('websocket')).toBe('Live · WebSocket');
    expect(realtimeTransportLabel('sse')).toBe('Live · SSE');
    expect(realtimeTransportLabel('polling')).toBe('Polling every 15 seconds');
    expect(realtimeTransportLabel('unsupported')).toBe('Live updates unavailable');
  });
});

describe('useLiveWebSocket', () => {
  it('reports unavailable with no URL configured (SSE stays the path)', async () => {
    installFakes();
    const client = makeClient();
    const { result } = renderHook(() => useLiveWebSocket(client, [['desktop-presence-dashboard']], {}));
    expect(result.current).toBe('unavailable');
    expect(sockets.length).toBe(0);
  });

  it('goes live on socket open and routes a presence event to the presence keys', async () => {
    installFakes();
    const client = makeClient();
    const { result } = renderHook(() => useLiveWebSocket(client, [['desktop-presence-dashboard']], {
      url: 'ws://127.0.0.1:6001/live',
      getToken: async () => 'test-token',
    }));
    await waitFor(() => expect(sockets.length).toBe(1));
    expect(sockets[0].url).toBe('ws://127.0.0.1:6001/live?token=test-token');
    expect(result.current).toBe('connecting');
    act(() => {
      sockets[0].onopen?.(new Event('open'));
    });
    expect(result.current).toBe('websocket');
    act(() => {
      sockets[0].onmessage?.({ data: presenceMessage } as MessageEvent);
    });
    expect(client.invalidateQueries).toHaveBeenCalledWith(
      expect.objectContaining({ queryKey: ['desktop-presence-dashboard'] }),
    );
  });

  it('ignores welcome/control frames and falls back on socket error', async () => {
    installFakes();
    const client = makeClient();
    const { result } = renderHook(() => useLiveWebSocket(client, [['desktop-presence-dashboard']], {
      url: 'ws://127.0.0.1:6001/live',
      getToken: async () => 'test-token',
    }));
    await waitFor(() => expect(sockets.length).toBe(1));
    act(() => {
      sockets[0].onopen?.(new Event('open'));
      sockets[0].onmessage?.({ data: JSON.stringify({ type: 'welcome', transport: 'websocket' }) } as MessageEvent);
    });
    expect(client.invalidateQueries).not.toHaveBeenCalled();
    expect(result.current).toBe('websocket');
    act(() => {
      sockets[0].onerror?.(new Event('error'));
    });
    expect(result.current).toBe('unavailable');
  });

  it('reports unavailable when no token can be minted (e.g. channel disabled)', async () => {
    installFakes();
    const client = makeClient();
    const { result } = renderHook(() => useLiveWebSocket(client, [['desktop-presence-dashboard']], {
      url: 'ws://127.0.0.1:6001/live',
      getToken: async () => null,
    }));
    await waitFor(() => expect(result.current).toBe('unavailable'));
    expect(sockets.length).toBe(0);
  });
});

describe('useRealtimeLiveUpdates (WS first, SSE fallback)', () => {
  it('uses SSE when no WebSocket URL is configured', async () => {
    installFakes();
    const client = makeClient();
    const { result } = renderHook(() => useRealtimeLiveUpdates(client, [['desktop-presence-dashboard']], {}));
    await waitFor(() => expect(sources.length).toBe(1));
    expect(sockets.length).toBe(0);
    act(() => {
      sources[0].onopen?.(new Event('open'));
    });
    expect(result.current.transport).toBe('sse');
  });

  it('prefers the socket while live, then falls back to SSE when it closes', async () => {
    installFakes();
    const client = makeClient();
    const { result } = renderHook(() => useRealtimeLiveUpdates(client, [['desktop-presence-dashboard']], {
      wsUrl: 'ws://127.0.0.1:6001/live',
      getToken: async () => 'test-token',
    }));
    await waitFor(() => expect(sockets.length).toBe(1));
    act(() => {
      sockets[0].onopen?.(new Event('open'));
    });
    expect(result.current.transport).toBe('websocket');
    // SSE must NOT be mounted while the socket is live.
    expect(sources.length).toBe(0);
    act(() => {
      sockets[0].onclose?.(new Event('close') as CloseEvent);
    });
    await waitFor(() => expect(sources.length).toBe(1));
    act(() => {
      sources[0].onopen?.(new Event('open'));
    });
    expect(result.current.transport).toBe('sse');
  });
});
