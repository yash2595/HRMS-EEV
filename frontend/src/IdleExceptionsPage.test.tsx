// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  dayIdleExclusionsUrl,
  dayIdleReportFromResponse,
  formatIdleSeconds,
  formatIdleTimestamp,
  IdleExceptionsPage,
  idleExceptionsFromResponse,
  validateIdleWindow,
  validateReason,
} from './IdleExceptionsPage';

const exceptionPayload = {
  data: [
    {
      id: 3, employee_id: 4, employee_name: 'Asha Verma', employee_number: 'EMP-4',
      attendance_day_id: 9, attendance_session_id: 12,
      desktop_activity_interval_id: 22, started_at_utc: '2026-12-11T09:02:00+00:00',
      ended_at_utc: '2026-12-11T09:12:00+00:00', reason: 'Was on a client call.',
      status: 'pending', requested_by_user_id: 7, decided_by_user_id: null,
      decision_reason: null, decided_at_utc: null,
    },
  ],
};

const dayReportPayload = {
  data: {
    employee_id: 4, work_date: '2026-12-11', gross_recorded_seconds: 3600,
    system_active_seconds: 3000, system_idle_seconds: 300,
    system_idle_seconds_before_adjustment: 600, idle_adjustment_seconds: 0,
    approved_excluded_idle_seconds: 300, gross_idle_seconds: 600,
    productive_hours_seconds: 3300, verified_productive_seconds: 3300,
    productivity_percent: 91,
    idle_exclusions: [
      {
        id: 5, idle_exception_id: 3, started_at_utc: '2026-12-11T09:02:00+00:00',
        ended_at_utc: '2026-12-11T09:07:00+00:00', approved_by_user_id: 2,
        reason: 'Verified against the client call log.', applied_seconds: 300,
      },
    ],
  },
};

describe('idle exceptions helpers', () => {
  it('formats seconds as h/m/s without hiding excluded idle inside active time', () => {
    expect(formatIdleSeconds(0)).toBe('0s');
    expect(formatIdleSeconds(300)).toBe('5m 00s');
    expect(formatIdleSeconds(3661)).toBe('1h 01m 01s');
  });

  it('builds the day idle-report URL', () => {
    expect(dayIdleExclusionsUrl(4, '2026-12-11')).toBe(
      '/api/v1/attendance/employees/4/days/2026-12-11/idle-exclusions',
    );
  });

  it('requires a 3+ character audit reason and a valid window of at most 12 hours', () => {
    expect(validateReason('')).not.toBeNull();
    expect(validateReason('ok')).not.toBeNull();
    expect(validateReason('Was in a meeting.')).toBeNull();
    expect(validateIdleWindow('2026-12-11T09:02', '2026-12-11T09:02')).not.toBeNull();
    expect(validateIdleWindow('2026-12-11T09:12', '2026-12-11T09:02')).not.toBeNull();
    expect(validateIdleWindow('2026-12-11T09:02', '2026-12-11T21:03')).not.toBeNull();
    expect(validateIdleWindow('2026-12-11T09:02', '2026-12-11T09:12')).toBeNull();
  });

  it('normalises the exception list and the day idle report in the real backend shape', () => {
    const exceptions = idleExceptionsFromResponse(exceptionPayload);
    expect(exceptions).toHaveLength(1);
    expect(exceptions[0]).toEqual({
      id: 3, employee_id: 4, employee_name: 'Asha Verma', employee_number: 'EMP-4',
      attendance_day_id: 9, attendance_session_id: 12,
      desktop_activity_interval_id: 22, started_at_utc: '2026-12-11T09:02:00+00:00',
      ended_at_utc: '2026-12-11T09:12:00+00:00', reason: 'Was on a client call.',
      status: 'pending', requested_by_user_id: 7, decided_by_user_id: null,
      decision_reason: null, decided_at_utc: null,
    });
    expect(idleExceptionsFromResponse({ data: [{ id: 'bad' }] })).toEqual([]);
    const report = dayIdleReportFromResponse(dayReportPayload);
    expect(report?.system_idle_seconds).toBe(300);
    expect(report?.approved_excluded_idle_seconds).toBe(300);
    expect(report?.gross_idle_seconds).toBe(600);
    expect(report?.productivity_percent).toBe(91);
    expect(report?.idle_exclusions[0]?.applied_seconds).toBe(300);
    expect(dayIdleReportFromResponse({ data: null })).toBeNull();
  });

  it('formats timestamps without throwing on bad input', () => {
    expect(formatIdleTimestamp('not-a-date')).toBe('not-a-date');
    const formatted = formatIdleTimestamp('2026-12-11T09:02:00+00:00');
    expect(formatted).not.toBe('2026-12-11T09:02:00+00:00');
    // Rendered in the viewer's local timezone (09:02 UTC is 14:32 IST),
    // so assert the formatted date, not a hardcoded clock time.
    expect(formatted).toMatch(/Dec 11/);
  });
});

describe('IdleExceptionsPage', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  function mockApiFetch() {
    const calls: { url: string; method: string; body: string | null }[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      const method = (init?.method ?? 'GET').toUpperCase();
      const body = typeof init?.body === 'string' ? init.body : null;
      calls.push({ url, method, body });
      const okJson = (payload: unknown, status = 200) =>
        new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } });
      if (url.includes('/api/v1/attendance/me/idle-exceptions')) return okJson(exceptionPayload);
      if (url.includes('/api/v1/attendance/idle-exceptions/review-queue')) return okJson(exceptionPayload);
      if (url.includes('/idle-exclusions') && method === 'GET') return okJson(dayReportPayload);
      if (url.includes('/decision') && method === 'POST') {
        return okJson({ data: { ...exceptionPayload.data[0], status: 'approved', decision_reason: 'Verified.' } });
      }
      return okJson({ data: [] });
    });
    return calls;
  }

  function renderPage(role: string) {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <IdleExceptionsPage role={role} />
        </QueryClientProvider>
      </MemoryRouter>,
    );
  }

  it('lets an employee raise an exception and shows their list', async () => {
    const calls = mockApiFetch();
    renderPage('Employee');

    expect(await screen.findByRole('heading', { name: 'Idle Time' })).toBeTruthy();
    expect(screen.getByText(/Explain genuine breaks here so they are not counted as idle\./)).toBeTruthy();
    expect(await screen.findByText(/Was on a client call\./)).toBeTruthy();
    expect(screen.queryByRole('heading', { name: 'Review queue' })).toBeNull();

    const raiseButton = screen.getByRole('button', { name: 'Raise exception' });
    expect((raiseButton as HTMLButtonElement).disabled).toBe(true);
    const [startInput, endInput] = screen.getAllByLabelText(/Idle (from|until)/) as HTMLInputElement[];
    fireEvent.change(startInput, { target: { value: '2026-12-11T09:02:00' } });
    fireEvent.change(endInput, { target: { value: '2026-12-11T09:12:00' } });
    fireEvent.change(screen.getByPlaceholderText(/Was in a client meeting/i), {
      target: { value: 'Was in a client meeting.' },
    });
    expect((raiseButton as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(raiseButton);

    await waitFor(() => {
      const post = calls.find((call) => call.method === 'POST' && call.url === '/api/v1/attendance/idle-exceptions');
      expect(post).toBeDefined();
      expect(JSON.parse(post?.body ?? '{}').reason).toBe('Was in a client meeting.');
    });
    expect(await screen.findByText(/Exception raised/)).toBeTruthy();
  });

  it('shows the approver queue, day report reconciliation and approve action for a Team Leader', async () => {
    const calls = mockApiFetch();
    renderPage('Team Leader');

    expect(await screen.findByRole('heading', { name: 'Idle Time Review' })).toBeTruthy();
    expect(await screen.findByRole('heading', { name: 'Review queue' })).toBeTruthy();
    expect((await screen.findAllByText(/Was on a client call\./)).length).toBeGreaterThanOrEqual(1);
    // Review queue shows the employee name + number, not only the numeric ID.
    expect(screen.getByText(/Asha Verma \(EMP-4\)/)).toBeTruthy();
    expect(screen.queryByText(/^Employee 4 ·/)).toBeNull();

    const decisionInput = screen.getByPlaceholderText(/Verified against the call log/i);
    fireEvent.change(decisionInput, { target: { value: 'Verified.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
    await waitFor(() => {
      const decision = calls.find((call) => call.url.includes('/decision'));
      expect(decision).toBeDefined();
      expect(JSON.parse(decision?.body ?? '{}')).toEqual({ decision: 'approved', decision_reason: 'Verified.' });
    });

    // The day-report Employee ID input comes first in the DOM; the direct
    // exclusion form has its own "e.g. 4" input further down.
    const reportEmployeeInput = screen.getAllByPlaceholderText(/e\.g\. 4/)[0] as HTMLInputElement;
    fireEvent.change(reportEmployeeInput, { target: { value: '4' } });
    fireEvent.change(screen.getByLabelText('Work date'), { target: { value: '2026-12-11' } });
    fireEvent.click(screen.getByRole('button', { name: 'Show day idle report' }));
    expect(await screen.findByText(/counted idle 5m 00s/)).toBeTruthy();
    expect(await screen.findByText(/approved-excluded idle 5m 00s/)).toBeTruthy();
    expect(await screen.findByText(/gross idle 10m 00s/)).toBeTruthy();
    expect(await screen.findByText(/productivity 91%/)).toBeTruthy();
  });
});
