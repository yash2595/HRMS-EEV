// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  AdminPolicyManagementPage,
  buildPolicyPatch,
  coercePolicyDraft,
  formatDocumentSize,
  formatPolicyDefault,
  formatPolicyValue,
  policySettingsFromResponse,
  policySourceLabel,
  validatePolicyDraft,
  type PolicyEntry,
} from './AdminPolicyManagementPage';

const entry = (overrides: Partial<PolicyEntry> = {}): PolicyEntry => ({
  name: 'attendance.min_base_shift_percent',
  label: 'Minimum base-shift percent (%)',
  description: 'Minimum percent of the base shift that counts as a worked day.',
  group: 'attendance_overtime',
  type: 'int',
  value: 100,
  default: 100,
  source: 'default',
  updated_at_utc: null,
  editable_here: true,
  update_endpoint: '/api/v1/admin/policy-settings',
  min: 1,
  max: 100,
  ...overrides,
});

const settingsPayload = {
  data: {
    groups: [
      {
        key: 'office_time', label: 'Office Time',
        policies: [
          { name: 'office_hours_start', label: 'Office start', description: 'Start of the window.', group: 'office_time', type: 'time', value: '09:00', default: '09:00', source: 'default', updated_at_utc: null, editable_here: true, update_endpoint: '/api/v1/admin/policy-settings', min: null, max: null },
          { name: 'office_hours_end', label: 'Office end', description: 'End of the window.', group: 'office_time', type: 'time', value: '18:00', default: '18:00', source: 'default', updated_at_utc: null, editable_here: true, update_endpoint: '/api/v1/admin/policy-settings', min: null, max: null },
        ],
      },
      {
        key: 'leave', label: 'Leave',
        policies: [
          { name: 'leave_policy', label: 'Leave entitlements', description: 'Managed per leave type.', group: 'leave', type: 'leave_policy', value: null, default: null, source: 'managed_elsewhere', updated_at_utc: null, editable_here: false, update_endpoint: '/api/v1/leave/policies', min: null, max: null },
        ],
      },
      {
        key: 'grace_periods', label: 'Grace Periods',
        policies: [
          { name: 'attendance.missed_logout_grace_minutes', label: 'Missed logout grace (minutes)', description: 'Grace after shift end.', group: 'grace_periods', type: 'int', value: 60, default: 60, source: 'default', updated_at_utc: null, editable_here: true, update_endpoint: '/api/v1/admin/policy-settings', min: 0, max: 1440 },
        ],
      },
      {
        key: 'breaks', label: 'Breaks',
        policies: [
          { name: 'break_duration_per_shift', label: 'Break duration (per shift)', description: 'Set on each shift.', group: 'breaks', type: 'info', value: null, default: null, source: 'managed_elsewhere', updated_at_utc: null, editable_here: false, update_endpoint: '/shifts', min: null, max: null },
        ],
      },
      {
        key: 'idle_tracking', label: 'Idle & Tracking',
        policies: [
          { name: 'attendance.idle_threshold_seconds', label: 'Idle threshold (seconds)', description: 'No-input seconds before idle.', group: 'idle_tracking', type: 'int', value: 300, default: 300, source: 'admin', updated_at_utc: '2026-12-12T06:00:00Z', editable_here: true, update_endpoint: '/api/v1/admin/policy-settings', min: 60, max: 3600 },
        ],
      },
      {
        key: 'attendance_overtime', label: 'Attendance & Overtime',
        policies: [
          { name: 'attendance.min_base_shift_percent', label: 'Minimum base-shift percent (%)', description: 'Minimum percent.', group: 'attendance_overtime', type: 'int', value: 100, default: 100, source: 'default', updated_at_utc: null, editable_here: true, update_endpoint: '/api/v1/admin/policy-settings', min: 1, max: 100 },
          { name: 'attendance.pending_login_on_unverifiable', label: 'Pending login when location unverifiable', description: 'Hold pending.', group: 'attendance_overtime', type: 'bool', value: false, default: false, source: 'default', updated_at_utc: null, editable_here: true, update_endpoint: '/api/v1/admin/policy-settings', min: null, max: null },
        ],
      },
    ],
    documents: [
      { id: 'doc-1', filename: 'leave-policy.pdf', original_filename: 'Leave Policy 2026.pdf', title: 'Leave policy 2026', policy_group: 'leave', mime_type: 'application/pdf', size_bytes: 12345, sha256: 'abcdef1234567890', storage_path: 'policy-documents/doc-1_leave-policy.pdf', uploaded_by_user_id: 1, uploaded_at_utc: '2026-12-12T06:30:00Z' },
    ],
  },
};

describe('policy settings response normalisation', () => {
  it('parses the grouped GET shape and keeps documents', () => {
    const parsed = policySettingsFromResponse(settingsPayload);
    expect(parsed?.groups).toHaveLength(6);
    expect(parsed?.groups.map((group) => group.key)).toEqual([
      'office_time', 'leave', 'grace_periods', 'breaks', 'idle_tracking', 'attendance_overtime',
    ]);
    expect(parsed?.groups[4]?.policies[0]?.source).toBe('admin');
    expect(parsed?.groups[4]?.policies[0]?.value).toBe(300);
    expect(parsed?.documents).toHaveLength(1);
    expect(parsed?.documents[0]?.title).toBe('Leave policy 2026');
  });

  it('degrades to null on an unusable payload', () => {
    expect(policySettingsFromResponse({})).toBeNull();
    expect(policySettingsFromResponse(null)).toBeNull();
    expect(policySettingsFromResponse({ data: { groups: 'nope' } })).toBeNull();
  });
});

describe('policy draft validation and patch building', () => {
  it('labels sources and formats values and defaults', () => {
    expect(policySourceLabel('admin')).toBe('Admin-set');
    expect(policySourceLabel('default')).toBe('Default');
    expect(policySourceLabel('managed_elsewhere')).toBe('Managed elsewhere');
    expect(formatPolicyValue(entry({ type: 'bool', value: true }))).toBe('On');
    expect(formatPolicyValue(entry({ type: 'bool', value: false }))).toBe('Off');
    expect(formatPolicyValue(entry({ value: null }))).toBe('—');
    expect(formatPolicyDefault(entry({ type: 'bool', default: false }))).toBe('Off');
    expect(formatDocumentSize(512)).toBe('512 B');
    expect(formatDocumentSize(2048)).toBe('2.0 KB');
    expect(formatDocumentSize(2 * 1024 * 1024)).toBe('2.0 MB');
  });

  it('validates integer ranges, time format and booleans', () => {
    const intEntry = entry();
    expect(validatePolicyDraft(intEntry, '90')).toBeNull();
    expect(validatePolicyDraft(intEntry, '0')).toBe('Must be at least 1.');
    expect(validatePolicyDraft(intEntry, '101')).toBe('Must be at most 100.');
    expect(validatePolicyDraft(intEntry, '9.5')).toBe('Enter a whole number.');
    expect(validatePolicyDraft(intEntry, '')).toBe('Enter a whole number.');
    expect(validatePolicyDraft(entry({ type: 'float', value: 500, default: 500, min: 50, max: 5000 }), '49')).toBe('Must be at least 50.');
    expect(validatePolicyDraft(entry({ type: 'time', value: '09:00', default: '09:00', min: null, max: null }), '09:00')).toBeNull();
    expect(validatePolicyDraft(entry({ type: 'time', value: '09:00', default: '09:00', min: null, max: null }), '25:00')).toBe('Enter a valid HH:MM time.');
    expect(validatePolicyDraft(entry({ type: 'bool', value: false, default: false, min: null, max: null }), 'true')).toBeNull();
    expect(coercePolicyDraft(intEntry, '90')).toBe(90);
    expect(coercePolicyDraft(intEntry, '101')).toBeUndefined();
    expect(coercePolicyDraft(entry({ type: 'bool', value: false, default: false, min: null, max: null }), 'true')).toBe(true);
  });

  it('builds a patch with only changed, valid fields', () => {
    const entries = [entry(), entry({ name: 'attendance.max_ot_per_day_minutes', label: 'Max OT/day', value: 180, default: 180, min: 0, max: 1440 })];
    expect(buildPolicyPatch(entries, { 'attendance.min_base_shift_percent': '90' }, 'Demo tuning.')).toEqual({
      policies: { 'attendance.min_base_shift_percent': 90 },
      reason: 'Demo tuning.',
    });
    // Nothing changed -> null (no empty PATCH).
    expect(buildPolicyPatch(entries, {}, 'No change.')).toBeNull();
    // Out-of-range drafts are skipped, not sent.
    expect(buildPolicyPatch(entries, { 'attendance.min_base_shift_percent': '101' }, 'Bad value.')).toBeNull();
  });
});

describe('AdminPolicyManagementPage', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  function mockApiFetch() {
    const calls: { url: string; method: string; body: string | null }[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      const method = (init?.method ?? 'GET').toUpperCase();
      const body = typeof init?.body === 'string' ? init.body : null;
      calls.push({ url, method, body });
      const okJson = (payload: unknown, status = 200) =>
        new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } });
      if (url.includes('/api/v1/admin/policy-settings')) {
        if (method === 'PATCH') {
          return okJson({ data: { updated: [{ name: 'attendance.min_base_shift_percent', value: 90, source: 'admin' }] } });
        }
        return okJson(settingsPayload);
      }
      return okJson({ data: [] });
    });
    return calls;
  }

  function renderPage() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <AdminPolicyManagementPage />
        </QueryClientProvider>
      </MemoryRouter>,
    );
  }

  it('renders all six sections with values, sources and the reference-only notice', async () => {
    mockApiFetch();
    renderPage();

    expect(await screen.findByRole('heading', { name: 'Policy Management' })).toBeTruthy();
    for (const section of ['Office Time', 'Leave', 'Grace Periods', 'Breaks', 'Idle & Tracking', 'Attendance & Overtime']) {
      expect(await screen.findByRole('heading', { name: section })).toBeTruthy();
    }
    expect(screen.getAllByText(/reference only/i).length).toBeGreaterThan(0);
    expect(screen.getByText(/Rules never come from parsing a document/i)).toBeTruthy();
    // Admin-set vs default badges come from the payload.
    expect(screen.getAllByText(/Admin-set/).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/Default/).length).toBeGreaterThan(0);
    // Leave + breaks point at their existing managers, not at this page.
    expect(screen.getByText('Open Leave Management')).toBeTruthy();
    expect(screen.getByText(/Open Shifts/)).toBeTruthy();
    // Uploaded reference document is listed.
    expect(screen.getByText('Leave policy 2026')).toBeTruthy();
    expect(screen.getByText(/12.1 KB/)).toBeTruthy();
  });

  it('keeps Save disabled until a reason is given, then PATCHes only the changed value', async () => {
    const calls = mockApiFetch();
    renderPage();

    const input = await screen.findByDisplayValue('100');
    const saveButton = await screen.findByRole('button', { name: 'Save Attendance & Overtime' });
    expect((saveButton as HTMLButtonElement).disabled).toBe(true);

    fireEvent.change(input, { target: { value: '90' } });
    expect((saveButton as HTMLButtonElement).disabled).toBe(true); // still no reason
    fireEvent.change(screen.getByPlaceholderText(/attendance & overtime policies are updated/i), {
      target: { value: 'Demo tuning.' },
    });
    expect((saveButton as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(saveButton);

    await waitFor(() => {
      const patch = calls.find((call) => call.method === 'PATCH');
      expect(patch).toBeDefined();
      expect(patch?.url).toContain('/api/v1/admin/policy-settings');
      expect(JSON.parse(patch?.body ?? '{}')).toEqual({
        policies: { 'attendance.min_base_shift_percent': 90 },
        reason: 'Demo tuning.',
      });
    });
    expect(await screen.findByText('1 policy updated.')).toBeTruthy();
  });

  it('shows a validation error for an out-of-range value and blocks saving', async () => {
    mockApiFetch();
    renderPage();

    const input = await screen.findByDisplayValue('100');
    fireEvent.change(input, { target: { value: '101' } });
    expect(await screen.findByText('Must be at most 100.')).toBeTruthy();
    const saveButton = screen.getByRole('button', { name: 'Save Attendance & Overtime' });
    fireEvent.change(screen.getByPlaceholderText(/attendance & overtime policies are updated/i), {
      target: { value: 'Out of range attempt.' },
    });
    expect((saveButton as HTMLButtonElement).disabled).toBe(true);
  });
});
