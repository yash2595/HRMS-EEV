// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmployeeWorkspaceDashboard } from './EmployeeWorkspace';

vi.mock('./auth', () => ({
  captureLoginLocation: vi.fn(async () => ({ latitude: 0, longitude: 0, accuracy_meters: 20, captured_at: new Date().toISOString() })),
  formatLocationCaptureError: vi.fn(() => 'Location unavailable.'),
}));

function mockFetch(wfhApproved: boolean) {
  const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
    status: 200, headers: { 'Content-Type': 'application/json' },
  });
  return vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    if (url.includes('/api/v1/desktop/status')) return okJson({ data: { connected: true, state: 'connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
    if (url.includes('/api/v1/wfh-requests')) {
      return okJson({ data: wfhApproved ? [{
        id: 1, status: 'approved',
        starts_at_utc: new Date(Date.now() - 3600_000).toISOString(),
        ends_at_utc: new Date(Date.now() + 3600_000).toISOString(),
      }] : [] });
    }
    if (url.includes('/api/v1/dashboard')) return okJson({ data: { sections: {} } });
    if (url.includes('/api/v1/attendance/me/days')) return okJson({ data: { data: [] } });
    return okJson({ data: [] });
  });
}

function renderDashboard() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <MemoryRouter>
      <QueryClientProvider client={queryClient}>
        <EmployeeWorkspaceDashboard name="Bhardwaj" userId={7} officeId={1} />
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

describe('clock-in clarity', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('defaults to Remote/WFH + System Work with visible consequences when WFH is approved now', async () => {
    mockFetch(true);
    renderDashboard();
    expect(await screen.findByText(/E2V Desktop connected ✓ — ready to clock in/)).toBeTruthy();
    await waitFor(() => {
      expect(screen.getByText(/your WFH approval covers right now/i)).toBeTruthy();
    });
    expect(screen.getByText(/System Work \(E2V tracking will run\)/)).toBeTruthy();
    expect(screen.getByText(/tracking starts automatically within about 10 seconds/i)).toBeTruthy();
    const remote = screen.getByRole('button', { name: /Remote \/ WFH/i });
    expect(remote.className).toContain('on');
  });

  it('without WFH approval keeps Office default and warns Remote needs approval', async () => {
    mockFetch(false);
    renderDashboard();
    expect(await screen.findByText(/inside the office geofence to clock in and track/i)).toBeTruthy();
    const office = screen.getByRole('button', { name: /Office/i });
    expect(office.className).toContain('on');
  });
});
