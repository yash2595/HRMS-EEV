// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  DRIVE_OAUTH_NOT_SETUP_MESSAGE,
  MasterDriveSettings,
  connectionStatusLabel,
  shouldAutoStartDriveConnect,
  validateMasterEmail,
  validateMasterFolderLink,
  type MasterDriveSettingsData,
} from './MasterDriveSettings';

const payload: MasterDriveSettingsData = {
  enabled: false,
  master_admin_email: null,
  master_folder_id: null,
  master_folder_link: null,
  configured: false,
  connection_mode: 'not_connected',
  oauth_connected_email: null,
  oauth_connect_available: true,
  service_account_email: null,
  migration_note: 'Changing the Master Drive email or folder only affects new saves.',
  append_only_note: 'HRMS only adds files to Drive.',
};

describe('Master Drive validation', () => {
  it('validates email with exact errors', () => {
    expect(validateMasterEmail('')).toMatch(/Enter the Master Drive admin email/);
    expect(validateMasterEmail('not-an-email')).toMatch(/not a valid email address/);
    expect(validateMasterEmail('master@company.com')).toBeNull();
  });

  it('validates folder link with exact errors', () => {
    expect(validateMasterFolderLink('')).toMatch(/Paste the master Drive folder link/);
    expect(validateMasterFolderLink('https://example.com/x')).toMatch(/not a Google Drive folder link/);
    expect(validateMasterFolderLink('https://drive.google.com/drive/folders/abc123XYZ_-folder')).toBeNull();
    expect(validateMasterFolderLink('https://drive.google.com/drive/u/0/folders/abc123XYZ_-folder?usp=sharing')).toBeNull();
  });

  it('labels connection status', () => {
    expect(connectionStatusLabel(payload)).toBe('Not connected yet');
    expect(connectionStatusLabel({ ...payload, connection_mode: 'oauth', oauth_connected_email: 'm@company.com' }))
      .toMatch(/Connected via Google sign-in as m@company\.com/);
    expect(connectionStatusLabel({ ...payload, connection_mode: 'service_account', service_account_email: 'svc@project.iam.gserviceaccount.com' }))
      .toMatch(/share the master folder with this email as Editor/);
  });
});

describe('auto-start Google sign-in on save (Yash 2026-12-19)', () => {
  it('auto-starts only when Auto-save is On, OAuth is set up and Drive is not connected', () => {
    expect(shouldAutoStartDriveConnect(payload, true)).toBe(true);
    expect(shouldAutoStartDriveConnect(payload, false)).toBe(false);
    expect(shouldAutoStartDriveConnect({ ...payload, oauth_connect_available: false }, true)).toBe(false);
    expect(shouldAutoStartDriveConnect({ ...payload, connection_mode: 'oauth' }, true)).toBe(false);
    expect(shouldAutoStartDriveConnect({ ...payload, connection_mode: 'service_account' }, true)).toBe(false);
  });

  it('not-setup message tells Admin exactly what Sir must do on the server', () => {
    expect(DRIVE_OAUTH_NOT_SETUP_MESSAGE).toMatch(/not set up on the server/);
    expect(DRIVE_OAUTH_NOT_SETUP_MESSAGE).toMatch(/Client ID and Secret in the server \.env/);
    expect(DRIVE_OAUTH_NOT_SETUP_MESSAGE).toMatch(/no data will copy/);
  });
});

describe('MasterDriveSettings', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('renders Admin-only append-only section and saves exact payload', async () => {
    const calls: { url: string; method: string; body: string | null }[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      const method = (init?.method ?? 'GET').toUpperCase();
      calls.push({ url, method, body: typeof init?.body === 'string' ? init.body : null });
      const okJson = (body: unknown) => new Response(JSON.stringify(body),
        { status: 200, headers: { 'Content-Type': 'application/json' } });
      if (url.includes('/oauth/connect-url')) {
        return okJson({ data: { url: 'https://accounts.google.com/o/oauth2/v2/auth?test=1' } });
      }
      if (method === 'PUT') {
        return okJson({ data: { ...payload, enabled: true,
          master_admin_email: 'master@company.com',
          master_folder_link: 'https://drive.google.com/drive/folders/abc123XYZ_-folder' } });
      }
      if (url.includes('/test-connection')) {
        return okJson({ data: { ok: true, checked_at_utc: '2026-12-16T00:00:00Z', checks: [
          { name: 'Master folder access', ok: true, detail: 'Folder "Master" is reachable.' },
        ] } });
      }
      return okJson({ data: payload });
    });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <QueryClientProvider client={queryClient}>
        <MasterDriveSettings />
      </QueryClientProvider>,
    );

    expect(await screen.findByRole('heading', { name: 'Master Drive (Admin only)' })).toBeTruthy();
    expect(screen.getByText(/Append-only: HRMS only adds files/)).toBeTruthy();
    expect(screen.getByText(/Deleting something in HRMS never deletes its Drive copy/)).toBeTruthy();
    expect(screen.getByText(/HR, Manager, Team Leader and Employee have no Drive access/)).toBeTruthy();

    const saveButton = await screen.findByRole('button', { name: 'Save Master Drive settings' });
    expect((saveButton as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(screen.getByPlaceholderText('e.g. director@company.com'),
      { target: { value: 'master@company.com' } });
    fireEvent.change(screen.getByPlaceholderText('https://drive.google.com/drive/folders/…'),
      { target: { value: 'https://drive.google.com/drive/folders/abc123XYZ_-folder' } });
    fireEvent.click(screen.getByLabelText(/Auto-save to Master Drive/));
    expect((saveButton as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(saveButton);

    // Save with Auto-save On auto-opens Google sign-in, no Connect click.
    expect(await screen.findByText(/Opening Google sign-in/)).toBeTruthy();
    expect(calls.some((call) => call.url.includes('/oauth/connect-url'))).toBe(true);
    const put = calls.find((call) => call.method === 'PUT');
    expect(put?.url).toContain('/api/v1/admin/drive-sync/settings');
    expect(JSON.parse(put?.body ?? '{}')).toEqual({
      master_admin_email: 'master@company.com',
      master_folder_link: 'https://drive.google.com/drive/folders/abc123XYZ_-folder',
      enabled: true,
    });

    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }));
    expect(await screen.findByText(/Connection test passed/)).toBeTruthy();
    expect(screen.getByText(/Folder "Master" is reachable/)).toBeTruthy();
  });
});
