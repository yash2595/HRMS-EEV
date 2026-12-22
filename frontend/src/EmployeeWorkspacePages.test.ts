import { describe, expect, it } from 'vitest';
import { attendanceDaysFromResponse, normalizeDisplayRows, employeeWorkspaceEndpoints, mfaConfirmationRequestBody, mfaEnrollmentRequestBody, mfaEnrollmentResult, mfaProofPayload, mfaStatusSummary, projectOptionsFromResponse, taskOptionsFromResponse, tcrDraftFromResponse, tcrEntriesFromResponse, tcrMinutesTotal } from './EmployeeWorkspacePages';

describe('employee page API contracts', () => {
  it('supplies the date filters required by attendance history and summary endpoints', () => {
    const [summary, days] = employeeWorkspaceEndpoints('/attendance');
    expect(summary).toMatch(/^\/api\/v1\/attendance\/me\/summary\?work_date=\d{4}-\d{2}-\d{2}$/);
    expect(days).toMatch(/^\/api\/v1\/attendance\/me\/days\?from=\d{4}-\d{2}-\d{2}&to=\d{4}-\d{2}-\d{2}&per_page=100$/);
  });

  it('uses the authenticated MFA status route and attendance options include real nested sessions', () => {
    expect(employeeWorkspaceEndpoints('/security')).toEqual([
      '/api/v1/me/workspaces', '/api/v1/me/mfa', '/api/v1/me/login-geofence-exemptions',
    ]);
    expect(attendanceDaysFromResponse([{ id: 7, work_date: '2026-12-04', status: 'present', sessions: [
      { id: 9, check_in_at_utc: '2026-12-04T03:30:00Z', check_out_at_utc: null, breaks: [{ id: 12, ended_at_utc: null }] },
    ] }])).toEqual([{ id: 7, work_date: '2026-12-04', status: 'present', sessions: [
      { id: 9, check_in_at_utc: '2026-12-04T03:30:00Z', check_out_at_utc: null, breaks: [{ id: 12, started_at_utc: null, ended_at_utc: null }] },
    ] }]);
  });
});

describe('employee MFA API contract', () => {
  it('reads the backend enrollment and status responses from their top-level fields', () => {
    expect(mfaEnrollmentResult({
      enabled: false,
      confirmed: false,
      secret: 'TEST-SETUP-KEY',
      qr_code_svg: '<svg viewBox="0 0 1 1"></svg>',
      message: 'Scan and confirm.',
    })).toEqual({ secret: 'TEST-SETUP-KEY', qrCodeSvg: '<svg viewBox="0 0 1 1"></svg>' });
    expect(mfaStatusSummary({ enabled: true, confirmed_at: '2026-12-08T10:00:00Z', recovery_codes_remaining: 8 }))
      .toBe('Enabled · 8 recovery codes remaining');
    expect(mfaStatusSummary({ enabled: false, confirmed_at: null, recovery_codes_remaining: 0 })).toBe('Not enabled');
  });

  it('sends the current password and exactly one second-factor proof', () => {
    expect(JSON.parse(mfaEnrollmentRequestBody('Correct Horse Battery')))
      .toEqual({ current_password: 'Correct Horse Battery' });
    expect(JSON.parse(mfaConfirmationRequestBody('Correct Horse Battery', '123456')))
      .toEqual({ current_password: 'Correct Horse Battery', code: '123456' });
    expect(mfaProofPayload('Correct Horse Battery', '123456'))
      .toEqual({ current_password: 'Correct Horse Battery', code: '123456' });
    expect(mfaProofPayload('Correct Horse Battery', 'recovery-code-123'))
      .toEqual({ current_password: 'Correct Horse Battery', recovery_code: 'recovery-code-123' });
    expect(mfaProofPayload('', '123456')).toBeNull();
    expect(mfaProofPayload('Correct Horse Battery', '   ')).toBeNull();
  });
});

describe('employee task timer option mapping', () => {
  it('keeps only active projects from the authorized project API response', () => {
    expect(projectOptionsFromResponse([
      { id: 3, name: 'Field rollout', project_code: 'FIELD-3', status: 'active' },
      { id: 4, name: 'Archived project', status: 'archived' },
      { id: 0, name: 'Invalid project', status: 'active' },
    ])).toEqual([{ id: 3, name: 'Field rollout', project_code: 'FIELD-3' }]);
  });

  it('keeps only eligible tasks directly assigned to the active employee', () => {
    expect(taskOptionsFromResponse([
      { id: 8, project_id: 3, title: 'Review rollout', task_code: 'TASK-8', assigned_employee_id: 12, status: 'in_progress' },
      { id: 9, project_id: 3, title: 'Team task', assigned_employee_id: null, status: 'not_started' },
      { id: 10, project_id: 3, title: 'Done task', assigned_employee_id: 12, status: 'completed' },
      { id: 11, project_id: 3, title: 'Other employee task', assigned_employee_id: 13, status: 'not_started' },
    ], 12)).toEqual([{ id: 8, project_id: 3, title: 'Review rollout', task_code: 'TASK-8', status: 'in_progress' }]);
  });
});

describe('employee TCR response mapping', () => {
  it('maps only a returned entries array and keeps nullable project references empty', () => {
    expect(tcrEntriesFromResponse({ entries: [{ project_id: null }] })).toEqual([]);
    expect(tcrEntriesFromResponse([
      { project_id: 12, project_task_id: null, work_description: 'Reviewed access flow', hours: 1, minutes: 25 },
      null,
    ])).toEqual([{
      project_id: '12', project_task_id: '', work_task_id: '', work_description: 'Reviewed access flow', work_completed: '',
      start_time: '', hours: 1, minutes: 25, additional_allocation: '', remarks: '',
    }]);
  });

  it('calculates minutes without changing submitted duration values', () => {
    const entries = tcrEntriesFromResponse([
      { work_description: 'Regular', hours: 7, minutes: 30 },
      { work_description: 'After hours', hours: 0, minutes: 45 },
    ]);
    expect(tcrMinutesTotal(entries)).toBe(495);
  });

  it('unwraps the Laravel report/entries envelope returned by draft preparation', () => {
    expect(tcrDraftFromResponse({
      report: { id: 41, status: 'draft' },
      entries: [{ work_description: 'Reviewed submitted session evidence', hours: 2, minutes: 10 }],
    })).toMatchObject({ reportId: 41, status: 'draft', entries: [{ work_description: 'Reviewed submitted session evidence', hours: 2, minutes: 10 }] });
  });
});

describe('paginated API payload display', () => {
  const paginator = (rows: unknown[]) => ({
    data: {
      current_page: 1, data: rows, first_page_url: 'https://hrms.e2vllp.com/api/v1/me/login-geofence-exemptions?page=1',
      from: rows.length ? 1 : null, last_page: 1,
      last_page_url: 'https://hrms.e2vllp.com/api/v1/me/login-geofence-exemptions?page=1',
      links: [{ url: null, label: '&laquo; Previous', active: false }],
      next_page_url: null, path: 'https://hrms.e2vllp.com/api/v1/me/login-geofence-exemptions',
      per_page: 25, prev_page_url: null, to: rows.length || null, total: rows.length,
    },
  });

  it('shows no rows for an empty exemption paginator instead of dumping pagination fields', () => {
    expect(normalizeDisplayRows('/api/v1/me/login-geofence-exemptions', paginator([]))).toEqual([]);
  });

  it('maps exemption rows to employee, reason, validity and status only', () => {
    const rows = normalizeDisplayRows('/api/v1/me/login-geofence-exemptions', paginator([{
      id: 5, employee_name: 'Navneet', reason: 'Client site visit',
      valid_from_utc: '2026-12-20T03:30:00Z', valid_to_utc: '2026-12-20T12:30:00Z', status: 'approved',
    }]));
    expect(rows).toHaveLength(1);
    expect(rows[0].title).toBe('Navneet');
    const labels = rows[0].fields.map(([label]) => label);
    expect(labels).toEqual(['Employee', 'Reason', 'Valid from', 'Valid through', 'Status']);
    expect(JSON.stringify(rows)).not.toMatch(/current_page|first_page_url|laquo|per_page/);
  });

  it('unwraps paginators for other generic list endpoints too', () => {
    const rows = normalizeDisplayRows('/api/v1/wfh-requests', paginator([{ id: 2, status: 'pending', reason: 'Home' }]));
    expect(rows).toHaveLength(1);
    expect(JSON.stringify(rows)).not.toMatch(/current_page|first_page_url|laquo/);
  });
});
