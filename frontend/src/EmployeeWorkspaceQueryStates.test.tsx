// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmployeeWorkspaceDashboard } from './EmployeeWorkspace';
import { UpcomingMeetingsWidget } from './EmployeeDashboardWidgets';

vi.mock('./auth', () => ({
  captureLoginLocation: vi.fn(async () => ({ latitude: 0, longitude: 0, accuracy_meters: 20, captured_at: new Date().toISOString() })),
  formatLocationCaptureError: vi.fn(() => 'Location unavailable.'),
}));

const FALSE_EMPTY_TEXTS = [
  /all caught up/i,
  /No upcoming or recent meetings/i,
  /No pending assigned project tasks/i,
  /No leave balance records/i,
  /No upcoming holidays/i,
  /No active projects/i,
  /Not Filed/i,
  /No meetings or events in the next 14 days/i,
];

const find = (text: RegExp) => screen.findByText(text, {}, { timeout: 15_000 });

function renderDashboard() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <MemoryRouter>
      <QueryClientProvider client={queryClient}>
        <EmployeeWorkspaceDashboard name="Test Employee" userId={7} officeId={1} />
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

describe('employee dashboard pending/error states (no false empty/zero)', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('when queries fail shows clear error + Retry per section, never false empty states', { timeout: 20_000 }, async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
      new Response(JSON.stringify({ message: 'boom' }), { status: 500, headers: { 'Content-Type': 'application/json' } }));
    renderDashboard();
    expect(await find(/Notifications could not be loaded\./)).toBeTruthy();
    expect(await find(/Leave balances could not be loaded\./)).toBeTruthy();
    expect(await find(/Upcoming holidays could not be loaded\./)).toBeTruthy();
    expect(await find(/Assigned projects could not be loaded\./)).toBeTruthy();
    expect(await find(/Company notices could not be loaded\./)).toBeTruthy();
    expect(await find(/Meetings could not be loaded\./)).toBeTruthy();
    expect(await find(/Weekly productivity score could not be loaded\./)).toBeTruthy();
    expect(screen.getAllByRole('button', { name: 'Retry' }).length).toBeGreaterThan(5);
    for (const text of FALSE_EMPTY_TEXTS) expect(screen.queryByText(text)).toBeNull();
  });

  it('only after successful empty responses shows the empty states', { timeout: 20_000 }, async () => {
    const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
      status: 200, headers: { 'Content-Type': 'application/json' },
    });
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      if (url.includes('/api/v1/dashboard')) return okJson({ data: { sections: {} } });
      if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
      return okJson({ data: [] });
    });
    renderDashboard();
    expect(await find(/all caught up/i)).toBeTruthy();
    expect(await find(/No leave balance records/i)).toBeTruthy();
    expect(await find(/No upcoming holidays/i)).toBeTruthy();
    expect(await find(/No active projects/i)).toBeTruthy();
    expect(await find(/No upcoming or recent meetings/i)).toBeTruthy();
  });

  it('upcoming widget: one failed source is an error, not a false empty list', { timeout: 20_000 }, async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/meetings')) {
        return new Response(JSON.stringify({ message: 'boom' }), { status: 500, headers: { 'Content-Type': 'application/json' } });
      }
      return new Response(JSON.stringify({ data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <UpcomingMeetingsWidget />
        </QueryClientProvider>
      </MemoryRouter>,
    );
    expect(await find(/Upcoming meetings could not be loaded — this list may be incomplete\./)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Retry' })).toBeTruthy();
    expect(screen.queryByText(/No meetings or events in the next 14 days/i)).toBeNull();
  });
  it('while queries are pending shows Loading… per section, never false empty states', { timeout: 20_000 }, () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(() => new Promise<Response>(() => undefined));
    renderDashboard();
    expect(screen.getAllByText(/Loading .*…/).length).toBeGreaterThan(5);
    expect(screen.getByText(/Loading notifications…/)).toBeTruthy();
    expect(screen.getByText(/Loading leave balances…/)).toBeTruthy();
    expect(screen.getByText(/Loading upcoming holidays…/)).toBeTruthy();
    expect(screen.getByText(/Loading assigned projects…/)).toBeTruthy();
    for (const text of FALSE_EMPTY_TEXTS) expect(screen.queryByText(text)).toBeNull();
  });

});

