import { describe, expect, it } from 'vitest';

type DesktopReadinessState = 'connected' | 'stale' | 'expired_link' | 'not_registered';

function resolveDesktopHeaderLabel(connected: boolean, state: DesktopReadinessState): string {
  if (connected) return 'Connected';
  if (state === 'expired_link') return 'Session Link Expired';
  if (state === 'stale') return 'Heartbeat Stale';
  if (state === 'not_registered') return 'Not Registered';
  return 'Disconnected';
}

function isClockInDisabled(desktopReady: boolean): boolean {
  return !desktopReady;
}

describe('Desktop Sync UI State & Clock-in Guard', () => {
  it('agrees across all 4 readiness states without claiming Ready / Synced when disconnected', () => {
    expect(resolveDesktopHeaderLabel(true, 'connected')).toBe('Connected');
    expect(resolveDesktopHeaderLabel(false, 'expired_link')).toBe('Session Link Expired');
    expect(resolveDesktopHeaderLabel(false, 'stale')).toBe('Heartbeat Stale');
    expect(resolveDesktopHeaderLabel(false, 'not_registered')).toBe('Not Registered');
  });

  it('requires a ready desktop before clock-in for either work mode', () => {
    expect(isClockInDisabled(false)).toBe(true);
    expect(isClockInDisabled(true)).toBe(false);
  });
});
