import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';

// Master Drive settings (Admin only, Yash spec 2026-12-16).
// Every employee's documents and accepted-policy acknowledgement auto-save into one master Google
// Drive folder, one folder per employee. Access is Admin ONLY: HR,
// Manager, Team Leader and Employee never see this section, the master
// link/mail, folder links or sync status.
// APPEND-ONLY: HRMS only adds files to Drive. It never deletes, trashes,
// moves or overwrites; re-uploads are new versioned files.

export const DRIVE_SETTINGS_URL = '/api/v1/admin/drive-sync/settings';
export const DRIVE_TEST_URL = '/api/v1/admin/drive-sync/test-connection';
export const DRIVE_CONNECT_URL = '/api/v1/admin/drive-sync/oauth/connect-url';
export const DRIVE_DISCONNECT_URL = '/api/v1/admin/drive-sync/oauth/disconnect';

export interface MasterDriveSettingsData {
  enabled: boolean;
  master_admin_email: string | null;
  master_folder_id: string | null;
  master_folder_link: string | null;
  configured: boolean;
  connection_mode: string;
  oauth_connected_email: string | null;
  oauth_connect_available: boolean;
  service_account_email: string | null;
  migration_note: string;
  append_only_note: string;
}

export interface DriveTestCheck { name: string; ok: boolean; detail: string }
export interface DriveTestResult { ok: boolean; checked_at_utc: string; checks: DriveTestCheck[] }

export function validateMasterEmail(email: string): string | null {
  const value = email.trim();
  if (value === '') return 'Enter the Master Drive admin email (the Google account that owns the master folder).';
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) return `Master Drive admin email is not a valid email address: ${value}`;
  return null;
}

export function validateMasterFolderLink(link: string): string | null {
  const value = link.trim();
  if (value === '') return 'Paste the master Drive folder link (open the folder in Drive and copy its URL).';
  if (/drive\.google\.com\/drive\/(u\/\d+\/)?folders\/[A-Za-z0-9_-]{10,}/.test(value)) return null;
  if (/drive\.google\.com\/open\?id=[A-Za-z0-9_-]{10,}/.test(value)) return null;
  if (/^[A-Za-z0-9_-]{10,}$/.test(value) && !value.includes('.')) return null;
  return 'That is not a Google Drive folder link. It should look like https://drive.google.com/drive/folders/<folder-id> — open the master folder in Drive and copy the URL from the address bar.';
}

export function connectionStatusLabel(data: MasterDriveSettingsData): string {
  if (data.connection_mode === 'oauth') {
    return `Connected via Google sign-in${data.oauth_connected_email ? ` as ${data.oauth_connected_email}` : ''}`;
  }
  if (data.connection_mode === 'service_account') {
    return `Service account${data.service_account_email ? ` ${data.service_account_email}` : ''} — share the master folder with this email as Editor`;
  }
  if (data.connection_mode === 'fake') return 'Fake/test driver (no real Drive)';
  return 'Not connected yet';
}

// Yash 2026-12-19: Save with Auto-save On must open Google sign-in by
// itself when Drive is not connected yet — no separate Connect click.
// Same-tab redirect (not a popup), so popup blockers cannot stop it.
export function shouldAutoStartDriveConnect(data: MasterDriveSettingsData, autoSaveOn: boolean): boolean {
  return autoSaveOn
    && data.oauth_connect_available
    && data.connection_mode !== 'oauth'
    && data.connection_mode !== 'service_account'
    && data.connection_mode !== 'fake';
}

export const DRIVE_OAUTH_NOT_SETUP_MESSAGE =
  'Settings saved, but Google sign-in is not set up on the server yet, so the sign-in page cannot open. '
  + 'Sir must add the Google OAuth Client ID and Secret in the server .env and clear the config. '
  + 'Until then Drive will not connect and no data will copy.';

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    const first = Object.values(error.errors ?? {})[0]?.[0];
    return first ?? error.message ?? fallback;
  }
  return fallback;
}

export function MasterDriveSettings() {
  const queryClient = useQueryClient();
  const settings = useQuery({
    queryKey: ['admin-drive-sync-settings'],
    queryFn: () => api<{ data: MasterDriveSettingsData }>(DRIVE_SETTINGS_URL),
  });
  const data = settings.data?.data;
  const [email, setEmail] = useState('');
  const [folderLink, setFolderLink] = useState('');
  const [enabled, setEnabled] = useState(false);
  const [notice, setNotice] = useState('');
  const [testResult, setTestResult] = useState<DriveTestResult | null>(null);

  useEffect(() => {
    if (data) {
      setEmail(typeof data.master_admin_email === 'string' ? data.master_admin_email : '');
      setFolderLink(typeof data.master_folder_link === 'string' ? data.master_folder_link : '');
      setEnabled(data.enabled === true);
    }
  }, [data]);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    if (params.get('drive_connected') === '1') setNotice('Google Drive connected. Now save the settings and run Test connection.');
    const driveError = params.get('drive_error');
    if (driveError) setNotice(driveError);
  }, []);

  const invalidate = () => queryClient.invalidateQueries({ queryKey: ['admin-drive-sync-settings'] });
  const connect = useMutation({
    mutationFn: () => api<{ data: { url: string } }>(DRIVE_CONNECT_URL),
    onSuccess: (result) => { window.location.href = result.data.url; },
    onError: (error) => setNotice(errorMessage(error,
      'Google sign-in could not start. Sir must check the Google OAuth setup on the server.')),
  });
  const save = useMutation({
    mutationFn: () => api<{ data: MasterDriveSettingsData }>(DRIVE_SETTINGS_URL, {
      method: 'PUT',
      body: JSON.stringify({ master_admin_email: email.trim(), master_folder_link: folderLink.trim(), enabled }),
    }),
    onSuccess: (result) => {
      void invalidate();
      const saved = result.data;
      if (enabled && saved.connection_mode !== 'oauth'
        && saved.connection_mode !== 'service_account' && saved.connection_mode !== 'fake') {
        if (shouldAutoStartDriveConnect(saved, enabled)) {
          setNotice('Settings saved. Opening Google sign-in… sign in with the Master Drive admin email above.');
          connect.mutate();
          return;
        }
        setNotice(DRIVE_OAUTH_NOT_SETUP_MESSAGE);
        return;
      }
      setNotice('Master Drive settings saved. Run Test connection to verify.');
    },
    onError: (error) => setNotice(errorMessage(error, 'Master Drive settings could not be saved.')),
  });
  const test = useMutation({
    mutationFn: () => api<{ data: DriveTestResult }>(DRIVE_TEST_URL, { method: 'POST' }),
    onSuccess: (result) => setTestResult(result.data),
    onError: (error) => setNotice(errorMessage(error, 'Connection test could not run.')),
  });
  const disconnect = useMutation({
    mutationFn: () => api<{ data: MasterDriveSettingsData }>(DRIVE_DISCONNECT_URL, { method: 'POST' }),
    onSuccess: () => { setNotice('Disconnected. No Drive folder or file was deleted or changed.'); void invalidate(); },
    onError: (error) => setNotice(errorMessage(error, 'Disconnect failed.')),
  });

  const emailError = validateMasterEmail(email);
  const folderError = validateMasterFolderLink(folderLink);
  const canSave = emailError === null && folderError === null && !save.isPending;

  return <section className="glass-card employee-data-card" aria-label="Master Drive settings">
    <h2>Master Drive (Admin only)</h2>
    <p className="page-lead">
      Every employee&apos;s documents and accepted-policy acknowledgement auto-save into one master Google Drive folder —
      one folder per employee (&quot;EmployeeCode - Full Name&quot;), documents and the
      accepted-policy acknowledgement directly inside — nothing else. Only Admin can see this
      section, the master link and sync status.
      HR, Manager, Team Leader and Employee have no Drive access.
    </p>
    <p className="form-note" role="note">
      Append-only: HRMS only adds files to Drive. It never deletes, trashes, moves or overwrites —
      a re-upload is saved as a new versioned file and the old file remains. Deleting something in
      HRMS never deletes its Drive copy.
    </p>
    {settings.isPending && <p role="status" className="dashboard-empty">Loading Master Drive settings…</p>}
    {settings.isError && <p role="alert" className="status error">Master Drive settings could not be loaded.</p>}
    {data && <>
      <p className="status"><strong>Connection:</strong> {connectionStatusLabel(data)}</p>
      <p className="status"><strong>Auto-save:</strong> {data.enabled ? 'On' : 'Off'} · <strong>Configured:</strong> {data.configured ? 'Yes' : 'No'}</p>
      <form className="role-form" onSubmit={(event) => { event.preventDefault(); if (canSave) { setNotice(''); save.mutate(); } }}>
        <label>Master Drive admin email
          <input type="email" required value={email} placeholder="e.g. director@company.com"
            onChange={(e) => setEmail(e.target.value)} />
        </label>
        <p className="status">The Google account that owns the master folder. Employee folders are shared with this email only, view-only. Connect Google Drive with this same account.</p>
        {email !== '' && emailError && <p role="alert" className="status error">{emailError}</p>}
        <label>Master Drive folder link
          <input required value={folderLink} placeholder="https://drive.google.com/drive/folders/…"
            onChange={(e) => setFolderLink(e.target.value)} />
        </label>
        <p className="status">Open the master folder in Google Drive and copy the URL from the address bar.</p>
        {folderLink !== '' && folderError && <p role="alert" className="status error">{folderError}</p>}
        <label className="notification-rule-toggle">
          <input type="checkbox" checked={enabled} onChange={(e) => setEnabled(e.target.checked)} />
          {' '}Auto-save to Master Drive {enabled ? 'On' : 'Off'}
        </label>
        <div className="role-action-row">
          <button className="primary-button" type="submit" disabled={!canSave}>{save.isPending ? 'Saving…' : 'Save Master Drive settings'}</button>
          <button className="secondary-button" type="button" disabled={test.isPending}
            onClick={() => { setNotice(''); test.mutate(); }}>{test.isPending ? 'Testing…' : 'Test connection'}</button>
          {data.oauth_connect_available && data.connection_mode !== 'oauth' && (
            <button className="secondary-button" type="button" disabled={connect.isPending}
              onClick={() => { setNotice(''); connect.mutate(); }}>Connect Google Drive</button>
          )}
          {data.connection_mode === 'oauth' && (
            <button className="secondary-button" type="button" disabled={disconnect.isPending}
              onClick={() => { if (window.confirm('Disconnect Google Drive from HRMS? No Drive folder or file will be deleted or changed.')) disconnect.mutate(); }}>
              Disconnect
            </button>
          )}
        </div>
      </form>
      {!data.oauth_connect_available && data.connection_mode === 'not_connected' && (
        <p className="status">
          Google sign-in is not set up on the server yet, so the sign-in page cannot open by itself.
          Sir must add the Google OAuth Client ID and Secret in the server .env and clear the config,
          or share the master folder with the HRMS service-account email as Editor.
          Never share Drive passwords or keys in chat.
        </p>
      )}
      {testResult && <div aria-label="Connection test result">
        <p role={testResult.ok ? 'status' : 'alert'} className={testResult.ok ? 'status' : 'status error'}>
          {testResult.ok ? 'Connection test passed.' : 'Connection test failed — see exact checks below.'}
        </p>
        <ul>
          {testResult.checks.map((check) => (
            <li key={check.name} className="status">{check.ok ? '✓' : '✗'} <strong>{check.name}:</strong> {check.detail}</li>
          ))}
        </ul>
      </div>}
      <p className="status">{data.migration_note}</p>
      {notice && <p role={notice.includes('could not') || notice.includes('failed') || notice.includes('cancelled') ? 'alert' : 'status'}
        className={notice.includes('could not') || notice.includes('failed') || notice.includes('cancelled') ? 'status error' : 'status'}>{notice}</p>}
    </>}
  </section>;
}
