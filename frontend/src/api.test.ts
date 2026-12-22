import { afterEach, describe, expect, it, vi } from 'vitest';
import { activateInvitation, ApiError, api, currentUser, mySessions, pauseCurrentTaskTimerOnTabExit, requestFirstLoginOtp, resetPassword, revokeAllMySessions, revokeDesktopDevice, revokeMyApiToken, revokeMyWebSession, safeDesktopDownloadUrl, safeDesktopLaunchUrl, safeDesktopPairUrl, safeDesktopShutdownUrl, signIn, switchWorkspace, verifyMfa } from './api';

afterEach(() => vi.unstubAllGlobals());

describe('central API client', () => {
  it('rejects non-local request targets', async () => {
    vi.stubGlobal('document', { cookie: '' });
    await expect(api('//external.example')).rejects.toThrow('Invalid API path.');
  });

  it('uses session cookies and CSRF protection for workspace changes', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=encoded-token' });
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: { active_workspace: { id: 4, name: 'HR', permissions: [] } } }) });
    vi.stubGlobal('fetch', fetchMock);
    await switchWorkspace(4);
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/me/workspace', expect.objectContaining({
      method: 'PUT', credentials: 'same-origin', body: '{"workspace_id":4}',
      headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'encoded-token' }),
    }));
  });

  it('sends an idempotent keepalive pause when the employee portal tab exits', () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    vi.stubGlobal('crypto', { randomUUID: () => 'f31331eb-b251-452b-b51a-4c91a691b201' });
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: null }) });
    vi.stubGlobal('fetch', fetchMock);
    pauseCurrentTaskTimerOnTabExit();
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/attendance/me/task-time/pause-on-tab-close', expect.objectContaining({
      method: 'POST', keepalive: true, credentials: 'same-origin',
      headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'csrf-value' }),
    }));
    expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toMatchObject({ event_id: expect.stringMatching(/^[0-9a-f-]{36}$/i) });
  });

  it('does not convert authorization failure into user data', async () => {
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 403, json: async () => ({ message: 'Forbidden' }) }));
    await expect(currentUser()).rejects.toBeInstanceOf(ApiError);
  });

  it('shows the expired-session notice only when the current-user endpoint confirms it', async () => {
    vi.stubGlobal('document', { cookie: '' });
    const windowMock = { dispatchEvent: vi.fn() };
    vi.stubGlobal('window', windowMock);
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: false, status: 401, json: async () => ({ message: 'Not permitted.' }) })
      .mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({ data: {} }) });
    vi.stubGlobal('fetch', fetchMock);

    await expect(api('/api/v1/restricted')).rejects.toBeInstanceOf(ApiError);
    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
    expect(fetchMock.mock.calls[1][0]).toBe('/api/v1/me');
    expect(windowMock.dispatchEvent).not.toHaveBeenCalled();
  });

  it('reports session expiry after the current-user endpoint confirms a 401', async () => {
    vi.stubGlobal('document', { cookie: '' });
    const windowMock = { dispatchEvent: vi.fn() };
    vi.stubGlobal('window', windowMock);
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: false, status: 401, json: async () => ({ message: 'Unauthorized.' }) })
      .mockResolvedValueOnce({ ok: false, status: 401, json: async () => ({ message: 'Unauthenticated.' }) });
    vi.stubGlobal('fetch', fetchMock);

    await expect(api('/api/v1/private')).rejects.toBeInstanceOf(ApiError);
    await vi.waitFor(() => expect(windowMock.dispatchEvent).toHaveBeenCalledOnce());
    expect(windowMock.dispatchEvent.mock.calls[0][0]).toMatchObject({ type: 'eev:session-expired' });
  });

  it('shows a useful fallback when the server error message is blank', async () => {
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 503,
      json: async () => ({ message: '   ' }),
    }));
    await expect(api('/api/v1/blank-error')).rejects.toMatchObject({
      message: 'The server could not complete this request. Try again later.',
    });
  });

  it('shows a friendly message for non-JSON errors (419 CSRF page, 502 proxy page)', async () => {
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false, status: 419, headers: { get: () => null },
      json: async () => { throw new Error('not json'); },
    }));
    await expect(api('/api/v1/thing', { method: 'POST', body: '{}' })).rejects.toMatchObject({
      status: 419,
      message: 'Your session security token has expired. Refresh the page and try again.',
    });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false, status: 502, headers: { get: () => null },
      json: async () => { throw new Error('not json'); },
    }));
    await expect(api('/api/v1/thing')).rejects.toMatchObject({
      status: 502,
      message: 'The server could not complete this request. Try again later.',
    });
  });

  it('preserves Laravel field-level validation errors for forms to display', async () => {
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 422, json: async () => ({
      message: 'The given data was invalid.',
      errors: { official_email: ['This email is already assigned.'], office_id: ['Choose an active office.'] },
    }) }));
    await expect(api('/api/v1/employees', { method: 'POST', body: '{}' })).rejects.toMatchObject({
      status: 422,
      errors: { official_email: ['This email is already assigned.'], office_id: ['Choose an active office.'] },
    });
  });

  it('uses the first non-empty validation error when the summary message is blank', async () => {
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 422,
      json: async () => ({ message: ' ', errors: { full_name: ['  ', 'Enter your full name.'] } }),
    }));
    await expect(api('/api/v1/blank-validation-message')).rejects.toMatchObject({
      message: 'Enter your full name.',
      errors: { full_name: ['Enter your full name.'] },
    });
  });

  it('uses existing Fortify login and Sanctum CSRF contracts for an employee identifier', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Authenticated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await signIn('EMP-1042', 'temporary secret', { latitude: 12, longitude: 77, accuracy_meters: 8, captured_at: '2026-12-04T10:00:00.000Z' });
    expect(fetchMock.mock.calls.map(([path]) => path)).toEqual(['/sanctum/csrf-cookie', '/login']);
    expect(fetchMock.mock.calls[1][1]).toMatchObject({
      method: 'POST', credentials: 'same-origin', body: JSON.stringify({
        email: 'EMP-1042', password: 'temporary secret',
        location: { latitude: 12, longitude: 77, accuracy_meters: 8, captured_at: '2026-12-04T10:00:00.000Z' },
      }), headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'csrf-value' }),
    });
  });

  it('supports the backend MFA recovery-code contract without storing the challenge', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Authenticated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await verifyMfa('a'.repeat(64), { recovery_code: 'one-time-code' });
    expect(fetchMock.mock.calls[1]).toMatchObject(['/two-factor-challenge', expect.objectContaining({
      method: 'POST', body: JSON.stringify({ challenge_id: 'a'.repeat(64), recovery_code: 'one-time-code' }),
    })]);
  });

  it('posts invitation activation through the existing API and protects the request with CSRF', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Account activated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await activateInvitation('single-use-token', 'StrongPassword!123', 'StrongPassword!123', 'employee@example.test');
    expect(fetchMock.mock.calls[1]).toMatchObject(['/api/v1/invitations/activate', expect.objectContaining({
      method: 'POST', credentials: 'same-origin',
      body: JSON.stringify({ token: 'single-use-token', email: 'employee@example.test', password: 'StrongPassword!123', password_confirmation: 'StrongPassword!123' }),
      headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'csrf-value' }),
    })]);
  });

  it('includes the emailed 6-digit OTP in invitation activation when provided', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Account activated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await activateInvitation('single-use-token', 'StrongPassword!123', 'StrongPassword!123', 'employee@example.test', '482913');
    expect(fetchMock.mock.calls[1]).toMatchObject(['/api/v1/invitations/activate', expect.objectContaining({
      method: 'POST', body: JSON.stringify({ token: 'single-use-token', email: 'employee@example.test', otp: '482913', password: 'StrongPassword!123', password_confirmation: 'StrongPassword!123' }),
    })]);
  });

  it('requests a first-login OTP for the invitation token', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'A 6-digit activation code was sent to your official email.', expires_in_seconds: 600, expires_at_utc: '2026-12-12T10:00:00Z' }) });
    vi.stubGlobal('fetch', fetchMock);
    const response = await requestFirstLoginOtp('a'.repeat(64));
    expect(response.expires_in_seconds).toBe(600);
    expect(fetchMock.mock.calls[1]).toMatchObject(['/api/v1/invitations/otp/request', expect.objectContaining({
      method: 'POST', body: JSON.stringify({ token: 'a'.repeat(64) }),
    })]);
  });

  it('lists my sessions and revokes a web session, an API token and a desktop device', async () => {
    vi.stubGlobal('document', { cookie: '' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: { web_sessions: [{ id: 3, type: 'web', status: 'active', logged_in_at_utc: '2026-12-12T09:00:00Z', is_current: false }], api_tokens: [{ id: 7, type: 'api_token', name: 'Desktop', abilities: ['*'], is_current: false }], desktop_devices: [{ id: 9, device_name: 'Office PC', status: 'active' }] } }) })
      .mockResolvedValue({ ok: true, json: async () => ({ message: 'Revoked.' }) });
    vi.stubGlobal('fetch', fetchMock);
    const sessions = await mySessions();
    expect(sessions.web_sessions).toHaveLength(1);
    expect(sessions.api_tokens).toHaveLength(1);
    expect(sessions.desktop_devices).toHaveLength(1);
    await revokeMyWebSession(3);
    await revokeMyApiToken(7);
    await revokeDesktopDevice(9);
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/me/sessions/3/revoke', expect.objectContaining({ method: 'POST' }));
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/me/api-tokens/7/revoke', expect.objectContaining({ method: 'POST' }));
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/desktop/devices/9/revoke', expect.objectContaining({ method: 'POST' }));
  });

  it('posts password recovery using the existing reset contract and session cookies', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Password updated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await resetPassword('employee@example.test', 'opaque-token', 'StrongPassword!123', 'StrongPassword!123');
    expect(fetchMock.mock.calls[1]).toMatchObject(['/reset-password', expect.objectContaining({
      method: 'POST', body: JSON.stringify({
        email: 'employee@example.test', token: 'opaque-token', password: 'StrongPassword!123', password_confirmation: 'StrongPassword!123',
      }), headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'csrf-value' }),
    })]);
  });

  it('accepts only backend-shaped one-time desktop protocol URLs', () => {
    expect(safeDesktopLaunchUrl(`eevworkforce://session/start?handoff=${'a'.repeat(64)}`)).toContain('eevworkforce://session/start?handoff=');
    expect(safeDesktopLaunchUrl('https://attacker.invalid/session/start?handoff=token')).toBeNull();
    expect(safeDesktopLaunchUrl(`eevworkforce://session/start?handoff=${'a'.repeat(64)}&next=https://attacker.invalid`)).toBeNull();
    expect(safeDesktopShutdownUrl(`eevworkforce://session/end?session_ref=${'b'.repeat(64)}`)).toContain('eevworkforce://session/end?session_ref=');
    expect(safeDesktopShutdownUrl(`eevworkforce://session/start?handoff=${'b'.repeat(64)}`)).toBeNull();
    const uuid = '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da';
    expect(safeDesktopPairUrl(`eevworkforce://device/pair?pairing_code=${'c'.repeat(64)}&client_device_uuid=${uuid}`)).toContain('eevworkforce://device/pair?');
    expect(safeDesktopPairUrl(`eevworkforce://device/pair?pairing_code=${'c'.repeat(64)}&client_device_uuid=${uuid}&extra=1`)).toBeNull();
    expect(safeDesktopDownloadUrl('http://downloads.example.com/E2V-Workforce-Setup.exe')).toBeNull();
    expect(safeDesktopDownloadUrl('https://downloads.example.com/E2V-Workforce-Setup.exe')).toContain('https://downloads.example.com/');
    expect(safeDesktopDownloadUrl('/downloads/E2V-Workforce-Setup.exe')).toBe('/downloads/E2V-Workforce-Setup.exe');
    expect(safeDesktopDownloadUrl('/downloads/E2V-Workforce-Setup-LOCAL-REVIEW-UNSIGNED.exe')).toBeNull();
    expect(safeDesktopDownloadUrl('//attacker.invalid/E2V-Workforce-Setup.exe')).toBeNull();
    expect(safeDesktopDownloadUrl('/downloads/other.exe')).toBeNull();
    // Google Drive direct-download links: strict host/path/params only.
    const driveId = '1MAPsB3UDyd8gfKDw4U0vb5kwMwux_RhF';
    expect(safeDesktopDownloadUrl(`https://drive.google.com/uc?id=${driveId}&export=download`))
      .toBe(`https://drive.google.com/uc?id=${driveId}&export=download`);
    expect(safeDesktopDownloadUrl(`https://drive.usercontent.google.com/download?id=${driveId}&export=download`))
      .toBe(`https://drive.usercontent.google.com/download?id=${driveId}&export=download`);
    expect(safeDesktopDownloadUrl(`http://drive.google.com/uc?id=${driveId}&export=download`)).toBeNull();
    expect(safeDesktopDownloadUrl(`https://drive.google.com/uc?id=${driveId}`)).toBeNull();
    expect(safeDesktopDownloadUrl(`https://drive.google.com/uc?id=${driveId}&export=view`)).toBeNull();
    expect(safeDesktopDownloadUrl(`https://drive.google.com/uc?id=${driveId}&export=download&next=https://attacker.invalid`)).toBeNull();
    expect(safeDesktopDownloadUrl(`https://drive.google.com/uc?id=${driveId}&export=download#frag`)).toBeNull();
    expect(safeDesktopDownloadUrl(`https://user:pass@drive.google.com/uc?id=${driveId}&export=download`)).toBeNull();
    expect(safeDesktopDownloadUrl(`https://drive.google.com/file/d/${driveId}/view?export=download`)).toBeNull();
    expect(safeDesktopDownloadUrl(`https://drive.usercontent.google.com/uc?id=${driveId}&export=download`)).toBeNull();
    expect(safeDesktopDownloadUrl('https://drive.google.com/uc?id=../../etc&export=download')).toBeNull();
    expect(safeDesktopDownloadUrl(`https://drive.google.com.evil.invalid/uc?id=${driveId}&export=download`)).toBeNull();
  });

  it('exposes the server retry time when a request is rate limited', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 429,
      headers: { get: (name: string) => name === 'Retry-After' ? '42' : null },
      json: async () => ({ message: 'Too Many Attempts.' }),
    }));
    await expect(api('/api/v1/desktop/enrollments', { method: 'POST', body: '{}' }))
      .rejects.toMatchObject({ status: 429, retryAfterSeconds: 42 });
  });

  it('preserves structured error codes and recovery data on ApiError responses', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 503,
      json: async () => ({
        code: 'invitation_delivery_failed',
        message: 'The account remains pending. Reissue the invitation to retry delivery.',
        data: { employee_id: 14, invitation_id: 42 },
      }),
    }));
    await expect(api('/api/v1/employees', { method: 'POST', body: '{}' })).rejects.toMatchObject({
      status: 503,
      code: 'invitation_delivery_failed',
      data: { employee_id: 14, invitation_id: 42 },
    });
  });
  it('dispatches session_replaced detail from the /me 401 body', async () => {
    vi.stubGlobal('document', { cookie: '' });
    const windowMock = { dispatchEvent: vi.fn() };
    vi.stubGlobal('window', windowMock);
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: false, status: 401, json: async () => ({ message: 'Unauthorized.' }) })
      .mockResolvedValueOnce({
        ok: false, status: 401,
        json: async () => ({ code: 'session_replaced', message: 'Signed in elsewhere.' }),
      });
    vi.stubGlobal('fetch', fetchMock);

    await expect(api('/api/v1/private')).rejects.toBeInstanceOf(ApiError);
    await vi.waitFor(() => expect(windowMock.dispatchEvent).toHaveBeenCalledOnce());
    const event = windowMock.dispatchEvent.mock.calls[0][0] as CustomEvent;
    expect(event.type).toBe('eev:session-expired');
    expect(event.detail).toEqual({ code: 'session_replaced', message: 'Signed in elsewhere.' });
  });

  it('revokes all other sessions through the revoke-all route', async () => {
    vi.stubGlobal('document', { cookie: '' });
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: {} }) });
    vi.stubGlobal('fetch', fetchMock);
    await revokeAllMySessions();
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/me/sessions/revoke-all',
      expect.objectContaining({ method: 'POST' }));
  });
});
