import { describe, expect, it } from 'vitest';
import { liveUpdateQueryKeys } from './liveUpdates';

describe('live update event routing (SSE -> query keys)', () => {
  it('routes presence/desktop events to the presence panels and desktop readiness', () => {
    expect(liveUpdateQueryKeys({ type: 'presence' })).toEqual([
      ['desktop-presence-dashboard'],
      ['desktop-live-presence'],
      ['employee-dashboard-desktop-presence'],
      ['desktop-readiness-status'],
    ]);
    expect(liveUpdateQueryKeys({ event: 'desktop.heartbeat' })).toEqual([
      ['desktop-presence-dashboard'],
      ['desktop-live-presence'],
      ['employee-dashboard-desktop-presence'],
      ['desktop-readiness-status'],
    ]);
  });

  it('routes activity/idle/work-mode events to the employee activity queries', () => {
    expect(liveUpdateQueryKeys({ type: 'activity' })).toEqual([
      ['employee-daily-activity'],
      ['employee-dashboard-days'],
      ['employee-current-work-mode'],
      ['monthly-analytics'],
    ]);
    expect(liveUpdateQueryKeys({ type: 'idle_detected' })).toEqual([
      ['employee-daily-activity'],
      ['employee-dashboard-days'],
      ['employee-current-work-mode'],
      ['monthly-analytics'],
    ]);
  });

  it('routes org snapshots to the presence panels and the dashboards', () => {
    expect(liveUpdateQueryKeys({ type: 'org_snapshot' })).toEqual([
      ['desktop-presence-dashboard'],
      ['desktop-live-presence'],
      ['workspace-dashboard'],
      ['employee-dashboard-days'],
    ]);
  });

  it('routes the real presence payload shape (type + today totals)', () => {
    expect(liveUpdateQueryKeys({
      type: 'presence', employee_id: 3, presence: 'idle',
      today: { date: '2026-12-12', active_seconds: 1800, idle_seconds: 361, productive_seconds: 1806, productivity_percent: 83 },
    })).toEqual([
      ['desktop-presence-dashboard'],
      ['desktop-live-presence'],
      ['employee-dashboard-desktop-presence'],
      ['desktop-readiness-status'],
    ]);
  });

  it('honours an explicit invalidate list from the server', () => {
    expect(liveUpdateQueryKeys({ type: 'custom', invalidate: ['workspace-dashboard', 'employee-daily-activity'] })).toEqual([
      ['workspace-dashboard'],
      ['employee-daily-activity'],
    ]);
  });

  it('returns no keys for unknown payloads so the caller falls back to its defaults', () => {
    expect(liveUpdateQueryKeys({ type: 'heartbeat' })).toEqual([]);
    expect(liveUpdateQueryKeys(null)).toEqual([]);
    expect(liveUpdateQueryKeys('not-json')).toEqual([]);
  });
});
