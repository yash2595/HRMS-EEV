// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmployeeWorkspaceDashboard } from './EmployeeWorkspace';
import { captureLoginLocation } from './auth';

const mockedCaptureLoginLocation = vi.mocked(captureLoginLocation);

vi.mock('./auth', () => ({
  captureLoginLocation: vi.fn(async () => ({
    latitude: 28.6139,
    longitude: 77.209,
    accuracy_meters: 20,
    captured_at: new Date().toISOString(),
  })),
  formatLocationCaptureError: vi.fn(() => 'Location unavailable.'),
}));

function mockApiFetch(desktopStatusData: Record<string, unknown>) {
  return vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    const okJson = (payload: unknown) =>
      new Response(JSON.stringify(payload), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });

    if (url.includes('/api/v1/desktop/status')) {
      // Realistic status payload: a connected desktop always carries a
      // fresh heartbeat, device id and max age (shared readiness truth).
      return okJson({ data: desktopStatusData.connected === true
        ? { device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString(), ...desktopStatusData }
        : desktopStatusData });
    }
    if (url.includes('/api/v1/dashboard')) {
      return okJson({ data: { meetings: [], tasks: [] } });
    }
    if (url.includes('/work-mode-summary')) {
      const workDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
      return okJson({ data: {
        work_date: workDate,
        activity: { system_active_seconds: 0, system_idle_seconds: 0 },
        live_activity: {
          observed_system_active_seconds: 2,
          observed_system_idle_seconds: 301,
          observed_offline_seconds: 0,
          observed_unclassified_seconds: 0,
          policy_unverified_seconds: 301,
          policy_exclusion_reasons: { NO_SHIFT_ASSIGNED: 301 },
          break_seconds: 0,
          declared_non_system_seconds: 0,
        },
      } });
    }
    if (url.includes('/api/v1/attendance/me/days')) {
      return okJson({ data: { data: [] } });
    }
    if (url.includes('/api/v1/task-time/current')) {
      return okJson({ data: { active: null, day_total_seconds: 0 } });
    }
    return okJson({ data: [] });
  });
}

describe('EmployeeWorkspaceDashboard Clock in desktop guard', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    window.localStorage.clear();
  });

  it('keeps Clock in disabled for both work modes until the desktop is ready', async () => {
    mockApiFetch({
      connected: false,
      state: 'not_connected',
      code: 'DESKTOP_NOT_CONNECTED',
      message: 'E2V Desktop is open but not connected to this portal yet. Click Connect E2V Desktop in the portal banner, then try again.',
    });

    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    });

    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    const clockInButton = await screen.findByRole('button', { name: 'Clock in' });
    expect((clockInButton as HTMLButtonElement).disabled).toBe(true);

    const manualModeButton = screen.getByRole('button', { name: /Non-System Work/i });
    expect((manualModeButton as HTMLButtonElement).disabled).toBe(true);
  });

  it('enables Clock in under SYSTEM_WORK when desktop status is connected', async () => {
    mockApiFetch({
      connected: true,
      state: 'connected',
      code: 'DESKTOP_CONNECTED',
      message: 'E2V Desktop is connected.',
    });

    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    });

    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    await waitFor(() => {
      expect((screen.getByRole('button', { name: 'Clock in' }) as HTMLButtonElement).disabled).toBe(false);
    });
  });

  it('shows the outdated prompt in the clock-in area for a connected older companion, without blocking Clock in', async () => {
    mockApiFetch({
      connected: true,
      state: 'connected',
      code: null,
      app_version: '0.1.23',
      message: 'E2V Desktop is connected.',
    });
    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    expect(await screen.findByText(
      'Your E2V Desktop is an older version. Download the latest (0.1.29) and install it over the old one — your pairing and saved time stay.',
    )).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Download latest E2V Desktop (0.1.29)' })
      .getAttribute('href')).toBe('/downloads/E2V-Workforce-Setup.exe');
    await waitFor(() => {
      expect((screen.getByRole('button', { name: 'Clock in' }) as HTMLButtonElement).disabled).toBe(false);
    });
  });

  it('shows Electron-observed seconds and explains why policy excluded telemetry', async () => {
    mockApiFetch({ connected: true, state: 'connected' });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    expect(await screen.findByText(/E2V observed 00:00:02 active and 00:05:01 idle/i)).toBeTruthy();
    expect(screen.getAllByRole('status').some((el) => el.textContent?.includes('Common shift unresolved'))).toBe(true);
  });

  it('checks attendance state and retries once after a Render 502 restart', async () => {
    let checkinAttempts = 0;
    const okJson = (payload: unknown, status = 200) => new Response(JSON.stringify(payload), {
      status,
      headers: { 'Content-Type': 'application/json' },
    });
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      if (url.includes('/api/v1/dashboard')) return okJson({ data: { sections: {} } });
      if (url.includes('/api/v1/attendance/work-sessions') && init?.method === 'POST') {
        checkinAttempts += 1;
        if (checkinAttempts === 1) return okJson({ message: 'upstream restarting' }, 502);
        return okJson({ data: { id: 77, policy_outcome: { count_reason: 'NO_SHIFT_ASSIGNED', countable: false } } }, 201);
      }
      if (url.includes('/api/v1/attendance/me/days')) {
        const sessions = checkinAttempts >= 2
          ? [{ id: 77, check_in_at_utc: new Date().toISOString(), check_out_at_utc: null, breaks: [] }]
          : [];
        return okJson({ data: { data: [{ id: 5, work_date: new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date()), status: 'open', sessions }] } });
      }
      if (url.includes('/api/v1/attendance/me/task-time/current')) return okJson({ data: null });
      return okJson({ data: [] });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    const clockInButton = await screen.findByRole('button', { name: 'Clock in' });
    await waitFor(() => expect((clockInButton as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(clockInButton);

    expect(await screen.findByText(/Today's attendance is saved pending review/i)).toBeTruthy();
    expect(checkinAttempts).toBe(2);
  });

  it('posts clock-in without any location first and never asks the browser for geolocation when the server accepts it', async () => {
    // After office hours the server accepts a remote clock-in with no
    // location, so the first POST must carry no `location` key and the
    // browser geolocation prompt must never fire.
    const bodies: string[] = [];
    const okJson = (payload: unknown, status = 200) => new Response(JSON.stringify(payload), {
      status,
      headers: { 'Content-Type': 'application/json' },
    });
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      if (url.includes('/api/v1/dashboard')) return okJson({ data: { sections: {} } });
      if (url.includes('/api/v1/attendance/work-sessions') && init?.method === 'POST') {
        bodies.push(typeof init?.body === 'string' ? init.body : '');
        return okJson({ data: { id: 78, policy_outcome: { count_reason: null, countable: true } } }, 201);
      }
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      if (url.includes('/api/v1/attendance/me/task-time/current')) return okJson({ data: null });
      return okJson({ data: [] });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    const clockInButton = await screen.findByRole('button', { name: 'Clock in' });
    await waitFor(() => expect((clockInButton as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(clockInButton);

    expect(await screen.findByText(/Checked in\. Your workday timer/i)).toBeTruthy();
    expect(bodies).toHaveLength(1);
    expect(JSON.parse(bodies[0] ?? '{}')).not.toHaveProperty('location');
    expect(mockedCaptureLoginLocation).not.toHaveBeenCalled();
  });

  it('captures location and retries only when the server answers with a location validation error', async () => {
    // Inside office hours the server 422s without a location; only then
    // may the browser be asked for geolocation, exactly once.
    const bodies: string[] = [];
    let attempts = 0;
    const okJson = (payload: unknown, status = 200) => new Response(JSON.stringify(payload), {
      status,
      headers: { 'Content-Type': 'application/json' },
    });
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      if (url.includes('/api/v1/dashboard')) return okJson({ data: { sections: {} } });
      if (url.includes('/api/v1/attendance/work-sessions') && init?.method === 'POST') {
        attempts += 1;
        bodies.push(typeof init?.body === 'string' ? init.body : '');
        if (attempts === 1) return okJson({ message: 'The given data was invalid.', errors: { location: ['A fresh location is required for this work session.'] } }, 422);
        return okJson({ data: { id: 79, policy_outcome: { count_reason: null, countable: true } } }, 201);
      }
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      if (url.includes('/api/v1/attendance/me/task-time/current')) return okJson({ data: null });
      return okJson({ data: [] });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    const clockInButton = await screen.findByRole('button', { name: 'Clock in' });
    await waitFor(() => expect((clockInButton as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(clockInButton);

    expect(await screen.findByText(/Checked in\. Your workday timer/i)).toBeTruthy();
    expect(attempts).toBe(2);
    expect(JSON.parse(bodies[0] ?? '{}')).not.toHaveProperty('location');
    expect(JSON.parse(bodies[1] ?? '{}')).toHaveProperty('location');
    expect(mockedCaptureLoginLocation).toHaveBeenCalledTimes(1);
  });

  it('blocks clock-out until the task-wise work summary is filled, then posts it to /end', async () => {
    // Mandatory logout summary: Clock out opens the form pre-filled from
    // this session's tracked task time; submit stays clickable but the
    // checklist names every blocker until entries are complete.
    mockedCaptureLoginLocation.mockClear();
    const endBodies: string[] = [];
    let ended = false;
    const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
    const checkIn = new Date(Date.now() - 2 * 60 * 60 * 1000).toISOString();
    const trackedStart = new Date(Date.now() - 90 * 60 * 1000).toISOString();
    const trackedEnd = new Date(Date.now() - 30 * 60 * 1000).toISOString();
    const okJson = (payload: unknown, status = 200) => new Response(JSON.stringify(payload), {
      status,
      headers: { 'Content-Type': 'application/json' },
    });
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      // Pin office hours around the session so the overtime logout path
      // never triggers regardless of the wall-clock time the test runs at.
      if (url.includes('/api/v1/office-hours')) return okJson({ data: { configured: true, start: '00:00', end: '23:59', timezone: 'Asia/Kolkata', is_after_hours: false } });
      if (url.includes('/api/v1/dashboard')) {
        return okJson({ data: { sections: { profile: { availability: 'ready', data: { employee_id: 9 } } } } });
      }
      if (url.includes('/work-mode-summary')) return okJson({ data: { work_date: today, activity: {}, live_activity: {} } });
      if (url.includes('/api/v1/attendance/me/task-time/days/')) {
        expect(url).toContain('attendance_session_id=55');
        return okJson({ data: { work_date: today, intervals: [{
          id: 1, project_id: 3, project_code: 'ALP', project_name: 'Alpha',
          task_id: 11, task_code: 'ALP-T1', task_title: 'Build logout summary',
          started_at_utc: trackedStart, ended_at_utc: trackedEnd, end_reason: 'paused', source: 'portal',
        }] } });
      }
      if (url.includes('/api/v1/attendance/work-sessions/55/end') && init?.method === 'POST') {
        endBodies.push(typeof init?.body === 'string' ? init.body : '');
        ended = true;
        return okJson({ data: {
          id: 55, check_out_at_utc: new Date().toISOString(),
          work_summary_outcome: {
            tcr_report_id: 4, tcr_status: 'draft', tcr_total_minutes: 45, entries_added: 1, total_minutes: 45,
            note: "Added to today's TCR draft. Review and submit it from the TCR page.",
          },
        } });
      }
      if (url.includes('/api/v1/attendance/me/days')) {
        return okJson({ data: { data: [{
          id: 5, work_date: today, status: 'open',
          sessions: [{ id: 55, check_in_at_utc: checkIn, check_out_at_utc: ended ? new Date().toISOString() : null, breaks: [] }],
        }] } });
      }
      if (url.includes('/api/v1/projects')) {
        return okJson({ data: [{ id: 3, name: 'Alpha', project_code: 'ALP', status: 'active' }], meta: { per_page: 100, total: 1 } });
      }
      if (url.includes('/api/v1/attendance/me/task-time/current')) return okJson({ data: null });
      return okJson({ data: [] });
    });

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    fireEvent.click(await screen.findByRole('button', { name: 'Clock out' }));

    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    const minutesInput = await within(form).findByLabelText(/Minutes for ALP-T1/i) as HTMLInputElement;
    expect(minutesInput.value).toBe('60'); // pre-filled from tracked task time
    const submit = within(form).getByRole('button', { name: /^Clock out/ }) as HTMLButtonElement;
    // Never silently disabled: clickable, with the blocker named exactly.
    expect(submit.disabled).toBe(false);
    expect(within(form).getByText(/1 entry needs a work-done note/i)).toBeTruthy();
    fireEvent.click(submit);
    expect(endBodies).toHaveLength(0); // invalid click posts nothing
    expect(within(form).getByText(/Add a short work-done note \(at least 3 characters — currently 0\)/i)).toBeTruthy();

    fireEvent.change(within(form).getByLabelText(/Work done for ALP-T1/i), {
      target: { value: 'Implemented the logout summary gate.' },
    });
    await waitFor(() => expect(within(form).queryByText(/entry needs a work-done note/i)).toBeNull());

    // Claiming more minutes than the 2-hour session blocks again, with numbers.
    fireEvent.change(minutesInput, { target: { value: '999' } });
    expect(await within(form).findByText(/Total 999 min is \d+ over this session \(\d+ min\)/i)).toBeTruthy();
    fireEvent.click(submit);
    expect(endBodies).toHaveLength(0);

    // Correcting the time unblocks; the corrected minutes are what posts.
    fireEvent.change(minutesInput, { target: { value: '45' } });
    await waitFor(() => expect(within(form).queryByText(/over this session/i)).toBeNull());
    fireEvent.click(submit);

    expect(await screen.findByText(/Added to today's TCR draft/i)).toBeTruthy();
    expect(endBodies).toHaveLength(1);
    expect(JSON.parse(endBodies[0] ?? '{}')).toEqual({
      work_summary: [{ project_id: 3, project_task_id: 11, minutes: 45, work_done: 'Implemented the logout summary gate.' }],
    });
    expect(mockedCaptureLoginLocation).not.toHaveBeenCalled();
  });
  it('blocks clock-in on device mismatch even when the server boolean says connected', async () => {
    // This browser is bound to device 99; the server reports device 24
    // connected with a fresh heartbeat (the 15:11 IST incident shape).
    window.localStorage.setItem('eev.desktop.companion.last_device_id.v1', '99');
    mockApiFetch({ connected: true, state: 'connected', device_id: 24 });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    await waitFor(() => {
      expect(screen.getAllByText(/E2V Desktop is connected on another computer/i).length).toBeGreaterThan(0);
    });
    expect((screen.getByRole('button', { name: 'Clock in' }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.queryByText(/E2V Desktop connected/i)).toBeNull();
  });

  it('shows the live idle banner with exact duration from the presence payload', async () => {
    // 2026-12-14 live issue: Electron idle, dashboard showed no idle
    // state. Presence now carries work_state system_idle plus the
    // exact current-episode seconds/since; the Activity Breakdown
    // banner must render it without a manual refresh.
    const idleSince = new Date(Date.now() - 301_000).toISOString();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
        status: 200, headers: { 'Content-Type': 'application/json' },
      });
      if (url.includes('/api/v1/desktop/status')) {
        return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      }
      if (url.includes('/api/v1/desktop/presence')) {
        return okJson({ data: [{
          device_id: 24, device_name: 'E2V Workforce Desktop', connection_state: 'online',
          work_state: 'system_idle', today_active_seconds: 2764, today_idle_seconds: 301,
          today_productivity_percent: 90, last_heartbeat_at_utc: new Date().toISOString(),
          current_idle_seconds: 301, current_idle_since_utc: idleSince,
        }] });
      }
      if (url.includes('/work-mode-summary')) {
        const workDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
        return okJson({ data: {
          work_date: workDate,
          activity: { system_active_seconds: 2764, system_idle_seconds: 301 },
          live_activity: {
            observed_system_active_seconds: 2764,
            observed_system_idle_seconds: 301,
            observed_offline_seconds: 0,
            observed_unclassified_seconds: 0,
            break_seconds: 0,
            declared_non_system_seconds: 0,
          },
        } });
      }
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      return okJson({ data: [] });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    const banner = (await screen.findByText(/Currently idle/i)).closest('p');
    expect(banner).toBeTruthy();
    expect(banner?.getAttribute('role')).toBe('alert');
    // 301s at payload time; the local 1s tick may have advanced it.
    expect(banner?.textContent).toMatch(/00:05:0[12] \(30[12]s\)/);
    expect(banner?.textContent).toMatch(/Idle today so far: 00:05:0[12]/);
  });

  it('reconciles Productive Hours with counted idle when observed idle differs', async () => {
    // Observed idle (900s, donut bucket) ≠ counted idle (300s, after
    // policy exclusions). Server productive = gross − counted idle −
    // break = 3600 − 300 − 300 = 3000s; verified subtracts the 300s
    // unverified too. The formula line must show counted idle so the
    // displayed arithmetic adds up, and name the observed figure.
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
        status: 200, headers: { 'Content-Type': 'application/json' },
      });
      if (url.includes('/api/v1/desktop/status')) {
        return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      }
      if (url.includes('/work-mode-summary')) {
        const workDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
        return okJson({ data: {
          work_date: workDate,
          activity: { system_active_seconds: 1800, system_idle_seconds: 300 },
          live_activity: {
            observed_system_active_seconds: 1800,
            observed_system_idle_seconds: 900,
            observed_offline_seconds: 0,
            observed_unclassified_seconds: 300,
            system_idle_seconds: 300,
            gross_recorded_seconds: 3600,
            break_seconds: 300,
            declared_non_system_seconds: 0,
            unknown_or_unverified_seconds: 300,
            productive_hours_seconds: 3000,
            verified_productive_seconds: 2700,
          },
        } });
      }
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      return okJson({ data: [] });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    expect(await screen.findByText('01:00:00 − 00:05:00 − 00:05:00 = 00:50:00 (3000s)')).toBeTruthy();
    expect(screen.getByText(/Counted idle excludes approved\/policy-excluded time; observed idle 00:15:00/)).toBeTruthy();
    expect(screen.getByText('00:45:00 (2700s)')).toBeTruthy();
    expect(screen.getByText(/included in Productive Hours, excluded from Verified productive/)).toBeTruthy();
  });

  it('shows the live productivity percent while the session is open, never 0% from a null completed figure', async () => {
    // 21 Dec 2026 live report: portal pill said "0% Productive" while
    // the companion showed 21%. Mid-session the server sends completed
    // activity.productivity_percent as null; Number(null) === 0 pinned
    // the pill to 0 and never fell through to live_activity's percent.
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
        status: 200, headers: { 'Content-Type': 'application/json' },
      });
      if (url.includes('/api/v1/desktop/status')) {
        return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      }
      if (url.includes('/work-mode-summary')) {
        const workDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
        return okJson({ data: {
          work_date: workDate,
          activity: { productivity_percent: null },
          live_activity: {
            observed_system_active_seconds: 80,
            observed_system_idle_seconds: 293,
            observed_offline_seconds: 59,
            observed_unclassified_seconds: 0,
            break_seconds: 0,
            declared_non_system_seconds: 0,
            productivity_percent: 21,
          },
        } });
      }
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      return okJson({ data: [] });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    expect(await screen.findByText(/21% Productive/)).toBeTruthy();
    expect(screen.queryByText(/0% Productive/)).toBeNull();
  });

  it('defers secondary widgets and never calls monthly analytics when the weekly score loads', async () => {
    // 21 Dec 2026 loading-speed fix: dashboard khulte hi ~23 calls ek
    // saath jaati thi. Secondary widgets primary data ke baad load
    // honge, aur monthly analytics (sirf weekly fallback) tabhi
    // chalegi jab weekly score na mile.
    const seen: string[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      seen.push(url);
      const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
        status: 200, headers: { 'Content-Type': 'application/json' },
      });
      if (url.includes('/api/v1/desktop/status')) {
        return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      }
      if (url.includes('/api/v1/attendance/me/weekly-score')) {
        return okJson({ data: { score: 82, productive_seconds: 3600, idle_seconds: 600, active_seconds: 3000, worked_days: 5 } });
      }
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      return okJson({ data: [] });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );

    // Secondary widget eventually loads (meetings), weekly score shows,
    // and the heavy monthly analytics fallback is never called.
    await waitFor(() => {
      expect(seen.some((url) => url.includes('/api/v1/meetings'))).toBe(true);
      expect(seen.some((url) => url.includes('/api/v1/attendance/me/weekly-score'))).toBe(true);
    });
    expect(seen.some((url) => url.includes('/api/v1/analytics/monthly'))).toBe(false);
  });

  it('never prints presence Online/System active while readiness is disconnected', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
        status: 200, headers: { 'Content-Type': 'application/json' },
      });
      if (url.includes('/api/v1/desktop/status')) {
        return okJson({ data: { connected: false, state: 'not_connected', code: 'DESKTOP_NOT_CONNECTED', message: 'Desktop not connected.' } });
      }
      if (url.includes('/api/v1/desktop/presence')) {
        // Stale/other-device presence row claiming online + system work.
        return okJson({ data: [{ device_id: 25, device_name: 'Other Laptop', connection_state: 'online', work_state: 'system_active', today_productivity_percent: 84 }] });
      }
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      return okJson({ data: [] });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    await waitFor(() => {
      expect(screen.getByText(/Desktop not connected/i)).toBeTruthy();
    });
    expect(screen.queryByText(/Other Laptop/)).toBeNull();
    expect(screen.queryByText(/Online · System/i)).toBeNull();
    expect(screen.queryByText(/84% observed/i)).toBeNull();
    expect((screen.getByRole('button', { name: 'Clock in' }) as HTMLButtonElement).disabled).toBe(true);
  });
});
