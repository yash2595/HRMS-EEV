// @vitest-environment jsdom
import { act, cleanup, renderHook, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  desktopConnectErrorMessage,
  isDesktopAbandoned,
  useDesktopConnect,
} from './desktopConnect';
import { ApiError } from './api';

const PAIRING_CODE = 'a'.repeat(64);
const DEVICE_UUID = '123e4567-e89b-42d3-a456-426614174000';
const LAUNCH_URL = `eevworkforce://device/pair?pairing_code=${PAIRING_CODE}&client_device_uuid=${DEVICE_UUID}`;

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function installFetchMock(handlers: {
  autoPair?: () => Response;
  statusSequence?: boolean[];
}) {
  let statusCalls = 0;
  const statusSequence = handlers.statusSequence ?? [true];
  const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    if (url.includes('/api/v1/desktop/enrollments/auto-pair')) {
      return handlers.autoPair ? handlers.autoPair() : jsonResponse({ data: { launch_url: LAUNCH_URL } }, 201);
    }
    if (url.includes('/api/v1/desktop/status')) {
      const connected = statusSequence[Math.min(statusCalls, statusSequence.length - 1)];
      statusCalls += 1;
      return jsonResponse({ data: { connected, state: connected ? 'connected' : 'not_connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
    }
    return jsonResponse({ data: [] });
  });
  return { fetchMock, statusCalls: () => statusCalls };
}


function autoPairCallCount(): number {
  const calls = (globalThis.fetch as unknown as { mock: { calls: unknown[][] } }).mock.calls;
  return calls.filter((call) => String(call[0]).includes('/api/v1/desktop/enrollments/auto-pair')).length;
}

describe('useDesktopConnect', () => {
  beforeEach(() => {
    window.localStorage.clear();
  });

  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('auto-pairs, opens the launch URL via navigation and polls status until connected', async () => {
    const { statusCalls } = installFetchMock({ statusSequence: [false, true] });
    const navigate = vi.fn();
    const onConnected = vi.fn();
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate, onConnected }));

    expect(result.current.status).toBe('idle');
    await act(async () => {
      await result.current.connect();
    });

    // One auto-pair POST, then the deep link opened — no copy-paste step.
    expect(autoPairCallCount()).toBe(1);
    // Connect while not connected must force-replace a ghost pairing:
    // payload carries replace_existing=true (server revokes + audits).
    const calls = (globalThis.fetch as unknown as { mock: { calls: unknown[][] } }).mock.calls;
    const autoPairCall = calls.find((call) => String(call[0]).includes('/api/v1/desktop/enrollments/auto-pair'));
    const init = autoPairCall?.[1] as { method?: string; body?: string } | undefined;
    expect(init?.method).toBe('POST');
    expect(JSON.parse(init?.body ?? '{}')).toEqual({ platform: 'windows', replace_existing: true });
    expect(navigate).toHaveBeenCalledTimes(1);
    expect(navigate).toHaveBeenCalledWith(LAUNCH_URL);
    expect(result.current.status).toBe('launched');
    expect(result.current.launchUrl).toBe(LAUNCH_URL);

    await waitFor(() => expect(result.current.status).toBe('connected'));
    expect(onConnected).toHaveBeenCalledTimes(1);
    expect(statusCalls()).toBeGreaterThanOrEqual(2);
  });

  it('connects to the NEW device auto-pair created, not the remembered old pairing', async () => {
    // Regression 2026-12-21: browser remembered device 7 from an
    // earlier pairing, auto-pair created device 24, polling compared
    // against 7 forever and reported failure after 2 minutes.
    window.localStorage.setItem('eev.desktop.companion.last_device_id.v1', '7');
    installFetchMock({
      autoPair: () => jsonResponse({ data: { launch_url: LAUNCH_URL, device_id: 24 } }, 201),
      statusSequence: [true],
    });
    const navigate = vi.fn();
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate }));
    await act(async () => {
      await result.current.connect();
    });
    await waitFor(() => expect(result.current.status).toBe('connected'));
    expect(window.localStorage.getItem('eev.desktop.companion.last_device_id.v1')).toBe('24');
  });

  it('fails without navigating when auto-pair returns an invalid launch URL', async () => {
    installFetchMock({
      autoPair: () => jsonResponse({ data: { launch_url: 'https://example.com/not-a-pair-link' } }, 201),
    });
    const navigate = vi.fn();
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate }));

    await act(async () => {
      await result.current.connect();
    });

    expect(navigate).not.toHaveBeenCalled();
    expect(result.current.status).toBe('failed');
    expect(result.current.error).toMatch(/Connecting did not start/i);
  });

  it('fails with the server message when a fresh device is already paired (409)', async () => {
    installFetchMock({
      autoPair: () => jsonResponse({ message: 'Your account or this computer is already connected or connecting. Wait a few seconds and click Connect again; if it keeps happening, disconnect the old computer in Sessions & devices or ask Admin/HR for help.' }, 409),
    });
    const navigate = vi.fn();
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate }));

    await act(async () => {
      await result.current.connect();
    });

    expect(navigate).not.toHaveBeenCalled();
    expect(result.current.status).toBe('failed');
    expect(result.current.error).toMatch(/already connected or connecting/i);
  });

  it('clears a failed connect error when clearError is called (stale errors must not stick)', async () => {
    installFetchMock({
      autoPair: () => jsonResponse({ message: 'Your account or this computer is already connected or connecting. Wait a few seconds and click Connect again; if it keeps happening, disconnect the old computer in Sessions & devices or ask Admin/HR for help.' }, 409),
    });
    const navigate = vi.fn();
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate }));

    await act(async () => {
      await result.current.connect();
    });
    expect(result.current.status).toBe('failed');
    expect(result.current.error).toMatch(/already connected or connecting/i);

    act(() => {
      result.current.clearError();
    });
    expect(result.current.error).toBe('');
  });

  it('clears the connect error once the desktop reports connected', async () => {
    installFetchMock({ statusSequence: [false, false, true] });
    const navigate = vi.fn();
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate }));

    await act(async () => {
      await result.current.connect();
    });
    expect(result.current.status).toBe('launched');
    await waitFor(() => expect(result.current.status).toBe('connected'));
    expect(result.current.error).toBe('');
  });

  it('does not fire a second auto-pair while a connect is already launched', async () => {
    installFetchMock({ statusSequence: [false] });
    const navigate = vi.fn();
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate }));

    await act(async () => {
      await result.current.connect();
    });
    expect(result.current.status).toBe('launched');

    await act(async () => {
      await result.current.connect();
    });
    expect(autoPairCallCount()).toBe(1);
    expect(navigate).toHaveBeenCalledTimes(1);
  });

  it('opens an existing session link and polls it until connected', async () => {
    const { statusCalls } = installFetchMock({ statusSequence: [false, false, true] });
    const navigate = vi.fn();
    const sessionUrl = 'eevworkforce://session/start?handoff=' + 'b'.repeat(64);
    const { result } = renderHook(() => useDesktopConnect({ pollIntervalMs: 10, navigate }));

    act(() => {
      result.current.openLaunchUrl(sessionUrl);
    });

    expect(navigate).toHaveBeenCalledTimes(1);
    expect(navigate).toHaveBeenCalledWith(sessionUrl);
    expect(result.current.status).toBe('launched');
    await waitFor(() => expect(result.current.status).toBe('connected'));
    expect(statusCalls()).toBeGreaterThanOrEqual(3);
  });

});

describe('desktopConnectErrorMessage', () => {
  it('explains the 429 cooldown with the server retry delay', () => {
    expect(desktopConnectErrorMessage(new ApiError(429, 'Too many requests.', undefined, undefined, undefined, 45)))
      .toMatch(/Try again in 45 seconds/i);
  });

  it('falls back to the API message for other failures', () => {
    expect(desktopConnectErrorMessage(new ApiError(500, 'The server could not complete this request.')))
      .toMatch(/server could not complete/i);
  });

  it('surfaces the server message for a 409 instead of a generic already-paired line', () => {
    expect(desktopConnectErrorMessage(new ApiError(409, 'Connecting another computer has already started and has not finished yet. Finish that first, or wait a few minutes for it to expire, then click Connect again.')))
      .toMatch(/Connecting another computer has already started/i);
    expect(desktopConnectErrorMessage(new ApiError(409, 'Connecting another computer has already started and has not finished yet. Finish that first, or wait a few minutes for it to expire, then click Connect again.')))
      .not.toMatch(/already paired to this account/i);
  });
});

describe('isDesktopAbandoned', () => {
  const elevenMinutesAgo = new Date(Date.now() - 11 * 60 * 1000).toISOString();
  const fiveMinutesAgo = new Date(Date.now() - 5 * 60 * 1000).toISOString();

  it('treats a stale heartbeat older than 10 minutes as abandoned', () => {
    expect(isDesktopAbandoned({ state: 'stale', last_heartbeat_at_utc: elevenMinutesAgo })).toBe(true);
  });

  it('does not treat a recently-stale heartbeat as abandoned', () => {
    expect(isDesktopAbandoned({ state: 'stale', last_heartbeat_at_utc: fiveMinutesAgo })).toBe(false);
  });

  it('treats a stale state with no heartbeat at all as abandoned', () => {
    expect(isDesktopAbandoned({ state: 'stale', last_heartbeat_at_utc: null })).toBe(true);
  });

  it('treats never-registered as abandoned', () => {
    expect(isDesktopAbandoned({ state: 'not_registered', last_heartbeat_at_utc: null })).toBe(true);
  });

  it('does not treat a fresh-but-unbound device as abandoned', () => {
    expect(isDesktopAbandoned({ state: 'not_connected', last_heartbeat_at_utc: fiveMinutesAgo })).toBe(false);
    expect(isDesktopAbandoned({ state: 'connected', last_heartbeat_at_utc: fiveMinutesAgo })).toBe(false);
  });

  it('returns false without readiness data', () => {
    expect(isDesktopAbandoned(null)).toBe(false);
    expect(isDesktopAbandoned(undefined)).toBe(false);
  });
});
