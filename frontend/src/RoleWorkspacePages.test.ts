import { describe, expect, it } from 'vitest';
import { allocationPercentError, attendanceExportApi, financeBudgetPayload, financeDateRangeError, financeExportApi, financeMoneyError, dashboardPresentation, employeeExitApi, employeeInvitationIdentity, expandPanelRows, notificationAction, notificationRuleApi, officeGeofenceApi, roleWorkspacePanels, safeFields, shiftScheduleApi, teamLeadershipApi, teamMembershipApi } from './RoleWorkspacePages';

describe('employee invitation identity display', () => {
  it('keeps the employee number separate from the one-time activation code', () => {
    expect(employeeInvitationIdentity({ employee_name: 'Yash Mishra', employee_number: 'EEV-A6E55B' })).toEqual({
      employeeName: 'Yash Mishra',
      employeeNumber: 'EEV-A6E55B',
    });
    expect(employeeInvitationIdentity({ employee_name: 'Yash Mishra' }).employeeNumber).toBeNull();
  });
});

describe('workspace dashboard presentation', () => {
  it('renders server aggregates and scoped records as readable metrics instead of raw objects', () => {
    const view = dashboardPresentation('workforce', {
      status_counts: { active: 1, archived: 1 },
      departments: [{ id: 1, name: 'Administration', employee_count: 1 }],
      designations: [{ id: 1, name: 'Portal Administrator', employee_count: 1 }],
    });

    expect(view.metrics).toEqual([{ label: 'Active', value: '1' }, { label: 'Archived', value: '1' }]);
    expect(view.groups[0]).toEqual({ title: 'Departments', totalCount: 1, rows: [{ label: 'Administration', details: [{ label: 'Employees', value: '1' }] }] });
    expect(JSON.stringify(view)).not.toContain('"id"');
    expect(JSON.stringify(view)).not.toContain('Record 1');
  });

  it('keeps empty server arrays empty and formats recorded durations', () => {
    expect(dashboardPresentation('attendance_trend', [])).toEqual({ metrics: [], groups: [] });
    expect(dashboardPresentation('recorded_task_duration', { recorded_seconds: 3660, duration_notice: 'internal note', basis: 'internal' }).metrics)
      .toEqual([{ label: 'Recorded time', value: '1 h 1 min' }]);
  });
});

describe('onboarding notification actions', () => {
  it('gives HR and Admin a direct route to onboarding review', () => {
    expect(notificationAction('HR', 'onboarding.submitted')).toEqual({ label: 'Review onboarding', path: '/onboarding' });
    expect(notificationAction('Admin', 'onboarding.submitted')).toEqual({ label: 'Review onboarding', path: '/onboarding' });
    expect(notificationAction('Admin', 'invitation.issued')).toEqual({ label: 'Manage invitation', path: '/employees' });
    expect(notificationAction('HR', 'invitation.accepted')).toEqual({ label: 'View employee', path: '/employees' });
  });

  it('retains the submitted event key needed to render the HR action', () => {
    const [row] = expandPanelRows({ data: [{ id: 'notice-1', data: JSON.stringify({ title: 'Onboarding ready for review', event_key: 'onboarding.submitted' }) }] });
    expect(row?.eventKey).toBe('onboarding.submitted');
  });
});

describe('role workspace API contracts', () => {
  it('uses scoped real directory and dashboard APIs for team workspaces', () => {
    expect(roleWorkspacePanels('Manager', '/team').map(({ endpoint }) => endpoint)).toEqual([
      '/api/v1/organization/chart?per_page=50', '/api/v1/project-dashboard/team',
    ]);
    expect(roleWorkspacePanels('Team Leader', '/approvals')[0]?.endpoint).toBe('/api/v1/approvals?per_page=50');
  });

  it('keeps archived employees out of the Admin active directory and shows them in the archive panel', () => {
    expect(roleWorkspacePanels('Admin', '/employees').map(({ title, endpoint }) => [title, endpoint])).toEqual([
      ['Archived employees', '/api/v1/employees/archived?per_page=50'],
      ['Employee directory', '/api/v1/employee-directory?status=active&per_page=50'],
    ]);
  });

  it('has no Automation page panels (UI removed; backend reminder engine untouched)', () => {
    expect(roleWorkspacePanels('Admin', '/automations')).toEqual([]);
  });

  it('shows biometric devices only through the Admin device workspace route', () => {
    expect(roleWorkspacePanels('Admin', '/devices').map(({ endpoint }) => endpoint)).toEqual([
      '/api/v1/desktop/devices?per_page=50',
    ]);
  });

  it('does not invent an exit queue or expose sensitive fields in record rendering', () => {
    expect(roleWorkspacePanels('HR', '/exit')).toEqual([]);
    expect(safeFields({ employee_number: 'EEV-7', api_token: 'secret', salary: 100 }).map(([key]) => key)).toEqual(['Employee ID', 'Salary']);
  });

  it('renders organization chart names without redundant database IDs', () => {
    expect(safeFields({ employee_id: 12, employee_name: 'Asha Rao', designation_id: 4, designation_name: 'Manager', reports_to_employee_id: 7, reports_to_employee_name: 'Dev Shah' }))
      .toEqual([['Employee', 'Asha Rao'], ['Designation', 'Manager'], ['Reporting manager', 'Dev Shah']]);
  });

  it('uses the existing employee exit API contract without inventing endpoints', () => {
    expect(employeeExitApi.history('12')).toBe('/api/v1/employees/12/exits');
    expect(employeeExitApi.start).toBe('/api/v1/employee-exits');
    expect(employeeExitApi.complete('34')).toBe('/api/v1/employee-exits/34/complete');
  });

  it('uses the existing scoped attendance and activity CSV export contracts', () => {
    expect(attendanceExportApi('12', '2026-12-01', '2026-12-02', 'attendance'))
      .toBe('/api/v1/attendance/employees/12/export?from=2026-12-01&to=2026-12-02');
    expect(attendanceExportApi('12', '2026-12-01', '2026-12-02', 'activity'))
      .toBe('/api/v1/attendance/employees/12/activity-export?from=2026-12-01&to=2026-12-02');
  });

  it('uses the existing versioned Admin notification-rule contracts', () => {
    expect(notificationRuleApi.rules).toBe('/api/v1/admin/notification-rules');
    expect(notificationRuleApi.update('approval.reminder')).toBe('/api/v1/admin/notification-rules/approval.reminder');
    expect(notificationRuleApi.history('approval.reminder')).toBe('/api/v1/admin/notification-rules/approval.reminder/history');
  });

  it('keeps geofence configuration on the existing organization office endpoint', () => {
    expect(officeGeofenceApi.offices).toBe('/api/v1/organization/offices?per_page=100');
      expect(officeGeofenceApi.create).toBe('/api/v1/organization/offices');
    expect(officeGeofenceApi.update('12')).toBe('/api/v1/organization/offices/12');
      expect(officeGeofenceApi.assign('21')).toBe('/api/v1/employees/21/office-assignments');
    expect(roleWorkspacePanels('Admin', '/offices')).toEqual([
      { title: 'Offices', endpoint: '/api/v1/organization/offices?per_page=50' },
    ]);
  });

  it('exposes only the read-only common shift view (office hours, no assignment)', () => {
    expect(shiftScheduleApi.officeHours).toBe('/api/v1/office-hours');
    expect(shiftScheduleApi.schedules).toBe('/api/v1/work-schedules?per_page=100');
    expect(shiftScheduleApi).not.toHaveProperty('assignEmployee');
  });

  it('uses the existing team leadership membership, history and lifecycle APIs', () => {
    expect(teamLeadershipApi.teams).toBe('/api/v1/organization/teams?status=active&per_page=100');
    expect(teamLeadershipApi.members('8')).toBe('/api/v1/organization/teams/8/members?per_page=100');
    expect(teamLeadershipApi.current('8')).toBe('/api/v1/organization/teams/8/leader');
    expect(teamLeadershipApi.history('8')).toBe('/api/v1/organization/teams/8/leadership-history?per_page=50');
    expect(teamLeadershipApi.assign('8')).toBe('/api/v1/organization/teams/8/leader-assignments');
    expect(teamLeadershipApi.remove('8', '19')).toBe('/api/v1/organization/teams/8/leader-assignments/19/remove');
  });

  it('uses the existing effective-dated team membership and employee history APIs', () => {
    expect(teamMembershipApi.assign('8')).toBe('/api/v1/organization/teams/8/members');
    expect(teamMembershipApi.history('12')).toBe('/api/v1/organization/employees/12/team-history');
  });

  it('unwraps nested dashboard sections cleanly without exposing raw database metadata', () => {
    const expanded = expandPanelRows({
      workspace: 'Manager',
      generated_at_utc: '2026-12-08T04:00:00Z',
      sections: {
        work_summaries: { availability: 'available', data: { submitted_count: 5 } },
        project_finance: { availability: 'unavailable', reason: 'permission_required' },
      },
    });
    expect(expanded).toEqual([
      { id: 'work_summaries', title: 'Work summaries', fields: [['Submitted summaries', '5']] },
    ]);
  });
});

describe('finance and allocation form guards', () => {
  it('validates money amounts the way the backend decimal regex does', () => {
    expect(financeMoneyError('1250.50')).toBeNull();
    expect(financeMoneyError('0')).toMatch(/more than zero/);
    expect(financeMoneyError('0', true)).toBeNull();
    expect(financeMoneyError('-5')).toMatch(/valid amount/);
    expect(financeMoneyError('10.999')).toMatch(/valid amount/);
    expect(financeMoneyError('')).toMatch(/Enter an amount/);
  });

  it('never clears the approved budget when only expected revenue is saved', () => {
    expect(financeBudgetPayload({ approved_budget: '', expected_revenue: '90000', reason: 'Revised forecast' }, '80000.00'))
      .toEqual({ approved_budget: '80000.00', expected_revenue: '90000', reason: 'Revised forecast' });
    expect(financeBudgetPayload({ approved_budget: '70000', expected_revenue: '', reason: 'Cut' }, '80000.00'))
      .toEqual({ approved_budget: '70000', reason: 'Cut' });
    expect(financeBudgetPayload({ approved_budget: '', expected_revenue: '90000', reason: 'First' }, null).approved_budget).toBeNull();
  });

  it('builds export URLs for csv, xlsx and pdf with the date range', () => {
    expect(financeExportApi('5', '', '', 'csv')).toBe('/api/v1/projects/5/finance/export');
    expect(financeExportApi('5', '2026-12-01', '2026-12-31', 'xlsx'))
      .toBe('/api/v1/projects/5/finance/export?from=2026-12-01&to=2026-12-31&format=xlsx');
    expect(financeExportApi('5', '', '', 'pdf')).toBe('/api/v1/projects/5/finance/export?format=pdf');
  });

  it('rejects reversed or over-long finance date ranges before querying', () => {
    expect(financeDateRangeError('2026-12-10', '2026-12-01')).toMatch(/before the From date/);
    expect(financeDateRangeError('2025-01-01', '2026-12-31')).toMatch(/366 days/);
    expect(financeDateRangeError('2026-12-01', '2026-12-31')).toBeNull();
    expect(financeDateRangeError('', '2026-12-31')).toBeNull();
  });

  it('requires whole-number allocation between 1 and 100 (0 must not become 100)', () => {
    expect(allocationPercentError('50')).toBeNull();
    expect(allocationPercentError('0')).toMatch(/between 1% and 100%/);
    expect(allocationPercentError('101')).toMatch(/between 1% and 100%/);
    expect(allocationPercentError('50.5')).toMatch(/whole number/);
    expect(allocationPercentError('')).toMatch(/whole number/);
  });
});


describe('expandPanelRows pagination safety', () => {
  it('unwraps a Laravel paginator envelope to rows only', () => {
    const rows = expandPanelRows({ data: { current_page: 1, data: [{ id: 1, employee_name: 'Asha Rao', status: 'approved' }], first_page_url: 'https://hrms.e2vllp.com/api/v1/x?page=1', last_page: 1, last_page_url: 'https://hrms.e2vllp.com/api/v1/x?page=1', links: [{ url: null, label: '&laquo; Previous', active: false }], next_page_url: null, path: 'https://hrms.e2vllp.com/api/v1/x', per_page: 25, prev_page_url: null, to: 1, total: 1 } });
    expect(rows).toHaveLength(1);
    expect(rows[0].title).toBe('Asha Rao');
    const rendered = JSON.stringify(rows);
    expect(rendered).not.toContain('laquo');
    expect(rendered).not.toContain('current_page');
    expect(rendered).not.toContain('hrms.e2vllp.com/api');
  });

  it('shows a clean empty list for an empty paginator', () => {
    expect(expandPanelRows({ data: { current_page: 1, data: [], total: 0, per_page: 25, links: [] } })).toEqual([]);
  });
});
