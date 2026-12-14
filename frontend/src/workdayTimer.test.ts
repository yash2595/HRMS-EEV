import { describe, expect, it } from 'vitest';
import { formatSecondsClock } from './format';
import { DEFAULT_SHIFT_TARGET_SECONDS, shiftTargetSeconds } from './workdayTimer';

describe('workday timer shift target', () => {
  it('renders 09:00:00 at 15:11 IST even when eligible_work_seconds is 44017 (12:13:37)', () => {
    // Screenshot regression 2026-12-14 15:11 IST: eligible_work_seconds had
    // grown to 44017 and the timer wrongly showed "of 12:13:37".
    const eligibleWorkSeconds = 44017;
    const target = shiftTargetSeconds({ start: '09:00', end: '18:00' });
    expect(eligibleWorkSeconds).toBe(12 * 3600 + 13 * 60 + 37);
    expect(target).toBe(32400);
    expect(formatSecondsClock(target)).toBe('09:00:00');
  });

  it('reflects an Admin office-hours change', () => {
    expect(shiftTargetSeconds({ start: '08:30', end: '17:30' })).toBe(32400);
    expect(shiftTargetSeconds({ start: '10:00', end: '19:30' })).toBe(34200);
    expect(formatSecondsClock(shiftTargetSeconds({ start: '10:00', end: '19:30' }))).toBe('09:30:00');
  });

  it('handles overnight office hours wrap', () => {
    expect(shiftTargetSeconds({ start: '22:00', end: '06:00' })).toBe(28800);
  });

  it('falls back to 9h when office hours are missing or invalid, never to a growing figure', () => {
    expect(shiftTargetSeconds(undefined)).toBe(DEFAULT_SHIFT_TARGET_SECONDS);
    expect(shiftTargetSeconds(null)).toBe(32400);
    expect(shiftTargetSeconds({ start: '09:00' })).toBe(32400);
    expect(shiftTargetSeconds({ start: 'nope', end: '18:00' })).toBe(32400);
    expect(shiftTargetSeconds({ start: '09:00', end: '09:00' })).toBe(32400);
  });
});
