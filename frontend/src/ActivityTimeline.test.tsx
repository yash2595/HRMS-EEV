// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  ActivityTimelinePanel,
  ActivityTimelineView,
  activityTimelineFromResponse,
  activityTimelineUrl,
  segmentLayout,
} from './ActivityTimeline';

const payload = {
  data: {
    employee_id: 5,
    full_name: 'Asha Rao',
    work_date: '2026-11-11',
    work_timezone: 'Asia/Kolkata',
    has_attendance_day: true,
    segments: [
      { type: 'active', started_at_utc: '2026-11-11T18:21:07+00:00', ended_at_utc: '2026-11-11T18:51:07+00:00', seconds: 1800 },
      { type: 'idle', started_at_utc: '2026-11-11T18:51:07+00:00', ended_at_utc: '2026-11-11T18:57:08+00:00', seconds: 361 },
      { type: 'unknown', started_at_utc: '2026-11-11T18:57:08+00:00', ended_at_utc: '2026-11-11T18:57:14+00:00', seconds: 6 },
    ],
    segment_totals: { active: 1800, idle: 361, break: 0, non_system: 0, lock: 0, offline: 0, unknown: 6 },
    totals: {
      gross_seconds: 2167, active_seconds: 1800, idle_seconds: 361, break_seconds: 0,
      non_system_seconds: 0, lock_seconds: 0, offline_seconds: 0, unknown_seconds: 6,
      productive_seconds: 1806, verified_productive_seconds: 1800, productivity_percent: 83,
    },
    reconciliation: {
      active_seconds: 0, idle_seconds: 0, break_seconds: 0, non_system_seconds: 0,
      offline_seconds: 0, lock_seconds: 0, unknown_seconds: 0,
    },
  },
};

describe('activity timeline', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('parses segments and exact bucket totals', () => {
    const data = activityTimelineFromResponse(payload);
    expect(data?.segments.map((s) => s.type)).toEqual(['active', 'idle', 'unknown']);
    expect(data?.totals.active_seconds).toBe(1800);
    expect(data?.totals.productive_seconds).toBe(1806);
    expect(activityTimelineFromResponse({ data: {} })).toBeNull();
    // Bogus segment types are dropped, never rendered.
    const bogus = activityTimelineFromResponse({
      data: { ...payload.data, segments: [{ type: 'screenshot', started_at_utc: 'x', ended_at_utc: 'y', seconds: 5 }] },
    });
    expect(bogus?.segments).toEqual([]);
  });

  it('lays segments out proportionally across the day span', () => {
    const data = activityTimelineFromResponse(payload)!;
    const layout = segmentLayout(data.segments);
    expect(layout[0].leftPct).toBe(0);
    expect(layout[0].widthPct).toBeCloseTo((1800 / 2167) * 100, 1);
    expect(layout[1].leftPct).toBeCloseTo((1800 / 2167) * 100, 1);
    expect(layout[2].leftPct + layout[2].widthPct).toBeGreaterThan(99);
    expect(segmentLayout([])).toEqual([]);
  });

  it('builds self and hierarchy URLs', () => {
    expect(activityTimelineUrl('2026-11-11')).toBe('/api/v1/attendance/me/activity-timeline?date=2026-11-11');
    expect(activityTimelineUrl('2026-11-11', 5)).toBe('/api/v1/attendance/employees/5/activity-timeline?date=2026-11-11');
  });

  it('renders Gantt segments with legend totals matching server buckets', () => {
    const data = activityTimelineFromResponse(payload)!;
    const { container } = render(<ActivityTimelineView data={data} />);
    expect(container.querySelectorAll('.activity-timeline-segment')).toHaveLength(3);
    const legend = container.querySelector('.activity-timeline-legend')?.textContent ?? '';
    expect(legend).toContain('Active');
    expect(legend).toContain('Idle');
    expect(legend).toContain('Non-system work');
    expect(legend).toContain('System lock');
    expect(legend).toContain('Offline (buffered)');
    expect(screen.getByRole('img').getAttribute('aria-label')).toContain('2026-11-11');
  });

  it('panel fetches with a date picker and shows the empty state', async () => {
    const seen: string[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      seen.push(String(input));
      return new Response(JSON.stringify({
        data: { ...payload.data, has_attendance_day: false, segments: [] },
      }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const { container } = render(
      <QueryClientProvider client={queryClient}>
        <ActivityTimelinePanel />
      </QueryClientProvider>,
    );
    expect(await screen.findByText(/No attendance recorded/)).toBeTruthy();
    expect(container.querySelector('input[type="date"]')).toBeTruthy();
    expect(seen.some((url) => url.includes('/api/v1/attendance/me/activity-timeline?date='))).toBe(true);
  });
});
