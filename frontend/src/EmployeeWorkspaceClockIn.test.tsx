// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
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
      return okJson({ data: desktopStatusData });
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
  });

  it('keeps Clock in disabled for both work modes until the desktop is ready', async () => {
    mockApiFetch({
      connected: false,
      state: 'not_connected',
      code: 'DESKTOP_NOT_CONNECTED',
      message: 'EEV Workforce Desktop is required to clock in. Reconnect the desktop companion to this browser session, then retry.',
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
      message: 'Connected with fresh desktop heartbeat.',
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

    expect(await screen.findByText(/EEV observed 00:00:02 active and 00:05:01 idle/i)).toBeTruthy();
    expect(screen.getByRole('status').textContent).toContain('No shift assigned');
  });

  it('checks attendance state and retries once after a Render 502 restart', async () => {
    let checkinAttempts = 0;
    const okJson = (payload: unknown, status = 200) => new Response(JSON.stringify(payload), {
      status,
      headers: { 'Content-Type': 'application/json' },
    });
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected' } });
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

    expect(await screen.findByText(/No shift is assigned, so today's attendance is saved pending review/i)).toBeTruthy();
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
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected' } });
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
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected' } });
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
});
