// @vitest-environment jsdom
//
// Worker-C backend wiring: MFA enrolment-confirm recovery codes shown
// once, grace nag from the MFA status read, and the Admin mail
// delivery-failure list with retry actions.
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { App } from './App';
import { sessionExpiryHeld, setSessionExpiryHold } from './api';
import {
  EmployeeWorkspacePage,
  mfaMissingNag,
  mfaRecoveryCodesFromResponse,
} from './EmployeeWorkspacePages';
import { AdminMailDeliveryFailures, EmployeeProvisioning, mailFailureRetryAction } from './RoleWorkspacePages';
import type { CurrentUser } from './api';

function json(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

const user = {
  id: 7,
  name: 'Smoke Tester',
  email: 'smoke@example.com',
  workspaces: [],
  active_workspace: null,
  employee: { id: 11, employee_number: 'EEV-11', designation: null, department: null, office_id: null, office: null },
} as unknown as CurrentUser;

function renderWithQuery(ui: React.ReactNode, entry = '/') {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <MemoryRouter initialEntries={[entry]}>
      <QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>
    </MemoryRouter>,
  );
}

describe('MFA recovery-code parsing and grace nag copy', () => {
  it('reads the one-time codes from the confirm response shape', () => {
    const codes = Array.from({ length: 8 }, (_, i) => `code-${i + 1}`);
    expect(mfaRecoveryCodesFromResponse({ enabled: true, recovery_codes: codes, recovery_codes_remaining: 8 }))
      .toEqual(codes);
    expect(mfaRecoveryCodesFromResponse({ data: { recovery_codes: codes } })).toEqual(codes);
    expect(mfaRecoveryCodesFromResponse({ recovery_codes: ['ok', '', 42, null] })).toEqual(['ok']);
    expect(mfaRecoveryCodesFromResponse(null)).toEqual([]);
    expect(mfaRecoveryCodesFromResponse({})).toEqual([]);
  });

  it('nags only when the status read says MFA is missing', () => {
    const base = { enabled: false, confirmed_at: null, recovery_codes_remaining: 0 };
    expect(mfaMissingNag(undefined)).toBeNull();
    expect(mfaMissingNag({ ...base, required: true, missing: false })).toBeNull();
    expect(mfaMissingNag({ ...base, required: true, missing: true, enforcement_enabled: false }))
      .toContain('before enforcement begins');
    expect(mfaMissingNag({ ...base, required: true, missing: true, enforcement_enabled: true }))
      .toContain('enforcement is on');
  });
});

describe('MfaControls enrolment confirm', () => {
  beforeEach(() => {
    window.sessionStorage.clear();
    // jsdom has no blob URLs; the QR <img> only needs a string.
    URL.createObjectURL = vi.fn(() => 'blob:qr');
    URL.revokeObjectURL = vi.fn();
  });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('shows grace nag, then the 8 recovery codes once, held against session-expiry flip', async () => {
    const codes = Array.from({ length: 8 }, (_, i) => `recovery-${i + 1}`);
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      const method = init?.method ?? 'GET';
      if (url.includes('/api/v1/me/mfa/enrollment/confirm')) {
        return json({ enabled: true, confirmed_at: new Date().toISOString(), recovery_codes: codes, recovery_codes_remaining: 8 });
      }
      if (url.includes('/api/v1/me/mfa/enrollment')) {
        return json({ enabled: false, confirmed: false, secret: 'JBSWY3DPEHPK3PXP', qr_code_svg: '<svg></svg>', message: 'Scan' }, 201);
      }
      if (url.includes('/api/v1/me/mfa')) {
        return json({
          enabled: false, confirmed_at: null, recovery_codes_remaining: 0,
          required: true, missing: true, enforcement_enabled: false, mfa_enrol_url: '/security',
        });
      }
      void method;
      return json({ data: [] });
    });

    renderWithQuery(<EmployeeWorkspacePage item={{ label: 'Security', path: '/security' }} user={user} />, '/security');

    // Grace nag from the status read, inside the security page itself.
    expect(await screen.findByText(/must use MFA/)).toBeTruthy();

    fireEvent.change(screen.getByLabelText('Current password'), { target: { value: 'correct horse battery' } });
    fireEvent.click(screen.getByRole('button', { name: 'Start enrollment' }));
    expect(await screen.findByText(/Setup key:/)).toBeTruthy();

    fireEvent.change(screen.getByLabelText('Authenticator code'), { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm enrollment' }));

    // All 8 codes displayed once with the save warning...
    for (const code of codes) {
      expect(await screen.findByText(code)).toBeTruthy();
    }
    expect(screen.getByText(/Save these 8 recovery codes now/)).toBeTruthy();
    // ...and the session-expiry notice is held while they are up, so
    // background polling cannot flip to login and lose them.
    expect(sessionExpiryHeld()).toBe(true);
    // Confirm must not refetch MFA status (session is logged out).
    const statusReads = fetchMock.mock.calls.filter(([input]) => String(input).endsWith('/api/v1/me/mfa'));
    expect(statusReads.length).toBeLessThanOrEqual(2);

    fireEvent.click(screen.getByRole('button', { name: 'I have saved these codes' }));
    await waitFor(() => expect(screen.queryByText(codes[0])).toBeNull());
    expect(sessionExpiryHeld()).toBe(false);
  });
});

describe('App MFA grace nag from status read', () => {
  beforeEach(() => { window.localStorage.clear(); window.sessionStorage.clear(); });
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  function mockAdmin(missing: boolean) {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      const path = url.split('?')[0];
      if (path === '/api/v1/me') {
        const workspace = { id: 1, name: 'Admin', permissions: ['desktop.devices.manage-own'] };
        return json({
          data: {
            id: 7, name: 'Smoke Tester', email: 'smoke@example.com',
            workspaces: [workspace], active_workspace: workspace,
            initial_setup_required: false, onboarding_stage: 'approved',
            employee: { id: 11, employee_number: 'EEV-11', designation: 'Admin', department: 'Ops', office_id: 1, office: 'HQ' },
          },
        });
      }
      if (path === '/api/v1/me/mfa') {
        return json({
          enabled: !missing, confirmed_at: null, recovery_codes_remaining: 0,
          required: true, missing, enforcement_enabled: false,
          mfa_enrol_url: missing ? '/security' : null,
        });
      }
      if (path === '/api/v1/notifications/counts') return json({ data: { unread: 0 } });
      if (path === '/api/v1/desktop/status') {
        return json({ data: { connected: true, state: 'connected', device_id: 24, bound_to_current_session: true, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
      }
      if (path === '/api/v1/desktop/devices') return json({ data: [] });
      if (path === '/api/v1/dashboard' || path === '/api/v1/admin-dashboard') return json({ data: {} });
      return json({ data: [] });
    });
  }

  it('shows the enrol nag on the dashboard when status says missing (session restore)', async () => {
    mockAdmin(true);
    renderWithQuery(<App />, '/');
    expect(await screen.findByText('Set up multi-factor authentication')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Enrol MFA now' }).getAttribute('href')).toBe('/security');
  });

  it('defers the session-expired flip while one-time codes are held, applies on release', async () => {
    mockAdmin(false);
    const view = renderWithQuery(<App />, '/');
    await waitFor(() => expect(view.container.querySelector('main')?.textContent ?? '').toContain('Desktop connected'));

    setSessionExpiryHold(true);
    window.dispatchEvent(new CustomEvent('eev:session-expired', { detail: { message: 'expired' } }));
    await new Promise((resolve) => { setTimeout(resolve, 50); });
    // Still on the portal, not flipped to login.
    expect(view.container.querySelector('main')).toBeTruthy();
    expect(screen.queryByText('Welcome to E2V')).toBeNull();

    setSessionExpiryHold(false);
    expect(await screen.findByText('Welcome to E2V')).toBeTruthy();
    expect(screen.getByText(/session expired or access was revoked/)).toBeTruthy();
  });

  it('does not nag when MFA is enrolled', async () => {
    mockAdmin(false);
    const view = renderWithQuery(<App />, '/');
    await waitFor(() => expect(view.container.querySelector('main')?.textContent ?? '').toContain('Desktop connected'));
    await new Promise((resolve) => { setTimeout(resolve, 50); });
    expect(screen.queryByText('Set up multi-factor authentication')).toBeNull();
  });
});

describe('Admin mail delivery failures', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  const notificationId = '123e4567-e89b-42d3-a456-426614174000';
  const items = [
    {
      type: 'notification_email', id: notificationId, recipient_user_id: 11,
      event_key: 'leave.approved', category: 'leave', delivery_status: 'failed',
      last_error_code: 'smtp_unavailable', attempt_count: 3,
      occurred_at_utc: '2026-12-14T10:00:00Z',
      retry: { method: 'POST', url: `/api/v1/admin/notifications/${notificationId}/retry-email` },
    },
    {
      type: 'invitation', id: 42, employee_id: 12, recipient_email: 'new@example.com',
      delivery_status: 'not_configured', last_error_code: 'mail_not_configured', attempt_count: 1,
      occurred_at_utc: '2026-12-14T09:00:00Z',
      retry: { method: 'POST', url: '/api/v1/employee-invitations/42/reissue' },
    },
    {
      type: 'password_recovery', id: 9, recipient_user_id: 13,
      delivery_status: 'failed', last_error_code: 'smtp_unavailable', attempt_count: null,
      occurred_at_utc: '2026-12-14T08:00:00Z',
      retry: { method: 'POST', url: '/forgot-password', note: 'User requests a fresh recovery link; Admin cannot re-send a single-use token.' },
    },
  ];

  it('allowlist: only notification retry and invitation reissue are Admin actions', () => {
    expect(mailFailureRetryAction(items[0])?.label).toBe('Retry email');
    expect(mailFailureRetryAction(items[1])?.label).toBe('Reissue invitation');
    expect(mailFailureRetryAction(items[2])).toBeNull();
    expect(mailFailureRetryAction({ retry: { url: 'https://evil.example/retry' } })).toBeNull();
    expect(mailFailureRetryAction({ retry: null })).toBeNull();
  });

  it('lists failures, retries notification email, reissues invitation with code, notes recovery', async () => {
    const posts: string[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/admin/mail-delivery-failures')) {
        const type = new URLSearchParams(url.split('?')[1] ?? '').get('type');
        const filtered = type ? items.filter((item) => item.type === type) : items;
        return json({
          data: filtered,
          meta: { counts: { notification_email: 1, invitation: 1, password_recovery: 1, first_login_otp: 0 }, total: 3, limit: 50 },
        });
      }
      if ((init?.method ?? 'GET') === 'POST') {
        posts.push(url);
        if (url.includes('/retry-email')) return json({ message: 'Notification email re-queued for delivery.', data: { id: notificationId, delivery_status: 'pending' } }, 202);
        if (url.includes('/reissue')) return json({ message: 'Invitation reissued.', data: { id: 43, delivery_status: 'failed', activation_code: 'ACT-CODE-123' } }, 201);
      }
      return json({ data: [] });
    });

    renderWithQuery(<AdminMailDeliveryFailures />, '/settings');

    expect(await screen.findByText('leave.approved')).toBeTruthy();
    expect(screen.getByText('new@example.com')).toBeTruthy();
    expect(screen.getByText(/Admin cannot re-send a single-use token/)).toBeTruthy();
    // No retry button for password recovery.
    expect(screen.getAllByRole('button', { name: /Retry email|Reissue invitation/ })).toHaveLength(2);

    fireEvent.click(screen.getByRole('button', { name: 'Retry email' }));
    expect(await screen.findByText('Notification email re-queued for delivery.')).toBeTruthy();
    expect(posts).toContain(`/api/v1/admin/notifications/${notificationId}/retry-email`);

    fireEvent.click(screen.getByRole('button', { name: 'Reissue invitation' }));
    expect(await screen.findByText(/Invitation reissued — email delivery: failed/)).toBeTruthy();
    expect(screen.getByText('ACT-CODE-123')).toBeTruthy();
    expect(posts).toContain('/api/v1/employee-invitations/42/reissue');

    // Type filter narrows the list via the server filter.
    fireEvent.change(screen.getByLabelText('Mail failure type'), { target: { value: 'invitation' } });
    expect(await screen.findByText('new@example.com')).toBeTruthy();
    await waitFor(() => expect(screen.queryByText('leave.approved')).toBeNull());
  });

  it('shows the empty state and a 403 error state', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => json({
      data: [], meta: { counts: { notification_email: 0, invitation: 0, password_recovery: 0, first_login_otp: 0 }, total: 0, limit: 50 },
    }));
    const first = renderWithQuery(<AdminMailDeliveryFailures />, '/settings');
    expect(await screen.findByText(/No failed mail deliveries/)).toBeTruthy();
    first.unmount();

    vi.restoreAllMocks();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => json({ message: 'Forbidden.' }, 403));
    renderWithQuery(<AdminMailDeliveryFailures />, '/settings');
    expect(await screen.findByText(/Mail delivery failures could not be loaded/)).toBeTruthy();
    expect(screen.getByText(/cannot view them/)).toBeTruthy();
  });
});

describe('Pending invitation email delivery visibility', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('shows delivery status per invitation and filters by it on the server', async () => {
    const requested: string[] = [];
    const rows = [
      { id: 1, employee_id: 11, employee_name: 'Sent Person', employee_number: 'EEV-11', recipient_email: 'sent@example.com', status: 'pending', expires_at: '2026-12-21T10:00:00Z', delivery_status: 'sent', delivery_attempt_count: 1 },
      { id: 2, employee_id: 12, employee_name: 'Failed Person', employee_number: 'EEV-12', recipient_email: 'failed@example.com', status: 'pending', expires_at: '2026-12-21T10:00:00Z', delivery_status: 'failed', delivery_error_code: 'smtp_unavailable', delivery_attempt_count: 2 },
    ];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      requested.push(url);
      if (url.includes('/api/v1/employee-invitations')) {
        const filter = new URLSearchParams(url.split('?')[1] ?? '').get('delivery_status');
        return json({ data: filter ? rows.filter((row) => row.delivery_status === filter) : rows });
      }
      return json({ data: [] });
    });

    renderWithQuery(<EmployeeProvisioning workspace="Admin" />, '/employees');

    expect(await screen.findByText('Failed Person')).toBeTruthy();
    expect(screen.getByText(/Failed — delivery failed, check mail settings · 2 attempts/)).toBeTruthy();
    expect(screen.getByText('Sent Person')).toBeTruthy();

    fireEvent.change(screen.getByLabelText('Invitation email delivery filter'), { target: { value: 'failed' } });
    expect(await screen.findByText('Failed Person')).toBeTruthy();
    await waitFor(() => expect(screen.queryByText('Sent Person')).toBeNull());
    expect(requested.some((url) => url.includes('delivery_status=failed'))).toBe(true);
  });
});
