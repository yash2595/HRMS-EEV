import { describe, expect, it, vi } from 'vitest';
import { clearRememberedDesktopDeviceId, LAST_DESKTOP_DEVICE_ID_KEY, preferredLiveDesktopDeviceId } from './desktopHandoffRecovery';

describe('stale desktop handoff recovery', () => {
  it('clears only the remembered device that returned not found', () => {
    const storage = {
      getItem: vi.fn().mockReturnValue('42'),
      removeItem: vi.fn(),
    };

    expect(clearRememberedDesktopDeviceId(storage, 42)).toBe(true);
    expect(storage.getItem).toHaveBeenCalledWith(LAST_DESKTOP_DEVICE_ID_KEY);
    expect(storage.removeItem).toHaveBeenCalledWith(LAST_DESKTOP_DEVICE_ID_KEY);
  });

  it('preserves another active device selection', () => {
    const storage = {
      getItem: vi.fn().mockReturnValue('43'),
      removeItem: vi.fn(),
    };

    expect(clearRememberedDesktopDeviceId(storage, 42)).toBe(false);
    expect(storage.removeItem).not.toHaveBeenCalled();
  });

  it('does not clear storage without a valid failed device id', () => {
    const storage = { getItem: vi.fn(), removeItem: vi.fn() };

    expect(clearRememberedDesktopDeviceId(storage)).toBe(false);
    expect(storage.getItem).not.toHaveBeenCalled();
    expect(storage.removeItem).not.toHaveBeenCalled();
  });
});

describe('paired desktop selection', () => {
  const now = Date.parse('2026-12-11T11:00:00Z');

  it('uses the only live desktop even when the browser remembers an older one', () => {
    expect(preferredLiveDesktopDeviceId([
      { id: 23, last_heartbeat_at_utc: '2026-12-11T10:45:00Z' },
      { id: 24, last_heartbeat_at_utc: '2026-12-11T10:59:55Z' },
    ], 23, 90, now)).toBe(24);
  });

  it('honors the remembered device when multiple are live and asks for selection otherwise', () => {
    const devices = [
      { id: 23, last_heartbeat_at_utc: '2026-12-11T10:59:55Z' },
      { id: 24, last_heartbeat_at_utc: '2026-12-11T10:59:50Z' },
    ];
    expect(preferredLiveDesktopDeviceId(devices, 24, 90, now)).toBe(24);
    expect(preferredLiveDesktopDeviceId(devices, undefined, 90, now)).toBeUndefined();
  });
});
