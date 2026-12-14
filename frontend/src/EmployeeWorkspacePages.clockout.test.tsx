// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { CurrentUser } from './api';
import { EmployeeWorkspacePage } from './EmployeeWorkspacePages';

vi.mock('./auth', () => ({
  captureLoginLocation: vi.fn(async () => ({
    latitude: 28.6139,
    longitude: 77.209,
    accuracy_meters: 20,
    captured_at: new Date().toISOString(),
  })),
  formatLocationCaptureError: vi.fn(() => 'Location unavailable.'),
}));

const okJson = (payload: unknown, status = 200) => new Response(JSON.stringify(payload), {
  status,
  headers: { 'Content-Type': 'application/json' },
});

const user: CurrentUser = {
  id: 7,
  name: 'Yash',
  email: 'yash@example.com',
  workspaces: [],
  active_workspace: null,
  employee: { id: 9, employee_number: 'E9', designation: null, department: null, office_id: 1, office: 'HQ' },
};

function renderAttendance() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <EmployeeWorkspacePage item={{ label: 'Attendance', path: '/attendance' }} user={user} />
    </QueryClientProvider>,
  );
}

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('Attendance End session clock-out', () => {
  it('happy path: session-scoped pre-fill, posts summary to /end', async () => {
    const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
    const now = Date.now();
    const checkIn = new Date(now - 60 * 60_000).toISOString();
    let ended = false;
    const endBodies: string[] = [];
    const urls: string[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      urls.push(url);
      if (url.includes('/api/v1/office-hours')) {
        return okJson({ data: { configured: true, start: '00:00', end: '23:59', timezone: 'Asia/Kolkata', is_after_hours: false } });
      }
      if (url.includes('/task-time/days/')) {
        return okJson({ data: { intervals: [{
          project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Work',
          started_at_utc: new Date(now - 50 * 60_000).toISOString(),
          ended_at_utc: new Date(now - 20 * 60_000).toISOString(),
        }] } });
      }
      if (url.includes('/work-sessions/88/end') && init?.method === 'POST') {
        endBodies.push(typeof init.body === 'string' ? init.body : '');
        ended = true;
        return okJson({ data: { id: 88, work_summary_outcome: { note: "Added to today's TCR draft." } } });
      }
      if (url.includes('/attendance/me/days')) {
        return okJson({ data: { data: [{
          id: 5, work_date: today, status: 'open',
          sessions: [{ id: 88, check_in_at_utc: checkIn, check_out_at_utc: ended ? new Date().toISOString() : null, breaks: [] }],
        }] } });
      }
      if (url.includes('/api/v1/projects')) return okJson({ data: [], meta: { per_page: 100, total: 0 } });
      return okJson({ data: [] });
    });

    renderAttendance();
    fireEvent.click(await screen.findByRole('button', { name: 'End session' }));
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    const minutes = await within(form).findByLabelText(/Minutes for ALP-T1/i) as HTMLInputElement;
    expect(minutes.value).toBe('30');
    expect(urls.some((url) => url.includes(`attendance_session_id=88`))).toBe(true);

    fireEvent.change(within(form).getByLabelText(/Work done for ALP-T1/i), {
      target: { value: 'Wrapped up the attendance flow.' },
    });
    fireEvent.click(within(form).getByRole('button', { name: /^End session/ }));

    expect(await screen.findByText(/Added to today's TCR draft/)).toBeTruthy();
    expect(endBodies).toHaveLength(1);
    expect(JSON.parse(endBodies[0] ?? '{}')).toEqual({
      work_summary: [{ project_id: 3, project_task_id: 11, minutes: 30, work_done: 'Wrapped up the attendance flow.' }],
    });
  });

  it('server 422 row errors map onto entries and the form stays open', async () => {
    const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
    const now = Date.now();
    const checkIn = new Date(now - 60 * 60_000).toISOString();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/office-hours')) {
        return okJson({ data: { configured: true, start: '00:00', end: '23:59', timezone: 'Asia/Kolkata', is_after_hours: false } });
      }
      if (url.includes('/task-time/days/')) {
        return okJson({ data: { intervals: [{
          project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Work',
          started_at_utc: new Date(now - 50 * 60_000).toISOString(),
          ended_at_utc: new Date(now - 20 * 60_000).toISOString(),
        }] } });
      }
      if (url.includes('/work-sessions/88/end') && init?.method === 'POST') {
        return okJson({
          message: 'The given data was invalid.',
          errors: { 'work_summary.0.minutes': ['Minutes exceed this session.'] },
        }, 422);
      }
      if (url.includes('/attendance/me/days')) {
        return okJson({ data: { data: [{
          id: 5, work_date: today, status: 'open',
          sessions: [{ id: 88, check_in_at_utc: checkIn, check_out_at_utc: null, breaks: [] }],
        }] } });
      }
      if (url.includes('/api/v1/projects')) return okJson({ data: [], meta: { per_page: 100, total: 0 } });
      return okJson({ data: [] });
    });

    renderAttendance();
    fireEvent.click(await screen.findByRole('button', { name: 'End session' }));
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    await within(form).findByLabelText(/Minutes for ALP-T1/i);
    fireEvent.change(within(form).getByLabelText(/Work done for ALP-T1/i), {
      target: { value: 'Wrapped up the attendance flow.' },
    });
    fireEvent.click(within(form).getByRole('button', { name: /^End session/ }));

    expect(await within(form).findByText('Minutes exceed this session.')).toBeTruthy();
    // Form stays open for correction; editing clears the row error.
    fireEvent.change(within(form).getByLabelText(/Minutes for ALP-T1/i), { target: { value: '25' } });
    await waitFor(() => expect(within(form).queryByText('Minutes exceed this session.')).toBeNull());
  });

  it('overtime parity: after-hours End session sends the logout report to the Team Lead', async () => {
    const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
    const now = Date.now();
    const checkIn = new Date(now - 60 * 60_000).toISOString();
    let ended = false;
    const reportBodies: string[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/office-hours')) {
        return okJson({ data: { configured: true, start: '09:00', end: '18:00', timezone: 'Asia/Kolkata', is_after_hours: true } });
      }
      if (url.includes('/task-time/days/')) return okJson({ data: { intervals: [] } });
      if (url.includes('/overtime/requests/logout-report') && init?.method === 'POST') {
        reportBodies.push(typeof init.body === 'string' ? init.body : '');
        return okJson({ data: { id: 1 } }, 201);
      }
      if (url.includes('/work-sessions/88/end') && init?.method === 'POST') {
        ended = true;
        return okJson({ data: { id: 88, work_summary_outcome: { note: "Added to today's TCR draft." } } });
      }
      if (url.includes('/attendance/me/days')) {
        return okJson({ data: { data: [{
          id: 5, work_date: today, status: 'open',
          sessions: [{ id: 88, check_in_at_utc: checkIn, check_out_at_utc: ended ? new Date().toISOString() : null, breaks: [] }],
        }] } });
      }
      if (url.includes('/api/v1/projects')) return okJson({ data: [], meta: { per_page: 100, total: 0 } });
      return okJson({ data: [] });
    });

    renderAttendance();
    fireEvent.click(await screen.findByRole('button', { name: 'End session' }));
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    expect(await within(form).findByText(/Overtime — report goes to your Team Lead/)).toBeTruthy();
    fireEvent.change(await within(form).findByLabelText(/Minutes for General work/i), { target: { value: '45' } });
    fireEvent.change(within(form).getByLabelText(/Work done for General work/i), {
      target: { value: 'Fixed the production issue.' },
    });
    fireEvent.click(within(form).getByRole('button', { name: /End session & send overtime report/ }));

    expect(await screen.findByText(/overtime report was sent to your Team Lead/i)).toBeTruthy();
    expect(reportBodies).toHaveLength(1);
    expect(JSON.parse(reportBodies[0] ?? '{}')).toEqual({
      attendance_day_id: 5,
      attendance_session_ids: [88],
      work_summary: 'General work — 45 min: Fixed the production issue.',
    });
  });
});
