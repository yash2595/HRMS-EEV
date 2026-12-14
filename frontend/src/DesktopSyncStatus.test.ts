// @vitest-environment jsdom
// Real shared-readiness tests (replaces the old tautological suite that
// re-implemented label logic inside the test file). These import the
// actual resolver every surface uses: App banner/topbar,
// EmployeeWorkspace banner/card/clock-in gate and the TaskTimer.
import { describe, expect, it } from 'vitest';
import {
  autoReconnectKey,
  decideAutoReconnect,
  presenceRowForReadiness,
  resolveDesktopReadiness,
  type DesktopStatusData,
} from './desktopReadiness';

const NOW = Date.parse('2026-12-14T09:41:00.000Z'); // 15:11 IST incident time

function connectedStatus(overrides: Partial<DesktopStatusData> = {}): DesktopStatusData {
  return {
    connected: true,
    state: 'connected',
    device_id: 24,
    max_age_seconds: 90,
    last_heartbeat_at_utc: new Date(NOW - 5_000).toISOString(),
    ...overrides,
  };
}

describe('resolveDesktopReadiness — one truth for every surface', () => {
  it('is connected only with fresh data, fresh heartbeat and matching device', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus(), dataUpdatedAt: NOW, nowMs: NOW, boundDeviceId: 24,
    });
    expect(readiness.connected).toBe(true);
    expect(readiness.reason).toBe('connected');
  });

  it('never claims connected when the status query errored', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus(), isError: true, dataUpdatedAt: NOW, nowMs: NOW,
    });
    expect(readiness.connected).toBe(false);
    expect(readiness.reason).toBe('status_error');
  });

  it('expires Connected client-side when cached status data goes stale (background tab)', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus(), dataUpdatedAt: NOW - 31_000, nowMs: NOW, boundDeviceId: 24,
    });
    expect(readiness.connected).toBe(false);
    expect(readiness.reason).toBe('stale_data');
  });

  it('rejects a heartbeat older than max_age_seconds even when the server boolean says connected', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus({ last_heartbeat_at_utc: new Date(NOW - 91_000).toISOString() }),
      dataUpdatedAt: NOW, nowMs: NOW, boundDeviceId: 24,
    });
    expect(readiness.connected).toBe(false);
    expect(readiness.reason).toBe('heartbeat_stale');
  });

  it('rejects connected without a heartbeat timestamp', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus({ last_heartbeat_at_utc: null }),
      dataUpdatedAt: NOW, nowMs: NOW,
    });
    expect(readiness.connected).toBe(false);
    expect(readiness.reason).toBe('heartbeat_stale');
  });

  it('blocks on device mismatch: another paired device heartbeat does not count for this browser', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus({ device_id: 25 }),
      dataUpdatedAt: NOW, nowMs: NOW, boundDeviceId: 24,
    });
    expect(readiness.connected).toBe(false);
    expect(readiness.reason).toBe('device_mismatch');
  });

  it('never shows Connected for another machine device (cross-machine incident)', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus({
        connected: false, state: 'another_device_connected',
        code: 'DESKTOP_OTHER_DEVICE_CONNECTED',
        bound_to_current_session: false, another_device_connected: true,
      }),
      dataUpdatedAt: NOW, nowMs: NOW,
    });
    expect(readiness.connected).toBe(false);
    expect(readiness.reason).toBe('another_device');
    // Even a lying connected=true boolean fails closed when unbound.
    const lying = resolveDesktopReadiness({
      data: connectedStatus({ bound_to_current_session: false, another_device_connected: true }),
      dataUpdatedAt: NOW, nowMs: NOW,
    });
    expect(lying.connected).toBe(false);
    expect(lying.reason).toBe('another_device');
    // No presence row -> no Online / observed-input from other machine.
    expect(presenceRowForReadiness([{ device_id: 24 }], readiness)).toBeUndefined();
    // Auto-reconnect must not silently revoke the other pairing.
    expect(decideAutoReconnect({ readiness, hasActiveDevice: true, abandoned: false })).toBe('none');
  });

  it('passes server-disconnected states through for messaging', () => {
    const readiness = resolveDesktopReadiness({
      data: { connected: false, state: 'not_registered', device_id: null, max_age_seconds: 90 },
      dataUpdatedAt: NOW, nowMs: NOW,
    });
    expect(readiness.connected).toBe(false);
    expect(readiness.reason).toBe('not_connected');
    expect(readiness.state).toBe('not_registered');
  });
});

describe('presenceRowForReadiness — no raw presence fallback', () => {
  const rows = [
    { device_id: 25, connection_state: 'online', work_state: 'system_active' },
    { device_id: 24, connection_state: 'online', work_state: 'system_idle' },
  ];

  it('returns only the row for the verified readiness device', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus(), dataUpdatedAt: NOW, nowMs: NOW, boundDeviceId: 24,
    });
    expect(presenceRowForReadiness(rows, readiness)?.work_state).toBe('system_idle');
  });

  it('returns nothing when disconnected, so Online/System active can never print', () => {
    const readiness = resolveDesktopReadiness({
      data: { connected: false, state: 'not_connected' }, dataUpdatedAt: NOW, nowMs: NOW,
    });
    expect(presenceRowForReadiness(rows, readiness)).toBeUndefined();
  });

  it('returns nothing on device mismatch', () => {
    const readiness = resolveDesktopReadiness({
      data: connectedStatus({ device_id: 25 }), dataUpdatedAt: NOW, nowMs: NOW, boundDeviceId: 24,
    });
    expect(presenceRowForReadiness(rows, readiness)).toBeUndefined();
  });
});

describe('decideAutoReconnect — retrigger states', () => {
  const readinessFor = (data: DesktopStatusData, boundDeviceId?: number) =>
    resolveDesktopReadiness({ data, dataUpdatedAt: NOW, nowMs: NOW, boundDeviceId });

  it('auto-pairs when nothing is registered or no active device exists', () => {
    expect(decideAutoReconnect({
      readiness: readinessFor({ connected: false, state: 'not_registered' }),
      hasActiveDevice: false, abandoned: false,
    })).toBe('auto_pair');
    expect(decideAutoReconnect({
      readiness: readinessFor({ connected: false, state: 'not_paired' }),
      hasActiveDevice: true, abandoned: false,
    })).toBe('auto_pair');
  });

  it('auto-pairs an abandoned device instead of reviving it with a session link', () => {
    expect(decideAutoReconnect({
      readiness: readinessFor({ connected: false, state: 'stale' }),
      hasActiveDevice: true, abandoned: true,
    })).toBe('auto_pair');
  });

  it('session-handoffs for not_connected / expired_link / stale active devices', () => {
    for (const state of ['not_connected', 'expired_link', 'stale']) {
      expect(decideAutoReconnect({
        readiness: readinessFor({ connected: false, state }),
        hasActiveDevice: true, abandoned: false,
      })).toBe('session_handoff');
    }
  });

  it('session-handoffs on device mismatch so this browser links its own device', () => {
    expect(decideAutoReconnect({
      readiness: readinessFor(connectedStatus({ device_id: 25 }), 24),
      hasActiveDevice: true, abandoned: false,
    })).toBe('session_handoff');
  });

  it('does nothing when connected, checking, errored or holding stale data', () => {
    expect(decideAutoReconnect({
      readiness: readinessFor(connectedStatus(), 24), hasActiveDevice: true, abandoned: false,
    })).toBe('none');
    expect(decideAutoReconnect({
      readiness: resolveDesktopReadiness({ data: null, nowMs: NOW }),
      hasActiveDevice: false, abandoned: false,
    })).toBe('none');
    expect(decideAutoReconnect({
      readiness: resolveDesktopReadiness({ data: connectedStatus(), isError: true, nowMs: NOW }),
      hasActiveDevice: true, abandoned: false,
    })).toBe('none');
    expect(decideAutoReconnect({
      readiness: resolveDesktopReadiness({
        data: connectedStatus(), dataUpdatedAt: NOW - 60_000, nowMs: NOW,
      }),
      hasActiveDevice: true, abandoned: false,
    })).toBe('none');
  });

  it('latch keys differ per user/state/device so transitions retrigger exactly once', () => {
    const base = { userId: 7, workspaceId: 1, action: 'session_handoff' as const, reason: 'not_connected' as const };
    expect(autoReconnectKey({ ...base, state: 'not_connected', deviceId: 24 }))
      .not.toBe(autoReconnectKey({ ...base, state: 'expired_link', deviceId: 24 }));
    expect(autoReconnectKey({ ...base, state: 'not_connected', deviceId: 24 }))
      .not.toBe(autoReconnectKey({ ...base, userId: 8, state: 'not_connected', deviceId: 24 }));
    expect(autoReconnectKey({ ...base, state: 'not_connected', deviceId: 24 }))
      .toBe(autoReconnectKey({ ...base, state: 'not_connected', deviceId: 24 }));
  });
});
