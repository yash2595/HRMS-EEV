// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmployeeWorkspacePage } from './EmployeeWorkspacePages';
import type { CurrentUser } from './api';

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

const user = {
  id: 1,
  name: 'Navneet Kumar',
  email: 'navneet@example.com',
  workspaces: [],
  active_workspace: null,
  employee: { id: 11, employee_number: 'EEV-11', designation: null, department: null, office_id: null, office: null },
} as unknown as CurrentUser;

function renderSessionsPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <EmployeeWorkspacePage item={{ label: 'Sessions & devices', path: '/sessions' }} user={user} />
    </QueryClientProvider>,
  );
}

describe('EmployeeWorkspacePage /sessions', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('renders the sessions & devices panel instead of "No records are available"', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/me/sessions')) {
        return jsonResponse({
          data: {
            web_sessions: [
              { id: 1, type: 'web', status: 'active', logged_in_at_utc: '2026-12-13T09:00:00Z', ip_address: '203.0.113.7', browser_information: 'Chrome on Windows', is_current: true },
            ],
            api_tokens: [],
            desktop_devices: [
              { id: 24, client_device_uuid: '123e4567-e89b-42d3-a456-426614174000', device_name: 'E2V Workforce Windows Desktop', status: 'active', last_heartbeat_at_utc: '2026-12-13T10:00:00Z' },
            ],
          },
        });
      }
      return jsonResponse({ data: [] });
    });

    renderSessionsPage();

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Sessions & devices', level: 2 })).toBeTruthy());
    await waitFor(() => expect(screen.getByText(/Chrome on Windows/)).toBeTruthy());
    expect(screen.getByText(/E2V Workforce Windows Desktop/)).toBeTruthy();
    // The employee can revoke their own desktop device from this page.
    expect(screen.getByRole('button', { name: 'Disconnect this computer' })).toBeTruthy();
    expect(screen.queryByText('No records are available for this section.')).toBeNull();
  });

  it('revokes a desktop device from the employee workspace', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/me/sessions')) {
        return jsonResponse({
          data: {
            web_sessions: [],
            api_tokens: [],
            desktop_devices: [
              { id: 24, client_device_uuid: '123e4567-e89b-42d3-a456-426614174000', device_name: 'E2V Workforce Windows Desktop', status: 'active', last_heartbeat_at_utc: null },
            ],
          },
        });
      }
      if (url.includes('/api/v1/desktop/devices/24/revoke')) {
        expect(init?.method).toBe('POST');
        return jsonResponse({ data: {} });
      }
      return jsonResponse({ data: [] });
    });

    renderSessionsPage();

    const revoke = await screen.findByRole('button', { name: 'Disconnect this computer' });
    fireEvent.click(revoke);
    // Two-step confirm before anything is revoked.
    expect(fetchMock.mock.calls.some((call) => String(call[0]).includes('/revoke'))).toBe(false);
    fireEvent.click(await screen.findByRole('button', { name: 'Confirm disconnect this computer?' }));

    await waitFor(() => expect(screen.getByText('Desktop device revoked.')).toBeTruthy());
    expect(fetchMock.mock.calls.some((call) => String(call[0]).includes('/api/v1/desktop/devices/24/revoke'))).toBe(true);
  });

  it('still shows web sessions when no desktop devices are paired', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/me/sessions')) {
        return jsonResponse({
          data: {
            web_sessions: [
              { id: 1, type: 'web', status: 'active', logged_in_at_utc: '2026-12-13T09:00:00Z', ip_address: '203.0.113.7', browser_information: 'Chrome on Windows', is_current: true },
            ],
            api_tokens: [],
            desktop_devices: [],
          },
        });
      }
      return jsonResponse({ data: [] });
    });

    renderSessionsPage();

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Sessions & devices', level: 2 })).toBeTruthy());
    await waitFor(() => expect(screen.getByText(/Chrome on Windows/)).toBeTruthy());
    expect(screen.getByText('No desktop devices paired.')).toBeTruthy();
    expect(screen.queryByText('No records are available for this section.')).toBeNull();
  });
});
