// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { AdminLivePanels, AnalyticsRangeSwitcher, DepartmentScores, TeamRanking } from './AdminLivePanels';

const livePayload = {
  data: {
    date: '2026-12-12',
    timezone: 'Asia/Kolkata',
    generated_at_utc: '2026-12-12T06:30:00+00:00',
    refresh_interval_ms: 15000,
    presence: {
      counts: { active: 1, idle: 1, offline: 2 },
      employees: [
        { employee_id: 2, employee_number: 'EMP-B', full_name: 'Bala', department_name: 'Engineering', presence: 'active', clocked_in: true, clock_in_at_utc: '2026-12-12T03:40:00+00:00', device_name: 'Bala laptop', last_heartbeat_at_utc: '2026-12-12T06:30:00+00:00', idle_since_utc: null, today_active_seconds: 1800, today_idle_seconds: 0 },
        { employee_id: 1, employee_number: 'EMP-A', full_name: 'Asha', department_name: 'Engineering', presence: 'idle', clocked_in: true, clock_in_at_utc: '2026-12-12T04:00:00+00:00', device_name: 'Asha laptop', last_heartbeat_at_utc: '2026-12-12T06:30:00+00:00', idle_since_utc: '2026-12-12T04:30:06+00:00', today_active_seconds: 1800, today_idle_seconds: 361 },
        { employee_id: 3, employee_number: 'EMP-C', full_name: 'Chetan', department_name: 'Operations', presence: 'offline', clocked_in: false, clock_in_at_utc: null, device_name: null, last_heartbeat_at_utc: null, idle_since_utc: null, today_active_seconds: 0, today_idle_seconds: 0 },
        { employee_id: 4, employee_number: 'EMP-D', full_name: 'Deepa', department_name: 'Operations', presence: 'offline', clocked_in: true, clock_in_at_utc: '2026-12-12T03:50:00+00:00', device_name: 'Deepa laptop', last_heartbeat_at_utc: '2026-12-12T04:30:00+00:00', idle_since_utc: null, today_active_seconds: 0, today_idle_seconds: 0 },
      ],
    },
    late_logins: {
      count: 1,
      rows: [{ employee_id: 1, employee_number: 'EMP-A', full_name: 'Asha', department_name: 'Engineering', shift_start_at_utc: '2026-12-12T03:30:00+00:00', shift_start_local: '09:00', first_check_in_at_utc: '2026-12-12T04:00:00+00:00', arrival_grace_minutes: 15, late_by_minutes: 15 }],
    },
    overtime: {
      count: 3,
      pending_count: 1,
      counts_by_status: { submitted: 1, approved: 1, rejected: 1 },
      approved_minutes: 90,
      approved_hours: 1.5,
      requests: [
        { id: 3, employee_id: 3, employee_number: 'EMP-C', full_name: 'Chetan', status: 'rejected', requested_minutes: 60, approved_minutes: null, planned_start_at_utc: '2026-12-12T12:30:00+00:00', planned_end_at_utc: '2026-12-12T13:30:00+00:00' },
        { id: 2, employee_id: 2, employee_number: 'EMP-B', full_name: 'Bala', status: 'approved', requested_minutes: 120, approved_minutes: 90, planned_start_at_utc: '2026-12-12T12:30:00+00:00', planned_end_at_utc: '2026-12-12T14:30:00+00:00' },
        { id: 1, employee_id: 1, employee_number: 'EMP-A', full_name: 'Asha', status: 'submitted', requested_minutes: 120, approved_minutes: null, planned_start_at_utc: '2026-12-12T12:30:00+00:00', planned_end_at_utc: '2026-12-12T14:30:00+00:00' },
      ],
    },
  },
};

function rangePayload(range: string) {
  const monthly = range === 'monthly';
  return {
    data: {
      range,
      start: monthly ? '2026-12-01' : '2026-12-07',
      end: monthly ? '2026-12-31' : '2026-12-13',
      month: monthly ? '2026-12' : null,
      timezone: 'Asia/Kolkata',
      scope: { type: 'organization', employee_id: null, team_id: null, department_id: null, employee_count: 3 },
      days: [
        { date: '2026-12-12', gross_seconds: 5767, active_seconds: 4500, idle_seconds: 1255, productive_seconds: 4512, verified_productive_seconds: 4500, break_seconds: 0, unknown_seconds: 12, lock_seconds: 0, worked: true, productivity_percent: 78 },
      ],
      totals: { gross_seconds: 5767, active_seconds: 4500, idle_seconds: 1255, productive_seconds: 4512, verified_productive_seconds: 4500, break_seconds: 0, unknown_seconds: 12, lock_seconds: 0, worked_days: 1, productivity_percent: 78 },
      averages: { per_worked_day: { active_seconds: 4500, idle_seconds: 1255, productive_seconds: 4512, break_seconds: 0 }, per_calendar_day: { active_seconds: 4500, productive_seconds: 4512 } },
      basis: 'completed_sessions',
    },
  };
}

const departmentsPayload = {
  data: {
    month: '2026-12',
    timezone: 'Asia/Kolkata',
    basis: 'completed_sessions',
    departments: [
      { department_id: 1, department_name: 'Engineering', employee_count: 2, worked_days: 1, active_seconds: 3600, idle_seconds: 361, productive_seconds: 3606, verified_productive_seconds: 3600, break_seconds: 0, unknown_seconds: 12, productivity_percent: 91, rank: 1 },
      { department_id: 2, department_name: 'Operations', employee_count: 1, worked_days: 1, active_seconds: 900, idle_seconds: 894, productive_seconds: 906, verified_productive_seconds: 900, break_seconds: 0, unknown_seconds: 6, productivity_percent: 50, rank: 2 },
    ],
  },
};

const teamsPayload = {
  data: {
    month: '2026-12',
    timezone: 'Asia/Kolkata',
    basis: 'completed_sessions',
    teams: [
      { team_id: 1, team_name: 'Team Alpha', department_id: 1, department_name: 'Engineering', member_count: 2, worked_days: 1, active_seconds: 3600, idle_seconds: 361, productive_seconds: 3606, verified_productive_seconds: 3600, break_seconds: 0, unknown_seconds: 6, productivity_percent: 91, rank: 1 },
      { team_id: 2, team_name: 'Team Beta', department_id: 2, department_name: 'Operations', member_count: 1, worked_days: 1, active_seconds: 900, idle_seconds: 894, productive_seconds: 906, verified_productive_seconds: 900, break_seconds: 0, unknown_seconds: 6, productivity_percent: 50, rank: 2 },
    ],
  },
};

function mockFetch() {
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    if (url.includes('/api/v1/admin-dashboard/live')) {
      return new Response(JSON.stringify(livePayload), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }
    if (url.includes('/api/v1/analytics/range')) {
      const range = new URL(url, 'http://localhost').searchParams.get('range') ?? 'monthly';
      return new Response(JSON.stringify(rangePayload(range)), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }
    if (url.includes('/api/v1/analytics/departments')) {
      return new Response(JSON.stringify(departmentsPayload), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }
    if (url.includes('/api/v1/analytics/teams')) {
      return new Response(JSON.stringify(teamsPayload), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }
    return new Response(JSON.stringify({ message: 'not found' }), { status: 404, headers: { 'Content-Type': 'application/json' } });
  });
}

function renderWithClient(element: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}>{element}</QueryClientProvider>);
}

describe('AdminLivePanels', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('renders live presence, late logins and the overtime panel', async () => {
    mockFetch();
    renderWithClient(<AdminLivePanels />);
    await waitFor(() => expect(screen.getByText('Live presence')).toBeTruthy());
    expect(screen.getByText('Active: 1 · Idle: 1 · Offline: 2')).toBeTruthy();
    expect(screen.getByText('Bala · Engineering')).toBeTruthy();
    expect(screen.getByText('Asha · Engineering')).toBeTruthy();
    expect(screen.getAllByText('Idle now')).toHaveLength(1);
    expect(screen.getAllByText('Active now')).toHaveLength(1);
    expect(screen.getByText('Late logins today')).toBeTruthy();
    expect(screen.getByText('15 min')).toBeTruthy();
    expect(screen.getByText('Overtime today')).toBeTruthy();
    expect(screen.getAllByText(/1 h 30 min/)).toHaveLength(2);
    expect(screen.getByText(/1 awaiting decision/)).toBeTruthy();
  });

  it('switches the analytics range and reloads real numbers', async () => {
    mockFetch();
    renderWithClient(<AnalyticsRangeSwitcher />);
    await waitFor(() => expect(screen.getByText(/2026-12-01 to 2026-12-31/)).toBeTruthy());
    expect(screen.getByText(/Productivity 78%/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Weekly' }));
    await waitFor(() => expect(screen.getByText(/2026-12-07 to 2026-12-13/)).toBeTruthy());
    expect(screen.getByRole('button', { name: 'Weekly' }).getAttribute('aria-pressed')).toBe('true');
  });

  it('renders department scores ordered best-first with animated bars', async () => {
    mockFetch();
    const { container } = renderWithClient(<DepartmentScores />);
    await waitFor(() => expect(screen.getByText('Department performance')).toBeTruthy());
    const rows = screen.getAllByRole('row');
    // Header + 2 departments; Engineering (91%) above Operations (50%).
    expect(rows).toHaveLength(3);
    expect(rows[1].textContent).toContain('Engineering');
    expect(rows[1].textContent).toContain('91%');
    expect(rows[2].textContent).toContain('Operations');
    expect(rows[2].textContent).toContain('50%');
    const fills = container.querySelectorAll('.prod-bar-fill');
    expect(fills).toHaveLength(2);
    expect((fills[0] as HTMLElement).style.width).toBe('91%');
    expect((fills[1] as HTMLElement).style.width).toBe('50%');
  });

  it('renders team ranking ordered best-first', async () => {
    mockFetch();
    renderWithClient(<TeamRanking />);
    await waitFor(() => expect(screen.getByText('Team ranking')).toBeTruthy());
    const rows = screen.getAllByRole('row');
    expect(rows).toHaveLength(3);
    expect(rows[1].textContent).toContain('Team Alpha');
    expect(rows[1].textContent).toContain('91%');
    expect(rows[2].textContent).toContain('Team Beta');
    expect(rows[2].textContent).toContain('50%');
  });
});
