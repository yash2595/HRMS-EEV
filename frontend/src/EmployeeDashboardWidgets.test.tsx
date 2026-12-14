// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  PerformanceRecordsWidget,
  UpcomingMeetingsWidget,
  calendarWidgetUrl,
  isOpenPerformanceRecord,
  meetingsWidgetUrl,
  mergeUpcoming,
  performanceRecordsFromResponse,
  upcomingEventsFromResponse,
  upcomingMeetingsFromResponse,
} from './EmployeeDashboardWidgets';

const now = new Date('2026-12-14T04:30:00Z'); // 10:00 IST

describe('employee dashboard widgets', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('parses own PIP/DAP/CAP/TAP records and open state', () => {
    const records = performanceRecordsFromResponse({
      data: [
        { id: 1, plan_type: 'pip', status: 'issued', issued_on: '2026-12-01', review_on: '2026-12-31', description: 'Improve TCR timeliness' },
        { id: 2, plan_type: 'tap', status: 'closed', issued_on: '2026-10-01', review_on: null, description: 'Training done' },
        { id: 'x', plan_type: 'dap', status: 'issued' },
      ],
    });
    expect(records).toHaveLength(2);
    expect(records[0]).toMatchObject({ planType: 'pip', status: 'issued', reviewOn: '2026-12-31' });
    expect(isOpenPerformanceRecord(records[0])).toBe(true);
    expect(isOpenPerformanceRecord(records[1])).toBe(false);
    expect(performanceRecordsFromResponse(null)).toEqual([]);
  });

  it('parses upcoming meetings (subject/start_at_utc) and drops past/cancelled', () => {
    const items = upcomingMeetingsFromResponse({
      data: [
        { id: 1, subject: 'Team sync', start_at_utc: '2026-12-15T04:30:00+00:00', end_at_utc: '2026-12-15T05:30:00+00:00', status: 'scheduled', location: 'Room 2' },
        { id: 2, subject: 'Old meeting', start_at_utc: '2026-12-13T04:30:00+00:00', end_at_utc: '2026-12-13T05:30:00+00:00', status: 'scheduled' },
        { id: 3, subject: 'Cancelled', start_at_utc: '2026-12-16T04:30:00+00:00', end_at_utc: '2026-12-16T05:30:00+00:00', status: 'cancelled' },
      ],
    }, now);
    expect(items).toHaveLength(1);
    expect(items[0]).toMatchObject({ kind: 'meeting', title: 'Team sync', detail: 'Room 2' });
  });

  it('parses calendar custom/holiday events only and merges sorted', () => {
    const events = upcomingEventsFromResponse({
      data: [
        { id: 'holiday:1', source: 'holiday', title: 'Christmas', starts_at_utc: '2026-12-25T00:00:00', ends_at_utc: '2026-12-26T00:00:00' },
        { id: 'custom:2', source: 'custom', title: 'Town hall', starts_at_utc: '2026-12-15T10:00:00+00:00', ends_at_utc: '2026-12-15T11:00:00+00:00' },
        { id: 'meeting:3', source: 'meeting', title: 'Duplicate meeting', starts_at_utc: '2026-12-15T04:30:00+00:00', ends_at_utc: '2026-12-15T05:30:00+00:00' },
      ],
    }, now);
    expect(events.map((e) => e.title)).toEqual(['Christmas', 'Town hall']);
    const merged = mergeUpcoming(
      upcomingMeetingsFromResponse({
        data: [{ id: 1, subject: 'Team sync', start_at_utc: '2026-12-15T04:30:00+00:00', end_at_utc: '2026-12-15T05:30:00+00:00', status: 'scheduled' }],
      }, now),
      events,
    );
    expect(merged.map((e) => e.title)).toEqual(['Team sync', 'Town hall', 'Christmas']);
  });

  it('builds widget URLs for the next 14 days', () => {
    expect(meetingsWidgetUrl(now)).toContain('/api/v1/meetings?from=2026-12-13&to=2026-12-28');
    expect(calendarWidgetUrl(now)).toContain('/api/v1/calendar?from=2026-12-14&to=2026-12-28');
    expect(calendarWidgetUrl(now)).toContain('sources[]=custom');
    expect(calendarWidgetUrl(now)).toContain('sources[]=holiday');
  });

  it('renders performance records widget with acknowledge for issued records', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
      new Response(JSON.stringify({
        data: [{ id: 7, plan_type: 'cap', status: 'issued', issued_on: '2026-12-01', review_on: '2026-12-31', description: 'Corrective plan' }],
      }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <QueryClientProvider client={queryClient}>
        <PerformanceRecordsWidget />
      </QueryClientProvider>,
    );
    expect(await screen.findByText(/CAP · Corrective Action Plan/)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Acknowledge' })).toBeTruthy();
    expect(screen.getByText(/1 open/)).toBeTruthy();
  });

  it('renders upcoming meetings widget from meetings + calendar', async () => {
    const future = new Date(Date.now() + 86_400_000).toISOString();
    const futureEnd = new Date(Date.now() + 90_000_000).toISOString();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      const body = url.includes('/api/v1/meetings')
        ? { data: [{ id: 1, subject: 'Team sync', start_at_utc: future, end_at_utc: futureEnd, status: 'scheduled' }] }
        : { data: [{ id: 'custom:2', source: 'custom', title: 'Town hall', starts_at_utc: futureEnd, ends_at_utc: new Date(Date.now() + 100_000_000).toISOString() }] };
      return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <UpcomingMeetingsWidget />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    expect(await screen.findByText('Team sync')).toBeTruthy();
    expect(await screen.findByText('Town hall')).toBeTruthy();
  });
});
