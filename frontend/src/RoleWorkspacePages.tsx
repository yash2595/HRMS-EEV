/* eslint-disable react-refresh/only-export-components -- exported route helpers have focused unit coverage. */
import { useMemo, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useLocation } from 'react-router-dom';
import { AdminAttendancePanel } from './AdminAttendancePanel';
import { AdminCompanyConfigPanel, AssetDocumentsPanel, LocationNoticeBanner, PerformanceRecordIssueForm, exitStatusLabel, planTypeLabel } from './SpecCompliancePanels';
import { EevLogo } from './BrandLogo';
import { ApiError, api, apiBlob, mySessions, revokeAllMySessions, revokeDesktopDevice, revokeMyApiToken, revokeMyWebSession } from './api';
import { CandidateReviewSummary } from './OnboardingWorkflow';
import { OrientationVoiceSetup } from './OrientationVoiceSetup';
import { loadReviewDetails } from './onboarding';
import { DesktopPresencePanel } from './DesktopPresencePanel';
import { useLiveUpdates } from './liveUpdates';
import { AttendanceReconciliationDashboard } from './AttendanceReconciliationDashboard';
import { InvitationActivationCode } from './InvitationActivationCode';
import { PolicyManagement } from './PolicyLibrary';
import { activationCodeSuccessNotice, activeProvisioningRows, buildEmployeeProvisioningPayload, changeProvisioningDepartment, changeProvisioningOffice, employeeEmploymentTypeOptions, provisioningDesignations, provisioningTeams } from './employeeProvisioning';
import {
  cleanRecordFields,
  extractRowTitle,
  formatCurrencyAmount,
  formatDateOnly,
  formatDurationMinutes,
  formatDurationSeconds,
  formatEnumText,
  formatFieldLabel,
  formatReadableValue,
  formatTimestamp,
  isHiddenTechnicalKey,
  isSectionAvailable,
  isSectionLinkOnly,
  isSensitiveKey,
  notificationSelectOption,
} from './format';
import type { Role } from './workspace';
import { RoleDashboardRouter } from './RoleDashboards';
import { ProjectExtensionPanel } from './WorkTasksPage';

type Item = { label: string; path: string };
type Panel = { title: string; endpoint: string; description?: string };
type Row = Record<string, unknown>;
type PagePayload = { data?: unknown; meta?: Record<string, unknown> };

export function employeeInvitationIdentity(row: Row): { employeeName: string; employeeNumber: string | null } {
  const employeeNumber = typeof row.employee_number === 'string' && row.employee_number.trim() !== ''
    ? row.employee_number
    : null;

  return {
    employeeName: typeof row.employee_name === 'string' && row.employee_name.trim() !== '' ? row.employee_name : 'Employee',
    employeeNumber,
  };
}

const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
const dateOffset = (days: number) => { const date = new Date(); date.setDate(date.getDate() + days); return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(date); };
const distanceMeters = (lat1: number, lon1: number, lat2: number, lon2: number) => {
  const radians = (degrees: number) => degrees * Math.PI / 180;
  const latitudeDelta = radians(lat2 - lat1);
  const longitudeDelta = radians(lon2 - lon1);
  const a = Math.sin(latitudeDelta / 2) ** 2 + Math.cos(radians(lat1)) * Math.cos(radians(lat2)) * Math.sin(longitudeDelta / 2) ** 2;
  return 6371008.8 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
};
const period = `from=${dateOffset(-30)}&to=${dateOffset(30)}`;

function localDateTimeInZone(iso: string, timezone: string): string {
  const date = new Date(iso);
  if (!Number.isFinite(date.getTime())) return '';
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(date);
  const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`;
}

function zonedDateTimeToIso(local: string, timezone: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(local);
  if (!match) throw new Error('Choose a valid meeting date and time.');
  const [, year, month, day, hour, minute] = match;
  const localEpoch = Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute));
  const zoneParts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(localEpoch));
  const values = Object.fromEntries(zoneParts.map(({ type, value }) => [type, value]));
  const representedEpoch = Date.UTC(Number(values.year), Number(values.month) - 1, Number(values.day), Number(values.hour), Number(values.minute), Number(values.second));
  const instant = new Date(localEpoch - (representedEpoch - localEpoch));
  if (localDateTimeInZone(instant.toISOString(), timezone) !== local) {
    throw new Error('That local time is invalid for the selected timezone. Choose another time.');
  }
  return instant.toISOString();
}

export function roleWorkspacePanels(role: Role, path: string): Panel[] {
  if (path === '/location-exemptions') return [];
  if (path === '/approvals') return [{ title: 'Scoped approval queue', endpoint: '/api/v1/approvals?per_page=50' }, { title: 'Approval counts', endpoint: '/api/v1/approvals/counts' }];
  if (path === '/notifications') return [{ title: 'Notifications', endpoint: '/api/v1/notifications?per_page=50' }, { title: 'Counts', endpoint: '/api/v1/notifications/counts' }];
  if (path === '/team') return [
    { title: 'Team reporting structure', endpoint: '/api/v1/organization/chart?per_page=50' },
    { title: 'Reporting scope', endpoint: '/api/v1/project-dashboard/team' },
  ];
  if (path === '/directory') return [{ title: 'Employee directory', endpoint: '/api/v1/employee-directory?per_page=50' }];
  if (path === '/employees') return role === 'Admin' ? [
    { title: 'Archived employees', endpoint: '/api/v1/employees/archived?per_page=50' },
    { title: 'Employee directory', endpoint: '/api/v1/employee-directory?status=active&per_page=50' },
  ] : [{ title: 'Employee directory', endpoint: '/api/v1/employee-directory?per_page=50' }, { title: 'Onboarding review queue', endpoint: '/api/v1/onboarding/review-queue?per_page=50' }];
  if (path === '/onboarding') return [{ title: 'Onboarding review queue', endpoint: '/api/v1/onboarding/review-queue?per_page=50' }, { title: 'Document review queue', endpoint: '/api/v1/onboarding/document-review-queue?per_page=50' }];
  if (path === '/attendance') return [
    { title: 'Attendance discrepancies', endpoint: `/api/v1/attendance/discrepancies?${period}&per_page=50` },
    { title: 'Attendance corrections', endpoint: '/api/v1/attendance/corrections/review-queue?per_page=50' },
    ...(['Admin', 'HR'].includes(role) ? [{ title: 'Invalid System Work check-ins (flagged)', endpoint: '/api/v1/attendance/system-work/invalid-checkins?per_page=50' }] : []),
  ];
  if (path === '/work-summary') return [{ title: 'Scoped work summary evidence', endpoint: `/api/v1/dashboard?from=${dateOffset(-7)}&to=${today()}` }];
  if (path === '/tcr') return [{ title: 'TCR approvals', endpoint: '/api/v1/approvals?category=tcr&per_page=50' }];
  if (path === '/leave') return [
    { title: 'Leave requests', endpoint: '/api/v1/approvals?category=leave&per_page=50' },
    { title: 'Leave balances', endpoint: '/api/v1/leave/balances?per_page=50' },
    ...(role === 'HR' ? [{ title: 'Leave policies', endpoint: '/api/v1/leave/policies?per_page=50' }] : []),
  ];
  if (path === '/wfh') return [{ title: 'WFH approvals', endpoint: '/api/v1/approvals?category=wfh&per_page=50' }];
  if (path === '/overtime') return [{ title: 'Overtime approvals', endpoint: '/api/v1/approvals?category=overtime&per_page=50' }];
  if (path === '/on-duty') return [{ title: 'Official duty approvals', endpoint: '/api/v1/approvals?category=official_duty&per_page=50' }];
  if (path === '/projects') return [
    { title: 'Projects', endpoint: '/api/v1/projects?per_page=50' },
    { title: 'Team project metrics', endpoint: '/api/v1/project-dashboard/team' },
  ];
  if (path === '/tasks' || path === '/assignments') return [
    { title: 'Assigned projects and tasks', endpoint: '/api/v1/projects?per_page=50' },
    { title: 'Task workload', endpoint: '/api/v1/project-dashboard/team' },
  ];
  if (path === '/meetings') return [{ title: 'Meetings', endpoint: `/api/v1/meetings?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=Asia%2FKolkata` }, { title: 'Calendar', endpoint: `/api/v1/calendar?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=Asia%2FKolkata&visibility=${role === 'HR' || role === 'Admin' ? 'organization' : 'personal'}` }];
  if (path === '/performance') return [
    { title: 'Performance records', endpoint: '/api/v1/performance/records?per_page=50' },
    { title: 'KPI cycles', endpoint: '/api/v1/performance/cycles?per_page=50' },
    { title: 'KPI templates', endpoint: '/api/v1/performance/kpi-templates?per_page=50' },
  ];
  if (path === '/salary') return [{ title: 'Salary records', endpoint: '/api/v1/salary/history?per_page=50' }, { title: 'Incentive approvals', endpoint: '/api/v1/approvals?category=incentive&per_page=50' }];
  if (path === '/finance') return [];
  if (path === '/assets') return [];
  if (path === '/exit') return [];
  if (path === '/import') return [];
  if (path === '/policies') return [
    ...(['Admin', 'HR'].includes(role) ? [] : [{ title: 'Policies', endpoint: '/api/v1/onboarding/policies?per_page=50' }]),
    { title: 'Notices', endpoint: '/api/v1/hr/notices?per_page=50' },
  ];
  if (path === '/notices') return [{ title: 'Notices', endpoint: '/api/v1/hr/notices?per_page=50' }];
  if (path === '/reports') return role === 'Admin'
    ? [
        { title: 'Finance report', endpoint: '/api/v1/finance/reports' },
        { title: 'Attendance discrepancy report', endpoint: `/api/v1/attendance/discrepancies?${period}&per_page=50` },
        { title: 'Invalid System Work check-ins (flagged)', endpoint: '/api/v1/attendance/system-work/invalid-checkins?per_page=50' },
      ]
    : [
        ...(role === 'HR' ? [{ title: 'Finance report', endpoint: '/api/v1/finance/reports' }] : []),
        { title: 'Attendance discrepancy report', endpoint: `/api/v1/attendance/discrepancies?${period}&per_page=50` },
        ...(role === 'HR' ? [{ title: 'Invalid System Work check-ins (flagged)', endpoint: '/api/v1/attendance/system-work/invalid-checkins?per_page=50' }] : []),
        { title: 'Employee directory report', endpoint: '/api/v1/employee-directory?per_page=50' },
      ];
  if (path === '/organization') return [
    { title: 'Departments', endpoint: '/api/v1/organization/departments?per_page=100' },
    { title: 'Designations', endpoint: '/api/v1/organization/designations?per_page=100' },
    { title: 'Teams', endpoint: '/api/v1/organization/teams?per_page=50' },
    { title: 'Organization chart', endpoint: '/api/v1/organization/chart?per_page=50' },
  ];
  if (path === '/offices') return [{ title: 'Offices', endpoint: '/api/v1/organization/offices?per_page=50' }];
  if (path === '/devices') return [{ title: 'Desktop devices', endpoint: '/api/v1/desktop/devices?per_page=50' }];
  if (path === '/permissions') return [{ title: 'Available workspaces and permissions', endpoint: '/api/v1/me/workspaces' }];
  if (path === '/settings') return [
    { title: 'System configuration', endpoint: '/api/v1/admin/system-settings' },
    { title: 'Notification rules', endpoint: '/api/v1/admin/notification-rules' },
  ];
  if (path === '/automations') return [
    { title: 'Automation rules', endpoint: '/api/v1/admin/automations' },
    { title: 'Execution history', endpoint: '/api/v1/admin/automations/executions?limit=50' },
  ];
  if (path === '/shifts') return [{ title: 'Shifts', endpoint: '/api/v1/shifts?per_page=100' }, { title: 'Work schedules', endpoint: '/api/v1/work-schedules?per_page=100' }];
  return [];
}

export const employeeExitApi = {
  history: (employeeId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/exits`,
  start: '/api/v1/employee-exits',
  complete: (exitId: string) => `/api/v1/employee-exits/${encodeURIComponent(exitId)}/complete`,
};

export function attendanceExportApi(employeeId: string, from: string, to: string, kind: 'attendance' | 'activity'): string {
  const endpoint = kind === 'activity' ? 'activity-export' : 'export';
  const query = new URLSearchParams({ from, to });
  return `/api/v1/attendance/employees/${encodeURIComponent(employeeId)}/${endpoint}?${query.toString()}`;
}

export const automationApi = {
  rules: '/api/v1/admin/automations',
  executions: '/api/v1/admin/automations/executions?limit=50',
  update: (type: string) => `/api/v1/admin/automations/${encodeURIComponent(type)}`,
  retry: (executionId: string) => `/api/v1/admin/automations/executions/${encodeURIComponent(executionId)}/retry`,
};

export const notificationRuleApi = {
  rules: '/api/v1/admin/notification-rules',
  update: (event: string) => `/api/v1/admin/notification-rules/${encodeURIComponent(event)}`,
  history: (event: string) => `/api/v1/admin/notification-rules/${encodeURIComponent(event)}/history`,
};

export const officeGeofenceApi = {
  offices: '/api/v1/organization/offices?per_page=100',
  create: '/api/v1/organization/offices',
  update: (officeId: string) => `/api/v1/organization/offices/${encodeURIComponent(officeId)}`,
  employees: '/api/v1/employee-directory?status=active&per_page=100',
  assignments: (employeeId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/office-assignments?per_page=20`,
  assign: (employeeId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/office-assignments`,
  cancelAssignment: (employeeId: string, assignmentId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/office-assignments/${encodeURIComponent(assignmentId)}/cancel`,
};

export const shiftScheduleApi = {
  // Common shift = office hours for everyone; there is no per-employee
  // shift assignment to manage. Admin changes office hours in Settings.
  officeHours: '/api/v1/office-hours',
  schedules: '/api/v1/work-schedules?per_page=100',
};

export const teamLeadershipApi = {
  teams: '/api/v1/organization/teams?status=active&per_page=100',
  members: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/members?per_page=100`,
  current: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leader`,
  history: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leadership-history?per_page=50`,
  assign: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leader-assignments`,
  remove: (teamId: string, assignmentId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leader-assignments/${encodeURIComponent(assignmentId)}/remove`,
};

export const teamMembershipApi = {
  assign: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/members`,
  history: (employeeId: string) => `/api/v1/organization/employees/${encodeURIComponent(employeeId)}/team-history`,
};

function rows(payload: unknown): Row[] {
  if (Array.isArray(payload)) return payload.filter((row): row is Row => Boolean(row) && typeof row === 'object');
  if (!payload || typeof payload !== 'object') return payload === undefined ? [] : [{ value: payload }];
  const object = payload as Record<string, unknown>;
  if (Array.isArray(object.data)) return rows(object.data);
  if (Array.isArray(object.items)) return rows(object.items);
  if (object.data && typeof object.data === 'object') return [object.data as Row];
  return [object];
}

export function safeFields(row: Row): [string, string][] {
  return Object.entries(row).filter(([key, value]) => !isSensitiveKey(key) && !isHiddenTechnicalKey(key) && !(typeof value === 'string' && /^\/api\/v\d+\//.test(value.trim())))
    .filter(([key]) => !(key === 'id' && [row.name, row.employee_name, row.full_name, row.title, row.subject].some((name) => typeof name === 'string' && name.length > 0)))
    .filter(([key]) => !(key.endsWith('_id') && Object.hasOwn(row, `${key.slice(0, -3)}_name`)))
    .filter(([key]) => !(key === 'employee_id' && (Object.hasOwn(row, 'employee_name') || Object.hasOwn(row, 'name'))))
    .filter(([key]) => !(key === 'project_id' && Object.hasOwn(row, 'project_name')))
    .filter(([key]) => !(key === 'team_id' && Object.hasOwn(row, 'team_name')))
    .filter(([key]) => !(key === 'department_id' && Object.hasOwn(row, 'department_name')))
    .map(([key, value]) => [key.replaceAll('_', ' '), formatFieldValueForRow(key, value, row)]);
}

function formatFieldValueForRow(key: string, value: unknown, row: Row): string {
  if (value === null || value === undefined) return '—';
  if (typeof value === 'string') {
    const trimmed = value.trim();
    if ((trimmed.startsWith('{') && trimmed.endsWith('}')) || (trimmed.startsWith('[') && trimmed.endsWith(']'))) {
      return formatReadableValue(key, trimmed, 0, row);
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(trimmed)) return formatDateOnly(trimmed);
    if (/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/.test(trimmed)) {
      const tz = typeof row.work_timezone === 'string' && row.work_timezone ? row.work_timezone : 'Asia/Kolkata';
      return formatTimestamp(trimmed, tz);
    }
    return value;
  }
  if (typeof value === 'object') return formatReadableValue(key, value, 0, row);
  return formatReadableValue(key, value, 0, row);
}

type DashboardMetric = { label: string; value: string };
type DashboardRow = { label: string; details: DashboardMetric[] };
type DashboardGroup = { title: string; rows: DashboardRow[]; totalCount: number };
type DashboardPresentation = { metrics: DashboardMetric[]; groups: DashboardGroup[] };

const dashboardSectionTitles: Record<string, string> = {
  attendance_discrepancies: 'Attendance discrepancies', attendance_trend: 'Attendance trend',
  current_work_status: 'Current work status', desktop_connectivity: 'Desktop connectivity',
  employee_exits: 'Employee exits', employee_imports: 'Employee imports',
  orientation_completion: 'Orientation completion', policy_compliance: 'Policy compliance',
  project_task_workload: 'Project and task workload', recorded_task_duration: 'Recorded task time',
  task_time_day: 'Task time today', task_timer: 'Current task timer', work_summaries: 'Work summaries',
};

const dashboardFieldTitles: Record<string, string> = {
  active_assignment_count: 'Assigned assets', active_devices: 'Active devices', active_required_policies: 'Required policies',
  active_task_count: 'Active tasks', approved_minutes: 'Approved minutes', archived: 'Archived',
  archived_employees: 'Archived employees', attended_count: 'Meetings attended', available_slip_count: 'Available salary slips',
  closed_interval_count: 'Completed task timers', count: 'Count', department: 'Department', employee_acceptances: 'Policy acceptances',
  employee_count: 'Employees', in_session: 'Working now', missing_acceptances: 'Missing policy acceptances',
  on_break: 'On break', open_count: 'Open cases', overdue_task_count: 'Overdue tasks', pending: 'Draft summaries',
  pending_count: 'Pending', pending_review_count: 'Pending review', recorded_days: 'Attendance days',
  recorded_sessions: 'Work sessions', recorded_seconds: 'Recorded time', recorded_task_seconds: 'Task time recorded',
  review_count: 'Performance reviews', submitted_count: 'Submitted summaries', unread_count: 'Unread notifications',
  unallocated_work_seconds: 'Unallocated work time', upcoming_or_recent_count: 'Meetings',
};

const hiddenDashboardFields = /^(id|.*_id|basis|.*_basis|duration_notice|generated_at_utc|work_date|work_timezone|endpoint|status)$/i;

function dashboardTitle(key: string): string {
  return dashboardSectionTitles[key] ?? key.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function dashboardFieldTitle(key: string, sectionKey: string): string {
  if (key === 'total' && sectionKey === 'approvals') return 'Pending approvals';
  if (key === 'pending_count' && sectionKey === 'invitations') return 'Pending invitations';
  if (key === 'pending_count' && sectionKey === 'work_summaries') return 'Draft summaries';
  return dashboardFieldTitles[key] ?? dashboardTitle(key);
}

function dashboardValue(key: string, value: unknown): string {
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  if (typeof value === 'number' && Number.isFinite(value)) {
    if (key.endsWith('_seconds')) {
      const minutes = Math.floor(value / 60);
      const hours = Math.floor(minutes / 60);
      const remainingMinutes = minutes % 60;
      return hours ? `${hours} h ${remainingMinutes} min` : `${remainingMinutes} min`;
    }
    return new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 }).format(value);
  }
  if (typeof value === 'string') {
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
      const date = new Date(`${value}T00:00:00Z`);
      return new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'UTC' }).format(date);
    }
    if (/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/.test(value)) return formatTimestamp(value);
    return value.replaceAll('_', ' ');
  }
  if (value !== null && typeof value === 'object') return formatReadableValue(key, value);
  return String(value ?? '—');
}

function recordRows(key: string, value: unknown): DashboardGroup | null {
  if (!Array.isArray(value) || value.length === 0) return null;
  const rows = value.filter((item): item is Record<string, unknown> => Boolean(item) && typeof item === 'object' && !Array.isArray(item));
  if (rows.length === 0) return null;
  return {
    title: dashboardTitle(key),
    totalCount: rows.length,
    rows: rows.slice(0, 5).map((row) => {
      const labelField = ['name', 'title', 'work_date', 'status', 'period'].find((field) => row[field] !== undefined && row[field] !== null);
      const details = Object.entries(row)
        .filter(([field, item]) => field !== labelField && !hiddenDashboardFields.test(field) && (typeof item === 'number' || typeof item === 'boolean' || typeof item === 'string'))
        .slice(0, 3)
        .map(([field, item]) => ({ label: dashboardFieldTitle(field, key), value: dashboardValue(field, item) }));
      return {
        label: labelField ? dashboardValue(labelField, row[labelField]) : 'Record',
        details,
      };
    }),
  };
}

export function dashboardPresentation(sectionKey: string, data: unknown): DashboardPresentation {
  const metrics: DashboardMetric[] = [];
  const groups: DashboardGroup[] = [];
  if (Array.isArray(data)) {
    const group = recordRows(sectionKey, data);
    if (group) groups.push(group);
  }
  const visit = (value: unknown, parentKey = ''): void => {
    if (!value || typeof value !== 'object') return;
    if (Array.isArray(value)) return;
    for (const [key, item] of Object.entries(value as Record<string, unknown>)) {
      if (hiddenDashboardFields.test(key) || item === null || item === undefined) continue;
      if (key === 'status_counts' || key.endsWith('_status_counts') || key === 'by_category') {
        if (Array.isArray(item)) {
          const countRows = item.filter((entry): entry is Record<string, unknown> => Boolean(entry) && typeof entry === 'object' && !Array.isArray(entry));
          countRows.forEach((entry) => {
            const statusKey = typeof entry.status === 'string' ? entry.status : typeof entry.category === 'string' ? entry.category : null;
            const count = typeof entry.total === 'number' ? entry.total : typeof entry.count === 'number' ? entry.count : null;
            if (statusKey && count !== null) metrics.push({ label: dashboardTitle(statusKey), value: dashboardValue('total', count) });
          });
        } else if (item && typeof item === 'object') {
          Object.entries(item as Record<string, unknown>).forEach(([status, count]) => {
            if (typeof count === 'number') metrics.push({ label: dashboardTitle(status), value: dashboardValue('total', count) });
          });
        }
        continue;
      }
      if (Array.isArray(item)) {
        const group = recordRows(key, item);
        if (group) groups.push(group);
        continue;
      }
      if (item && typeof item === 'object') {
        visit(item, key);
        continue;
      }
      if (typeof item === 'number' || typeof item === 'boolean' || typeof item === 'string') {
        metrics.push({ label: dashboardFieldTitle(key, sectionKey || parentKey), value: dashboardValue(key, item) });
      }
    }
  };
  visit(data);
  return { metrics, groups };
}

export function DashboardSectionCard({ sectionKey, section }: { sectionKey: string; section: Record<string, unknown> }) {
  const title = dashboardTitle(sectionKey);
  if (isSectionLinkOnly(section)) {
    const linkTarget = sectionKey === 'activity_reports' ? '/attendance' : sectionKey === 'project_finance' ? '/finance' : '/';
    return <section className="glass-card employee-data-card role-dashboard-card"><h2>{title}</h2><div className="dashboard-empty"><p>Open the dedicated module to view and manage {title.toLowerCase()}.</p><Link to={linkTarget}>Open {title.toLowerCase()} →</Link></div></section>;
  }
  if (!isSectionAvailable(section)) {
    return <section className="glass-card employee-data-card role-dashboard-card"><h2>{title}</h2><p className="dashboard-empty">This information is not available in the active workspace.</p></section>;
  }
  if (sectionKey === 'desktop_presence' || sectionKey === 'desktop_connectivity') return <DesktopPresencePanel />;
  const presentation = dashboardPresentation(sectionKey, section.data);
  const emptyCopy: Record<string, string> = {
    attendance_trend: 'No attendance was recorded in this reporting period.',
    approvals: 'There are no pending approvals.',
    projects: 'No project activity is available for this workspace yet.',
    workforce: 'No workforce records are available yet.',
    task_timer: 'No task timer is currently running.',
  };
  const empty = presentation.metrics.length === 0 && presentation.groups.length === 0;
  return <section className="glass-card employee-data-card role-dashboard-card"><h2>{title}</h2>
    {empty ? <p className="dashboard-empty">{emptyCopy[sectionKey] ?? `No ${title.toLowerCase()} data is available for this reporting period.`}</p> : <>
      {presentation.metrics.length > 0 && <dl className="dashboard-metrics">{presentation.metrics.map((metric, index) => <div className="dashboard-metric" key={`${metric.label}:${index}`}><dt>{metric.label}</dt><dd>{metric.value}</dd></div>)}</dl>}
      {presentation.groups.map((group) => <div className="dashboard-group" key={group.title}><h3>{group.title}</h3><ul>{group.rows.map((row, index) => <li key={`${row.label}:${index}`}><strong>{row.label}</strong>{row.details.length > 0 && <span>{row.details.map((item) => `${item.label}: ${item.value}`).join(' · ')}</span>}</li>)}</ul>{group.totalCount > group.rows.length && <p className="dashboard-more">Showing {group.rows.length} of {group.totalCount} records.</p>}</div>)}
    </>}
  </section>;
}

function cleanSummaryText(row: Row, excludeKeys: string[] = []): string {
  const filtered: Row = {};
  const excluded = new Set(excludeKeys);
  for (const [k, v] of Object.entries(row)) {
    if (!excluded.has(k)) filtered[k] = v;
  }
  const fields = cleanRecordFields(filtered).filter(([k]) => !excluded.has(k.toLowerCase()));
  return fields.slice(0, 6).map(([k, v]) => `${k}: ${v}`).join(' · ');
}

function notificationEventKey(row: Row): string | undefined {
  const raw = row.data;
  let data: Row | null = raw && typeof raw === 'object' && !Array.isArray(raw) ? raw as Row : null;
  if (!data && typeof raw === 'string' && raw.trim().startsWith('{')) {
    try {
      const parsed: unknown = JSON.parse(raw);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) data = parsed as Row;
    } catch {
      data = null;
    }
  }
  const eventKey = row.event_key ?? data?.event_key;
  return typeof eventKey === 'string' ? eventKey : undefined;
}

export function notificationAction(role: Role, eventKey?: string): { label: string; path: string } | null {
  if ((role === 'HR' || role === 'Admin') && eventKey === 'onboarding.submitted') {
    return { label: 'Review onboarding', path: '/onboarding' };
  }
  if (['HR', 'Admin'].includes(role) && eventKey === 'invitation.issued') {
    return { label: 'Manage invitation', path: '/employees' };
  }
  if (['HR', 'Admin'].includes(role) && eventKey === 'invitation.accepted') {
    return { label: 'View employee', path: '/employees' };
  }
  return null;
}

export function expandPanelRows(payload: unknown): Array<{ id: string; title: string; fields: Array<[string, string]>; eventKey?: string }> {
  const raw = payload && typeof payload === 'object' && 'data' in (payload as Record<string, unknown>)
    ? (payload as Record<string, unknown>).data
    : payload;
  if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
    const obj = raw as Record<string, unknown>;
    if (obj.sections && typeof obj.sections === 'object' && !Array.isArray(obj.sections)) {
      const sectionRows: Array<{ id: string; title: string; fields: Array<[string, string]> }> = [];
      for (const [secKey, secValue] of Object.entries(obj.sections as Record<string, unknown>)) {
        if (!secValue || typeof secValue !== 'object' || Array.isArray(secValue)) continue;
        const sec = secValue as Record<string, unknown>;
        if (!isSectionAvailable(sec)) continue;
        const data = sec.data;
        if (data === null || data === undefined) continue;
        const title = dashboardSectionTitles[secKey] ?? formatFieldLabel(secKey);
        if (Array.isArray(data)) {
          data.forEach((entry, idx) => {
            if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
              const rec = entry as Row;
              sectionRows.push({
                id: `${secKey}-${String(rec.id ?? idx)}`,
                title: `${title} · ${extractRowTitle(rec, idx)}`,
                fields: cleanRecordFields(rec),
              });
            }
          });
        } else if (typeof data === 'object') {
          const fields = cleanRecordFields(data as Row);
          if (fields.length > 0) sectionRows.push({ id: secKey, title, fields });
        }
      }
      if (sectionRows.length > 0) return sectionRows;
    }
    if (Array.isArray(obj.data) && ('current_page' in obj || 'first_page_url' in obj || 'per_page' in obj || 'links' in obj)) {
      return rows(obj.data).map((row, index) => ({
        id: String(row.id ?? row.employee_id ?? index),
        title: extractRowTitle(row, index),
        fields: cleanRecordFields(row),
        eventKey: notificationEventKey(row),
      }));
    }
    const ignoredKeys = new Set(['links', 'meta', 'first_page_url', 'last_page_url', 'next_page_url', 'prev_page_url', 'path']);
    const arrayEntries = Object.entries(obj).filter(([key, value]) => !ignoredKeys.has(key) && Array.isArray(value));
    if (arrayEntries.length > 0) {
      const expanded: Array<{ id: string; title: string; fields: Array<[string, string]> }> = [];
      const scalarFields = cleanRecordFields(
        Object.fromEntries(Object.entries(obj).filter(([key, value]) => !ignoredKeys.has(key) && !Array.isArray(value) && (typeof value !== 'object' || value === null))),
      );
      if (scalarFields.length > 0) {
        expanded.push({ id: 'summary-metrics', title: 'Summary', fields: scalarFields });
      }
      for (const [groupKey, list] of arrayEntries) {
        const groupLabel = formatFieldLabel(groupKey);
        (list as unknown[]).forEach((entry, idx) => {
          if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const record = entry as Row;
            expanded.push({
              id: `${groupKey}-${String(record.id ?? idx)}`,
              title: `${groupLabel} · ${extractRowTitle(record, idx)}`,
              fields: cleanRecordFields(record),
            });
          }
        });
      }
      if (expanded.length > 0) return expanded;
    }
    return [{
      id: String(obj.id ?? 'summary'),
      title: extractRowTitle(obj, 0) === 'Item 1' ? 'Summary' : extractRowTitle(obj, 0),
      fields: cleanRecordFields(obj),
    }];
  }
  return rows(payload).map((row, index) => ({
    id: String(row.id ?? row.employee_id ?? index),
    title: extractRowTitle(row, index),
    fields: cleanRecordFields(row),
    eventKey: notificationEventKey(row),
  }));
}

function permissionGroupName(perm: string): string {
  const prefix = perm.split('.')[0] ?? '';
  if (['employees', 'onboarding', 'employee-exits'].includes(prefix)) return 'People & Onboarding';
  if (['organization', 'offices', 'shifts'].includes(prefix)) return 'Organization, Offices & Shifts';
  if (['attendance', 'leave', 'tcr', 'wfh', 'overtime', 'official-duty'].includes(prefix)) return 'Attendance, Time & Leave';
  if (['projects', 'finance'].includes(prefix)) return 'Projects & Finance';
  if (['performance', 'salary', 'incentives'].includes(prefix)) return 'Performance & Compensation';
  return 'Devices, Governance & System';
}

function formatPermissionLabel(perm: string): string {
  const parts = perm.split('.').map((part) => part.replace(/[-_]/g, ' ').replace(/\b\w/g, (ch) => ch.toUpperCase()));
  if (parts.length <= 1) return parts[0] ?? perm;
  return `${parts[0]}: ${parts.slice(1).join(' · ')}`;
}

function PermissionsDirectory() {
  const query = useQuery({
    queryKey: ['permissions-directory'],
    queryFn: () => api<{ data?: { workspaces?: Array<{ id: number; name: string; permissions: string[] }>; active_workspace?: { id: number; name: string; permissions: string[] } | null } }>('/api/v1/me/workspaces'),
  });
  const workspaces = query.data?.data?.workspaces ?? [];
  const active = query.data?.data?.active_workspace ?? workspaces[0] ?? null;
  const permissions = useMemo(() => active?.permissions ?? [], [active]);
  const grouped = useMemo(() => {
    const map = new Map<string, string[]>();
    for (const perm of permissions) {
      const group = permissionGroupName(perm);
      const list = map.get(group) ?? [];
      list.push(perm);
      map.set(group, list);
    }
    return Array.from(map.entries());
  }, [permissions]);

  return <div className="employee-module">
    <section className="glass-card employee-data-card">
      <h2>Workspace access summary</h2>
      {query.isPending ? <p role="status" className="status">Loading workspace permissions…</p>
        : query.isError ? <div className="role-action-row"><p role="alert" className="status error">Permissions could not be loaded for this workspace.</p><button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry</button></div>
          : !active ? <p className="status">No active workspace permissions returned.</p>
            : <>
              <dl className="dashboard-metrics">
                <div className="dashboard-metric"><dt>Active workspace</dt><dd>{active.name}</dd></div>
                <div className="dashboard-metric"><dt>Enabled permissions</dt><dd>{permissions.length}</dd></div>
                <div className="dashboard-metric"><dt>Assigned workspaces</dt><dd>{workspaces.map((ws) => ws.name).join(', ') || active.name}</dd></div>
              </dl>
            </>}
    </section>
    {grouped.length > 0 && <div className="role-panel-grid">
      {grouped.map(([group, perms]) => <section className="glass-card employee-data-card" key={group}>
        <h2>{group} ({perms.length})</h2>
        <div className="role-fields-wrap">
          {perms.map((perm) => <span className="role-field role-perm-badge" key={perm}>{formatPermissionLabel(perm)}</span>)}
        </div>
      </section>)}
    </div>}
  </div>;
}

function DataPanel({ panel, data, error, errorStatus, pending, retry, role }: { panel: Panel; data?: PagePayload; error: boolean; errorStatus?: number; pending: boolean; retry: () => void; role?: Role }) {
  const values = expandPanelRows(data);
  const showActions = (role === 'HR' || role === 'Admin') && panel.endpoint.startsWith('/api/v1/notifications?');
  const errorText = errorStatus === 426
    ? 'Desktop device endpoints require a verified HTTPS connection.'
    : 'This resource is unavailable to the active workspace or could not be loaded.';
  return <section className="glass-card employee-data-card role-data-panel"><h2>{panel.title}</h2>
    {panel.description && <p>{panel.description}</p>}
    {pending ? <p role="status" className="dashboard-empty">Loading authorized records…</p> : error ? <><p role="alert" className="status error">{errorText}</p><button className="secondary-button" onClick={retry}>Retry</button></>
      : values.length === 0 ? <p className="dashboard-empty">No records found.</p>
        : <div className="data-card-list">{values.map((row) => {
          const cleanFields = row.fields.filter(([key, value]) => !(key === 'Name' && value === row.title) && !(key === 'Title' && value === row.title));
          const statusField = cleanFields.find(([key]) => key === 'Status');
          const detailFields = cleanFields.filter(([key]) => key !== 'Status');
          const statusSlug = statusField ? statusField[1].toLowerCase().replace(/[^a-z]+/g, '-') : '';
          const action = role ? notificationAction(role, row.eventKey) : null;
          return <article className="data-card-item" key={row.id}>
            <header className="data-card-head">
              <strong className="data-card-title">{row.title}</strong>
              <div className="role-action-row">
                {statusField && <span className={`role-field role-status-badge status-${statusSlug}`}>{formatEnumText(statusField[1])}</span>}
                {showActions && action ? <Link className="secondary-button" to={action.path}>{action.label}</Link> : null}
              </div>
            </header>
            {detailFields.length > 0 && (
              <dl className="data-card-grid">
                {detailFields.map(([key, value], fieldIndex) => (
                  <div className="data-card-kv" key={`${key}:${fieldIndex}`}>
                    <dt>{key}</dt>
                    <dd>{value}</dd>
                  </div>
                ))}
              </dl>
            )}
          </article>;
        })}</div>}
  </section>;
}

function RoleNotificationActions({ notifications }: { notifications?: PagePayload }) {
  const client = useQueryClient();
  const [selectedId, setSelectedId] = useState('');
  const [notice, setNotice] = useState('');
  const options = rows(notifications?.data)
    .map((row) => notificationSelectOption(row))
    .filter((entry): entry is { id: string; label: string } => entry !== null);
  const markRead = useMutation({
    mutationFn: (id: string) => api(`/api/v1/notifications/${encodeURIComponent(id)}/read`, { method: 'POST', body: '{}' }),
    onSuccess: () => {
      setNotice('Notification marked as read.');
      setSelectedId('');
      void client.invalidateQueries({ queryKey: ['role-panels'] });
      void client.invalidateQueries({ queryKey: ['portal-access'] });
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Could not mark notification as read.'),
  });
  return <section className="glass-card employee-action-form">
    <h2>Mark notification read</h2>
    {options.length === 0 ? <p className="status">No notifications available to update.</p> : <div className="role-form">
      <label>Notification<select value={selectedId} onChange={(e) => setSelectedId(e.target.value)}><option value="">Choose a notification</option>{options.map((opt) => <option key={opt.id} value={opt.id}>{opt.label}</option>)}</select></label>
      <button className="primary-button" type="button" disabled={!selectedId || markRead.isPending} onClick={() => markRead.mutate(selectedId)}>{markRead.isPending ? 'Saving…' : 'Mark read'}</button>
    </div>}
    {notice && <p role={markRead.isError ? 'alert' : 'status'} className={markRead.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

export function ApprovalQueue({ fixedCategory }: { fixedCategory?: string } = {}) {
  const queryClient = useQueryClient();
  const [categoryFilter, setCategoryFilter] = useState(fixedCategory ?? 'all');
  // Default to pending (overnight audit 2026-12-14): the queue previously
  // fetched the newest 50 rows of every status, burying older pending
  // requests behind decided ones. Filters go to the server now.
  const [statusFilter, setStatusFilter] = useState('pending');
  const [overdueOnly, setOverdueOnly] = useState(false);
  const queueParams = new URLSearchParams({ per_page: '100' });
  if (categoryFilter !== 'all') queueParams.set('category', categoryFilter);
  if (statusFilter !== 'all') queueParams.set('status', statusFilter);
  if (overdueOnly) queueParams.set('overdue', '1');
  const query = useQuery({ queryKey: ['role-approval-queue', categoryFilter, statusFilter, overdueOnly], queryFn: () => api<PagePayload>(`/api/v1/approvals?${queueParams.toString()}`), refetchInterval: 60_000, refetchIntervalInBackground: false });
  const [reasons, setReasons] = useState<Record<string, string>>({}); const [choices, setChoices] = useState<Record<string, string>>({}); const [minutes, setMinutes] = useState<Record<string, string>>({}); const [fieldAccess, setFieldAccess] = useState<Record<string, boolean>>({});
  const [selectedDetail, setSelectedDetail] = useState<{ category: string; id: string } | null>(null);
  const [entryDurations, setEntryDurations] = useState<Record<string, { hours: string; minutes: string }>>({});
  const detail = useQuery({
    queryKey: ['role-approval-detail', selectedDetail?.category, selectedDetail?.id],
    enabled: Boolean(selectedDetail),
    queryFn: async () => {
      const response = await api<PagePayload>(`/api/v1/approvals/${encodeURIComponent(selectedDetail!.category)}/${encodeURIComponent(selectedDetail!.id)}`);
      return response.data as Record<string, unknown>;
    },
  });
  const detailRequest = detail.data?.request && typeof detail.data.request === 'object' ? detail.data.request as Record<string, unknown> : null;
  const detailEntries = Array.isArray(detailRequest?.entries) ? detailRequest.entries as Row[] : [];
  const decision = useMutation({ mutationFn: ({ category, id, value, approvedMinutes, entryAdjustments, fieldAccessApproved }: { category: string; id: string; value: string; approvedMinutes?: number; entryAdjustments?: Array<{ entry_id: number; hours: number; minutes: number }>; fieldAccessApproved?: boolean }) => api(`/api/v1/approvals/${encodeURIComponent(category)}/${encodeURIComponent(id)}/decision`, { method: 'POST', body: JSON.stringify({ decision: value, reason: reasons[`${category}:${id}`]?.trim(), ...(approvedMinutes ? { approved_minutes: approvedMinutes } : {}), ...(entryAdjustments ? { entry_adjustments: entryAdjustments } : {}), ...(category === 'official_duty' ? { field_access_approved: fieldAccessApproved === true } : {}) }) }), onSuccess: () => { void queryClient.invalidateQueries({ queryKey: ['role-approval-queue'] }); if (selectedDetail) void queryClient.invalidateQueries({ queryKey: ['role-approval-detail', selectedDetail.category, selectedDetail.id] }); setSelectedDetail(null); } });
  const allItems = rows(query.data?.data).filter((row) => typeof row.category === 'string' && (row.request_id !== undefined || row.id !== undefined));
  const approvalCategories = [
    ['all', 'All categories'],
    ['leave', 'Leave'],
    ['tcr', 'TCR'],
    ['incentive', 'Incentives'],
    ['finance_expense', 'Expenses'],
    ['finance_invoice', 'Invoices'],
    ['finance_revenue', 'Revenue'],
    ['attendance_correction', 'Attendance'],
    ['wfh', 'WFH'],
    ['overtime', 'Overtime'],
    ['official_duty', 'On Duty'],
    ['document_verification', 'Document verification'],
    ['performance_review', 'Performance reviews'],
    ['salary_adjustment', 'Salary adjustments'],
  ] as const;
  const approvalStatuses = ['pending', 'all', 'approved', 'rejected', 'clarification_requested'] as const;
  const items = allItems; // category/status filtering is server-side now
  return <section className="glass-card employee-data-card"><h2>Approval actions</h2>
    <div className="role-inline">
      {!fixedCategory && <label>Category<select value={categoryFilter} onChange={(e) => setCategoryFilter(e.target.value)}>{approvalCategories.map(([val, lbl]) => <option key={val} value={val}>{lbl}</option>)}</select></label>}
      <label>Status<select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)}>{approvalStatuses.map((st) => <option key={st} value={st}>{st === 'all' ? 'All statuses' : formatEnumText(st)}</option>)}</select></label>
      <label><input type="checkbox" checked={overdueOnly} onChange={(e) => setOverdueOnly(e.target.checked)} /> Overdue only</label>
    </div>
    {!fixedCategory && <div className="role-inline" aria-label="Approval category filters">
      {approvalCategories.map(([val, lbl]) => <button key={val} type="button" className={categoryFilter === val ? 'primary-button' : 'secondary-button'} aria-pressed={categoryFilter === val} onClick={() => setCategoryFilter(val)}>{lbl}</button>)}
    </div>}
    {query.isError && <p role="alert" className="status error">Approval queue unavailable for this workspace.</p>}{query.isPending && <p role="status" className="dashboard-empty">Loading approval queue…</p>}
    {!query.isPending && !query.isError && items.length === 0 && <p className="dashboard-empty">No approval requests match the selected filters.</p>}
    {items.map((row, index) => { const category = String(row.category); const id = String(row.request_id ?? row.id); const key = `${category}:${id}`; const selected = choices[key] ?? 'approved'; const options = category === 'tcr' ? ['approved', 'modified', 'rejected', 'clarification_requested'] : category === 'leave' ? ['approved', 'rejected', 'clarification_requested'] : ['approved', 'rejected']; const isPendingRow = String(row.status ?? 'pending').toLowerCase() === 'pending'; const isSelectedDetail = selectedDetail?.category === category && selectedDetail.id === id; const hasReduction = detailEntries.some((entry) => { const duration = Number(entry.duration_minutes ?? 0); const value = entryDurations[String(entry.id)] ?? { hours: String(Math.floor(duration / 60)), minutes: String(duration % 60) }; return Number(value.hours) * 60 + Number(value.minutes) < duration; }); const isOvertimeDetail = category === 'overtime' && isSelectedDetail && detailRequest !== null && !detail.isPending && !detail.isError; const claimableMinutes = isOvertimeDetail ? Number(detailRequest.requested_minutes ?? 0) : null; const approvedMinutesValue = minutes[key] ?? (claimableMinutes !== null ? String(claimableMinutes) : ''); const approvedMinutesNumber = Number(approvedMinutesValue); const overtimeMinutesError = category === 'overtime' && selected === 'approved' && claimableMinutes !== null && approvedMinutesValue !== '' && (!Number.isInteger(approvedMinutesNumber) || approvedMinutesNumber < 1 || approvedMinutesNumber > claimableMinutes) ? `Approved minutes must be between 1 and ${claimableMinutes} claimable minutes.` : ''; const overtimeReviewPending = category === 'overtime' && selected === 'approved' && !isOvertimeDetail; return <form className="role-approval-row" key={key || index} onSubmit={(event) => event.preventDefault()}><p><strong>{formatEnumText(category)}</strong>{row.is_overdue === true ? <> · <span className="status error">Overdue{typeof row.age_hours === 'number' ? ` (${Math.floor(row.age_hours)}h)` : ''}</span></> : null} · {cleanSummaryText(row, ['category', 'request_id', 'id', 'is_overdue', 'age_hours'])}</p>{(category === 'tcr' || category === 'overtime') && <button type="button" className="secondary-button" onClick={() => setSelectedDetail(isSelectedDetail ? null : { category, id })}>{isSelectedDetail ? (category === 'tcr' ? 'Hide TCR details' : 'Hide overtime details') : (category === 'tcr' ? 'Review TCR entries' : 'Review overtime details')}</button>}{isSelectedDetail && category === 'overtime' && <div className="role-tcr-review"><h3>Overtime request details</h3>{detail.isPending ? <p role="status">Loading overtime details…</p> : detail.isError || !detailRequest ? <p role="alert" className="status error">Overtime details could not be loaded; approval cannot be submitted until the full eligible overtime is visible.</p> : <><p className="status"><strong>Full eligible overtime: {formatDurationMinutes(Number(detailRequest.eligible_minutes ?? 0))} ({Number(detailRequest.eligible_minutes ?? 0)} minutes)</strong></p><p className="status">Claimable under cap: {formatDurationMinutes(Number(detailRequest.requested_minutes ?? 0))} ({Number(detailRequest.requested_minutes ?? 0)} minutes)</p>{Number(detailRequest.eligible_minutes ?? 0) > Number(detailRequest.requested_minutes ?? 0) && <p className="status">Cap applied: {Number(detailRequest.requested_minutes ?? 0)} of {Number(detailRequest.eligible_minutes ?? 0)} minutes claimable under daily/weekly cap. The full eligible overtime above is what the employee actually worked.</p>}<p className="status">Work date: {String(detailRequest.work_date ?? '—')}</p><p className="status">Reason: {String(detailRequest.reason ?? '—')}</p></>}</div>}{isSelectedDetail && category === 'tcr' && <div className="role-tcr-review"><h3>Submitted TCR details</h3>{detail.isPending ? <p role="status">Loading authorized TCR entries…</p> : detail.isError ? <p role="alert" className="status error">TCR details could not be loaded; no review decision can be submitted.</p> : <>{detailEntries.length === 0 ? <p className="status">This report has no reviewable entries.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Work</th><th>Claimed duration</th>{selected === 'modified' && <th>Approved duration</th>}</tr></thead><tbody>{detailEntries.map((entry) => { const entryId = String(entry.id); const claimed = Number(entry.duration_minutes ?? 0); const value = entryDurations[entryId] ?? { hours: String(Math.floor(claimed / 60)), minutes: String(claimed % 60) }; return <tr key={entryId}><td>{String(entry.work_description ?? 'Work entry')}<br /><small>{String(entry.project_name ?? 'Unallocated')} · {String(entry.task_title ?? 'No task')}</small></td><td>{Math.floor(claimed / 60)} h {claimed % 60} min</td>{selected === 'modified' && <td><div className="role-inline"><label>Hours<input type="number" min="0" max="24" value={value.hours} onChange={(event) => setEntryDurations((current) => ({ ...current, [entryId]: { ...value, hours: event.target.value } }))} /></label><label>Minutes<input type="number" min="0" max="59" value={value.minutes} onChange={(event) => setEntryDurations((current) => ({ ...current, [entryId]: { ...value, minutes: event.target.value } }))} /></label></div></td>}</tr>; })}</tbody></table></div>}{selected === 'modified' && <p className="status">Modified approval creates an approved successor version; the submitted source stays locked in history. Reduce at least one entry. Entries cannot be increased or removed.</p>}</>}</div>}{isPendingRow ? <><label>Decision<select value={selected} onChange={(event) => setChoices((current) => ({ ...current, [key]: event.target.value }))}>{options.map((option) => <option key={option} value={option}>{option.replaceAll('_', ' ')}</option>)}</select></label>{category === 'overtime' && selected === 'approved' && <label>Approved minutes<input required type="number" min="1" max={claimableMinutes ?? 65535} value={approvedMinutesValue} onChange={(event) => setMinutes((current) => ({ ...current, [key]: event.target.value }))} />{claimableMinutes !== null ? <small>Maximum claimable: {claimableMinutes} minutes. Full eligible overtime is shown above.</small> : <small>Review overtime details first — full eligible and claimable minutes will show above before you approve.</small>}{overtimeMinutesError && <span role="alert" className="status error">{overtimeMinutesError}</span>}</label>}{category === 'official_duty' && selected === 'approved' && <label><input type="checkbox" checked={fieldAccess[key] === true} onChange={(event) => setFieldAccess((current) => ({ ...current, [key]: event.target.checked }))} /> Approve field access</label>}<label>Decision reason<textarea required minLength={3} maxLength={2000} value={reasons[key] ?? ''} onChange={(event) => setReasons((current) => ({ ...current, [key]: event.target.value }))} /></label><div className="role-action-row"><button className="primary-button" disabled={!reasons[key]?.trim() || (category === 'overtime' && selected === 'approved' && (overtimeReviewPending || !approvedMinutesValue || Boolean(overtimeMinutesError))) || (category === 'tcr' && (detail.isError || (selected === 'modified' && (!isSelectedDetail || detail.isPending || !hasReduction)))) || decision.isPending} onClick={() => decision.mutate({ category, id, value: selected, fieldAccessApproved: fieldAccess[key] === true, ...(category === 'overtime' && selected === 'approved' ? { approvedMinutes: approvedMinutesNumber } : {}), ...(category === 'tcr' && selected === 'modified' ? { entryAdjustments: detailEntries.map((entry) => { const duration = Number(entry.duration_minutes ?? 0); const value = entryDurations[String(entry.id)] ?? { hours: String(Math.floor(duration / 60)), minutes: String(duration % 60) }; return { entry_id: Number(entry.id), hours: Number(value.hours), minutes: Number(value.minutes) }; }) } : {}) })}>Submit decision</button></div></> : <p className="status">Status: {formatEnumText(String(row.status ?? 'pending'))} — already decided.</p>}</form>; })}
    {decision.isError && <p role="alert" className="status error">{decision.error instanceof ApiError ? decision.error.message : 'Decision was not saved.'}</p>}{decision.isSuccess && <p role="status">Decision saved and history refreshed.</p>}</section>;
}

function LeavePolicyDrafts() {
  const client = useQueryClient();
  const types = useQuery({ queryKey: ['hr-leave-types'], queryFn: () => api<PagePayload>('/api/v1/leave/types') });
  const policies = useQuery({ queryKey: ['hr-leave-policies'], queryFn: () => api<PagePayload>('/api/v1/leave/policies') });
  const [selectedTypeIds, setSelectedTypeIds] = useState<string[]>([]);
  const [rules, setRules] = useState<Record<string, { minimum_service_months: string; annual_entitlement_days: string; monthly_accrual_days: string; maximum_carry_forward_days: string; allow_half_day: boolean }>>({});
  const [form, setForm] = useState({ code: '', name: '', effective_from: '', effective_to: '', advance_notice_days: '', advance_exempt_type_codes: '', exclude_weekly_offs: '', exclude_holidays: '', allow_unpaid: '', sandwich_review: '', balance_shortfall_behavior: 'block', required_document_types: '{}' });
  const [notice, setNotice] = useState('');
  const leaveTypes = rows(types.data?.data); const policyRows = rows(policies.data?.data);
  const save = useMutation({
    mutationFn: () => api('/api/v1/leave/policies', { method: 'POST', body: JSON.stringify({
      code: form.code.trim(), name: form.name.trim(), effective_from: form.effective_from, effective_to: form.effective_to || null,
      leave_types: selectedTypeIds.map((id) => ({ leave_type_id: Number(id), ...rules[id], minimum_service_months: Number(rules[id]?.minimum_service_months), annual_entitlement_days: Number(rules[id]?.annual_entitlement_days), monthly_accrual_days: Number(rules[id]?.monthly_accrual_days), maximum_carry_forward_days: Number(rules[id]?.maximum_carry_forward_days) })),
       application_rules: { advance_notice_days: Number(form.advance_notice_days), advance_exempt_type_codes: form.advance_exempt_type_codes.split(',').map((code) => code.trim()).filter(Boolean), exclude_weekly_offs: form.exclude_weekly_offs === 'true', exclude_holidays: form.exclude_holidays === 'true', allow_unpaid: form.allow_unpaid === 'true', sandwich_review: form.sandwich_review === 'true', balance_shortfall_behavior: form.balance_shortfall_behavior, required_document_types: JSON.parse(form.required_document_types || '{}') },
    }) }),
    onSuccess: () => { setNotice('Policy draft saved. It does not change balances or active rules until official approval and activation.'); void client.invalidateQueries({ queryKey: ['hr-leave-policies'] }); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Leave policy draft was not saved.'),
  });
  const [activationReasons, setActivationReasons] = useState<Record<string, string>>({});
  const activate = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason: string }) => api(`/api/v1/leave/policies/${encodeURIComponent(id)}/activate`, {
      method: 'POST', body: JSON.stringify({ approval_reason: reason.trim() }),
    }),
    onSuccess: () => { setNotice('Leave policy activated.'); void client.invalidateQueries({ queryKey: ['hr-leave-policies'] }); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Leave policy could not be activated.'),
  });
  const toggleType = (id: string) => setSelectedTypeIds((current) => current.includes(id) ? current.filter((value) => value !== id) : [...current, id]);
  const [policyFile, setPolicyFile] = useState<File | null>(null);
  const [holidayFile, setHolidayFile] = useState<File | null>(null);
  const [importNotice, setImportNotice] = useState('');
  const importPolicy = useMutation({
    mutationFn: (upload: File) => {
      const fd = new FormData();
      fd.set('file', upload);
      fd.set('activate', '1');
      return api<{ data: { parsed_rules_count: number; policy?: { name?: string } } }>('/api/v1/leave/policies/import', { method: 'POST', body: fd });
    },
    onSuccess: (res) => {
      setPolicyFile(null);
      setImportNotice(`Leave policy "${res.data?.policy?.name ?? 'Imported'}" activated with ${res.data?.parsed_rules_count ?? 0} leave rules.`);
      void client.invalidateQueries({ queryKey: ['hr-leave-policies'] });
      void client.invalidateQueries({ queryKey: ['hr-leave-types'] });
    },
    onError: (err) => setImportNotice(err instanceof ApiError ? err.message : 'Leave policy import failed.'),
  });
  const importHolidays = useMutation({
    mutationFn: (upload: File) => {
      const fd = new FormData();
      fd.set('file', upload);
      return api<{ data: { imported_count: number; skipped_count: number } }>('/api/v1/hr/holidays/import', { method: 'POST', body: fd });
    },
    onSuccess: (res) => {
      setHolidayFile(null);
      setImportNotice(`Holiday calendar imported: ${res.data?.imported_count ?? 0} added, ${res.data?.skipped_count ?? 0} skipped (already existed).`);
      void client.invalidateQueries({ queryKey: ['leave-calendar'] });
    },
    onError: (err) => setImportNotice(err instanceof ApiError ? err.message : 'Holiday calendar import failed.'),
  });
  return <section className="glass-card employee-data-card"><h2>Configurable leave policy drafts</h2><p>Rules are saved as drafts until officially approved and activated.</p>
    <div className="att-controls-subcard" style={{ marginBottom: 16 }}>
      <h3>Auto-Import from Document (PDF / CSV / TXT)</h3>
      <div className="att-controls-row">
        <label>Upload Leave Policy
          <input type="file" accept=".pdf,.csv,.txt,application/pdf,text/csv,text/plain" onChange={(e) => setPolicyFile(e.target.files?.[0] ?? null)} />
        </label>
        <button type="button" className="primary-button" disabled={!policyFile || importPolicy.isPending} onClick={() => policyFile && importPolicy.mutate(policyFile)}>
          {importPolicy.isPending ? 'Importing…' : 'Import & Activate Policy'}
        </button>
      </div>
      <div className="att-controls-row">
        <label>Upload Holiday Calendar
          <input type="file" accept=".pdf,.csv,.txt,application/pdf,text/csv,text/plain" onChange={(e) => setHolidayFile(e.target.files?.[0] ?? null)} />
        </label>
        <button type="button" className="secondary-button" disabled={!holidayFile || importHolidays.isPending} onClick={() => holidayFile && importHolidays.mutate(holidayFile)}>
          {importHolidays.isPending ? 'Importing…' : 'Import Holidays to Calendar'}
        </button>
      </div>
      {importNotice && <p role="status" className={importPolicy.isError || importHolidays.isError ? 'status error' : 'status'}>{importNotice}</p>}
    </div>
    {types.isError && <p role="alert" className="status error">Leave types could not be loaded. The server will not accept an unverified type ID.</p>}
    {policies.isError && <p role="alert" className="status error">Existing leave policy history could not be loaded.</p>}
    <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); save.mutate(); }}>
      <label>Policy code<input required maxLength={48} pattern="[A-Za-z0-9_-]+" value={form.code} onChange={(event) => setForm((current) => ({ ...current, code: event.target.value }))} /></label>
      <label>Policy name<input required maxLength={160} value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))} /></label>
      <label>Effective from<input required type="date" value={form.effective_from} onChange={(event) => setForm((current) => ({ ...current, effective_from: event.target.value }))} /></label>
      <label>Effective to (optional)<input type="date" min={form.effective_from || undefined} value={form.effective_to} onChange={(event) => setForm((current) => ({ ...current, effective_to: event.target.value }))} /></label>
      <fieldset className="att-controls-subcard role-form-full"><legend>Leave types and entitlements</legend>{leaveTypes.map((type) => { const id = String(type.id); const value = rules[id] ?? { minimum_service_months: '', annual_entitlement_days: '', monthly_accrual_days: '', maximum_carry_forward_days: '', allow_half_day: false }; return <div className="role-form role-form-grid" key={id}><label className="role-checkbox"><input type="checkbox" checked={selectedTypeIds.includes(id)} onChange={() => toggleType(id)} />{String(type.name ?? type.code ?? `Leave type ${id}`)}</label>{selectedTypeIds.includes(id) && <><label>Minimum service (months)<input required type="number" min="0" max="1200" value={value.minimum_service_months} onChange={(event) => setRules((current) => ({ ...current, [id]: { ...value, minimum_service_months: event.target.value } }))} /></label><label>Annual entitlement (days)<input required type="number" min="0" max="366" step="0.001" value={value.annual_entitlement_days} onChange={(event) => setRules((current) => ({ ...current, [id]: { ...value, annual_entitlement_days: event.target.value } }))} /></label><label>Monthly accrual (days)<input required type="number" min="0" max="31" step="0.001" value={value.monthly_accrual_days} onChange={(event) => setRules((current) => ({ ...current, [id]: { ...value, monthly_accrual_days: event.target.value } }))} /></label><label>Carry forward cap (days)<input required type="number" min="0" max="366" step="0.001" value={value.maximum_carry_forward_days} onChange={(event) => setRules((current) => ({ ...current, [id]: { ...value, maximum_carry_forward_days: event.target.value } }))} /></label><label className="role-checkbox"><input type="checkbox" checked={value.allow_half_day} onChange={(event) => setRules((current) => ({ ...current, [id]: { ...value, allow_half_day: event.target.checked } }))} />Allow half-day request</label></>}</div>; })}</fieldset>
       <fieldset className="att-controls-subcard role-form-full"><legend>Application rules</legend><label>Advance notice days<input required type="number" min="0" max="90" value={form.advance_notice_days} onChange={(event) => setForm((current) => ({ ...current, advance_notice_days: event.target.value }))} /></label><label>Advance notice exempt type codes (comma separated)<input value={form.advance_exempt_type_codes} onChange={(event) => setForm((current) => ({ ...current, advance_exempt_type_codes: event.target.value }))} /></label>{([['exclude_weekly_offs','Exclude weekly offs'],['exclude_holidays','Exclude holidays'],['allow_unpaid','Allow unpaid leave'],['sandwich_review','Require sandwich rule review']] as const).map(([key,label]) => <label key={key}>{label}<select required value={form[key]} onChange={(event) => setForm((current) => ({ ...current, [key]: event.target.value }))}><option value="">Choose rule</option><option value="true">Yes</option><option value="false">No</option></select></label>)}<label>Paid balance shortage<select required value={form.balance_shortfall_behavior} onChange={(event) => setForm((current) => ({ ...current, balance_shortfall_behavior: event.target.value }))}><option value="block">Block application</option><option value="split_paid_unpaid">Split remaining days as unpaid</option></select></label><label>Required document types by leave type code (JSON)<textarea value={form.required_document_types} onChange={(event) => setForm((current) => ({ ...current, required_document_types: event.target.value }))} placeholder='{"SL":["identity"]}' /></label></fieldset>
      <button className="primary-button" disabled={save.isPending || types.isPending || types.isError || selectedTypeIds.length === 0}>{save.isPending ? 'Saving draft…' : 'Save policy draft'}</button>
    </form>
    {(save.isError || activate.isError) && <p role="alert" className="status error">{notice || 'Leave policy action failed.'}</p>}{notice && !save.isError && !activate.isError && <p role="status" className="status">{notice}</p>}
    <h3>Existing policy versions</h3>{policies.isPending ? <p role="status" className="status">Loading policy history…</p> : policyRows.length === 0 ? <p className="dashboard-empty">No policy versions were returned.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Policy</th><th>Status</th><th>Effective period</th><th>Action</th></tr></thead><tbody>{policyRows.map((policy) => { const id = String(policy.id); const isDraft = policy.status === 'draft'; return <tr key={id}><td>{String(policy.name ?? policy.code ?? 'Leave policy')}</td><td><span className={`role-field role-status-badge status-${String(policy.status ?? 'unknown').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(policy.status ?? 'unknown'))}</span></td><td>{typeof policy.effective_from === 'string' ? formatDateOnly(policy.effective_from) : '—'} – {typeof policy.effective_to === 'string' ? formatDateOnly(policy.effective_to) : 'Open'}</td><td>{isDraft ? <div className="role-form"><input placeholder="Approval reason (min 20 chars)" minLength={20} value={activationReasons[id] ?? ''} onChange={(e) => setActivationReasons((c) => ({ ...c, [id]: e.target.value }))} /><button type="button" className="secondary-button" disabled={(activationReasons[id]?.trim().length ?? 0) < 20 || activate.isPending} onClick={() => activate.mutate({ id, reason: activationReasons[id] ?? '' })}>Activate policy</button></div> : 'Active / locked'}</td></tr>; })}</tbody></table></div>}
  </section>;
}

function ImportPreview() {
  const client = useQueryClient(); const [file, setFile] = useState<File | null>(null); const [batchId, setBatchId] = useState('');
  const preview = useMutation({ mutationFn: (upload: File) => { const form = new FormData(); form.set('file', upload); return api<PagePayload & { rows?: Row[] }>('/api/v1/employee-imports/preview', { method: 'POST', body: form }); }, onSuccess: (data) => { const record = rows(data.data)[0]; if (record?.id) setBatchId(String(record.id)); } });
  const confirm = useMutation({ mutationFn: () => api<PagePayload & { rows?: Row[] }>(`/api/v1/employee-imports/${encodeURIComponent(batchId)}/confirm`, { method: 'POST', body: JSON.stringify({}) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['role-panels'] }); } });
  const summary = preview.data?.data && typeof preview.data.data === 'object' ? preview.data.data as Row : null;
  const previewRows = Array.isArray(preview.data?.rows) ? preview.data.rows : [];
  const confirmSummary = confirm.data && typeof confirm.data === 'object' ? ((confirm.data as Row).data as Row | undefined) : undefined;
  return <section className="glass-card employee-data-card"><h2>Employee import validation</h2><p>Preview validates the file before the backend can confirm its batch.</p><form onSubmit={(event: FormEvent) => { event.preventDefault(); if (file) preview.mutate(file); }} className="role-form"><label>Import file<input required type="file" onChange={(event) => setFile(event.target.files?.[0] ?? null)} /></label><button className="primary-button" disabled={!file || preview.isPending}>Validate preview</button></form>
    {preview.isError && <p role="alert" className="status error">{preview.error instanceof ApiError ? preview.error.message : 'Preview failed.'}</p>}
    {summary && <div className="role-preview"><p role="status" className="status">Preview returned by the server. Review any row errors before confirming.</p>
      <dl className="dashboard-metrics">
        <div className="dashboard-metric"><dt>Status</dt><dd>{formatEnumText(String(summary.status ?? 'queued'))}</dd></div>
        <div className="dashboard-metric"><dt>Total rows</dt><dd>{String(summary.total_rows ?? 0)}</dd></div>
        <div className="dashboard-metric"><dt>Valid rows</dt><dd>{String(summary.valid_rows ?? 0)}</dd></div>
        <div className="dashboard-metric"><dt>Rejected rows</dt><dd>{String(summary.rejected_rows ?? 0)}</dd></div>
      </dl>
      {previewRows.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Row</th><th>Status</th><th>Validation issues</th></tr></thead><tbody>{previewRows.map((row, idx) => { const errs = row.errors && typeof row.errors === 'object' ? Object.entries(row.errors as Record<string, unknown>).map(([f, m]) => `${formatFieldLabel(f)}: ${formatReadableValue(f, m)}`).join(' · ') : '—'; return <tr key={String(row.row_number ?? idx)}><td>Row {String(row.row_number ?? idx + 1)}</td><td><span className={`role-field role-status-badge status-${String(row.status ?? 'pending').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(row.status ?? 'pending'))}</span></td><td>{errs || 'Ready'}</td></tr>; })}</tbody></table></div>}
      {batchId && <div className="role-action-row"><button className="secondary-button" disabled={confirm.isPending} onClick={() => confirm.mutate()}>{confirm.isPending ? 'Confirming…' : 'Confirm validated batch'}</button></div>}
    </div>}
    {confirmSummary && <p role="status" className="status">Import finished ({formatEnumText(String(confirmSummary.status ?? 'completed'))}): {String(confirmSummary.created_rows ?? 0)} created, {String(confirmSummary.rejected_rows ?? 0)} rejected.</p>}
    {confirm.isError && <p role="alert" className="status error">{confirm.error instanceof ApiError ? confirm.error.message : 'Import confirmation failed.'}</p>}</section>;
}

function EmployeeLifecycle() {
  const client = useQueryClient(); const query = useQuery({ queryKey: ['role-panels', '/api/v1/employees/archived?per_page=50'], queryFn: () => api<PagePayload>('/api/v1/employees/archived?per_page=50') });
  const [proof, setProof] = useState<Record<string, string>>({});
  const restore = useMutation({ mutationFn: ({ id, reactivate }: { id: string; reactivate: boolean }) => api(`/api/v1/employees/${reactivate ? '' : 'archived/'}${encodeURIComponent(id)}/${reactivate ? 'reactivate' : 'restore'}`, { method: 'POST', body: JSON.stringify({ current_password: proof[`${id}:password`], mfa_code: proof[`${id}:mfa`], reason: proof[`${id}:reason`], confirmation: proof[`${id}:confirmation`] }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['role-panels'] }); } });
  const values = rows(query.data?.data);
  return <section className="glass-card employee-data-card"><h2>Archived employees</h2>{query.isPending && <p role="status" className="status">Loading archived employees…</p>}{query.isError && <p role="alert" className="status error">Archived employee list unavailable.</p>}{!query.isPending && !query.isError && values.length === 0 && <p className="dashboard-empty">No archived employees.</p>}{values.map((row, i) => { const id = String(row.id ?? row.employee_id ?? i); return <div className="role-lifecycle-row" key={id}><p className="status">{cleanSummaryText(row)}</p><label>Reason<input minLength={10} value={proof[`${id}:reason`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:reason`]: e.target.value }))} /></label><label>Type employee number to confirm<input required value={proof[`${id}:confirmation`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:confirmation`]: e.target.value }))} /></label><label>Current password<input type="password" autoComplete="current-password" value={proof[`${id}:password`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:password`]: e.target.value }))} /></label><label>MFA code (when required)<input inputMode="numeric" value={proof[`${id}:mfa`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:mfa`]: e.target.value }))} /></label><div className="role-action-row"><button className="secondary-button" disabled={!proof[`${id}:password`] || !proof[`${id}:reason`] || !proof[`${id}:confirmation`] || restore.isPending} onClick={() => restore.mutate({ id, reactivate: false })}>Restore archived record</button><button className="primary-button" disabled={!proof[`${id}:password`] || !proof[`${id}:reason`] || !proof[`${id}:confirmation`] || restore.isPending} onClick={() => restore.mutate({ id, reactivate: true })}>Reactivate account</button></div></div>; })}{restore.isError && <p role="alert" className="status error">{restore.error instanceof ApiError ? restore.error.message : 'Lifecycle action was not completed.'}</p>}{restore.isSuccess && <p role="status" className="status">Lifecycle change saved. Account access remains subject to server eligibility checks.</p>}</section>;
}

function EmployeeExitManagement() {
  const client = useQueryClient();
  const employees = useQuery({
    queryKey: ['shared', 'employees-all'],
    queryFn: () => api<PagePayload>('/api/v1/employee-directory?per_page=100'),
  });
  const [employeeId, setEmployeeId] = useState('');
  const [form, setForm] = useState({
    exit_type: 'resignation',
    notice_given_on: '',
    last_working_day: '',
    reason: '',
  });
  const [confirmationReasons, setConfirmationReasons] = useState<Record<string, string>>({});
  const history = useQuery({
    queryKey: ['employee-exit-history', employeeId],
    enabled: Boolean(employeeId),
    queryFn: () => api<PagePayload>(employeeExitApi.history(employeeId)),
  });
  const start = useMutation({
    mutationFn: ({ employeeId: selectedEmployeeId, values }: { employeeId: string; values: typeof form }) => api(employeeExitApi.start, {
      method: 'POST',
      body: JSON.stringify({ employee_id: Number(selectedEmployeeId), ...values }),
    }),
    onSuccess: (_, variables) => {
      setForm({ exit_type: 'resignation', notice_given_on: '', last_working_day: '', reason: '' });
      void client.invalidateQueries({ queryKey: ['employee-exit-history', variables.employeeId] });
    },
  });
  const complete = useMutation({
    mutationFn: ({ exitId, reason }: { employeeId: string; exitId: string; reason: string }) => api(employeeExitApi.complete(exitId), {
      method: 'POST',
      body: JSON.stringify({ confirmation_reason: reason }),
    }),
    onSuccess: (_, variables) => {
      void client.invalidateQueries({ queryKey: ['employee-exit-history', variables.employeeId] });
      void client.invalidateQueries({ queryKey: ['employee-exit-directory'] });
    },
  });
  const employeeRows = rows(employees.data?.data);
  const exitRows = rows(history.data?.data);

  return <section className="glass-card employee-data-card">
    <h2>Employee exit and clearance</h2>
    <p>Exit dates, asset clearance, open tasks and pending approvals are checked by the server before completion.</p>
    <label className="role-form">Employee
      <select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}>
        <option value="">Select an employee</option>
        {employeeRows.map((employee, index) => {
          const id = String(employee.id ?? employee.employee_id ?? '');
          if (!id) return null;
          return <option key={id || index} value={id}>{String(employee.name ?? employee.employee_number ?? id)}</option>;
        })}
      </select>
    </label>
    {employees.isPending && <p role="status" className="status">Loading employees within your authorized scope…</p>}
    {employees.isError && <p role="alert" className="status error">The authorized employee directory is unavailable.</p>}
    {!employees.isPending && !employees.isError && employeeRows.length === 0 && <p className="dashboard-empty">No employees are available within this workspace scope.</p>}

    <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); start.mutate({ employeeId, values: form }); }}>
      <label>Exit type<select required value={form.exit_type} onChange={(event) => setForm({ ...form, exit_type: event.target.value })}>
        <option value="resignation">Resignation</option><option value="termination">Termination</option>
        <option value="retirement">Retirement</option><option value="contract_end">Contract end</option><option value="other">Other</option>
      </select></label>
      <label>Notice given on<input required type="date" value={form.notice_given_on} onChange={(event) => setForm({ ...form, notice_given_on: event.target.value })} /></label>
      <label>Last working day<input required type="date" min={form.notice_given_on || undefined} value={form.last_working_day} onChange={(event) => setForm({ ...form, last_working_day: event.target.value })} /></label>
      <label className="role-form-full">Reason<textarea required minLength={10} maxLength={5000} value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} /></label>
      <button className="primary-button" disabled={!employeeId || employees.isError || start.isPending}>Start exit process</button>
    </form>
    {start.isError && <p role="alert" className="status error">{start.error instanceof ApiError ? start.error.message : 'The exit process could not be started.'}</p>}
    {start.isSuccess && <p role="status" className="status">Exit process created. The employee remains subject to server-side access and eligibility rules until completion.</p>}

    {employeeId && <div className="role-lifecycle-list">
      <h3>Exit history</h3>
      {history.isPending && <p role="status" className="status">Loading exit history…</p>}
      {history.isError && <p role="alert" className="status error">Exit history is unavailable for this employee or workspace.</p>}
      {!history.isPending && !history.isError && exitRows.length === 0 && <p className="dashboard-empty">No exit records are available for this employee.</p>}
      {exitRows.map((exit, index) => {
        const id = String(exit.id ?? '');
        const canComplete = Boolean(id && ['notice_period', 'pending_clearance'].includes(String(exit.status)));
        return <div className="role-lifecycle-row" key={id || index}>
          <p className="status"><strong>{exitStatusLabel(exit)}</strong> · {cleanSummaryText(exit)}</p>
          {canComplete && <>
            <label>Completion confirmation reason
              <textarea minLength={20} maxLength={2000} value={confirmationReasons[id] ?? ''}
                onChange={(event) => setConfirmationReasons({ ...confirmationReasons, [id]: event.target.value })} />
            </label>
            <button className="secondary-button" disabled={(confirmationReasons[id]?.trim().length ?? 0) < 20 || complete.isPending}
              onClick={() => complete.mutate({ employeeId, exitId: id, reason: confirmationReasons[id]!.trim() })}>
              Complete after clearance
            </button>
          </>}
        </div>;
      })}
      {complete.isError && <p role="alert" className="status error">{complete.error instanceof ApiError ? complete.error.message : 'Exit completion was not accepted.'}</p>}
      {complete.isSuccess && <p role="status" className="status">Exit completion saved by the server. The archived employee is retained in historical records.</p>}
    </div>}
  </section>;
}

function AttendanceExportPanel() {
  const employees = useQuery({
    queryKey: ['shared', 'employees-all'],
    queryFn: () => api<PagePayload>('/api/v1/employee-directory?per_page=100'),
  });
  const [employeeId, setEmployeeId] = useState('');
  const [kind, setKind] = useState<'attendance' | 'activity'>('attendance');
  const [from, setFrom] = useState(dateOffset(-30));
  const [to, setTo] = useState(today());
  const [notice, setNotice] = useState('');
  const exportFile = useMutation({
    mutationFn: async () => ({ blob: await apiBlob(attendanceExportApi(employeeId, from, to, kind)), employeeId, from, to, kind }),
    onSuccess: ({ blob, employeeId: selectedEmployee, from: startDate, to: endDate, kind: exportKind }) => {
      const objectUrl = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = `${exportKind}-${selectedEmployee}-${startDate}-${endDate}.csv`;
      link.rel = 'noopener';
      link.click();
      window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60_000);
      setNotice('The authorized CSV export was downloaded.');
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Attendance export is unavailable for this employee or workspace.'),
  });
  const employeeRows = rows(employees.data?.data);
  const fromTime = Date.parse(`${from}T00:00:00Z`);
  const toTime = Date.parse(`${to}T00:00:00Z`);
  const rangeDays = Number.isFinite(fromTime) && Number.isFinite(toTime) ? (toTime - fromTime) / 86_400_000 : Number.POSITIVE_INFINITY;
  const rangeValid = Boolean(from && to && rangeDays >= 0 && rangeDays <= (kind === 'activity' ? 30 : 365));

  return <section className="glass-card employee-action-form">
    <h2>Export attendance evidence</h2>
    <p>Exports are authorized and bounded by the server. Activity evidence is not a productivity score.</p>
    {employees.isPending && <p role="status" className="status">Loading employees within your authorized scope…</p>}
    {employees.isError && <p role="alert" className="status error">The authorized employee directory is unavailable.</p>}
    {!employees.isPending && !employees.isError && employeeRows.length === 0 && <p className="dashboard-empty">No employees are available within this workspace scope.</p>}
    <div className="role-form role-form-grid">
      <label>Employee<select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}>
        <option value="">Select an employee</option>
        {employeeRows.map((employee, index) => {
          const id = String(employee.id ?? employee.employee_id ?? '');
          if (!id) return null;
          return <option key={id || index} value={id}>{String(employee.name ?? employee.employee_number ?? id)}</option>;
        })}
      </select></label>
      <label>Export type<select value={kind} onChange={(event) => setKind(event.target.value as 'attendance' | 'activity')}>
        <option value="attendance">Attendance days (up to 366 days)</option>
        <option value="activity">Work activity (up to 31 days)</option>
      </select></label>
      <label>From<input type="date" required value={from} max={to || undefined} onChange={(event) => setFrom(event.target.value)} /></label>
      <label>To<input type="date" required value={to} min={from || undefined} onChange={(event) => setTo(event.target.value)} /></label>
      <button className="primary-button" disabled={!employeeId || !rangeValid || employees.isError || exportFile.isPending}
        onClick={() => { setNotice(''); exportFile.mutate(); }}>
        {exportFile.isPending ? 'Preparing export…' : 'Download CSV'}
      </button>
    </div>
    {notice && <p role={exportFile.isError ? 'alert' : 'status'} className={exportFile.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

const AUTOMATION_CATALOG: Record<string, { title: string; summary: string; audience: string }> = {
  approval_reminders: {
    title: 'Pending Approval Reminders',
    summary: 'Automatically notifies managers and HR when leave, WFH, overtime, TCR, or attendance correction requests sit unreviewed.',
    audience: 'Managers & HR approvers',
  },
  work_summary_reminders: {
    title: 'Daily Work Summary Reminders',
    summary: 'Reminds employees to save and submit their daily session work summary before finishing their workday.',
    audience: 'Employees with pending summaries',
  },
  attendance_exception_reminders: {
    title: 'Attendance Discrepancy Alerts',
    summary: 'Flags missed check-outs or unverified attendance records so team leads and HR can resolve them quickly.',
    audience: 'Team leads & HR',
  },
};

function AutomationControlCentre() {
  const client = useQueryClient();
  const rules = useQuery({ queryKey: ['admin-automation-rules'], queryFn: () => api<PagePayload>(automationApi.rules) });
  const executions = useQuery({ queryKey: ['admin-automation-executions'], queryFn: () => api<PagePayload>(automationApi.executions) });
  const [editingType, setEditingType] = useState<string | null>(null);
  const [nextEnabledState, setNextEnabledState] = useState(true);
  const [reason, setReason] = useState('');
  const [proof, setProof] = useState({ current_password: '', mfa_code: '' });
  const [retryingId, setRetryingId] = useState<string | null>(null);
  const [statusFilter, setStatusFilter] = useState<'all' | 'failed'>('all');
  const [notice, setNotice] = useState<{ text: string; error?: boolean } | null>(null);

  const configure = useMutation({
    mutationFn: ({ rule, enabled, changeReason }: { rule: Row; enabled: boolean; changeReason: string }) => api(automationApi.update(String(rule.type)), {
      method: 'PUT',
      body: JSON.stringify({
        expected_version: Number(rule.version ?? 0),
        enabled,
        current_password: proof.current_password,
        ...(proof.mfa_code ? { mfa_code: proof.mfa_code } : {}),
        reason: changeReason.trim(),
      }),
    }),
    onSuccess: (_, vars) => {
      const meta = AUTOMATION_CATALOG[String(vars.rule.type)];
      setNotice({ text: `${meta?.title ?? 'Automation'} is now ${vars.enabled ? 'active' : 'paused'}.` });
      setEditingType(null);
      setReason('');
      setProof({ current_password: '', mfa_code: '' });
      void client.invalidateQueries({ queryKey: ['admin-automation-rules'] });
      void client.invalidateQueries({ queryKey: ['admin-automation-executions'] });
    },
    onError: (error) => {
      setNotice({ text: error instanceof ApiError ? error.message : 'Automation change could not be saved.', error: true });
    },
  });

  const retry = useMutation({
    mutationFn: (executionId: string) => api(automationApi.retry(executionId), {
      method: 'POST',
      body: JSON.stringify({ current_password: proof.current_password, ...(proof.mfa_code ? { mfa_code: proof.mfa_code } : {}) }),
    }),
    onSuccess: () => {
      setNotice({ text: 'Retry queued. Status will update after the next scheduler cycle.' });
      setRetryingId(null);
      setProof({ current_password: '', mfa_code: '' });
      void client.invalidateQueries({ queryKey: ['admin-automation-executions'] });
    },
    onError: (error) => {
      setNotice({ text: error instanceof ApiError ? error.message : 'Execution could not be queued for retry.', error: true });
    },
  });

  const ruleRows = rows(rules.data?.data);
  const executionRows = rows(executions.data?.data);
  const activeCount = ruleRows.filter((r) => Boolean(r.enabled)).length;
  const failedCount = executionRows.filter((e) => e.status === 'failed').length;
  const visibleExecutions = statusFilter === 'failed'
    ? executionRows.filter((e) => e.status === 'failed')
    : executionRows;
  const proofReady = proof.current_password.length > 0 && (!proof.mfa_code || /^\d{6}$/.test(proof.mfa_code));

  return <div className="automation-centre">
    <section className="glass-card">
      <div className="automation-header-row">
        <div>
          <h2>Workflow Automations</h2>
          <p>Turn automatic background reminders on or off for your organization. Reminder timings and email delivery are managed in Notification Settings.</p>
        </div>
        <Link className="automation-link-btn" to="/settings">Reminder timings &amp; Settings →</Link>
      </div>
      <dl className="dashboard-metrics">
        <div className="dashboard-metric"><dt>Active workflows</dt><dd>{activeCount} / {ruleRows.length || 3}</dd></div>
        <div className="dashboard-metric"><dt>Recent scheduler runs</dt><dd>{executionRows.length}</dd></div>
        <div className="dashboard-metric"><dt>Failed runs</dt><dd>{failedCount}</dd></div>
      </dl>
    </section>

    {notice && <p role={notice.error ? 'alert' : 'status'} className={notice.error ? 'status error' : 'status'}>{notice.text}</p>}

    <section className="glass-card">
      {rules.isPending && <p role="status" className="status">Loading automation workflows…</p>}
      {rules.isError && <p role="alert" className="status error">Automation workflows are unavailable for the active Admin workspace.</p>}
      {!rules.isPending && !rules.isError && ruleRows.length === 0 && <p className="dashboard-empty">No automation workflows are configured.</p>}
      <div className="automation-cards-grid">
        {ruleRows.map((rule, index) => {
          const type = String(rule.type ?? '');
          const isEnabled = Boolean(rule.enabled);
          const meta = AUTOMATION_CATALOG[type] ?? {
            title: formatFieldLabel(type),
            summary: 'Scheduled system check.',
            audience: 'Authorized staff',
          };
          const afterMin = typeof rule.after_minutes === 'number' ? formatDurationMinutes(rule.after_minutes) : 'Default';
          const repeatMin = typeof rule.repeat_minutes === 'number' ? formatDurationMinutes(rule.repeat_minutes) : 'Default';
          const isEditing = editingType === type;

          return <article className="automation-card" key={type || index}>
            <div className="automation-card-top">
              <h3>{meta.title}</h3>
              <span className={`role-field role-status-badge ${isEnabled ? 'status-active' : 'status-draft'}`}>
                {isEnabled ? 'Active' : 'Paused'}
              </span>
            </div>
            <p className="automation-card-desc">{meta.summary}</p>
            <div className="automation-meta-list">
              <div className="automation-meta-row"><span>Audience</span><b>{meta.audience}</b></div>
              <div className="automation-meta-row"><span>First reminder</span><b>{afterMin}</b></div>
              <div className="automation-meta-row"><span>Repeat interval</span><b>{repeatMin}</b></div>
              <div className="automation-meta-row"><span>Delivery rule</span><b>{rule.notification_enabled ? 'Enabled in Settings' : 'Paused in Settings'}</b></div>
            </div>
            {!isEditing ? <div className="role-action-row">
              <button
                type="button"
                className={isEnabled ? 'secondary-button' : 'primary-button'}
                onClick={() => {
                  setEditingType(type);
                  setNextEnabledState(!isEnabled);
                  setReason('');
                  setRetryingId(null);
                  setNotice(null);
                }}
              >
                {isEnabled ? 'Pause automation' : 'Turn on automation'}
              </button>
            </div> : <form className="automation-confirm-box" onSubmit={(event) => { event.preventDefault(); configure.mutate({ rule, enabled: nextEnabledState, changeReason: reason }); }}>
              <strong>{nextEnabledState ? 'Turn on' : 'Pause'} “{meta.title}”</strong>
              <label>Reason for change (min 10 characters)
                <textarea required minLength={10} maxLength={500} placeholder="e.g., Enabling automatic approval reminders for active teams" value={reason} onChange={(e) => setReason(e.target.value)} />
              </label>
              <label>Admin password
                <input required type="password" autoComplete="current-password" value={proof.current_password} onChange={(e) => setProof((p) => ({ ...p, current_password: e.target.value }))} />
              </label>
              <label>MFA code (if enabled on your account)
                <input inputMode="numeric" autoComplete="one-time-code" maxLength={6} placeholder="6-digit code" value={proof.mfa_code} onChange={(e) => setProof((p) => ({ ...p, mfa_code: e.target.value.replace(/\D/g, '').slice(0, 6) }))} />
              </label>
              <div className="role-action-row">
                <button type="submit" className="primary-button" disabled={!proofReady || reason.trim().length < 10 || configure.isPending}>
                  {configure.isPending ? 'Saving…' : 'Confirm'}
                </button>
                <button type="button" className="text-button" onClick={() => setEditingType(null)}>Cancel</button>
              </div>
            </form>}
          </article>;
        })}
      </div>
    </section>

    <section className="glass-card employee-data-card">
      <div className="automation-filter-bar">
        <h2>Recent Run Activity</h2>
        <div className="role-action-row">
          <button type="button" className={statusFilter === 'all' ? 'secondary-button' : 'text-button'} onClick={() => setStatusFilter('all')}>All runs ({executionRows.length})</button>
          <button type="button" className={statusFilter === 'failed' ? 'secondary-button' : 'text-button'} onClick={() => setStatusFilter('failed')}>Failed ({failedCount})</button>
          <button type="button" className="text-button" disabled={executions.isFetching} onClick={() => void executions.refetch()}>{executions.isFetching ? 'Refreshing…' : 'Refresh'}</button>
        </div>
      </div>

      {executions.isPending && <p role="status" className="status">Loading recent automation runs…</p>}
      {executions.isError && <p role="alert" className="status error">Automation run history is unavailable.</p>}
      {!executions.isPending && !executions.isError && visibleExecutions.length === 0 && (
        <p className="dashboard-empty">
          {statusFilter === 'failed'
            ? 'No failed runs right now.'
            : 'No automated runs recorded yet. Runs appear automatically once active workflows are triggered by the server scheduler.'}
        </p>
      )}

      {visibleExecutions.length > 0 && <div className="employee-table-wrap">
        <table>
          <thead><tr><th>Workflow</th><th>Status</th><th>Triggered</th><th>Attempts</th><th>Action / Notes</th></tr></thead>
          <tbody>
            {visibleExecutions.map((execution, index) => {
              const id = String(execution.id ?? index);
              const eventKey = String(execution.event_key ?? '');
              const title = AUTOMATION_CATALOG[eventKey]?.title ?? formatFieldLabel(eventKey || 'Automation');
              const status = String(execution.status ?? 'unknown');
              const attempts = Number(execution.attempt_count ?? 0);
              const eligible = status === 'failed' && attempts < 3;
              const isRetryingThis = retryingId === id;
              const statusSlug = status === 'completed' || status === 'succeeded' ? 'active' : status === 'failed' ? 'rejected' : 'draft';
              return <tr key={id}>
                <td className="role-record-title">{title}</td>
                <td><span className={`role-field role-status-badge status-${statusSlug}`}>{formatEnumText(status)}</span></td>
                <td>{typeof execution.triggered_at_utc === 'string' ? formatTimestamp(execution.triggered_at_utc) : '—'}</td>
                <td>{attempts} / 3</td>
                <td>
                  {execution.failure_code ? <span>{formatEnumText(String(execution.failure_code))} </span> : null}
                  {eligible && !isRetryingThis && <button type="button" className="secondary-button" onClick={() => { setRetryingId(id); setEditingType(null); setNotice(null); }}>Retry run</button>}
                  {!eligible && !execution.failure_code && (execution.completed_at_utc && typeof execution.completed_at_utc === 'string' ? `Completed ${formatTimestamp(execution.completed_at_utc)}` : '—')}
                  {isRetryingThis && <form className="automation-confirm-box" onSubmit={(event) => { event.preventDefault(); retry.mutate(id); }}>
                    <label>Admin password<input required type="password" autoComplete="current-password" value={proof.current_password} onChange={(e) => setProof((p) => ({ ...p, current_password: e.target.value }))} /></label>
                    <label>MFA code (if enabled)<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={proof.mfa_code} onChange={(e) => setProof((p) => ({ ...p, mfa_code: e.target.value.replace(/\D/g, '').slice(0, 6) }))} /></label>
                    <div className="role-action-row">
                      <button type="submit" className="primary-button" disabled={!proofReady || retry.isPending}>{retry.isPending ? 'Queuing…' : 'Confirm retry'}</button>
                      <button type="button" className="text-button" onClick={() => setRetryingId(null)}>Cancel</button>
                    </div>
                  </form>}
                </td>
              </tr>;
            })}
          </tbody>
        </table>
      </div>}
    </section>
  </div>;
}

type NotificationRuleDraft = { enabled: boolean; email: boolean; after_minutes: string; repeat_minutes: string; delay_minutes: string };

function AdminSystemSettings() {
  const client = useQueryClient();
  const settings = useQuery({
    queryKey: ['admin-system-settings'],
    queryFn: () => api<{ data?: Record<string, { value?: unknown; updated_at_utc?: string | null; update_endpoint?: string }> }>('/api/v1/admin/system-settings'),
  });
  const currentHours = settings.data?.data?.['finance.monthly_cost_basis_hours']?.value;
  const updatedAt = settings.data?.data?.['finance.monthly_cost_basis_hours']?.updated_at_utc;
  const officeHoursValue = settings.data?.data?.['office.hours']?.value as { start?: string; end?: string; timezone?: string } | undefined;
  const officeHoursUpdatedAt = settings.data?.data?.['office.hours']?.updated_at_utc;
  const [hoursInput, setHoursInput] = useState('');
  const [reason, setReason] = useState('');
  const [notice, setNotice] = useState('');
  const [officeStartInput, setOfficeStartInput] = useState('');
  const [officeEndInput, setOfficeEndInput] = useState('');
  const [officeReason, setOfficeReason] = useState('');
  const [officeNotice, setOfficeNotice] = useState('');
  const effectiveHours = hoursInput !== '' ? hoursInput : (typeof currentHours === 'number' || typeof currentHours === 'string' ? String(currentHours) : '160');
  const effectiveOfficeStart = officeStartInput !== '' ? officeStartInput : (officeHoursValue?.start ?? '09:00');
  const effectiveOfficeEnd = officeEndInput !== '' ? officeEndInput : (officeHoursValue?.end ?? '18:00');

  const saveOfficeHours = useMutation({
    mutationFn: () => api('/api/v1/admin/office-hours', {
      method: 'PATCH',
      body: JSON.stringify({ start: effectiveOfficeStart, end: effectiveOfficeEnd, timezone: 'Asia/Kolkata', reason: officeReason.trim() }),
    }),
    onSuccess: () => {
      setOfficeNotice('Office hours updated. Inside these hours, login needs the office geofence (unless approved WFH); outside them, login from anywhere counts as overtime.');
      setOfficeReason('');
      void client.invalidateQueries({ queryKey: ['admin-system-settings'] });
    },
    onError: (err) => setOfficeNotice(err instanceof ApiError ? err.message : 'Unable to update office hours.'),
  });

  const saveBasis = useMutation({
    mutationFn: () => api('/api/v1/finance/policy/monthly-cost-basis-hours', {
      method: 'PATCH',
      body: JSON.stringify({ monthly_cost_basis_hours: Number(effectiveHours), reason: reason.trim() }),
    }),
    onSuccess: () => {
      setNotice('Monthly cost basis hours updated.');
      setReason('');
      void client.invalidateQueries({ queryKey: ['admin-system-settings'] });
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Unable to update monthly cost basis hours.'),
  });

  return <section className="glass-card employee-data-card">
    <h2>System configuration</h2>
    <p>Configure organization-wide finance costing basis and jump directly to operational configuration modules.</p>
    {settings.isPending && <p role="status" className="status">Loading system settings…</p>}
    {settings.isError && <p role="alert" className="status error">System settings could not be loaded.</p>}
    {settings.isSuccess && <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); saveBasis.mutate(); }}>
      <label>Monthly cost basis hours (1–744)
        <input type="number" min={1} max={744} required value={effectiveHours} onChange={(e) => setHoursInput(e.target.value)} />
      </label>
      <label>Audit reason (min 3 chars)
        <input required minLength={3} maxLength={1000} placeholder="Explain why the costing basis is updated" value={reason} onChange={(e) => setReason(e.target.value)} />
      </label>
      <button className="primary-button" disabled={saveBasis.isPending || reason.trim().length < 3}>{saveBasis.isPending ? 'Saving…' : 'Save costing basis'}</button>
      {updatedAt && <p className="status">Last updated: {formatTimestamp(updatedAt)}</p>}
    </form>}
    {notice && <p role={saveBasis.isError ? 'alert' : 'status'} className={saveBasis.isError ? 'status error' : 'status'}>{notice}</p>}
    {settings.isSuccess && <form className="role-form role-form-grid att-controls-subcard" onSubmit={(event) => { event.preventDefault(); setOfficeNotice(''); saveOfficeHours.mutate(); }}>
      <h3>Office hours (geofence &amp; overtime window)</h3>
      <p className="status role-form-full">
        {officeHoursValue ? `Current: ${officeHoursValue.start ?? '09:00'}–${officeHoursValue.end ?? '18:00'} Asia/Kolkata.` : 'Not set yet — the default 09:00–18:00 Asia/Kolkata applies.'}{' '}
        Office hours are also every employee’s one common shift — nobody assigns shifts, and changing office hours changes the common shift for everyone. Inside office hours, employees without approved WFH can sign in only inside the office geofence; outside office hours they can sign in from anywhere and the work counts as overtime.
      </p>
      <label>Office start (HH:MM)
        <input type="time" required value={effectiveOfficeStart} onChange={(e) => setOfficeStartInput(e.target.value)} />
      </label>
      <label>Office end (HH:MM)
        <input type="time" required value={effectiveOfficeEnd} onChange={(e) => setOfficeEndInput(e.target.value)} />
      </label>
      <label className="role-form-full">Audit reason (min 3 chars)
        <input required minLength={3} maxLength={1000} placeholder="Explain why office hours are updated" value={officeReason} onChange={(e) => setOfficeReason(e.target.value)} />
      </label>
      <button className="primary-button" disabled={saveOfficeHours.isPending || officeReason.trim().length < 3 || effectiveOfficeStart >= effectiveOfficeEnd}>{saveOfficeHours.isPending ? 'Saving…' : 'Save office hours'}</button>
      {officeHoursUpdatedAt && <p className="status">Last updated: {formatTimestamp(officeHoursUpdatedAt)}</p>}
    </form>}
    {officeNotice && <p role={saveOfficeHours.isError ? 'alert' : 'status'} className={saveOfficeHours.isError ? 'status error' : 'status'}>{officeNotice}</p>}
    <div className="role-action-row">
      <Link className="secondary-button" to="/policy-settings">Policy Management</Link>
      <Link className="secondary-button" to="/offices">Office geofencing</Link>
      <Link className="secondary-button" to="/shifts">Shifts & schedules</Link>
      <Link className="secondary-button" to="/organization">Departments & teams</Link>
      <Link className="secondary-button" to="/policies">Policies & video</Link>
      <Link className="secondary-button" to="/automations">Workflow automations</Link>
      <Link className="secondary-button" to="/permissions">Workspace permissions</Link>
    </div>
  </section>;
}

function AdminIdleControls() {
  const client = useQueryClient();
  const todayIst = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
  // Idle threshold (audit #26): org-wide seconds of no input before time
  // counts as idle. There is no GET endpoint for the stored value, so the
  // form starts at the documented default (300s) and shows the last value
  // saved from this form; freshly connecting desktops pick the stored value
  // up from the desktop config response.
  const [thresholdInput, setThresholdInput] = useState('300');
  const [thresholdReason, setThresholdReason] = useState('');
  const [thresholdNotice, setThresholdNotice] = useState('');
  const [savedThreshold, setSavedThreshold] = useState<number | null>(null);
  const thresholdSeconds = Number(thresholdInput);
  const thresholdValid = Number.isInteger(thresholdSeconds) && thresholdSeconds >= 60 && thresholdSeconds <= 3600;
  const saveThreshold = useMutation({
    mutationFn: () => api<{ data?: { seconds?: number; updated_at_utc?: string } }>('/api/v1/admin/idle-threshold', {
      method: 'PATCH',
      body: JSON.stringify({ idle_threshold_seconds: thresholdSeconds, reason: thresholdReason.trim() }),
    }),
    onSuccess: (res) => {
      const seconds = typeof res.data?.seconds === 'number' ? res.data.seconds : thresholdSeconds;
      setSavedThreshold(seconds);
      setThresholdNotice(`Idle threshold updated to ${seconds}s (${Math.round(seconds / 60)} min). Newly connecting desktops pick it up; the desktop still applies the threshold locally.`);
      setThresholdReason('');
    },
    onError: (err) => setThresholdNotice(err instanceof ApiError ? err.message : 'Unable to update the idle threshold.'),
  });

  // Manual idle adjustment for one employee-day (audit #26): positive adds
  // idle (moves unverified time to idle), negative removes idle. Audited,
  // reason mandatory; the work-mode summary applies it to productive and
  // verified-productive seconds and surfaces it as idle_adjustment_seconds.
  const employeesQuery = useQuery({ queryKey: ['shared', 'employees-active'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?status=active&per_page=100') });
  const employees = rows(employeesQuery.data?.data);
  const [employeeId, setEmployeeId] = useState('');
  const [workDate, setWorkDate] = useState(todayIst);
  const [adjustSeconds, setAdjustSeconds] = useState('0');
  const [adjustReason, setAdjustReason] = useState('');
  const [adjustNotice, setAdjustNotice] = useState('');
  const adjustValue = Number(adjustSeconds);
  const adjustValid = Number.isInteger(adjustValue) && adjustValue >= -43200 && adjustValue <= 43200;
  const currentAdjustment = useQuery({
    queryKey: ['admin-idle-adjustment', employeeId, workDate],
    enabled: Boolean(employeeId) && /^\d{4}-\d{2}-\d{2}$/.test(workDate),
    queryFn: () => api<{ data?: { seconds?: number; reason?: string | null; updated_at_utc?: string | null } }>(`/api/v1/admin/attendance/employees/${employeeId}/days/${workDate}/idle-adjustment`),
    retry: false,
  });
  const currentSeconds = typeof currentAdjustment.data?.data?.seconds === 'number' ? currentAdjustment.data.data.seconds : null;
  const saveAdjustment = useMutation({
    mutationFn: () => api<{ data?: { seconds?: number } }>(`/api/v1/admin/attendance/employees/${employeeId}/days/${workDate}/idle-adjustment`, {
      method: 'PUT',
      body: JSON.stringify({ idle_adjustment_seconds: adjustValue, reason: adjustReason.trim() }),
    }),
    onSuccess: (res) => {
      const seconds = typeof res.data?.seconds === 'number' ? res.data.seconds : adjustValue;
      setAdjustNotice(`Idle adjustment saved: ${seconds > 0 ? '+' : ''}${seconds}s for ${workDate}. The employee's Productive Hours for that day update immediately.`);
      setAdjustReason('');
      void client.invalidateQueries({ queryKey: ['admin-idle-adjustment', employeeId, workDate] });
    },
    onError: (err) => setAdjustNotice(err instanceof ApiError ? err.message : 'Unable to save the idle adjustment.'),
  });

  return <section className="glass-card employee-data-card" aria-label="Admin idle controls">
    <h2>Idle controls</h2>
    <p>Configure the idle threshold and correct one employee-day&apos;s idle time. Both actions are audited and need a reason.</p>
    <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setThresholdNotice(''); saveThreshold.mutate(); }}>
      <h3>Idle threshold</h3>
      <p className="status role-form-full">
        {savedThreshold !== null ? `Last saved here: ${savedThreshold}s.` : 'Default is 300s (5 min) unless changed.'}{' '}
        Seconds of no keyboard/mouse input before time counts as idle. Range 60–3600s.
      </p>
      <label>Idle threshold (seconds, 60–3600)
        <input type="number" min={60} max={3600} required value={thresholdInput} onChange={(e) => setThresholdInput(e.target.value)} />
      </label>
      <label>Audit reason (min 3 chars)
        <input required minLength={3} maxLength={1000} placeholder="Explain why the idle threshold is updated" value={thresholdReason} onChange={(e) => setThresholdReason(e.target.value)} />
      </label>
      <button className="primary-button" disabled={saveThreshold.isPending || !thresholdValid || thresholdReason.trim().length < 3}>{saveThreshold.isPending ? 'Saving…' : 'Save idle threshold'}</button>
    </form>
    {thresholdNotice && <p role={saveThreshold.isError ? 'alert' : 'status'} className={saveThreshold.isError ? 'status error' : 'status'}>{thresholdNotice}</p>}
    <form className="role-form role-form-grid att-controls-subcard" onSubmit={(event) => { event.preventDefault(); setAdjustNotice(''); saveAdjustment.mutate(); }}>
      <h3>Manual idle adjustment</h3>
      <p className="status role-form-full">
        Correct one employee-day: positive seconds move unverified time to idle, negative seconds move idle back. Idle exceptions that need approval still go through attendance corrections in the Approval Centre — this is a direct audited correction, not an approval flow.
      </p>
      <label>Employee
        <select required value={employeeId} onChange={(e) => setEmployeeId(e.target.value)}>
          <option value="">Select employee</option>
          {employees.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.full_name ?? employee.name ?? employee.employee_number ?? employee.id)} · #{String(employee.employee_number ?? employee.id)}</option>)}
        </select>
      </label>
      <label>Work date
        <input type="date" required value={workDate} max={todayIst} onChange={(e) => setWorkDate(e.target.value)} />
      </label>
      <label>Adjustment (seconds, −43200 to 43200)
        <input type="number" min={-43200} max={43200} required value={adjustSeconds} onChange={(e) => setAdjustSeconds(e.target.value)} />
      </label>
      {employeeId && /^\d{4}-\d{2}-\d{2}$/.test(workDate) && <p className="status role-form-full">
        {currentAdjustment.isPending ? 'Reading current adjustment…' : currentAdjustment.isError ? 'Current adjustment could not be read.' : currentSeconds !== null && currentSeconds !== 0
          ? `Current adjustment for this day: ${currentSeconds > 0 ? '+' : ''}${currentSeconds}s${currentAdjustment.data?.data?.reason ? ` — “${currentAdjustment.data.data.reason}”` : ''}. Saving replaces it.`
          : 'No adjustment set for this day yet (0s).'}
      </p>}
      <label className="role-form-full">Audit reason (min 3 chars, mandatory)
        <input required minLength={3} maxLength={1000} placeholder="Explain why this day's idle time is corrected" value={adjustReason} onChange={(e) => setAdjustReason(e.target.value)} />
      </label>
      <button className="primary-button" disabled={saveAdjustment.isPending || !employeeId || !/^\d{4}-\d{2}-\d{2}$/.test(workDate) || !adjustValid || adjustReason.trim().length < 3}>{saveAdjustment.isPending ? 'Saving…' : 'Save idle adjustment'}</button>
    </form>
    {adjustNotice && <p role={saveAdjustment.isError ? 'alert' : 'status'} className={saveAdjustment.isError ? 'status error' : 'status'}>{adjustNotice}</p>}
  </section>;
}

function AdminNotificationRules() {
  const client = useQueryClient();
  const rules = useQuery({ queryKey: ['admin-notification-rules'], queryFn: () => api<PagePayload>(notificationRuleApi.rules) });
  const [proof, setProof] = useState({ current_password: '', mfa_code: '' });
  const [drafts, setDrafts] = useState<Record<string, NotificationRuleDraft>>({});
  const [reasons, setReasons] = useState<Record<string, string>>({});
  const [historyEvent, setHistoryEvent] = useState('');
  const history = useQuery({
    queryKey: ['admin-notification-history', historyEvent],
    enabled: Boolean(historyEvent),
    queryFn: () => api<PagePayload>(notificationRuleApi.history(historyEvent)),
  });
  const update = useMutation({
    mutationFn: ({ event, version, draft, reason }: { event: string; version: number; draft: NotificationRuleDraft; reason: string }) => api(notificationRuleApi.update(event), {
      method: 'PUT',
      body: JSON.stringify({
        expected_version: version, enabled: draft.enabled,
        channels: draft.email ? ['in_app', 'email'] : ['in_app'],
        after_minutes: Number(draft.after_minutes), repeat_minutes: Number(draft.repeat_minutes), delay_minutes: Number(draft.delay_minutes),
        current_password: proof.current_password, ...(proof.mfa_code ? { mfa_code: proof.mfa_code } : {}), reason: reason.trim(),
      }),
    }),
    onSuccess: () => {
      setProof({ current_password: '', mfa_code: '' }); setDrafts({}); setReasons({});
      void client.invalidateQueries({ queryKey: ['admin-notification-rules'] });
      if (historyEvent) void client.invalidateQueries({ queryKey: ['admin-notification-history', historyEvent] });
    },
  });
  const ruleRows = rows(rules.data?.data);
  const proofReady = proof.current_password.length > 0 && (!proof.mfa_code || /^\d{6}$/.test(proof.mfa_code));
  const draftFor = (rule: Row): NotificationRuleDraft => {
    const event = String(rule.event_key ?? '');
    return drafts[event] ?? {
      enabled: Boolean(rule.enabled), email: Array.isArray(rule.channels) && rule.channels.includes('email'),
      after_minutes: String(rule.after_minutes ?? 60), repeat_minutes: String(rule.repeat_minutes ?? 1440), delay_minutes: String(rule.delay_minutes ?? 0),
    };
  };

  return <div className="role-task-workspace">
    <section className="glass-card employee-action-form">
      <h2>Notification rules</h2>
      <p>In-app delivery stays enabled. Email delivery runs only when the server has a working mail configuration.</p>
      {rules.isPending && <p role="status" className="status">Loading notification rules…</p>}
      {rules.isError && <p role="alert" className="status error">Notification rules are unavailable for the active Admin workspace.</p>}
      {!rules.isPending && !rules.isError && ruleRows.length === 0 && <p className="dashboard-empty">No notification rules are configured.</p>}
      {ruleRows.map((rule, index) => {
        const event = String(rule.event_key ?? ''); const draft = draftFor(rule); const reason = reasons[event] ?? '';
        const currentEmail = Array.isArray(rule.channels) && rule.channels.includes('email');
        const changed = draft.enabled !== Boolean(rule.enabled) || draft.email !== currentEmail
          || draft.after_minutes !== String(rule.after_minutes ?? 60) || draft.repeat_minutes !== String(rule.repeat_minutes ?? 1440)
          || draft.delay_minutes !== String(rule.delay_minutes ?? 0);
        const setDraft = (values: Partial<NotificationRuleDraft>) => setDrafts({ ...drafts, [event]: { ...draft, ...values } });
        const validNumbers = [draft.after_minutes, draft.repeat_minutes].every((value) => /^\d+$/.test(value) && Number(value) >= 5 && Number(value) <= 10080)
          && /^\d+$/.test(draft.delay_minutes) && Number(draft.delay_minutes) >= 0 && Number(draft.delay_minutes) <= 10080;
        return <article className="role-lifecycle-row role-form role-form-grid" key={event || index}>
          <h3>{formatFieldLabel(event.replaceAll('.', '_'))}</h3><p className="status role-form-full">Version {String(rule.version ?? 0)} · Updated {typeof rule.updated_at_utc === 'string' && rule.updated_at_utc ? formatTimestamp(rule.updated_at_utc) : 'not yet changed'}</p>
          <label className="notification-rule-toggle"><input type="checkbox" checked={draft.enabled} onChange={(e) => setDraft({ enabled: e.target.checked })} /> Enable this reminder</label>
          <label className="notification-rule-toggle"><input type="checkbox" checked={draft.email} onChange={(e) => setDraft({ email: e.target.checked })} /> Also send email</label>
          <label>First reminder after (minutes)<input type="number" min={5} max={10080} value={draft.after_minutes} onChange={(e) => setDraft({ after_minutes: e.target.value })} /></label>
          <label>Repeat after (minutes)<input type="number" min={5} max={10080} value={draft.repeat_minutes} onChange={(e) => setDraft({ repeat_minutes: e.target.value })} /></label>
          <label>Additional delivery delay (minutes)<input type="number" min={0} max={10080} value={draft.delay_minutes} onChange={(e) => setDraft({ delay_minutes: e.target.value })} /></label>
          <label className="role-form-full">Change reason<textarea minLength={10} maxLength={500} value={reason} onChange={(e) => setReasons({ ...reasons, [event]: e.target.value })} /></label>
          <div className="role-action-row role-form-full">
            <button className="secondary-button" disabled={!changed || !validNumbers || !proofReady || reason.trim().length < 10 || update.isPending}
              onClick={() => update.mutate({ event, version: Number(rule.version ?? 0), draft, reason })}>Save rule</button>
            <button className="text-button" disabled={history.isFetching} onClick={() => setHistoryEvent(event)}>View history</button>
          </div>
        </article>;
      })}
      <div className="role-form role-form-grid">
        <label>Current password<input type="password" autoComplete="current-password" value={proof.current_password} onChange={(e) => setProof({ ...proof, current_password: e.target.value })} /></label>
        <label>MFA code, if enabled<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={proof.mfa_code} onChange={(e) => setProof({ ...proof, mfa_code: e.target.value.replace(/\D/g, '').slice(0, 6) })} /></label>
      </div>
      {update.isError && <p role="alert" className="status error">{update.error instanceof ApiError ? update.error.message : 'Notification rule was not saved.'}</p>}
      {update.isSuccess && <p role="status" className="status">Notification rule saved with a new server version.</p>}
    </section>
    {historyEvent && <section className="glass-card employee-data-card">
      <h2>Rule history: {historyEvent}</h2>{history.isPending && <p role="status" className="status">Loading rule history…</p>}
      {history.isError && <p role="alert" className="status error">Rule history is unavailable.</p>}
      {rows(history.data?.data).map((record, index) => <div className="role-lifecycle-row" key={String(record.version ?? index)}><p className="status">{cleanSummaryText(record)}</p></div>)}
    </section>}
  </div>;
}

export type MailFailureItem = {
  type?: string;
  id?: string | number;
  recipient_email?: string | null;
  recipient_user_id?: number | null;
  employee_id?: number | null;
  event_key?: string | null;
  category?: string | null;
  delivery_status?: string | null;
  last_error_code?: string | null;
  attempt_count?: number | null;
  occurred_at_utc?: string | null;
  retry?: { method?: string; url?: string; note?: string } | null;
};

/**
 * The only retry actions Admin may trigger from the mail-failure
 * list. Password-recovery / OTP failures deliberately have no Admin
 * retry button (single-use secrets; the user re-requests) — their
 * server note is shown instead. URLs are allowlisted by shape, never
 * POSTed blindly from the payload.
 */
export function mailFailureRetryAction(item: MailFailureItem): { url: string; label: string } | null {
  const url = item.retry?.url ?? '';
  if (/^\/api\/v1\/admin\/notifications\/[0-9a-fA-F-]{36}\/retry-email$/.test(url)) {
    return { url, label: 'Retry email' };
  }
  if (/^\/api\/v1\/employee-invitations\/\d+\/reissue$/.test(url)) {
    return { url, label: 'Reissue invitation' };
  }
  return null;
}

const MAIL_FAILURE_TYPES = [
  { value: '', label: 'All mail types' },
  { value: 'notification_email', label: 'Notification email' },
  { value: 'invitation', label: 'Employee invitations' },
  { value: 'password_recovery', label: 'Password recovery' },
  { value: 'first_login_otp', label: 'First-login OTP' },
] as const;

export function AdminMailDeliveryFailures() {
  const client = useQueryClient();
  const [typeFilter, setTypeFilter] = useState('');
  const [notice, setNotice] = useState('');
  const [activationCode, setActivationCode] = useState('');
  const query = useQuery({
    queryKey: ['admin-mail-delivery-failures', typeFilter],
    queryFn: () => api<{ data?: MailFailureItem[]; meta?: { counts?: Record<string, number>; total?: number } }>(
      `/api/v1/admin/mail-delivery-failures?limit=50${typeFilter ? `&type=${encodeURIComponent(typeFilter)}` : ''}`,
    ),
    retry: false,
  });
  const retry = useMutation({
    mutationFn: (action: { url: string; label: string }) => api<PagePayload>(action.url, { method: 'POST', body: '{}' }),
    onSuccess: (response, action) => {
      const data = response?.data && typeof response.data === 'object' ? response.data as Row : null;
      const code = typeof data?.activation_code === 'string' ? data.activation_code : '';
      setActivationCode(code);
      const delivery = typeof data?.delivery_status === 'string' ? data.delivery_status : null;
      setNotice(action.label === 'Reissue invitation'
        ? `Invitation reissued${delivery ? ` — email delivery: ${delivery}` : ''}. ${code ? 'Share the one-time activation code below if the email did not arrive.' : 'The previous activation code no longer works.'}`
        : 'Notification email re-queued for delivery.');
      void client.invalidateQueries({ queryKey: ['admin-mail-delivery-failures'] });
    },
    onError: (error) => {
      setActivationCode('');
      setNotice(error instanceof ApiError ? error.message : 'The retry could not be queued.');
    },
  });
  const items = Array.isArray(query.data?.data) ? query.data.data : [];
  const counts = query.data?.meta?.counts ?? {};
  const total = typeof query.data?.meta?.total === 'number' ? query.data.meta.total : items.length;

  return <section className="glass-card employee-data-card" aria-label="Mail delivery failures">
    <h2>Mail delivery failures</h2>
    <p className="status">Every email the system failed to deliver — notification mail, invitations, password recovery and first-login OTPs. Retry notification email or reissue an invitation here; password-recovery and OTP mail carry single-use secrets, so the employee must request a fresh one.</p>
    <div className="role-form role-form-grid">
      <label>Mail type<select aria-label="Mail failure type" value={typeFilter} onChange={(event) => setTypeFilter(event.target.value)}>
        {MAIL_FAILURE_TYPES.map((option) => <option key={option.value} value={option.value}>{option.label}{option.value && typeof counts[option.value] === 'number' ? ` (${counts[option.value]})` : ''}</option>)}
      </select></label>
      <div className="role-action-row"><button className="secondary-button" type="button" disabled={query.isFetching} onClick={() => void query.refetch()}>{query.isFetching ? 'Refreshing…' : 'Refresh'}</button></div>
    </div>
    {query.isPending && <p role="status" className="status">Loading mail delivery failures…</p>}
    {query.isError && <p role="alert" className="status error">Mail delivery failures could not be loaded. {query.error instanceof ApiError && query.error.status === 403 ? 'This workspace cannot view them.' : ''}<button type="button" onClick={() => void query.refetch()}>Retry</button></p>}
    {!query.isPending && !query.isError && items.length === 0 && <p className="dashboard-empty">No failed mail deliveries{typeFilter ? ' of this type' : ''}. Total failures: {total}.</p>}
    {items.length > 0 && <div className="employee-table-wrap"><table>
      <thead><tr><th>Type</th><th>Recipient</th><th>Event</th><th>Status</th><th>Error</th><th>Attempts</th><th>When</th><th>Action</th></tr></thead>
      <tbody>{items.map((item, index) => {
        const action = mailFailureRetryAction(item);
        const recipient = item.recipient_email
          ?? (item.recipient_user_id != null ? `User #${item.recipient_user_id}` : item.employee_id != null ? `Employee #${item.employee_id}` : '—');
        return <tr key={`${item.type ?? 'mail'}-${String(item.id ?? index)}`}>
          <td>{formatEnumText(String(item.type ?? 'mail'))}</td>
          <td>{recipient}</td>
          <td>{item.event_key ?? item.category ?? '—'}</td>
          <td>{formatEnumText(String(item.delivery_status ?? 'failed'))}</td>
          <td>{item.last_error_code ?? '—'}</td>
          <td>{typeof item.attempt_count === 'number' ? item.attempt_count : '—'}</td>
          <td>{item.occurred_at_utc ? formatTimestamp(item.occurred_at_utc) : '—'}</td>
          <td>{action
            ? <button className="secondary-button" type="button" disabled={retry.isPending} onClick={() => { setNotice(''); setActivationCode(''); retry.mutate(action); }}>{retry.isPending ? 'Working…' : action.label}</button>
            : <span className="status">{item.retry?.note ?? 'No Admin retry for this mail type.'}</span>}</td>
        </tr>;
      })}</tbody>
    </table></div>}
    {notice && <p role={retry.isError ? 'alert' : 'status'} className={retry.isError ? 'status error' : 'status'}>{notice}</p>}
    {activationCode && <InvitationActivationCode code={activationCode} />}
  </section>;
}

type SetupEmployee = { id: number; name: string };

function OfficeGeofenceManager({ initialSetupEmployee, onSetupComplete }: {
  initialSetupEmployee?: SetupEmployee;
  onSetupComplete?: () => void;
} = {}) {
  const client = useQueryClient();
  const initialSetup = Boolean(initialSetupEmployee);
  const [officeSearch, setOfficeSearch] = useState('');
  const query = useQuery({ queryKey: ['admin-office-geofences', officeSearch], queryFn: () => api<PagePayload>(`${officeGeofenceApi.offices}&q=${encodeURIComponent(officeSearch.trim())}`) });
  const offices = rows(query.data?.data);
  const [selectedId, setSelectedId] = useState('');
  const [fields, setFields] = useState({ latitude: '', longitude: '', geofence_radius_meters: '', status: 'active' });
  const [proof, setProof] = useState({ current_password: '', mfa_code: '', change_reason: '' });
  const [newOffice, setNewOffice] = useState(() => initialSetup ? {
    code: 'EEV-NOIDA-001', name: 'Employment Express Verband LLP', address_line_1: 'C56A/25, C Block, Phase 2, Industrial Area',
    city: 'Noida', state: 'Uttar Pradesh', postal_code: '201309', country_code: 'IN', latitude: '', longitude: '',
    geofence_radius_meters: '100', current_password: '', mfa_code: '', change_reason: '',
  } : { code: '', name: '', address_line_1: '', city: '', state: '', postal_code: '', country_code: '', latitude: '', longitude: '', geofence_radius_meters: '', current_password: '', mfa_code: '', change_reason: '' });
  const [employeeId, setEmployeeId] = useState(initialSetupEmployee ? String(initialSetupEmployee.id) : '');
  const [assignmentOfficeId, setAssignmentOfficeId] = useState('');
  const [effectiveFrom, setEffectiveFrom] = useState(() => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16));
  const [assignmentLocation, setAssignmentLocation] = useState<{ latitude: number; longitude: number; accuracy_meters: number; captured_at: string } | null>(null);
  const [capturingLocation, setCapturingLocation] = useState(false);
  const [notice, setNotice] = useState('');
  const selected = offices.find((office) => String(office.id) === selectedId);
  const coordinateCount = [fields.latitude, fields.longitude, fields.geofence_radius_meters].filter((value) => value.trim() !== '').length;
  const valuesValid = coordinateCount === 0 || coordinateCount === 3;
  const employeeQuery = useQuery({ queryKey: ['shared', 'employees-active'], queryFn: () => api<PagePayload>(officeGeofenceApi.employees), enabled: !initialSetup });
  const employees = initialSetupEmployee ? [initialSetupEmployee as unknown as Row] : rows(employeeQuery.data?.data);
  const assignmentsQuery = useQuery({ queryKey: ['admin-office-assignments', employeeId], queryFn: () => api<PagePayload>(officeGeofenceApi.assignments(employeeId)), enabled: Boolean(employeeId) });
  const assignmentRows = rows(assignmentsQuery.data?.data);
  const selectedAssignmentOfficeId = assignmentOfficeId || (initialSetup ? String(offices.find((office) => office.status === 'active' && office.latitude != null && office.longitude != null && office.geofence_radius_meters != null)?.id ?? '') : '');
  const assignmentOffice = offices.find((office) => String(office.id) === selectedAssignmentOfficeId);
  const assignmentDistance = assignmentLocation && assignmentOffice?.latitude != null && assignmentOffice.longitude != null
    ? distanceMeters(assignmentLocation.latitude, assignmentLocation.longitude, Number(assignmentOffice.latitude), Number(assignmentOffice.longitude))
    : null;
  const refreshOffices = () => { void client.invalidateQueries({ queryKey: ['admin-office-geofences'] }); void client.invalidateQueries({ queryKey: ['role-panels'] }); };
  const captureCurrentLocation = (target: 'new' | 'selected' | 'assignment') => {
    if (!navigator.geolocation) { setNotice('This browser does not provide office geolocation. Enter coordinates manually.'); return; }
    if (target === 'assignment') setAssignmentLocation(null);
    setCapturingLocation(true);
    navigator.geolocation.getCurrentPosition((position) => {
      if (target === 'assignment' && position.coords.accuracy > 1000) {
        setAssignmentLocation(null);
        setCapturingLocation(false);
        setNotice(`This reading is accurate only to ±${Math.round(position.coords.accuracy)} m. Setup needs 1000 m accuracy or better. Enable Windows Location services or retry from a GPS-capable device; no assignment was submitted.`);
        return;
      }
      const coordinates = { latitude: position.coords.latitude.toFixed(7), longitude: position.coords.longitude.toFixed(7) };
      setAssignmentLocation({ latitude: position.coords.latitude, longitude: position.coords.longitude,
        accuracy_meters: position.coords.accuracy, captured_at: new Date(position.timestamp).toISOString() });
      if (target === 'new') setNewOffice((current) => ({ ...current, ...coordinates }));
      else if (target === 'selected') setFields((current) => ({ ...current, ...coordinates }));
      setCapturingLocation(false); setNotice(target === 'assignment'
        ? 'Fresh browser location captured. Save the assignment promptly so the server can verify the 100 m office boundary.'
        : 'Current browser coordinates captured. Verify the office pin before saving.');
    }, (error) => {
      setCapturingLocation(false);
      if (target === 'assignment') setAssignmentLocation(null);
      setNotice(error.code === error.PERMISSION_DENIED
        ? 'Location permission was denied. Allow location for this site in browser settings, then retry.'
        : error.code === error.POSITION_UNAVAILABLE
          ? 'The browser could not determine your location. Enable Windows Location services and retry.'
          : error.code === error.TIMEOUT
            ? 'Location request timed out after 15 seconds. Keep location services enabled and retry.'
            : 'Office coordinates could not be captured. Check browser location settings and retry.');
    }, { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
  };
  const create = useMutation({
    mutationFn: () => api<PagePayload>(officeGeofenceApi.create, { method: 'POST', body: JSON.stringify({
      code: newOffice.code.trim(), name: newOffice.name.trim(), address_line_1: newOffice.address_line_1.trim() || null,
      city: newOffice.city.trim() || null, state: newOffice.state.trim() || null, postal_code: newOffice.postal_code.trim() || null,
      country_code: newOffice.country_code.trim().toUpperCase(), status: 'active',
      latitude: newOffice.latitude.trim() === '' ? null : Number(newOffice.latitude),
      longitude: newOffice.longitude.trim() === '' ? null : Number(newOffice.longitude),
      geofence_radius_meters: newOffice.geofence_radius_meters.trim() === '' ? null : Number(newOffice.geofence_radius_meters),
      current_password: newOffice.current_password, mfa_code: newOffice.mfa_code || undefined,
      change_reason: newOffice.change_reason.trim(),
    }) }),
    onSuccess: (response) => {
      const office = response.data && typeof response.data === 'object' ? response.data as Row : null;
      if (!initialSetup) setNewOffice({ code: '', name: '', address_line_1: '', city: '', state: '', postal_code: '', country_code: '', latitude: '', longitude: '', geofence_radius_meters: '', current_password: '', mfa_code: '', change_reason: '' });
      else setNewOffice((current) => ({ ...current, current_password: '', mfa_code: '', change_reason: '' }));
      if (office?.id !== undefined) {
        selectOffice(office);
        setOfficeSearch(String(office.code ?? ''));
        if (initialSetup) setAssignmentOfficeId(String(office.id));
      }
      setNotice('Office created. Geofence settings and change reason were verified and audited by the server.'); refreshOffices();
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Office could not be created.'),
  });
  const save = useMutation({
    mutationFn: () => {
      if (!selected || !valuesValid) throw new Error('Choose an office and provide all three geofence values, or leave all three blank.');
      const numberOrNull = (value: string) => value.trim() === '' ? null : Number(value);
      return api(officeGeofenceApi.update(selectedId), { method: 'PATCH', body: JSON.stringify({
        latitude: numberOrNull(fields.latitude), longitude: numberOrNull(fields.longitude),
        geofence_radius_meters: numberOrNull(fields.geofence_radius_meters), status: fields.status,
        current_password: proof.current_password, mfa_code: proof.mfa_code || undefined,
        change_reason: proof.change_reason,
      }) });
    },
    onSuccess: () => {
      setProof({ current_password: '', mfa_code: '', change_reason: '' });
      setNotice('Office geofence change saved. The server recorded the reason and audit event.');
      refreshOffices();
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Geofence change was not saved.'),
  });
  function selectOffice(office: Row) {
    setSelectedId(String(office.id));
    setFields({ latitude: office.latitude == null ? '' : String(office.latitude), longitude: office.longitude == null ? '' : String(office.longitude), geofence_radius_meters: office.geofence_radius_meters == null ? '' : String(office.geofence_radius_meters), status: String(office.status ?? 'inactive') });
    setProof({ current_password: '', mfa_code: '', change_reason: '' });
    setNotice('');
  }
  const assignOffice = useMutation({
    mutationFn: () => {
      if (!employeeId || !selectedAssignmentOfficeId || !effectiveFrom) throw new Error('Choose an employee, office and effective start.');
      if (initialSetup && assignmentLocation === null) throw new Error('Capture a fresh current location before completing setup.');
      return api<{ setup_complete?: boolean }>(officeGeofenceApi.assign(employeeId), { method: 'POST', body: JSON.stringify({
        office_id: Number(selectedAssignmentOfficeId),
        ...(!initialSetup ? { effective_from_utc: new Date(effectiveFrom).toISOString().replace(/\.\d{3}Z$/, '+00:00') } : {}),
        ...(initialSetup ? { location: assignmentLocation } : {}),
      }) });
    },
    onSuccess: (response) => {
      setNotice(initialSetup ? 'Office geofence and effective assignment verified. Opening the Admin workspace…' : 'Effective-dated office assignment saved. Employee location checks resolve the server-side assignment.');
      void client.invalidateQueries({ queryKey: ['admin-office-assignments', employeeId] }); void client.invalidateQueries({ queryKey: ['role-panels'] });
      if (initialSetup && response.setup_complete) onSetupComplete?.();
    },
    onError: (error) => {
      if (initialSetup && assignmentLocation && assignmentOffice && assignmentDistance !== null
        && error instanceof ApiError && error.message.includes('cannot be verified inside')) {
        const radius = Number(assignmentOffice.geofence_radius_meters);
        setNotice(`Location check failed: the measured point is about ${Math.round(assignmentDistance)} m from this office pin, outside its ${radius} m boundary. Verify the saved office coordinates or retry while at the office. The server rejected the assignment.`);
        return;
      }
      setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Office assignment was not saved.');
    },
  });
  const cancelAssignment = useMutation({
    mutationFn: (assignmentId: string) => api(officeGeofenceApi.cancelAssignment(employeeId, assignmentId), { method: 'POST', body: JSON.stringify({}) }),
    onSuccess: () => { setNotice('Future office assignment cancelled. Historical assignment records were retained.'); void client.invalidateQueries({ queryKey: ['admin-office-assignments', employeeId] }); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Assignment could not be cancelled.'),
  });
  const preview = (latitude: string, longitude: string, radius: string) => {
    const valid = latitude.trim() !== '' && longitude.trim() !== '' && radius.trim() !== ''
      && Number.isFinite(Number(latitude)) && Number(latitude) >= -90 && Number(latitude) <= 90
      && Number.isFinite(Number(longitude)) && Number(longitude) >= -180 && Number(longitude) <= 180
      && Number.isInteger(Number(radius)) && Number(radius) >= 1 && Number(radius) <= 5000;
    return <div className="geofence-preview role-form-full" aria-label="Geofence preview">
      {valid ? <><svg viewBox="0 0 120 120" role="img" aria-label={`Circular geofence preview with ${radius} meter radius`}><circle cx="60" cy="60" r="48" className="geofence-preview-radius" /><circle cx="60" cy="60" r="5" className="geofence-preview-pin" /><path d="M60 12v12M60 96v12M12 60h12M96 60h12" className="geofence-preview-axis" /></svg>
        <p><strong>{radius} m radius</strong><br />{Number(latitude).toFixed(6)}, {Number(longitude).toFixed(6)}</p></>
        : <p>Enter valid coordinates and a radius to preview the configured circular boundary.</p>}
      <small>Schematic radius preview; login distance is verified automatically.</small>
    </div>;
  };
  return <section className="glass-card employee-data-card">
    <h2>{initialSetup ? 'Secure organization setup' : 'Admin-only office geofencing'}</h2>
    {initialSetup && <p>This restricted setup session can only create the first office and assign it to your own Admin account. Capture your live office location in this browser; all other workspace APIs remain locked until the server verifies that assignment.</p>}
    {initialSetup && <p className="setup-step-hint"><strong>Step 1:</strong> Capture this office’s coordinates, create the 100 m geofence, then verify your own office assignment below. The Admin dashboard opens after the server accepts both steps.</p>}
    <p>Coordinates, radius and office status require a fresh password, MFA when enabled, and an audited reason. The API rechecks Admin workspace and permission on every save.</p>
    {query.isPending && <p role="status" className="status">Loading authorized office records…</p>}
    {query.isError && <p role="alert" className="status error">Office settings are unavailable in this workspace.</p>}
    {query.isError && <button className="secondary-button" onClick={() => void query.refetch()}>Retry</button>}
    <details className="role-lifecycle-row" open={offices.length === 0}>
      <summary>Create an office location</summary>
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); create.mutate(); }}>
        <label>Office code<input required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value={newOffice.code} onChange={(event) => setNewOffice({ ...newOffice, code: event.target.value })} /></label>
        <label>Office name<input required maxLength={120} value={newOffice.name} onChange={(event) => setNewOffice({ ...newOffice, name: event.target.value })} /></label>
        <label className="role-form-full">Address<input maxLength={255} value={newOffice.address_line_1} onChange={(event) => setNewOffice({ ...newOffice, address_line_1: event.target.value })} /></label>
        <label>City<input maxLength={120} value={newOffice.city} onChange={(event) => setNewOffice({ ...newOffice, city: event.target.value })} /></label>
        <label>State<input maxLength={120} value={newOffice.state} onChange={(event) => setNewOffice({ ...newOffice, state: event.target.value })} /></label>
        <label>Postal code<input maxLength={20} value={newOffice.postal_code} onChange={(event) => setNewOffice({ ...newOffice, postal_code: event.target.value })} /></label>
        <label>Country code<input required minLength={2} maxLength={2} pattern="[A-Za-z]{2}" value={newOffice.country_code} onChange={(event) => setNewOffice({ ...newOffice, country_code: event.target.value.toUpperCase() })} /></label>
        {initialSetup && <p className="setup-step-hint role-form-full">Click <strong>Capture current office coordinates</strong> while you are at the office. It fills latitude and longitude; keep the radius at 100 m unless your company requires a different boundary.</p>}
        <button type="button" className="secondary-button" disabled={capturingLocation} onClick={() => captureCurrentLocation('new')}>{capturingLocation ? 'Capturing location…' : 'Capture current office coordinates'}</button>
        <label>Latitude<input type="number" inputMode="decimal" step="any" min="-90" max="90" value={newOffice.latitude} onChange={(event) => setNewOffice({ ...newOffice, latitude: event.target.value })} /></label>
        <label>Longitude<input type="number" inputMode="decimal" step="any" min="-180" max="180" value={newOffice.longitude} onChange={(event) => setNewOffice({ ...newOffice, longitude: event.target.value })} /></label>
        <label>Permitted radius (meters)<input type="number" min="1" max="5000" step="1" value={newOffice.geofence_radius_meters} onChange={(event) => setNewOffice({ ...newOffice, geofence_radius_meters: event.target.value })} /></label>
        {preview(newOffice.latitude, newOffice.longitude, newOffice.geofence_radius_meters)}
        <label>{initialSetup ? 'Confirm your current Admin password' : 'Current password'}<input type="password" autoComplete="current-password" required value={newOffice.current_password} onChange={(event) => setNewOffice({ ...newOffice, current_password: event.target.value })} /></label>
        <label>MFA code, if enabled<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={newOffice.mfa_code} onChange={(event) => setNewOffice({ ...newOffice, mfa_code: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></label>
        <label className="role-form-full">{initialSetup ? 'Reason for setup (at least 10 characters)' : 'Reason for change'}<textarea required minLength={10} maxLength={500} value={newOffice.change_reason} onChange={(event) => setNewOffice({ ...newOffice, change_reason: event.target.value })} /></label>
        {initialSetup && <p className="setup-step-hint role-form-full">For example: <strong>Initial office geofence setup</strong>. Enter the reason above; the server saves it in audit history.</p>}
        {initialSetup && <p className="status role-form-full">Business timezone: Asia/Kolkata.</p>}
        <button type="submit" className="primary-button" disabled={create.isPending || (initialSetup && ([newOffice.latitude, newOffice.longitude, newOffice.geofence_radius_meters].some((value) => !value.trim()))) }>{create.isPending ? 'Creating…' : 'Create office and protected geofence'}</button>
      </form>
    </details>
    {!initialSetup && <label className="employee-filter">Search office code or name<input type="search" maxLength={100} value={officeSearch} onChange={(event) => setOfficeSearch(event.target.value)} /></label>}
    {!initialSetup && offices.length > 0 && <div className="employee-actions" aria-label="Office records">{offices.map((office) => <button type="button" className="secondary-button" key={String(office.id)} aria-pressed={selectedId === String(office.id)} onClick={() => selectOffice(office)}>{String(office.name ?? office.code ?? `Office ${office.id}`)}</button>)}</div>}
    {!initialSetup && selected && <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); save.mutate(); }}>
      <h3>Configure {String(selected.name ?? selected.code ?? 'office')}</h3>
      <p className="status role-form-full">To clear a geofence, keep latitude, longitude and radius all empty. To configure one, enter all three values.</p>
      <label>Latitude<input type="number" inputMode="decimal" step="any" min="-90" max="90" value={fields.latitude} onChange={(event) => setFields({ ...fields, latitude: event.target.value })} /></label>
      <label>Longitude<input type="number" inputMode="decimal" step="any" min="-180" max="180" value={fields.longitude} onChange={(event) => setFields({ ...fields, longitude: event.target.value })} /></label>
      <label>Permitted radius (meters)<input type="number" min="1" max="5000" step="1" value={fields.geofence_radius_meters} onChange={(event) => setFields({ ...fields, geofence_radius_meters: event.target.value })} /></label>
      <button type="button" className="secondary-button" disabled={capturingLocation} onClick={() => captureCurrentLocation('selected')}>{capturingLocation ? 'Capturing location…' : 'Capture current office coordinates'}</button>
      {preview(fields.latitude, fields.longitude, fields.geofence_radius_meters)}
      <label>Office status<select value={fields.status} onChange={(event) => setFields({ ...fields, status: event.target.value })}><option value="active">Active</option><option value="inactive">Inactive</option></select></label>
      <label>Current password<input type="password" autoComplete="current-password" value={proof.current_password} onChange={(event) => setProof({ ...proof, current_password: event.target.value })} required /></label>
      <label>MFA code, if enabled<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={proof.mfa_code} onChange={(event) => setProof({ ...proof, mfa_code: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></label>
      <label className="role-form-full">Reason for change<input minLength={10} maxLength={500} value={proof.change_reason} onChange={(event) => setProof({ ...proof, change_reason: event.target.value })} required /></label>
      <button type="submit" className="primary-button" disabled={save.isPending || !valuesValid || proof.change_reason.trim().length < 10}>{save.isPending ? 'Saving…' : 'Save protected geofence settings'}</button>
    </form>}
    <section className="role-lifecycle-row"><h3>Effective-dated employee office assignments</h3>
      <p>{initialSetup ? 'Only your own Admin employee identity is available in this setup flow.' : 'Only active offices with a saved geofence can be assigned. Future assignments take effect at their server-validated UTC start time.'}</p>
      {!initialSetup && employeeQuery.isPending && <p role="status" className="status">Loading employees within Admin scope…</p>}
      {!initialSetup && employeeQuery.isError && <p role="alert" className="status error">Employee directory could not be loaded.</p>}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); assignOffice.mutate(); }}>
        {initialSetup ? <p className="status"><strong>Employee:</strong> {initialSetupEmployee?.name} (your account)</p> : <label>Employee<select required value={employeeId} onChange={(event) => { setEmployeeId(event.target.value); setEffectiveFrom(''); }}><option value="">Select employee</option>{employees.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)} · {String(employee.employee_number ?? '')}</option>)}</select></label>}
        <label>Office<select required value={selectedAssignmentOfficeId} onChange={(event) => setAssignmentOfficeId(event.target.value)}><option value="">Select configured office</option>{offices.filter((office) => office.status === 'active' && office.latitude != null && office.longitude != null && office.geofence_radius_meters != null).map((office) => <option key={String(office.id)} value={String(office.id)}>{String(office.name ?? office.code ?? office.id)}</option>)}</select></label>
        {initialSetup ? <p className="setup-step-hint"><strong>Step 2:</strong> After creating the office, select it here, click <strong>Use Current Location to verify office assignment</strong>, then click <strong>Assign office</strong>. Choose Allow if the browser asks for your location.</p> : <label>Effective from (your local time)<input required type="datetime-local" value={effectiveFrom} onChange={(event) => setEffectiveFrom(event.target.value)} /></label>}
        {initialSetup && <button type="button" className="secondary-button" disabled={capturingLocation} onClick={() => captureCurrentLocation('assignment')}>{capturingLocation ? 'Verifying…' : 'Use Current Location to verify office assignment'}</button>}
        {initialSetup && assignmentLocation && <p role="status" className="status role-form-full">Fresh browser location captured (accuracy ±{Math.round(assignmentLocation.accuracy_meters)} m){assignmentDistance !== null ? `; about ${Math.round(assignmentDistance)} m from the saved office pin.` : '.'} Save the assignment promptly.</p>}
        <button type="submit" className="primary-button" disabled={assignOffice.isPending || !employeeId || !selectedAssignmentOfficeId || !effectiveFrom || (initialSetup && !assignmentLocation)}>{assignOffice.isPending ? 'Saving…' : 'Assign office'}</button>
      </form>
      {employeeId && <>{assignmentsQuery.isPending && <p role="status" className="status">Loading assignment history…</p>}{assignmentsQuery.isError && <p role="alert" className="status error">Office assignment history is unavailable.</p>}
        {assignmentRows.map((assignment) => <div className="role-lifecycle-row" key={String(assignment.id)}><p className="status">{String(offices.find((office) => String(office.id) === String(assignment.office_id))?.name ?? `Office ${assignment.office_id}`)} · {formatEnumText(String(assignment.status ?? 'active'))} · From {typeof assignment.effective_from_utc === 'string' ? formatTimestamp(assignment.effective_from_utc) : '—'} · To {typeof assignment.effective_to_utc === 'string' ? formatTimestamp(assignment.effective_to_utc) : 'Open'}</p>
          {assignment.status === 'scheduled' && <button type="button" className="secondary-button" disabled={cancelAssignment.isPending} onClick={() => cancelAssignment.mutate(String(assignment.id))}>Cancel future assignment</button>}</div>)}
      </>}
    </section>
    {!initialSetup && !query.isPending && !query.isError && offices.length === 0 && <p className="dashboard-empty">No office records are available.</p>}
    {notice && <p role={save.isError || create.isError || assignOffice.isError || cancelAssignment.isError ? 'alert' : 'status'}
      className={save.isError || create.isError || assignOffice.isError || cancelAssignment.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

export function InitialOrganizationSetup({ employee, onSetupComplete }: {
  employee: SetupEmployee;
  onSetupComplete: () => void;
}) {
  return <div className="auth-app organization-setup-app"><main className="organization-setup-shell">
    <header className="organization-setup-header"><span className="brand-mark brand-logo" aria-hidden="true"><EevLogo /></span><div><p className="hero-kicker">Secure first-time setup</p><h1>Welcome, {employee.name}</h1><p>Configure the company office boundary to unlock your Admin workspace.</p></div></header>
    <OfficeGeofenceManager initialSetupEmployee={employee} onSetupComplete={onSetupComplete} />
  </main></div>;
}

function TeamLeadershipManager() {
  const client = useQueryClient();
  const teamsQuery = useQuery({ queryKey: ['shared', 'teams-active'], queryFn: () => api<PagePayload>(teamLeadershipApi.teams) });
  const teams = rows(teamsQuery.data?.data);
  const [teamId, setTeamId] = useState('');
  const [employeeId, setEmployeeId] = useState('');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [effectiveTo, setEffectiveTo] = useState('');
  const [notice, setNotice] = useState('');
  const membersQuery = useQuery({ queryKey: ['admin-leadership-members', teamId], queryFn: () => api<PagePayload>(teamLeadershipApi.members(teamId)), enabled: Boolean(teamId) });
  const currentQuery = useQuery({ queryKey: ['admin-team-leader', teamId], queryFn: () => api<PagePayload>(teamLeadershipApi.current(teamId)), enabled: Boolean(teamId) });
  const historyQuery = useQuery({ queryKey: ['admin-team-leadership-history', teamId], queryFn: () => api<PagePayload>(teamLeadershipApi.history(teamId)), enabled: Boolean(teamId) });
  const currentValue = currentQuery.data?.data;
  const current = currentValue && typeof currentValue === 'object' ? currentValue as Row : null;
  const members = rows(membersQuery.data?.data);
  const history = rows(historyQuery.data?.data);
  const invalidate = () => {
    void client.invalidateQueries({ queryKey: ['admin-team-leader', teamId] });
    void client.invalidateQueries({ queryKey: ['admin-team-leadership-history', teamId] });
    void client.invalidateQueries({ queryKey: ['admin-leadership-members', teamId] });
    void client.invalidateQueries({ queryKey: ['role-panels'] });
  };
  const assign = useMutation({
    mutationFn: () => {
      if (!teamId || !employeeId) throw new Error('Select an active team member.');
      if (effectiveFrom && effectiveTo && new Date(effectiveTo) <= new Date(effectiveFrom)) throw new Error('Effective end must be later than effective start.');
      const payload: Row = { employee_id: Number(employeeId) };
      if (effectiveFrom) payload.effective_from = new Date(effectiveFrom).toISOString();
      if (effectiveTo) payload.effective_to = new Date(effectiveTo).toISOString();
      return api(teamLeadershipApi.assign(teamId), { method: 'POST', body: JSON.stringify(payload) });
    },
    onSuccess: () => { setNotice('Leadership assignment recorded. The server validated eligibility and effective dates.'); setEmployeeId(''); invalidate(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Leadership assignment was not saved.'),
  });
  const remove = useMutation({
    mutationFn: (assignmentId: string) => api(teamLeadershipApi.remove(teamId, assignmentId), { method: 'POST', body: JSON.stringify({}) }),
    onSuccess: () => { setNotice('Leadership ended by the server; historical assignment remains available.'); invalidate(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Leadership assignment was not removed.'),
  });
  return <section className="glass-card employee-data-card">
    <h2>Team leadership assignments</h2>
    <p>Choose an active team. Only current team members are offered; the server remains authoritative for permissions, eligibility and overlapping effective periods.</p>
    <div className="role-form role-form-grid">
      <label>Active team<select value={teamId} onChange={(event) => { setTeamId(event.target.value); setEmployeeId(''); setNotice(''); }}><option value="">Select team</option>{teams.map((team) => <option key={String(team.id)} value={String(team.id)}>{String(team.name ?? team.code ?? team.id)}</option>)}</select></label>
      {teamId && <>
        <label>Eligible active team member<select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}><option value="">Select employee</option>{members.map((member) => <option key={String(member.employee_id)} value={String(member.employee_id)}>{String(member.employee_name ?? `Employee #${String(member.employee_id)}`)}{member.employee_number ? ` · ${String(member.employee_number)}` : ''}</option>)}</select></label>
        <label>Effective from (optional; browser local time)<input type="datetime-local" value={effectiveFrom} onChange={(event) => setEffectiveFrom(event.target.value)} /></label>
        <label>Effective to (optional; browser local time)<input type="datetime-local" min={effectiveFrom || undefined} value={effectiveTo} onChange={(event) => setEffectiveTo(event.target.value)} /></label>
        <button className="secondary-button" type="button" disabled={!employeeId || assign.isPending} onClick={() => assign.mutate()}>{assign.isPending ? 'Saving…' : 'Assign team leader'}</button>
      </>}
    </div>
    {teamsQuery.isPending && <p role="status" className="status">Loading teams…</p>}
    {teamsQuery.isError && <p role="alert" className="status error">Team list unavailable.</p>}
    {teamId && membersQuery.isPending && <p role="status" className="status">Loading active team members…</p>}
    {teamId && membersQuery.isError && <p role="alert" className="status error">Team members are unavailable for this workspace.</p>}
    {teamId && !membersQuery.isPending && !membersQuery.isError && members.length === 0 && <p className="dashboard-empty">No active team members are available.</p>}
    {teamId && currentQuery.isPending && <p role="status" className="status">Loading current team leader…</p>}
    {teamId && currentQuery.isError && <p role="alert" className="status error">Current leadership cannot be viewed in this scope.</p>}
    {current && <div className="role-lifecycle-row"><p className="status">Current leader: {String(current.employee_name ?? `Employee #${String(current.employee_id)}`)}{current.employee_number ? ` (${String(current.employee_number)})` : ''} · effective {formatTimestamp(String(current.effective_from))} – {current.effective_to ? formatTimestamp(String(current.effective_to)) : 'open'}</p><button className="text-button" type="button" disabled={remove.isPending} onClick={() => remove.mutate(String(current.id))}>End assignment</button></div>}
    {teamId && historyQuery.isError && <p role="alert" className="status error">Leadership history unavailable.</p>}
    {history.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Employee</th><th>Status</th><th>Effective period</th><th>Ended</th></tr></thead><tbody>{history.map((entry) => <tr key={String(entry.id)}><td>{String(entry.employee_name ?? `#${String(entry.employee_id)}`)}{entry.employee_number ? ` · ${String(entry.employee_number)}` : ''}</td><td><span className={`role-field role-status-badge status-${String(entry.status ?? '').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(entry.status ?? '—'))}</span></td><td>{formatTimestamp(String(entry.effective_from))} – {entry.effective_to ? formatTimestamp(String(entry.effective_to)) : 'open'}</td><td>{entry.termination_reason || entry.cancellation_reason ? formatEnumText(String(entry.termination_reason ?? entry.cancellation_reason)) : '—'}</td></tr>)}</tbody></table></div>}
    {notice && <p role={assign.isError || remove.isError ? 'alert' : 'status'} className={assign.isError || remove.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

function TeamMembershipManager() {
  const client = useQueryClient();
  const teamsQuery = useQuery({ queryKey: ['shared', 'teams-active'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?status=active&per_page=100') });
  const employeesQuery = useQuery({ queryKey: ['shared', 'employees-active'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?status=active&per_page=100') });
  const [teamId, setTeamId] = useState('');
  const [employeeId, setEmployeeId] = useState('');
  const [membershipType, setMembershipType] = useState<'primary' | 'secondary'>('primary');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [effectiveTo, setEffectiveTo] = useState('');
  const [notice, setNotice] = useState('');
  const teams = rows(teamsQuery.data?.data);
  const employees = rows(employeesQuery.data?.data);
  const historyQuery = useQuery({ queryKey: ['admin-team-history', employeeId], queryFn: () => api<PagePayload>(teamMembershipApi.history(employeeId)), enabled: Boolean(employeeId) });
  const history = rows(historyQuery.data?.data);
  const assign = useMutation({
    mutationFn: () => {
      if (!teamId || !employeeId || !effectiveFrom) throw new Error('Choose an active employee, team and effective start.');
      if (effectiveTo && new Date(effectiveTo) <= new Date(effectiveFrom)) throw new Error('Effective end must be later than effective start.');
      return api(teamMembershipApi.assign(teamId), { method: 'POST', body: JSON.stringify({
        employee_id: Number(employeeId), membership_type: membershipType,
        effective_from: new Date(effectiveFrom).toISOString(), effective_to: effectiveTo ? new Date(effectiveTo).toISOString() : null,
      }) });
    },
    onSuccess: () => {
      setNotice(membershipType === 'primary' ? 'Primary team assignment saved. Any replaced primary membership remains in history.' : 'Secondary team assignment saved.');
      void client.invalidateQueries({ queryKey: ['admin-team-history', employeeId] });
      void client.invalidateQueries({ queryKey: ['admin-leadership-members', teamId] });
      void client.invalidateQueries({ queryKey: ['role-panels'] });
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Team assignment was not saved.'),
  });
  return <section className="glass-card employee-data-card">
    <h2>Effective-dated team membership</h2>
    <p>Primary changes are handled transactionally by the server; department compatibility, overlap rules and team-leader reconciliation remain server-enforced.</p>
    <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); assign.mutate(); }}>
      <label>Active employee<select required value={employeeId} onChange={(event) => { setEmployeeId(event.target.value); setNotice(''); }}><option value="">Select employee</option>{employees.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.full_name ?? employee.name ?? employee.employee_number ?? employee.id)} · #{String(employee.employee_number ?? employee.id)}</option>)}</select></label>
      <label>Active team<select required value={teamId} onChange={(event) => setTeamId(event.target.value)}><option value="">Select team</option>{teams.map((team) => <option key={String(team.id)} value={String(team.id)}>{String(team.name ?? team.code ?? team.id)}</option>)}</select></label>
      <label>Membership type<select value={membershipType} onChange={(event) => setMembershipType(event.target.value as 'primary' | 'secondary')}><option value="primary">Primary (replaces prior primary at effective date)</option><option value="secondary">Secondary</option></select></label>
      <label>Effective from (browser local time)<input type="datetime-local" value={effectiveFrom} onChange={(event) => setEffectiveFrom(event.target.value)} required /></label>
      <label>Effective to (optional)<input type="datetime-local" min={effectiveFrom || undefined} value={effectiveTo} onChange={(event) => setEffectiveTo(event.target.value)} /></label>
      <button className="secondary-button" type="submit" disabled={assign.isPending || !teamId || !employeeId || !effectiveFrom}>{assign.isPending ? 'Saving…' : 'Save team membership'}</button>
    </form>
    {teamsQuery.isError && <p role="alert" className="status error">Team catalog is unavailable.</p>}
    {employeesQuery.isError && <p role="alert" className="status error">Employee directory is unavailable in this workspace.</p>}
    {employeeId && historyQuery.isPending && <p role="status" className="status">Loading employee team history…</p>}
    {employeeId && historyQuery.isError && <p role="alert" className="status error">Team history is unavailable.</p>}
    {history.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Team</th><th>Type</th><th>Status</th><th>Effective period</th></tr></thead><tbody>{history.map((entry) => <tr key={String(entry.id)}><td>{String(entry.team_name ?? teams.find((t) => String(t.id) === String(entry.team_id))?.name ?? `Team #${String(entry.team_id)}`)}</td><td>{formatEnumText(String(entry.membership_type ?? '—'))}</td><td><span className={`role-field role-status-badge status-${String(entry.status ?? '').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(entry.status ?? '—'))}</span></td><td>{formatTimestamp(String(entry.effective_from))} – {entry.effective_to ? formatTimestamp(String(entry.effective_to)) : 'open'}</td></tr>)}</tbody></table></div>}
    {notice && <p role={assign.isError ? 'alert' : 'status'} className={assign.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

function CommonShiftPanel() {
  const officeHoursQuery = useQuery({ queryKey: ['office-hours'], queryFn: () => api<{ data?: { configured?: boolean; start?: string; end?: string; timezone?: string } }>(shiftScheduleApi.officeHours) });
  const schedulesQuery = useQuery({ queryKey: ['admin-work-schedules'], queryFn: () => api<PagePayload>(shiftScheduleApi.schedules) });
  const officeHours = officeHoursQuery.data?.data;
  const start = officeHours?.start ?? '09:00';
  const end = officeHours?.end ?? '18:00';
  const timezone = officeHours?.timezone ?? 'Asia/Kolkata';
  const commonSchedule = rows(schedulesQuery.data?.data).find((item) => item.is_default === true && item.status === 'published');
  const weekPlan = commonSchedule && Array.isArray(commonSchedule.days)
    ? commonSchedule.days.map((entry) => {
      const weekday = entry && typeof entry === 'object' ? entry as Row : {};
      return `${String(weekday.weekday_name ?? weekday.day_of_week)}: ${weekday.is_weekly_off ? 'Weekly off' : `${start}–${end}`}`;
    }).join(' · ')
    : 'Sunday: Weekly off · Monday–Saturday: ' + start + '–' + end;
  return <div className="employee-module">
    <section className="glass-card employee-data-card"><h2>Common shift</h2>
      <p className="status">
        Every employee has one common shift, and it equals the office hours: <strong>{start}–{end} {timezone}</strong>
        {officeHours?.configured === false ? ' (default — Admin has not changed office hours yet)' : ''}.
        Nobody assigns shifts — Admin, Manager and Team Leader have no assignment step, and new employees are on the common shift automatically.
      </p>
      <p className="status">Week plan: {schedulesQuery.isPending ? 'Loading…' : weekPlan}</p>
      <p className="status">
        To change the common shift, Admin updates the office hours in Settings; the new timings apply to everyone for future days.
        Historical attendance keeps the timings it was recorded with.
      </p>
      {officeHoursQuery.isError && <div className="role-action-row"><p role="alert" className="status error">Office hours unavailable; showing the 09:00–18:00 default.</p><button type="button" className="secondary-button" onClick={() => void officeHoursQuery.refetch()}>Retry</button></div>}
      {schedulesQuery.isError && <div className="role-action-row"><p role="alert" className="status error">Week plan unavailable.</p><button type="button" className="secondary-button" onClick={() => void schedulesQuery.refetch()}>Retry</button></div>}
    </section>
  </div>;
}

function LocationExemptionsPanel() {
  const client = useQueryClient();
  const [employeeId, setEmployeeId] = useState('');
  const [requestReason, setRequestReason] = useState('');
  const [validFrom, setValidFrom] = useState('');
  const [validTo, setValidTo] = useState('');
  const [reasons, setReasons] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState('');
  const queryKey = ['role-location-exemptions'];
  const query = useQuery({ queryKey, queryFn: () => api<PagePayload>('/api/v1/admin/login-geofence-exemptions?per_page=100') });
  const payload = query.data?.data;
  const records = Array.isArray(payload) ? payload.filter((item): item is Row => Boolean(item) && typeof item === 'object')
    : payload && typeof payload === 'object' && Array.isArray((payload as Record<string, unknown>).data)
      ? ((payload as Record<string, unknown>).data as unknown[]).filter((item): item is Row => Boolean(item) && typeof item === 'object') : [];
  const refresh = () => void client.invalidateQueries({ queryKey });
  const request = useMutation({
    mutationFn: () => api('/api/v1/login-geofence-exemptions', { method: 'POST', body: JSON.stringify({
      ...(employeeId.trim() ? { employee_id: Number(employeeId) } : {}), reason: requestReason.trim(),
      valid_from_utc: new Date(validFrom).toISOString(), valid_to_utc: new Date(validTo).toISOString(),
    }) }),
    onSuccess: () => { setNotice('Request submitted and recorded as pending.'); setRequestReason(''); setEmployeeId(''); refresh(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Request could not be submitted.'),
  });
  const action = useMutation({
    mutationFn: async ({ id, action: decision }: { id: string; action: 'approve' | 'reject' | 'revoke' }) => {
      const reason = (reasons[id] ?? '').trim();
      if (decision !== 'approve' && reason.length < 10) throw new Error('Enter a reason of at least 10 characters.');
      return api(`/api/v1/admin/login-geofence-exemptions/${encodeURIComponent(id)}/${decision}`, {
        method: 'POST', body: JSON.stringify({ reason }),
      });
    },
    onSuccess: (_data, variables) => { setNotice(`Exemption ${({ approve: 'approved', reject: 'rejected', revoke: 'revoked' } as const)[variables.action]} successfully.`); refresh(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Action failed.'),
  });

  return <section className="glass-card employee-data-card">
    <h2>Location exemption requests</h2>
    <p className="status">Review each request, its validity window, and its reason. Only an approved, unexpired request can affect sign-in location checks.</p>
    <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); request.mutate(); }}>
      <h3>Request an exemption</h3>
      <label>Employee ID (optional for your own request)<input type="number" min="1" value={employeeId} onChange={(event) => setEmployeeId(event.target.value)} /></label>
      <label className="role-form-full">Reason<textarea required minLength={10} maxLength={2000} value={requestReason} onChange={(event) => setRequestReason(event.target.value)} /></label>
      <label>Valid from<input type="datetime-local" required value={validFrom} onChange={(event) => setValidFrom(event.target.value)} /></label>
      <label>Valid through<input type="datetime-local" required min={validFrom || undefined} value={validTo} onChange={(event) => setValidTo(event.target.value)} /></label>
      <button className="primary-button" type="submit" disabled={request.isPending || requestReason.trim().length < 10 || !validFrom || !validTo}>{request.isPending ? 'Submitting…' : 'Create pending request'}</button>
    </form>
    {notice && <p role={action.isError || request.isError ? 'alert' : 'status'} className={action.isError || request.isError ? 'status error' : 'status'}>{notice}</p>}
    {query.isPending && <p role="status" className="status">Loading exemption requests…</p>}
    {query.isError && <div role="alert" className="inline-error">Review queue unavailable.<button type="button" onClick={() => void query.refetch()}>Retry</button></div>}
    {!query.isPending && !query.isError && records.length === 0 && <p className="dashboard-empty">No exemption requests found.</p>}
    <div className="role-panel-grid">{records.map((record) => {
      const id = String(record.id ?? '');
      const status = String(record.status ?? '');
      return <article className="glass-card employee-data-card" key={id}>
        <h3>{String(record.employee_name ?? 'Employee')} · {formatEnumText(status)}</h3>
        <p className="status"><strong>Reason:</strong> {String(record.reason ?? '—')}</p>
        <p className="status"><strong>Valid:</strong> {formatTimestamp(String(record.valid_from_utc ?? ''))} – {formatTimestamp(String(record.valid_to_utc ?? ''))}</p>
        {typeof record.decision_reason === 'string' && record.decision_reason !== '' && <p className="status"><strong>Decision reason:</strong> {record.decision_reason}</p>}
        {['pending', 'approved'].includes(status) && <>
          <label className="role-form">Action reason{status === 'pending' ? ' (required for rejection)' : ' (required for revocation)'}<textarea value={reasons[id] ?? ''} onChange={(event) => setReasons((current) => ({ ...current, [id]: event.target.value }))} /></label>
          <div className="role-action-row">
            {status === 'pending' && <>
              <button type="button" className="primary-button" disabled={action.isPending} onClick={() => action.mutate({ id, action: 'approve' })}>Approve</button>
              <button type="button" className="secondary-button" disabled={action.isPending || (reasons[id] ?? '').trim().length < 10} onClick={() => action.mutate({ id, action: 'reject' })}>Reject</button>
            </>}
            {status === 'approved' && <button type="button" className="secondary-button" disabled={action.isPending || (reasons[id] ?? '').trim().length < 10} onClick={() => action.mutate({ id, action: 'revoke' })}>Revoke</button>}
          </div>
        </>}
      </article>;
    })}</div>
  </section>;
}

export function RoleWorkspacePage({ role, item }: { role: Role; item: Item }) {
  const panels = useMemo(() => roleWorkspacePanels(role, item.path), [role, item.path]);
  const visiblePanels = (((role === 'Admin' && ['/automations', '/settings', '/offices'].includes(item.path)) || ((role === 'Admin' || role === 'HR') && item.path === '/shifts')) || ['/meetings', '/performance', '/permissions'].includes(item.path) || (role === 'HR' && (item.path === '/leave' || item.path === '/notices'))
    ? []
    : panels).filter((panel) => !(role === 'Admin' && item.path === '/employees' && panel.title === 'Archived employees')
    && !(['HR', 'Admin'].includes(role) && item.path === '/onboarding')
    && !(['Admin', 'HR'].includes(role) && item.path === '/policies' && panel.title === 'Notices')
    && !(item.path === '/notifications' && panel.title === 'Counts'));
  const panelInterval = item.path === '/notifications' ? 60_000 : ['/approvals', '/tcr', '/leave', '/wfh', '/overtime', '/on-duty', '/automations'].includes(item.path) ? 60_000 : false;
  const queries = useQueries({ queries: visiblePanels.map((panel) => ({ queryKey: ['role-panels', panel.endpoint], queryFn: () => api<PagePayload>(panel.endpoint), refetchInterval: panelInterval, refetchIntervalInBackground: false })) });
  return <div className="resource-page role-workspace-page"><div className="hero compact"><div><div className="hero-kicker">{role} workspace</div><h1>{item.label}</h1></div></div>
    <LocationNoticeBanner />
    {(role === 'HR' || role === 'Admin') && item.path === '/import' && <ImportPreview />}
    {(role === 'HR' || role === 'Admin') && item.path === '/employees' && <EmployeeProvisioning workspace={role} />}
    {(role === 'HR' || role === 'Admin') && item.path === '/policies' && <PolicyManagement />}
    {role === 'HR' && item.path === '/notices' && <NoticeManagement />}
    {(role === 'HR' || role === 'Admin') && item.path === '/onboarding' && <OnboardingReviewQueue />}
    {(role === 'HR' || role === 'Admin') && item.path === '/onboarding' && <OnboardingDocumentReviewQueue />}
    {(role === 'HR' || role === 'Admin') && item.path === '/assets' && <><AssetAssignments /><AssetDocumentsPanel canUpload /></>}
    {role === 'HR' && item.path === '/exit' && <EmployeeExitManagement />}
    {(role === 'HR' || role === 'Admin') && item.path === '/attendance' && <AdminAttendancePanel />}
    {(role === 'HR' || role === 'Admin') && item.path === '/attendance' && <AttendanceExportPanel />}
    {(role === 'HR' || role === 'Admin') && item.path === '/attendance-reconciliation' && <AttendanceReconciliationDashboard role={role} />}
    {(role === 'HR' || role === 'Admin') && item.path === '/location-exemptions' && <LocationExemptionsPanel />}
    {role === 'Admin' && item.path === '/automations' && <AutomationControlCentre />}
    {role === 'Admin' && item.path === '/settings' && <><AdminSystemSettings /><AdminIdleControls /><AdminNotificationRules /><AdminCompanyConfigPanel /><AdminMailDeliveryFailures /></>}
    {role === 'Admin' && item.path === '/offices' && <OfficeGeofenceManager />}
    {(role === 'Admin' || role === 'HR') && item.path === '/shifts' && <CommonShiftPanel />}
    {role === 'Admin' && item.path === '/organization' && <OrganizationStaffCatalog />}
    {role === 'Admin' && item.path === '/organization' && <TeamLeadershipManager />}
    {role === 'Admin' && item.path === '/organization' && <TeamMembershipManager />}
    {role === 'Admin' && item.path === '/devices' && <BiometricSyncPanel />}
    {role === 'Admin' && item.path === '/devices' && <LiveDesktopPresencePanel />}
    {item.path === '/sessions' && <MySessionsPanel />}
    {item.path === '/permissions' && <PermissionsDirectory />}
    {(role === 'HR' || role === 'Admin') && item.path === '/attendance' && <BiometricSyncPanel compact />}
    {item.path === '/meetings' && <MeetingManagement role={role} />}
    {role === 'HR' && item.path === '/leave' && <LeavePolicyDrafts />}
    {(role === 'HR' || role === 'Admin') && item.path === '/policies' && <OnboardingContentManager showPolicyDocuments={role !== 'Admin'} />}
    {item.path === '/performance' && <PerformanceManagementWorkspace role={role} />}
    {(role === 'Manager' || role === 'Admin') && item.path === '/finance' && <ManagerProjectFinance role={role} />}
    {(role === 'Manager' || role === 'Team Leader' || role === 'Admin') && (item.path === '/tasks' || item.path === '/assignments') && <TaskManagement />}
    {(role === 'Manager' || role === 'Admin') && item.path === '/projects' && <ProjectManagement role={role} />}
    {role === 'Admin' && item.path === '/employees' && <EmployeeLifecycle />}
    {item.path === '/notifications' && <RoleNotificationActions notifications={queries[0]?.data} />}
    {item.path === '/tcr' && (role === 'Team Leader' || role === 'Manager' || role === 'Admin') && <section className="glass-card"><h2>Monthly TCR</h2><p className="status">Employees submit one compiled report at month end. Review submitted months, download Excel/PDF and decide correction requests in <Link to="/tcr-monthly-review">TCR Monthly Review</Link>. Your own month is in <Link to="/tcr-monthly">TCR Monthly</Link>.</p></section>}
    {item.path === '/approvals' ? <ApprovalQueue /> : item.path === '/tcr' ? <ApprovalQueue fixedCategory="tcr" /> : item.path === '/leave' ? <ApprovalQueue fixedCategory="leave" /> : item.path === '/wfh' ? <ApprovalQueue fixedCategory="wfh" /> : item.path === '/overtime' ? <ApprovalQueue fixedCategory="overtime" /> : item.path === '/on-duty' ? <ApprovalQueue fixedCategory="official_duty" /> : null}
    {panels.length === 0 && item.path !== '/import' && item.path !== '/exit' && item.path !== '/sessions' && item.path !== '/policies' && item.path !== '/location-exemptions' && item.path !== '/attendance-reconciliation' && !((role === 'Manager' || role === 'Admin') && item.path === '/finance') && !((role === 'HR' || role === 'Admin') && item.path === '/assets') && <section className="glass-card"><h2>{item.label}</h2><p className="status">This module is not available for the current workspace.</p></section>}
    <div className="role-panel-grid">{visiblePanels.map((panel, index) => <DataPanel key={panel.endpoint} panel={panel} role={role} data={queries[index]?.data} pending={queries[index]?.isPending ?? false} error={queries[index]?.isError ?? false} errorStatus={queries[index]?.error instanceof ApiError ? queries[index].error.status : undefined} retry={() => void queries[index]?.refetch()} />)}</div>
  </div>;
}

export function RoleWorkspaceDashboard({ role, name, unread }: { role: Role; name: string; unread?: number }) {
  return <RoleDashboardRouter role={role} name={name} unread={unread} />;
}

function OrganizationStaffCatalog({ preferredDepartmentId = '', onDepartmentCreated, onDesignationCreated }: {
  preferredDepartmentId?: string; onDepartmentCreated?: (id: string) => void; onDesignationCreated?: (id: string) => void;
} = {}) {
  const client = useQueryClient();
  const departments = useQuery({ queryKey: ['shared', 'departments-all'], queryFn: () => api<PagePayload>('/api/v1/organization/departments?per_page=100') });
  const designations = useQuery({ queryKey: ['shared', 'designations-all'], queryFn: () => api<PagePayload>('/api/v1/organization/designations?per_page=100') });
  const [department, setDepartment] = useState({ code: '', name: '' });
  const [designation, setDesignation] = useState({ department_id: preferredDepartmentId, code: '', name: '' });
  const cacheCatalogRecord = (key: string[], record: Row) => {
    client.setQueryData<PagePayload>(key, (current) => ({
      ...(current ?? {}),
      data: [...rows(current?.data).filter((item) => String(item.id) !== String(record.id)), record],
    }));
  };
  const refreshOrganizationList = (resource: 'departments' | 'designations') => {
    void client.invalidateQueries({ queryKey: ['role-panels', `/api/v1/organization/${resource}?per_page=100`] });
  };
  const createDepartment = useMutation({ mutationFn: () => api<PagePayload>('/api/v1/organization/departments', { method: 'POST', body: JSON.stringify({ ...department, status: 'active' }) }), onSuccess: (response) => {
    const created = response.data as Row | undefined;
    setDepartment({ code: '', name: '' });
    if (created?.id) {
      cacheCatalogRecord(['shared', 'departments-all'], created);
      cacheCatalogRecord(['shared', 'departments-active'], created);
      setDesignation((current) => ({ ...current, department_id: String(created.id) }));
      onDepartmentCreated?.(String(created.id));
    }
    refreshOrganizationList('departments');
  } });
  const createDesignation = useMutation({ mutationFn: () => api<PagePayload>('/api/v1/organization/designations', { method: 'POST', body: JSON.stringify({ ...designation, department_id: Number(designation.department_id), status: 'active' }) }), onSuccess: (response) => {
    const created = response.data as Row | undefined;
    if (created?.id) {
      cacheCatalogRecord(['shared', 'designations-all'], created);
      onDesignationCreated?.(String(created.id));
    }
    setDesignation((current) => ({ ...current, code: '', name: '' }));
    refreshOrganizationList('designations');
  } });
  return <section className="glass-card employee-data-card"><h2>Departments and staff designations</h2><p>Create the correct department and job title before inviting HR or other employees. Account role and designation remain separate.</p>
    <div className="organization-staff-forms"><form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); createDepartment.mutate(); }}><h3>Add department</h3>
      <label>Code<input required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value={department.code} onChange={(event) => setDepartment({ ...department, code: event.target.value.toUpperCase() })} /></label>
      <label>Name<input required maxLength={120} value={department.name} onChange={(event) => setDepartment({ ...department, name: event.target.value })} /></label>
      <button className="primary-button" disabled={createDepartment.isPending}>{createDepartment.isPending ? 'Saving…' : 'Create department'}</button>
      {createDepartment.isError && <p role="alert" className="status error">{createDepartment.error instanceof ApiError ? createDepartment.error.message : 'Department was not created.'}</p>}</form>
      <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); createDesignation.mutate(); }}><h3>Add designation</h3>
        <label>Department<select required value={designation.department_id} onChange={(event) => setDesignation({ ...designation, department_id: event.target.value })}><option value="">Select department</option>{rows(departments.data?.data).filter((row) => row.status === 'active').map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name)}</option>)}</select></label>
        <label>Code<input required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value={designation.code} onChange={(event) => setDesignation({ ...designation, code: event.target.value.toUpperCase() })} /></label>
        <label>Job title<input required maxLength={120} value={designation.name} onChange={(event) => setDesignation({ ...designation, name: event.target.value })} /></label>
        <button className="primary-button" disabled={createDesignation.isPending || departments.isPending || departments.isError}>{createDesignation.isPending ? 'Saving…' : 'Create designation'}</button>
        {createDesignation.isError && <p role="alert" className="status error">{createDesignation.error instanceof ApiError ? createDesignation.error.message : 'Designation was not created.'}</p>}</form></div>
    {(departments.isError || designations.isError) && <p role="alert" className="status error">The organization catalog could not be loaded.</p>}
    {!designations.isPending && !designations.isError && <p className="status">{rows(designations.data?.data).filter((row) => row.status === 'active' && String(row.code) !== 'REVIEW-SYSADMIN').length} active staff designations available for employee invitations.</p>}
  </section>;
}

export function EmployeeProvisioning({ workspace = 'HR' }: { workspace?: 'HR' | 'Admin' }) {
  const client = useQueryClient();
  const sources = useQueries({ queries: [
    { queryKey: ['shared', 'departments-all'], queryFn: () => api<PagePayload>('/api/v1/organization/departments?per_page=100') },
    { queryKey: ['shared', 'designations-all'], queryFn: () => api<PagePayload>('/api/v1/organization/designations?per_page=100') },
    { queryKey: ['shared', 'offices-all'], queryFn: () => api<PagePayload>('/api/v1/organization/offices?per_page=100') },
    { queryKey: ['shared', 'teams-all'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?per_page=100') },
    { queryKey: ['shared', 'employees-managers'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?reporting_manager_eligible=1&per_page=100') },
  ] });
  const [invitationDeliveryFilter, setInvitationDeliveryFilter] = useState('');
  const invitations = useQuery({
    queryKey: ['employee-invitations', 'pending', invitationDeliveryFilter],
    queryFn: () => api<PagePayload>(`/api/v1/employee-invitations?status=pending&per_page=50${invitationDeliveryFilter ? `&delivery_status=${encodeURIComponent(invitationDeliveryFilter)}` : ''}`),
    refetchInterval: 60_000,
    refetchIntervalInBackground: false,
  });
  const emptyForm = { full_name: '', official_email: '', mobile_number: '', department_id: '', designation_id: '', office_id: '', reporting_manager_employee_id: '', team_id: '', joining_date: '', pre_onboarding_date: '', employment_type: '', role: 'Employee' };
  const [form, setForm] = useState(emptyForm);
  const [activationCodes, setActivationCodes] = useState<Record<string, string>>({});
  const [invitationNotice, setInvitationNotice] = useState('');
  const [invitationError, setInvitationError] = useState('');
  const submissionLock = useRef(false);
  const cachePendingInvitation = (entry: Row, replaceId?: number) => {
    client.setQueryData<PagePayload>(['employee-invitations', 'pending', invitationDeliveryFilter], (current) => {
      const existing = rows(current?.data);
      const filtered = existing.filter((item) => {
        const itemId = Number(item.id ?? 0);
        return itemId !== Number(entry.id ?? 0) && (replaceId === undefined || itemId !== replaceId);
      });
      return { ...(current ?? {}), data: [entry, ...filtered] };
    });
  };
  const refreshProvisioning = () => Promise.all([
    client.invalidateQueries({ queryKey: ['role-dashboard'] }),
    client.invalidateQueries({ queryKey: ['employee-invitations'] }),
    client.invalidateQueries({ queryKey: ['role-panels'] }),
  ]);
  const save = useMutation({
    mutationFn: () => api<PagePayload>('/api/v1/employees', { method: 'POST', body: JSON.stringify(buildEmployeeProvisioningPayload(form, workspace === 'Admin' ? form.role as 'Employee' | 'HR' | 'Manager' : 'Employee')) }),
    onSuccess: (response) => {
      const created = response?.data && typeof response.data === 'object' ? response.data as Row : null;
      const empNumber = typeof created?.employee_number === 'string' ? created.employee_number : '';
      const empEmail = typeof created?.official_email === 'string' ? created.official_email : form.official_email.trim();
      const invitationId = Number(created?.invitation_id ?? 0);
      const activationCode = typeof created?.activation_code === 'string' ? created.activation_code : '';
      if (invitationId) {
        if (activationCode) setActivationCodes((current) => ({ ...current, [String(invitationId)]: activationCode }));
        cachePendingInvitation({
          id: invitationId,
          employee_name: form.full_name.trim() || 'Employee',
          employee_number: empNumber || null,
          recipient_email: empEmail,
          expires_at: created?.expires_at ?? null,
        });
      }
      setForm(emptyForm);
      setInvitationError('');
      setInvitationNotice(activationCode
        ? activationCodeSuccessNotice(empEmail, 'below')
        : empNumber
          ? `Employee ${empNumber} (${empEmail}) provisioned. Its one-time activation code is in the pending invitation below.`
          : 'Employee provisioned. Its one-time activation code is in the pending invitation below.');
      void refreshProvisioning();
    },
    onError: (error) => {
      if (error instanceof ApiError && error.code === 'invitation_delivery_failed' && error.data?.invitation_id) {
        const invitationId = Number(error.data.invitation_id);
        const activationCode = typeof error.data.activation_code === 'string' ? error.data.activation_code : '';
        const email = form.official_email.trim();
        const empNumber = typeof error.data.employee_number === 'string' ? error.data.employee_number : null;
        if (invitationId && activationCode) setActivationCodes((current) => ({ ...current, [String(invitationId)]: activationCode }));
        cachePendingInvitation({
          id: invitationId,
          employee_name: form.full_name.trim() || 'Employee',
          employee_number: empNumber,
          recipient_email: email,
          expires_at: null,
        });
        setInvitationError('');
        if (activationCode) {
          save.reset();
          setInvitationNotice(activationCodeSuccessNotice(email, 'below'));
        } else {
          setInvitationNotice('');
        }
        setForm(emptyForm);
        void refreshProvisioning();
      } else {
        setInvitationNotice('');
      }
    },
  });
  const reissueInvitation = useMutation({
    mutationFn: (invitationId: number) => api<PagePayload>(`/api/v1/employee-invitations/${invitationId}/reissue`, { method: 'POST', body: '{}' }),
    onSuccess: (response, oldInvitationId) => {
      const issued = response?.data && typeof response.data === 'object' ? response.data as Row : null;
      const nextInvitationId = Number(issued?.id ?? oldInvitationId);
      const activationCode = typeof issued?.activation_code === 'string' ? issued.activation_code : '';
      setActivationCodes((current) => {
        const next = { ...current };
        delete next[String(oldInvitationId)];
        if (nextInvitationId && activationCode) next[String(nextInvitationId)] = activationCode;
        return next;
      });
      client.setQueryData<PagePayload>(['employee-invitations', 'pending', invitationDeliveryFilter], (current) => ({
        ...(current ?? {}),
        data: rows(current?.data).map((item) => Number(item.id ?? 0) === oldInvitationId
          ? { ...item, id: nextInvitationId, expires_at: issued?.expires_at ?? item.expires_at ?? null }
          : item),
      }));
      save.reset();
      setInvitationError('');
      setInvitationNotice('Invitation reissued. The new activation code is shown in its pending row; the previous code no longer works.');
      void refreshProvisioning();
    },
    onError: (error, oldInvitationId) => {
      if (error instanceof ApiError && error.code === 'invitation_delivery_failed' && error.data?.invitation_id) {
        const nextId = Number(error.data.invitation_id);
        const activationCode = typeof error.data.activation_code === 'string' ? error.data.activation_code : '';
        setActivationCodes((current) => {
          const next = { ...current };
          delete next[String(oldInvitationId)];
          if (nextId && activationCode) next[String(nextId)] = activationCode;
          return next;
        });
        client.setQueryData<PagePayload>(['employee-invitations', 'pending', invitationDeliveryFilter], (current) => ({
          ...(current ?? {}),
          data: rows(current?.data).map((item) => Number(item.id ?? 0) === oldInvitationId ? { ...item, id: nextId } : item),
        }));
        void client.invalidateQueries({ queryKey: ['employee-invitations'] });
        if (activationCode) {
          save.reset();
          setInvitationError('');
          setInvitationNotice(activationCodeSuccessNotice('', 'below'));
          return;
        }
      }
      setInvitationNotice('');
      setInvitationError(error instanceof ApiError ? error.message : 'Invitation reissue failed.');
    },
  });
  const cancelInvitation = useMutation({
    mutationFn: (invitationId: number) => api<PagePayload>(`/api/v1/employee-invitations/${invitationId}/cancel`, { method: 'POST', body: '{}' }),
    onSuccess: (_, invitationId) => {
      setActivationCodes((current) => {
        const next = { ...current };
        delete next[String(invitationId)];
        return next;
      });
      client.setQueryData<PagePayload>(['employee-invitations', 'pending', invitationDeliveryFilter], (current) => ({
        ...(current ?? {}),
        data: rows(current?.data).filter((item) => Number(item.id ?? 0) !== invitationId),
      }));
      save.reset();
      setInvitationError('');
      setInvitationNotice('Pending invitation cancelled.');
      void refreshProvisioning();
    },
    onError: (error) => {
      setInvitationNotice('');
      setInvitationError(error instanceof ApiError ? error.message : 'Invitation could not be cancelled.');
    },
  });
  const pendingInvitations = rows(invitations.data?.data);
  const lists = sources.map((query) => rows(query.data?.data));
  const departmentId = form.department_id;
  const matchingDesignations = provisioningDesignations(lists[1], departmentId);
  const matchingTeams = provisioningTeams(lists[3], departmentId, form.office_id);
  const fieldError = (field: string) => save.error instanceof ApiError ? save.error.errors?.[field]?.[0] : undefined;
  const select = (label: string, value: string, key: keyof typeof form, choices: Row[], filter?: (row: Row) => boolean, allowNull = false, onChange?: (value: string) => void) => <label>{label}<select required={!allowNull} value={value} onChange={(event) => { if (onChange) onChange(event.target.value); else setForm((current) => ({ ...current, [key]: event.target.value })); }}><option value="">{allowNull ? 'None' : 'Select'}</option>{choices.filter((row) => !filter || filter(row)).map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name ?? row.title ?? row.employee_number ?? row.id)}</option>)}</select>{fieldError(key) && <span role="alert" className="field-error">{fieldError(key)}</span>}</label>;
  return <section className="glass-card"><h2>Create employee and issue invitation</h2><p>Choose Employee for a regular employee or HR for HR staff. The invitation and onboarding approval control when the account can sign in.</p>
    {sources.some((query) => query.isError) && <div className="role-action-row"><p role="alert" className="status error">Required organization or reporting data could not be loaded; employee creation is unavailable.</p><button type="button" className="secondary-button" onClick={() => { sources.forEach((query) => { if (query.isError) void query.refetch(); }); }}>Retry</button></div>}
    {workspace === 'Admin' && form.department_id && matchingDesignations.length === 0 && <details className="provision-catalog-help" open><summary>Add the missing staff designation here</summary><p>The review database contains only the bootstrap administrator title in this department. Create the correct department and job title below; your employee form stays filled.</p>
      <OrganizationStaffCatalog preferredDepartmentId={form.department_id} onDepartmentCreated={(id) => setForm((current) => ({ ...current, department_id: id, designation_id: '' }))} onDesignationCreated={(id) => setForm((current) => ({ ...current, designation_id: id }))} /></details>}
    <form className="role-form role-provision-form" onSubmit={(event) => { event.preventDefault(); if (submissionLock.current || save.isPending) return; setInvitationNotice(''); setInvitationError(''); submissionLock.current = true; save.mutate(undefined, { onSettled: () => { submissionLock.current = false; } }); }}>
      {workspace === 'Admin' && <label>Account workspace<select value={form.role} onChange={(event) => setForm((current) => ({ ...current, role: event.target.value, department_id: '', designation_id: '', team_id: '' }))}><option value="Employee">Employee</option><option value="HR">HR</option><option value="Manager">Manager</option></select>{fieldError('role') && <span role="alert" className="field-error">{fieldError('role')}</span>}</label>}
      <label>Full name *<input required maxLength={255} value={form.full_name} onChange={(e) => setForm((s) => ({ ...s, full_name: e.target.value }))} />{fieldError('full_name') && <span role="alert" className="field-error">{fieldError('full_name')}</span>}</label>
      <label>Official email *<input required type="email" maxLength={254} value={form.official_email} onChange={(e) => setForm((s) => ({ ...s, official_email: e.target.value }))} />{fieldError('official_email') && <span role="alert" className="field-error">{fieldError('official_email')}</span>}</label>
      <label>Mobile number *<input required type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="10-digit mobile number" value={form.mobile_number} onChange={(e) => setForm((s) => ({ ...s, mobile_number: e.target.value.replace(/\D/g, '').slice(0, 10) }))} />{fieldError('mobile_number') && <span role="alert" className="field-error">{fieldError('mobile_number')}</span>}</label>
      <label>Department *<select required value={form.department_id} onChange={(event) => setForm((current) => changeProvisioningDepartment(current, event.target.value))}><option value="">Select department</option>{activeProvisioningRows(lists[0]).map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name)}</option>)}</select>{fieldError('department_id') && <span role="alert" className="field-error">{fieldError('department_id')}</span>}</label>
      <label>Designation *<select required value={form.designation_id} onChange={(event) => setForm((current) => ({ ...current, designation_id: event.target.value }))}><option value="">Select designation</option>{matchingDesignations.map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name)}</option>)}</select>{fieldError('designation_id') && <span role="alert" className="field-error">{fieldError('designation_id')}</span>}</label>
      {workspace !== 'Admin' && form.department_id && matchingDesignations.length === 0 && <p className="provision-field-note">No staff designation exists in this department. Ask Admin to add the appropriate title under Organization.</p>}
      {select('Office', form.office_id, 'office_id', lists[2], (row) => row.status === 'active', false, (officeId) => setForm((current) => changeProvisioningOffice(current, officeId, lists[3])))}
      {select('Reporting manager', form.reporting_manager_employee_id, 'reporting_manager_employee_id', lists[4], (row) => row.status === 'active')}
      {select('Team', form.team_id, 'team_id', matchingTeams, undefined, true)}
      <label>Joining date *<input type="date" required value={form.joining_date} onChange={(e) => setForm((s) => ({ ...s, joining_date: e.target.value }))} />{fieldError('joining_date') && <span role="alert" className="field-error">{fieldError('joining_date')}</span>}</label>
      <label>Pre-onboarding date *<input type="date" required max={form.joining_date || undefined} value={form.pre_onboarding_date} onChange={(e) => setForm((s) => ({ ...s, pre_onboarding_date: e.target.value }))} />{fieldError('pre_onboarding_date') && <span role="alert" className="field-error">{fieldError('pre_onboarding_date')}</span>}</label>
      <label>Employment type *<select required value={form.employment_type} onChange={(e) => setForm((s) => ({ ...s, employment_type: e.target.value }))}><option value="">Select employment type</option>{employeeEmploymentTypeOptions.map((employmentType) => <option key={employmentType} value={employmentType}>{employmentType}</option>)}</select>{fieldError('employment_type') && <span role="alert" className="field-error">{fieldError('employment_type')}</span>}</label>
      <button className="primary-button" disabled={sources.some((query) => query.isPending || query.isError) || save.isPending}>{save.isPending ? 'Creating employee & sending invitation…' : 'Create and send invitation'}</button>
    </form>
    {save.isPending && <p role="status" className="status">Provisioning employee and sending invitation email…</p>}
    {save.isError && <p role="alert" className="status error">{save.error instanceof ApiError ? save.error.message : 'Employee could not be provisioned.'}</p>}
    {invitationError && <p role="alert" className="status error">{invitationError}</p>}
    {invitationNotice && <p role="status" className="success-notice">{invitationNotice}</p>}
    {save.data && !invitationNotice && <p role="status" className="status">Employee provisioned. {((save.data.data as Row | undefined)?.invitation_delivery_status === 'sent') ? 'Invitation email delivery succeeded.' : 'The server did not confirm invitation delivery.'}</p>}
    <div className="role-lifecycle-list invitation-list">
      <div className="invitation-list-heading">
        <div>
          <h3>Pending employee invitations</h3>
          <p>Create or reissue an invite here to reveal its one-time activation code.</p>
        </div>
        {pendingInvitations.length > 0 && <span className="invitation-list-count">{pendingInvitations.length} awaiting activation</span>}
        <label>Email delivery<select aria-label="Invitation email delivery filter" value={invitationDeliveryFilter} onChange={(event) => setInvitationDeliveryFilter(event.target.value)}>
          <option value="">All delivery states</option>
          <option value="sent">Sent</option>
          <option value="failed">Failed</option>
          <option value="not_configured">Not configured</option>
        </select></label>
      </div>
      {invitations.isPending ? <p role="status" className="status">Loading pending invitations…</p> : invitations.isError ? <p role="alert" className="status error">Pending invitations are unavailable for this workspace.</p> : pendingInvitations.length === 0 ? <p className="dashboard-empty">No pending employee invitations{invitationDeliveryFilter ? ' with this email delivery state' : ''}.</p> : <div className="invitation-scroll-box">{pendingInvitations.map((row, index) => {
        const invitationId = Number(row.id ?? 0);
        const identity = employeeInvitationIdentity(row);
        const activationCode = activationCodes[String(invitationId)];
        return <article className="role-lifecycle-row invitation-row" key={invitationId || index}>
          <div className="invitation-identity-grid">
            <div><span>Employee</span><strong>{identity.employeeName}</strong></div>
            <div><span>Employee ID</span><strong>{identity.employeeNumber ?? '—'}</strong></div>
            <div><span>Official email</span><strong>{String(row.recipient_email ?? '—')}</strong></div>
            <div><span>Expires</span><strong>{row.expires_at ? formatTimestamp(String(row.expires_at)) : '—'}</strong></div>
            <div><span>Email delivery</span><strong>{typeof row.delivery_status === 'string' && row.delivery_status
              ? `${formatEnumText(row.delivery_status)}${row.delivery_error_code ? ` (${String(row.delivery_error_code)})` : ''}${typeof row.delivery_attempt_count === 'number' && row.delivery_attempt_count > 0 ? ` · ${row.delivery_attempt_count} attempt${row.delivery_attempt_count === 1 ? '' : 's'}` : ''}`
              : 'Not tracked yet'}</strong></div>
          </div>
          {activationCode && <InvitationActivationCode code={activationCode} />}
          {!activationCode && <div className="invitation-code-prompt" role="note">
            <span className="invitation-code-kicker">ACTIVATION CODE</span>
            <strong>Code not available in this session</strong>
            <p>Reissue this invite to create a fresh code. The new code will appear here.</p>
          </div>}
          <div className="role-action-row">
            <button className={activationCode ? 'secondary-button' : 'primary-button'} type="button" disabled={!invitationId || reissueInvitation.isPending || cancelInvitation.isPending} onClick={() => reissueInvitation.mutate(invitationId)}>{reissueInvitation.isPending ? 'Generating code…' : activationCode ? 'Reissue invitation' : 'Generate activation code'}</button>
            <button className="text-button" type="button" disabled={!invitationId || reissueInvitation.isPending || cancelInvitation.isPending} onClick={() => cancelInvitation.mutate(invitationId)}>Cancel invitation</button>
          </div>
        </article>;
      })}</div>}
    </div>
  </section>;
}

export function OnboardingReviewQueue() {
  const client = useQueryClient();
  const [page, setPage] = useState(1);
  const query = useQuery({ queryKey: ['hr-onboarding-review', page], queryFn: () => api<PagePayload>(`/api/v1/onboarding/review-queue?per_page=25&page=${page}`) });
  const [decision, setDecision] = useState<Record<string, string>>({}); const [notes, setNotes] = useState<Record<string, string>>({});
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [documentNotice, setDocumentNotice] = useState('');
  const [documentChoices, setDocumentChoices] = useState<Record<string, { status: string; reason: string }>>({});
  const reviewRows = rows(query.data?.data);
  const reviewMeta = query.data?.meta ?? {};
  const currentPage = Number(reviewMeta.current_page ?? page);
  const lastPage = Math.max(1, Number(reviewMeta.last_page ?? 1));
  const totalReviews = Number(reviewMeta.total ?? reviewRows.length);
  const details = useQuery({ queryKey: ['onboarding-review-details', selectedId], queryFn: () => loadReviewDetails(selectedId!), enabled: selectedId !== null, staleTime: 0 });
  const review = useMutation({ mutationFn: ({ id, value }: { id: string; value: string }) => api(`/api/v1/employees/${encodeURIComponent(id)}/onboarding/review`, { method: 'POST', body: JSON.stringify({ decision: value, notes: notes[id]?.trim() || undefined }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['hr-onboarding-review'] }); void client.invalidateQueries({ queryKey: ['onboarding-review-details'] }); setSelectedId(null); if (reviewRows.length === 1 && currentPage > 1) setPage(currentPage - 1); } });
  const documentReview = useMutation({
    mutationFn: ({ employeeId, documentId, choice }: { employeeId: number; documentId: string; choice: { status: string; reason: string } }) => api(`/api/v1/employees/${employeeId}/documents/${encodeURIComponent(documentId)}/review`, { method: 'PUT', body: JSON.stringify({ verification_status: choice.status, decision_reason_code: choice.reason }) }),
    onSuccess: () => { setDocumentNotice('Document decision was saved securely.'); void client.invalidateQueries({ queryKey: ['onboarding-review-details', selectedId] }); void client.invalidateQueries({ queryKey: ['hr-document-review'] }); },
  });
  const selectedRow = reviewRows.find((row) => Number(row.employee_id ?? row.id) === selectedId);
  const selectedDecision = selectedId === null ? 'approved' : decision[String(selectedId)] ?? 'approved';
  return <section className="glass-card employee-data-card onboarding-review-queue"><div className="review-queue-heading"><div><p className="review-kicker">Employee records</p><h2>Onboarding review</h2><p>Only employees who have completed the required steps and submitted their form appear here. Draft or incomplete profiles remain in the employee directory until they submit. Review the submitted form and its private files together; decisions and each submitted version are stored by the server.</p></div><span className="review-queue-count">{totalReviews} awaiting review</span></div>
    {query.isPending && <p role="status" className="status">Loading review queue…</p>}{query.isError && <p role="alert" className="status error">Onboarding queue is unavailable for this workspace.</p>}
    {!query.isPending && !query.isError && reviewRows.length === 0 && <p className="role-empty">No pending candidate onboarding reviews.</p>}
    <div className="review-employee-list">{reviewRows.map((row, index) => {
      const id = String(row.employee_id ?? row.id ?? ''); if (!id) return null;
      const opened = selectedId === Number(id);
      return <article className={`review-employee-card${opened ? ' is-open' : ''}`} key={id || index}>
        <div className="review-employee-identity"><div><h3>{String(row.employee_name ?? 'Employee')}</h3><p>{String(row.employee_number ?? 'Employee ID unavailable')}</p></div><div className="review-employee-submission"><span>Submission v{String(row.submission_version ?? '1')}</span><time>{row.submitted_at_utc ? formatTimestamp(String(row.submitted_at_utc)) : 'Submission time unavailable'}</time></div></div>
        <button className={opened ? 'secondary-button' : 'primary-button'} type="button" onClick={() => { setDocumentNotice(''); setSelectedId((current) => current === Number(id) ? null : Number(id)); }}>{opened ? 'Close employee dossier' : 'Review complete employee dossier'}</button>
      </article>;
    })}</div>
    {lastPage > 1 && <nav className="review-pagination" aria-label="Employee review pages"><button className="secondary-button" type="button" disabled={currentPage <= 1 || query.isFetching} onClick={() => setPage(Math.max(1, currentPage - 1))}>Previous employees</button><span>Page {currentPage} of {lastPage} · {totalReviews} submitted employees</span><button className="secondary-button" type="button" disabled={currentPage >= lastPage || query.isFetching} onClick={() => setPage(Math.min(lastPage, currentPage + 1))}>More employees</button></nav>}
    {selectedId !== null && <div className="review-dossier-shell"><form className="onboarding-review-form" onSubmit={(event) => { event.preventDefault(); review.mutate({ id: String(selectedId), value: selectedDecision }); }}>
      <div className="review-form-heading"><div><p className="review-kicker">Full submitted record</p><h3>{String(selectedRow?.employee_name ?? 'Employee dossier')}</h3><p>Every section below reflects the saved onboarding submission. Review supporting files using the private, audited actions.</p></div><span className="review-submission-status">Awaiting HR/Admin review</span></div>
      {details.isPending ? <p role="status" className="status">Loading scoped candidate record…</p> : details.isError ? <p role="alert" className="status error">Details are unavailable or outside your review scope.</p> : details.data ? <>
        <CandidateReviewSummary details={details.data} />
        <section className="review-section review-documents"><div className="review-section-heading"><div><p className="review-kicker">Private files</p><h4>Uploaded documents</h4></div><span>{rows(details.data.documents).length} file{rows(details.data.documents).length === 1 ? '' : 's'}</span></div>
          {rows(details.data.documents).length === 0 ? <p className="review-empty">No files were attached to this submitted version. If the employee uploaded files, verify their upload status in the employee record before approving.</p> : <div className="review-document-list">{rows(details.data.documents).map((documentRecord) => {
            const documentId = String(documentRecord.id ?? '');
            const choice = documentChoices[documentId] ?? { status: 'verified', reason: 'hr_approved' };
            return <article className="review-document-card" key={documentId}>
              <div className="review-document-meta"><strong>{formatEnumText(String(documentRecord.document_type ?? 'Document'))}</strong><span>{formatEnumText(String(documentRecord.verification_status ?? 'pending'))} · {formatReadableValue('size_bytes', documentRecord.size_bytes)}{documentRecord.mime_type ? ` · ${String(documentRecord.mime_type)}` : ''}</span><time>{documentRecord.uploaded_at_utc ? formatTimestamp(String(documentRecord.uploaded_at_utc)) : 'Upload time unavailable'}</time>{typeof documentRecord.employment_evidence_period === 'string' && <small>Evidence period: {formatDateOnly(documentRecord.employment_evidence_period)}</small>}{documentRecord.file_unavailable === true && <small role="alert">This uploaded file is unavailable; ask the employee to upload it again.</small>}</div>
              <div className="review-document-actions">{documentRecord.can_download === true && <button type="button" className="secondary-button" disabled={!documentId} onClick={() => {
                void apiBlob(`/api/v1/employees/${selectedId}/documents/${encodeURIComponent(documentId)}/download`).then((blob) => {
                  const url = URL.createObjectURL(blob); const link = document.createElement('a');
                  link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click();
                  window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
                  setDocumentNotice(`Private ${formatEnumText(String(documentRecord.document_type ?? 'document'))} opened.`);
                }).catch((error: unknown) => setDocumentNotice(error instanceof ApiError ? error.message : 'Private document could not be opened.'));
              }}>Open private file</button>}
                {documentRecord.can_review === true && <div className="review-document-decision"><label>Document decision<select aria-label={`${formatEnumText(String(documentRecord.document_type ?? 'Document'))} decision`} value={choice.status} onChange={(event) => setDocumentChoices((current) => ({ ...current, [documentId]: { ...choice, status: event.target.value, reason: event.target.value === 'verified' ? 'hr_approved' : choice.reason === 'hr_approved' ? 'illegible' : choice.reason } }))}><option value="verified">Verify</option><option value="rejected">Request replacement</option></select></label>{choice.status === 'rejected' && <label>Reason<select aria-label="Document replacement reason" value={choice.reason} onChange={(event) => setDocumentChoices((current) => ({ ...current, [documentId]: { ...choice, reason: event.target.value } }))}><option value="incorrect_employer">Incorrect employer</option><option value="missing_pages">Missing pages</option><option value="illegible">Illegible</option><option value="document_unavailable">Document unavailable</option></select></label>}<button className="secondary-button" type="button" disabled={documentReview.isPending} onClick={() => documentReview.mutate({ employeeId: selectedId, documentId, choice })}>{documentReview.isPending ? 'Saving…' : 'Save document review'}</button></div>}
              </div>
            </article>;
          })}</div>}
        </section>
        <section className="review-section review-decision-section"><div className="review-section-heading"><div><p className="review-kicker">HR decision</p><h4>Return, reject or approve onboarding</h4></div></div>
          <label>Review decision<select value={selectedDecision} onChange={(event) => setDecision((current) => ({ ...current, [String(selectedId)]: event.target.value }))}><option value="approved">Approve onboarding</option><option value="correction_required">Request employee corrections</option><option value="rejected">Reject onboarding</option></select></label>
          {selectedDecision !== 'approved' && (
            <label>Required review notes
              <textarea required minLength={3} maxLength={2000} value={notes[String(selectedId)] ?? ''}
                onChange={(event) => setNotes((current) => ({ ...current, [String(selectedId)]: event.target.value }))}
                placeholder="Describe exactly what the employee needs to correct." />
            </label>
          )}
          <div className="role-action-row"><button className="primary-button" disabled={review.isPending || details.isPending || details.isError || (selectedDecision !== 'approved' && !notes[String(selectedId)]?.trim())}>{review.isPending ? 'Saving decision…' : 'Save HR review'}</button></div>
        </section>
      </> : null}
    </form></div>}
    {documentNotice && <p role="status" className="status">{documentNotice}</p>}
    {documentReview.isError && <p role="alert" className="status error">{documentReview.error instanceof ApiError ? documentReview.error.message : 'Document decision was not saved.'}</p>}
    {review.isError && <p role="alert" className="status error">{review.error instanceof ApiError ? review.error.message : 'Review was not saved.'}</p>}{review.isSuccess && <p role="status" className="status">Review saved in the onboarding history.</p>}</section>;
}

export function OnboardingDocumentReviewQueue() {
  const client = useQueryClient(); const query = useQuery({ queryKey: ['hr-document-review'], queryFn: () => api<PagePayload>('/api/v1/onboarding/document-review-queue?per_page=50') });
  const [choices, setChoices] = useState<Record<string, { status: string; reason: string }>>({});
  const review = useMutation({ mutationFn: ({ employeeId, documentId, choice }: { employeeId: string; documentId: string; choice: { status: string; reason: string } }) => api(`/api/v1/employees/${encodeURIComponent(employeeId)}/documents/${encodeURIComponent(documentId)}/review`, { method: 'PUT', body: JSON.stringify({ verification_status: choice.status, decision_reason_code: choice.reason }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['hr-document-review'] }); } });
  return <section className="glass-card employee-data-card"><h2>Candidate document review</h2>{query.isPending && <p role="status" className="status">Loading document review queue…</p>}{query.isError && <p role="alert" className="status error">Private document review queue is unavailable.</p>}
    {!query.isPending && !query.isError && rows(query.data?.data).length === 0 && <p className="role-empty">No pending candidate document reviews.</p>}
    {rows(query.data?.data).map((row, index) => { const employeeId = String(row.employee_id ?? ''); const documentId = String(row.id ?? row.document_id ?? ''); if (!employeeId || !documentId) return null; const key = `${employeeId}:${documentId}`; const choice = choices[key] ?? { status: 'verified', reason: 'hr_approved' }; return <form className="role-approval-row role-form role-form-grid" key={key || index} onSubmit={(event) => { event.preventDefault(); review.mutate({ employeeId, documentId, choice }); }}><p className="status role-form-full"><strong>{String(row.employee_name ?? 'Employee')} · {String(row.employee_number ?? 'ID unavailable')}</strong><br />{cleanSummaryText(row, ['employee_id', 'employee_name', 'employee_number', 'document_id', 'id'])}</p><label>Verification<select value={choice.status} onChange={(event) => setChoices((old) => ({ ...old, [key]: { ...choice, status: event.target.value, reason: event.target.value === 'verified' ? 'hr_approved' : 'illegible' } }))}><option value="verified">Verified</option><option value="rejected">Rejected</option></select></label>{choice.status === 'rejected' && <label>Rejection reason<select value={choice.reason} onChange={(event) => setChoices((old) => ({ ...old, [key]: { ...choice, reason: event.target.value } }))}><option value="incorrect_employer">Incorrect employer</option><option value="missing_pages">Missing pages</option><option value="illegible">Illegible</option><option value="document_unavailable">Document unavailable</option></select></label>}<button className="primary-button" disabled={review.isPending}>Save document review</button></form>; })}
    {review.isError && <p role="alert" className="status error">{review.error instanceof ApiError ? review.error.message : 'Document review was not saved.'}</p>}{review.isSuccess && <p role="status" className="status">Document review saved.</p>}</section>;
}

function PerformanceManagementWorkspace({ role }: { role: Role }) {
  const client = useQueryClient();
  const canManageConfig = role === 'HR' || role === 'Admin';
  const templates = useQuery({ queryKey: ['performance-kpi-templates'], queryFn: () => api<PagePayload>('/api/v1/performance/kpi-templates?per_page=100') });
  const cycles = useQuery({ queryKey: ['performance-cycles'], queryFn: () => api<PagePayload>('/api/v1/performance/cycles?per_page=100') });
  const perfRecords = useQuery({ queryKey: ['performance-records-list', role], queryFn: () => api<PagePayload>('/api/v1/performance/records?per_page=50') });
  const employeeSource = canManageConfig ? '/api/v1/employee-directory?status=active&per_page=100' : '/api/v1/organization/chart?per_page=100';
  const employees = useQuery({ queryKey: ['shared', canManageConfig ? 'employees-active' : 'org-chart'], queryFn: () => api<PagePayload>(employeeSource) });
  const [templateForm, setTemplateForm] = useState({ code: '', name: '', description: '', measurement_type: '', unit: '', default_target: '' });
  const [cycleForm, setCycleForm] = useState({ code: '', name: '', starts_on: '', ends_on: '', appraisal_window_starts_on: '', appraisal_window_ends_on: '', score_component_weights: '' });
  const [selectedCycle, setSelectedCycle] = useState(''); const [assignment, setAssignment] = useState({ employee_id: '', kpi_template_id: '', target_value: '', weight_percent: '' });
  const [actualValues, setActualValues] = useState<Record<string, string>>({}); const [reviewNotes, setReviewNotes] = useState<Record<string, string>>({});
  const [approvalReasons, setApprovalReasons] = useState<Record<string, string>>({}); const [notice, setNotice] = useState('');
  const templateRows = rows(templates.data?.data); const cycleRows = rows(cycles.data?.data); const perfRecordRows = rows(perfRecords.data?.data);
  const employeeRows = rows(employees.data?.data).map((e): Row => ({ ...e, id: e.id ?? e.employee_id, name: e.name ?? e.employee_name }));
  const kpis = useQuery({ queryKey: ['performance-cycle-kpis', selectedCycle], enabled: Boolean(selectedCycle), queryFn: () => api<PagePayload>(`/api/v1/performance/cycles/${encodeURIComponent(selectedCycle)}/kpis`) });
  const createTemplate = useMutation({ mutationFn: () => api('/api/v1/performance/kpi-templates', { method: 'POST', body: JSON.stringify({ code: templateForm.code.trim(), name: templateForm.name.trim(), description: templateForm.description.trim() || null, measurement_type: templateForm.measurement_type, unit: templateForm.unit.trim() || null, default_target: templateForm.default_target === '' ? null : Number(templateForm.default_target) }) }), onSuccess: () => { setNotice('KPI template saved as a draft configuration.'); void client.invalidateQueries({ queryKey: ['performance-kpi-templates'] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'KPI template was not saved.') });
  const activateTemplate = useMutation({ mutationFn: ({ id, reason }: { id: string; reason: string }) => api(`/api/v1/performance/kpi-templates/${encodeURIComponent(id)}/activate`, { method: 'POST', body: JSON.stringify({ approval_reason: reason }) }), onSuccess: () => { setNotice('KPI template activated by the authorized backend workflow.'); void client.invalidateQueries({ queryKey: ['performance-kpi-templates'] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'KPI template was not activated.') });
  const createCycle = useMutation({ mutationFn: () => {
    let weights: Record<string, number> | undefined;
    if (cycleForm.score_component_weights.trim()) {
      try { weights = JSON.parse(cycleForm.score_component_weights) as Record<string, number>; }
      catch { throw new Error('Score component weights must be valid JSON, such as {"quality": 40, "delivery": 60}.'); }
    }
    return api('/api/v1/performance/cycles', { method: 'POST', body: JSON.stringify({ code: cycleForm.code.trim(), name: cycleForm.name.trim(), starts_on: cycleForm.starts_on, ends_on: cycleForm.ends_on, appraisal_window_starts_on: cycleForm.appraisal_window_starts_on || null, appraisal_window_ends_on: cycleForm.appraisal_window_ends_on || null, ...(weights ? { score_component_weights: weights } : {}) }) });
  }, onSuccess: () => { setNotice('Performance cycle draft saved. It remains unopened until the authorized approval step.'); void client.invalidateQueries({ queryKey: ['performance-cycles'] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Performance cycle was not saved.') });
  const openCycle = useMutation({ mutationFn: ({ id, reason }: { id: string; reason: string }) => api(`/api/v1/performance/cycles/${encodeURIComponent(id)}/open`, { method: 'POST', body: JSON.stringify({ approval_reason: reason }) }), onSuccess: () => { setNotice('Performance cycle opened by the authorized backend workflow.'); void client.invalidateQueries({ queryKey: ['performance-cycles'] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Cycle was not opened.') });
  const assignKpi = useMutation({ mutationFn: () => api('/api/v1/performance/kpis', { method: 'POST', body: JSON.stringify({ employee_id: Number(assignment.employee_id), performance_cycle_id: Number(selectedCycle), kpi_template_id: Number(assignment.kpi_template_id), target_value: assignment.target_value === '' ? null : Number(assignment.target_value), weight_percent: Number(assignment.weight_percent) }) }), onSuccess: () => { setNotice('KPI assigned by the server.'); setAssignment({ employee_id: '', kpi_template_id: '', target_value: '', weight_percent: '' }); void client.invalidateQueries({ queryKey: ['performance-cycle-kpis', selectedCycle] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'KPI was not assigned.') });
  const submitActual = useMutation({ mutationFn: ({ id, value }: { id: string; value: string }) => api(`/api/v1/performance/kpis/${encodeURIComponent(id)}/actual`, { method: 'PUT', body: JSON.stringify({ actual_value: Number(value) }) }), onSuccess: () => { setNotice('KPI actual value saved.'); void client.invalidateQueries({ queryKey: ['performance-cycle-kpis', selectedCycle] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'KPI actual value was not saved.') });
  const reviewKpi = useMutation({ mutationFn: (id: string) => api(`/api/v1/performance/kpis/${encodeURIComponent(id)}/review`, { method: 'POST', body: JSON.stringify({ reviewer_comments: reviewNotes[id]?.trim() || null }) }), onSuccess: () => { setNotice('KPI review saved.'); void client.invalidateQueries({ queryKey: ['performance-cycle-kpis', selectedCycle] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'KPI review was not saved.') });
  const submitCycle = useMutation({ mutationFn: () => api(`/api/v1/performance/cycles/${encodeURIComponent(selectedCycle)}/submit`, { method: 'POST', body: '{}' }), onSuccess: () => { setNotice('Cycle submitted for review.'); void client.invalidateQueries({ queryKey: ['performance-cycle-kpis', selectedCycle] }); void client.invalidateQueries({ queryKey: ['performance-cycles'] }); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Cycle was not submitted.') });
  const records = rows(kpis.data?.data);
  return <div className="role-task-workspace">
    <section className="glass-card employee-data-card"><p role="note" className="status"><strong>KPI rules are pending Director approval.</strong> Templates and cycles here are configuration only — this is not live KPI scoring, and no appraisal outcome is calculated from it yet.</p></section>
    {canManageConfig && <section className="glass-card employee-data-card"><h2>Performance configuration</h2><p>Create draft KPI templates and cycles before activating or opening them.</p>
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); createTemplate.mutate(); }}><h3>Create KPI template</h3><label>Code<input required maxLength={48} pattern="[A-Za-z0-9_-]+" value={templateForm.code} onChange={(event) => setTemplateForm((current) => ({ ...current, code: event.target.value }))} /></label><label>Name<input required maxLength={160} value={templateForm.name} onChange={(event) => setTemplateForm((current) => ({ ...current, name: event.target.value }))} /></label><label>Measurement<select required value={templateForm.measurement_type} onChange={(event) => setTemplateForm((current) => ({ ...current, measurement_type: event.target.value }))}><option value="">Choose measurement type</option><option value="numeric">Numeric</option><option value="boolean">Boolean</option><option value="percentage">Percentage</option></select></label><label>Unit (optional)<input maxLength={48} value={templateForm.unit} onChange={(event) => setTemplateForm((current) => ({ ...current, unit: event.target.value }))} /></label><label>Default target (optional)<input type="number" min="0" step="any" value={templateForm.default_target} onChange={(event) => setTemplateForm((current) => ({ ...current, default_target: event.target.value }))} /></label><label className="role-form-full">Description<textarea maxLength={5000} value={templateForm.description} onChange={(event) => setTemplateForm((current) => ({ ...current, description: event.target.value }))} /></label><button disabled={createTemplate.isPending}>Save template draft</button></form>
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); createCycle.mutate(); }}><h3>Create performance cycle</h3><label>Code<input required maxLength={48} pattern="[A-Za-z0-9_-]+" value={cycleForm.code} onChange={(event) => setCycleForm((current) => ({ ...current, code: event.target.value }))} /></label><label>Name<input required maxLength={160} value={cycleForm.name} onChange={(event) => setCycleForm((current) => ({ ...current, name: event.target.value }))} /></label><label>Cycle starts<input required type="date" value={cycleForm.starts_on} onChange={(event) => setCycleForm((current) => ({ ...current, starts_on: event.target.value }))} /></label><label>Cycle ends<input required type="date" min={cycleForm.starts_on || undefined} value={cycleForm.ends_on} onChange={(event) => setCycleForm((current) => ({ ...current, ends_on: event.target.value }))} /></label><label>Appraisal window starts (optional)<input type="date" value={cycleForm.appraisal_window_starts_on} onChange={(event) => setCycleForm((current) => ({ ...current, appraisal_window_starts_on: event.target.value }))} /></label><label>Appraisal window ends (optional)<input type="date" min={cycleForm.appraisal_window_starts_on || undefined} value={cycleForm.appraisal_window_ends_on} onChange={(event) => setCycleForm((current) => ({ ...current, appraisal_window_ends_on: event.target.value }))} /></label><label className="role-form-full">Score weights (optional)<textarea placeholder={'{"quality": 40, "delivery": 60}'} value={cycleForm.score_component_weights} onChange={(event) => setCycleForm((current) => ({ ...current, score_component_weights: event.target.value }))} /></label><button disabled={createCycle.isPending}>Save cycle draft</button></form>
    </section>}
    <section className="glass-card employee-data-card"><h2>Templates and cycles</h2>
      {!canManageConfig && <p className="status">Templates and appraisal cycles are configured by HR &amp; Admin. Choose a cycle below to assign or review KPIs.</p>}
      {templates.isError && <p role="alert" className="status error">KPI templates are unavailable.</p>}{cycles.isError && <p role="alert" className="status error">Performance cycles are unavailable.</p>}
      <h3>Templates</h3>{templateRows.length === 0 ? <p className="dashboard-empty">No KPI templates configured.</p> : templateRows.map((template) => <div className="role-lifecycle-row" key={String(template.id)}><p className="status">{String(template.name ?? template.code)} · {formatEnumText(String(template.status ?? 'draft'))}{template.code ? ` · Code: ${String(template.code)}` : ''}</p>{canManageConfig && template.status === 'draft' && <><label>Approval reason (min 20 characters)<textarea minLength={20} value={approvalReasons[`template:${String(template.id)}`] ?? ''} onChange={(event) => setApprovalReasons((current) => ({ ...current, [`template:${String(template.id)}`]: event.target.value }))} /></label><button type="button" className="secondary-button" disabled={(approvalReasons[`template:${String(template.id)}`] ?? '').trim().length < 20 || activateTemplate.isPending} onClick={() => activateTemplate.mutate({ id: String(template.id), reason: approvalReasons[`template:${String(template.id)}`].trim() })}>Activate approved template</button></>}</div>)}
      <h3>Cycles</h3>{cycleRows.length === 0 ? <p className="dashboard-empty">No performance cycles configured.</p> : cycleRows.map((cycle) => <div className="role-lifecycle-row" key={String(cycle.id)}><p className="status">{String(cycle.name ?? cycle.code)} · {typeof cycle.starts_on === 'string' ? formatDateOnly(cycle.starts_on) : String(cycle.starts_on ?? '—')} to {typeof cycle.ends_on === 'string' ? formatDateOnly(cycle.ends_on) : String(cycle.ends_on ?? '—')} · {formatEnumText(String(cycle.status ?? 'draft'))}</p>{canManageConfig && cycle.status === 'draft' && <><label>Approval reason (min 20 characters)<textarea minLength={20} value={approvalReasons[`cycle:${String(cycle.id)}`] ?? ''} onChange={(event) => setApprovalReasons((current) => ({ ...current, [`cycle:${String(cycle.id)}`]: event.target.value }))} /></label><button type="button" className="secondary-button" disabled={(approvalReasons[`cycle:${String(cycle.id)}`] ?? '').trim().length < 20 || openCycle.isPending} onClick={() => openCycle.mutate({ id: String(cycle.id), reason: approvalReasons[`cycle:${String(cycle.id)}`].trim() })}>Open approved cycle</button></>}</div>)}
    </section>
    <section className="glass-card employee-data-card"><h2>KPI assignments and review</h2><label className="role-form">Performance cycle<select value={selectedCycle} onChange={(event) => setSelectedCycle(event.target.value)}><option value="">Select a cycle</option>{cycleRows.map((cycle) => <option key={String(cycle.id)} value={String(cycle.id)}>{String(cycle.name)} · {formatEnumText(String(cycle.status ?? 'draft'))}</option>)}</select></label>
      {selectedCycle && <><form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); assignKpi.mutate(); }}><h3>Assign KPI</h3><label>Employee<select required value={assignment.employee_id} onChange={(event) => setAssignment((current) => ({ ...current, employee_id: event.target.value }))} disabled={employees.isPending || employees.isError}><option value="">Choose employee</option>{employeeRows.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)}</option>)}</select></label><label>Template<select required value={assignment.kpi_template_id} onChange={(event) => setAssignment((current) => ({ ...current, kpi_template_id: event.target.value }))}><option value="">Choose active template</option>{templateRows.filter((template) => template.status === 'active').map((template) => <option key={String(template.id)} value={String(template.id)}>{String(template.name)}</option>)}</select></label><label>Target (optional)<input type="number" min="0" step="any" value={assignment.target_value} onChange={(event) => setAssignment((current) => ({ ...current, target_value: event.target.value }))} /></label><label>Weight percent<input required type="number" min="0.001" max="100" step="0.001" value={assignment.weight_percent} onChange={(event) => setAssignment((current) => ({ ...current, weight_percent: event.target.value }))} /></label><button disabled={assignKpi.isPending || employees.isError}>Assign KPI</button></form>
        {kpis.isPending ? <p role="status" className="status">Loading KPI records…</p> : kpis.isError ? <p role="alert" className="status error">Cycle KPI records are unavailable in this workspace.</p> : records.length === 0 ? <p className="dashboard-empty">No KPI records are assigned to this cycle.</p> : <div className="employee-table-wrap"><table><thead><tr><th>KPI</th><th>Employee and target</th><th>Actual / review</th></tr></thead><tbody>{records.map((record) => { const id = String(record.id); return <tr key={id}><td>{String(record.kpi_name ?? record.template_name ?? 'KPI')} · <span className={`role-field role-status-badge status-${String(record.status ?? 'assigned').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(record.status ?? 'assigned'))}</span></td><td>{String(record.employee_name ?? `Employee ${record.employee_id ?? '—'}`)} · Target {String(record.target_value ?? '—')} · Weight {String(record.weight_percent ?? '—')}%</td><td><input aria-label="Actual KPI value" type="number" min="0" step="any" value={actualValues[id] ?? String(record.actual_value ?? '')} onChange={(event) => setActualValues((current) => ({ ...current, [id]: event.target.value }))} /><button type="button" className="secondary-button" disabled={!actualValues[id] || submitActual.isPending} onClick={() => submitActual.mutate({ id, value: actualValues[id] })}>Save actual</button><textarea aria-label="Reviewer comments" value={reviewNotes[id] ?? ''} onChange={(event) => setReviewNotes((current) => ({ ...current, [id]: event.target.value }))} /><button type="button" className="secondary-button" disabled={reviewKpi.isPending} onClick={() => reviewKpi.mutate(id)}>Review KPI</button></td></tr>; })}</tbody></table></div>}
        <button type="button" className="primary-button" disabled={submitCycle.isPending || kpis.isError || records.length === 0} onClick={() => submitCycle.mutate()}>Submit KPI cycle</button></>}
    </section>
    <section className="glass-card employee-data-card"><h2>Performance improvement, action &amp; letter records</h2>
      <PerformanceRecordIssueForm employees={employeeRows} />
      {perfRecords.isPending ? <p role="status" className="status">Loading performance records…</p> : perfRecords.isError ? <p role="alert" className="status error">Performance records are unavailable in this workspace.</p> : perfRecordRows.length === 0 ? <p className="dashboard-empty">No PIP / DAP / CAP / TAP or warning / appraisal / promotion letter records found in your scope.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Record</th><th>Details</th></tr></thead><tbody>{perfRecordRows.map((rec, idx) => <tr key={String(rec.id ?? idx)}><td className="role-record-title">{planTypeLabel(rec.plan_type)} · {extractRowTitle(rec, idx)}</td><td>{cleanSummaryText(rec) || '—'}</td></tr>)}</tbody></table></div>}
    </section>
    {(notice || createTemplate.isError || createCycle.isError || activateTemplate.isError || openCycle.isError || assignKpi.isError || submitActual.isError || reviewKpi.isError || submitCycle.isError) && <p role={createTemplate.isError || createCycle.isError || activateTemplate.isError || openCycle.isError || assignKpi.isError || submitActual.isError || reviewKpi.isError || submitCycle.isError ? 'alert' : 'status'} className={createTemplate.isError || createCycle.isError || activateTemplate.isError || openCycle.isError || assignKpi.isError || submitActual.isError || reviewKpi.isError || submitCycle.isError ? 'status error' : 'status'}>{notice}</p>}
  </div>;
}

function MeetingManagement({ role }: { role: Role }) {
  const client = useQueryClient();
  const timezone = 'Asia/Kolkata';
  const visibility = role === 'HR' || role === 'Admin' ? 'organization' : 'personal';
  const meetingPath = `/api/v1/meetings?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=${encodeURIComponent(timezone)}&per_page=100`;
  const calendarPath = `/api/v1/calendar?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=${encodeURIComponent(timezone)}&visibility=${visibility}`;
  const meetings = useQuery({ queryKey: ['meeting-management-list', role], queryFn: () => api<PagePayload>(meetingPath) });
  const calendar = useQuery({ queryKey: ['meeting-management-calendar', role], queryFn: () => api<PagePayload>(calendarPath) });
  const employeeSource = role === 'HR' || role === 'Admin' ? '/api/v1/employee-directory?status=active&per_page=100' : '/api/v1/organization/chart?per_page=100';
  const employees = useQuery({ queryKey: ['shared', role === 'HR' || role === 'Admin' ? 'employees-active' : 'org-chart'], queryFn: () => api<PagePayload>(employeeSource) });
  const teams = useQuery({ queryKey: ['shared', 'teams-active'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?status=active&per_page=100') });
  const [subject, setSubject] = useState('');
  const [description, setDescription] = useState('');
  const [agenda, setAgenda] = useState('');
  const [startsAt, setStartsAt] = useState('');
  const [endsAt, setEndsAt] = useState('');
  const [meetingType, setMeetingType] = useState('');
  const [teamId, setTeamId] = useState('');
  const [participantIds, setParticipantIds] = useState<string[]>([]);
  const [location, setLocation] = useState('');
  const [privateMeeting, setPrivateMeeting] = useState(true);
  const [cancelId, setCancelId] = useState('');
  const [cancelReason, setCancelReason] = useState('');
  const [notice, setNotice] = useState('');
  const [conflictWarnings, setConflictWarnings] = useState<Row[]>([]);
  const activeEmployees = rows(employees.data?.data).map((e): Row => ({ ...e, id: e.id ?? e.employee_id, name: e.name ?? e.employee_name }));
  const activeTeams = rows(teams.data?.data);
  const meetingRows = rows(meetings.data?.data);
  const create = useMutation({
    mutationFn: () => api<PagePayload>('/api/v1/meetings', { method: 'POST', body: JSON.stringify({
      subject: subject.trim(), description: description.trim() || null, agenda: agenda.trim() || null,
      starts_at: zonedDateTimeToIso(startsAt, timezone), ends_at: zonedDateTimeToIso(endsAt, timezone), timezone,
      meeting_type: meetingType, team_id: teamId ? Number(teamId) : null, is_private: privateMeeting,
      location: location.trim() || null, participants: participantIds.map((id) => ({ employee_id: Number(id), role: 'required' })),
    }) }),
    onSuccess: (response) => {
      const payload = response.data && typeof response.data === 'object' ? response.data as Row : {};
      setConflictWarnings(Array.isArray(payload.conflict_warnings) ? payload.conflict_warnings as Row[] : []);
      setNotice('Meeting saved. Invitations use the shared notification service; the server reports whether conflict warnings were found.');
      setSubject(''); setDescription(''); setAgenda(''); setStartsAt(''); setEndsAt(''); setMeetingType(''); setTeamId(''); setParticipantIds([]); setLocation(''); setPrivateMeeting(true);
      void client.invalidateQueries({ queryKey: ['meeting-management-list'] });
      void client.invalidateQueries({ queryKey: ['meeting-management-calendar'] });
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Meeting was not saved.'),
  });
  const cancel = useMutation({
    mutationFn: () => api(`/api/v1/meetings/${encodeURIComponent(cancelId)}/cancel`, { method: 'POST', body: JSON.stringify({ reason: cancelReason.trim() }) }),
    onSuccess: () => { setNotice('Meeting cancelled by the server. Participants have been notified.'); setCancelId(''); setCancelReason(''); void client.invalidateQueries({ queryKey: ['meeting-management-list'] }); void client.invalidateQueries({ queryKey: ['meeting-management-calendar'] }); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Meeting was not cancelled.'),
  });
  const validRange = startsAt !== '' && endsAt !== '' && startsAt < endsAt;
  const calendarPanel = { title: `${visibility.replaceAll('_', ' ')} calendar events`, endpoint: calendarPath };
  return <div className="role-task-workspace">
    <section className="glass-card employee-data-card">
      <h2>Schedule a meeting</h2>
      <p>Schedule meetings and invite participants. Times are shown in Asia/Kolkata.</p>
      {employees.isError && <p role="alert" className="status error">Active employees could not be loaded. Scheduling is disabled until authorized participant choices are available.</p>}
      {teams.isError && <p className="status">The team list is unavailable. You can still try a meeting without a team audience; the server will check participant scope.</p>}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); setConflictWarnings([]); create.mutate(); }}>
        <label>Subject<input required maxLength={190} value={subject} onChange={(event) => setSubject(event.target.value)} /></label>
        <label>Meeting type<select required value={meetingType} onChange={(event) => setMeetingType(event.target.value)}><option value="">Choose a meeting type</option>{['one_to_one','team','project','appraisal','other'].map((type) => <option key={type} value={type}>{type.replaceAll('_', ' ')}</option>)}</select></label>
        <label>Start time<input required type="datetime-local" value={startsAt} onChange={(event) => setStartsAt(event.target.value)} /></label>
        <label>End time<input required type="datetime-local" min={startsAt || undefined} value={endsAt} onChange={(event) => setEndsAt(event.target.value)} /></label>
        <label>Team (optional)<select value={teamId} onChange={(event) => setTeamId(event.target.value)} disabled={teams.isPending || teams.isError}><option value="">No team audience</option>{activeTeams.map((team) => <option key={String(team.id)} value={String(team.id)}>{String(team.name ?? team.team_name ?? `Team ${team.id}`)}</option>)}</select></label>
        <label>Meeting link or location<input maxLength={255} placeholder="Optional HTTPS link or room" value={location} onChange={(event) => setLocation(event.target.value)} /></label>
        <label className="role-form-full">Participants<select required multiple value={participantIds} onChange={(event) => setParticipantIds(Array.from(event.target.selectedOptions, (option) => option.value))} disabled={employees.isPending || employees.isError}>{activeEmployees.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_name ?? employee.employee_number ?? `Employee ${employee.id}`)}</option>)}</select></label>
        <label className="role-form-full">Agenda<textarea maxLength={10000} value={agenda} onChange={(event) => setAgenda(event.target.value)} /></label>
        <label className="role-form-full">Description<textarea maxLength={10000} value={description} onChange={(event) => setDescription(event.target.value)} /></label>
        <label className="role-checkbox"><input type="checkbox" checked={privateMeeting} onChange={(event) => setPrivateMeeting(event.target.checked)} /> Private event</label>
        <button className="primary-button" disabled={create.isPending || employees.isPending || employees.isError || participantIds.length === 0 || !validRange}>{create.isPending ? 'Saving meeting…' : 'Schedule meeting'}</button>
      </form>
      {notice && <p role={create.isError || cancel.isError ? 'alert' : 'status'} className={create.isError || cancel.isError ? 'status error' : 'status'}>{notice}</p>}
      {conflictWarnings.length > 0 && <div role="status" className="status"><strong>Schedule conflict warnings:</strong><ul className="record-list">{conflictWarnings.map((warning, index) => { const emp = activeEmployees.find((e) => String(e.id) === String(warning.employee_id)); return <li key={`${String(warning.employee_id)}:${index}`}>{String(emp?.name ?? `Employee ${warning.employee_id}`)} has a conflicting meeting.</li>; })}</ul></div>}
    </section>
    <section className="glass-card employee-action-form"><h2>Cancel an upcoming meeting</h2>
      {meetings.isError && <p role="alert" className="status error">Meeting list could not be loaded.</p>}
      <label>Meeting<select value={cancelId} onChange={(event) => setCancelId(event.target.value)} disabled={meetings.isPending || meetings.isError}><option value="">Choose a meeting you can manage</option>{meetingRows.filter((meeting) => meeting.status === 'scheduled').map((meeting) => <option key={String(meeting.id)} value={String(meeting.id)}>{String(meeting.subject ?? 'Meeting')} · {meeting.start_at_utc ? formatTimestamp(String(meeting.start_at_utc)) : 'Time unavailable'}</option>)}</select></label>
      <label>Cancellation reason<textarea required minLength={3} maxLength={1000} value={cancelReason} onChange={(event) => setCancelReason(event.target.value)} /></label>
      <button className="secondary-button" disabled={!cancelId || cancelReason.trim().length < 3 || cancel.isPending || meetings.isError} onClick={() => cancel.mutate()}>{cancel.isPending ? 'Cancelling…' : 'Cancel meeting'}</button>
    </section>
    <DataPanel panel={calendarPanel} data={calendar.data} pending={calendar.isPending} error={calendar.isError} retry={() => void calendar.refetch()} />
    {calendar.isError && <p role="alert" className="status error">Calendar access is unavailable in this workspace. Server authorization remains unchanged.</p>}
  </div>;
}

/** Backend money fields are decimal strings: max 14 integer digits, max 2 decimals. */
export function financeMoneyError(value: string, allowZero = false): string | null {
  const trimmed = value.trim();
  if (!trimmed) return 'Enter an amount.';
  if (!/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/.test(trimmed)) return 'Enter a valid amount with at most 2 decimal places.';
  if (!allowZero && Number(trimmed) <= 0) return 'Amount must be more than zero.';
  return null;
}

export function financeDateRangeError(fromDate: string, toDate: string): string | null {
  if (!fromDate || !toDate) return null;
  if (toDate < fromDate) return 'The To date is before the From date. Fix the range to load the report.';
  const days = (Date.parse(toDate) - Date.parse(fromDate)) / 86_400_000;
  if (days > 366) return 'Date range cannot be longer than 366 days.';
  return null;
}

export function financeExportApi(projectId: string, fromDate: string, toDate: string, format: 'csv' | 'xlsx' | 'pdf'): string {
  const params = new URLSearchParams();
  if (fromDate) params.set('from', fromDate);
  if (toDate) params.set('to', toDate);
  if (format !== 'csv') params.set('format', format);
  const qs = params.toString();
  return `/api/v1/projects/${encodeURIComponent(projectId)}/finance/export${qs ? `?${qs}` : ''}`;
}

/**
 * The budget endpoint always overwrites approved_budget (present + nullable),
 * so a blank field must resend the current budget instead of null — otherwise
 * saving only an expected revenue would silently clear the approved budget.
 */
export function financeBudgetPayload(
  form: { approved_budget: string; expected_revenue: string; reason: string },
  currentApprovedBudget: unknown,
): { approved_budget: string | null; expected_revenue?: string; reason: string } {
  return {
    approved_budget: form.approved_budget.trim() || (currentApprovedBudget == null ? null : String(currentApprovedBudget)),
    ...(form.expected_revenue.trim() ? { expected_revenue: form.expected_revenue.trim() } : {}),
    reason: form.reason.trim(),
  };
}

export function allocationPercentError(value: string): string | null {
  const trimmed = value.trim();
  if (!/^\d+$/.test(trimmed)) return 'Allocation must be a whole number between 1 and 100.';
  const percent = Number(trimmed);
  if (percent < 1 || percent > 100) return 'Allocation must be between 1% and 100%.';
  return null;
}

export function ManagerProjectFinance({ role = 'Manager' }: { role?: Role }) {
  const location = useLocation();
  const requestedProjectId = new URLSearchParams(location.search).get('project_id') ?? '';
  return <ManagerProjectFinanceContent key={requestedProjectId} role={role} requestedProjectId={requestedProjectId} />;
}

function ManagerProjectFinanceContent({ role, requestedProjectId }: { role: Role; requestedProjectId: string }) {
  const client = useQueryClient();
  const projects = useQuery({ queryKey: ['manager-finance-projects'], queryFn: () => api<PagePayload>('/api/v1/projects?per_page=100') });
  const categories = useQuery({ queryKey: ['finance-expense-categories'], queryFn: () => api<PagePayload>('/api/v1/finance/expense-categories') });
  const vendors = useQuery({ queryKey: ['finance-vendors'], queryFn: () => api<PagePayload>('/api/v1/finance/vendors') });
  const available = rows(projects.data?.data);
  const [projectId, setProjectId] = useState(requestedProjectId);
  const [fromDate, setFromDate] = useState('');
  const [toDate, setToDate] = useState('');
  const [notice, setNoticeState] = useState<{ text: string; error: boolean }>({ text: '', error: false });
  const setNotice = (text: string) => setNoticeState({ text, error: false });
  const setNoticeError = (text: string) => setNoticeState({ text, error: true });
  const [adminNotice, setAdminNoticeState] = useState<{ text: string; error: boolean }>({ text: '', error: false });
  const setAdminNotice = (text: string) => setAdminNoticeState({ text, error: false });
  const setAdminNoticeError = (text: string) => setAdminNoticeState({ text, error: true });

  const [vendorForm, setVendorForm] = useState({ vendor_code: '', name: '', email: '' });
  const createVendor = useMutation({ mutationFn: () => api('/api/v1/finance/vendors', { method: 'POST', body: JSON.stringify({ vendor_code: vendorForm.vendor_code.trim(), name: vendorForm.name.trim(), email: vendorForm.email.trim() || null }) }), onSuccess: () => { setAdminNotice('Vendor added to vendor master.'); setVendorForm({ vendor_code: '', name: '', email: '' }); void client.invalidateQueries({ queryKey: ['finance-vendors'] }); }, onError: (e) => setAdminNoticeError(e instanceof ApiError ? e.message : 'Vendor creation failed.') });

  const [allocForm, setAllocForm] = useState({ category_id: '', method: 'equal', reason: '' });
  const updateAllocMethod = useMutation({ mutationFn: () => api(`/api/v1/finance/expense-categories/${encodeURIComponent(allocForm.category_id)}/allocation-method`, { method: 'PATCH', body: JSON.stringify({ allocation_method: allocForm.method, reason: allocForm.reason.trim() }) }), onSuccess: () => { setAdminNotice('Fixed expense allocation method updated.'); setAllocForm({ category_id: '', method: 'equal', reason: '' }); void client.invalidateQueries({ queryKey: ['finance-expense-categories'] }); }, onError: (e) => setAdminNoticeError(e instanceof ApiError ? e.message : 'Allocation method update failed.') });

  const [lockForm, setLockForm] = useState({ period_month: '', reason: '' });
  const lockPeriod = useMutation({ mutationFn: () => api('/api/v1/finance/periods/lock', { method: 'POST', body: JSON.stringify({ period_month: lockForm.period_month, reason: lockForm.reason.trim() }) }), onSuccess: () => { setAdminNotice(`Period ${lockForm.period_month} locked.`); setLockForm({ period_month: '', reason: '' }); }, onError: (e) => setAdminNoticeError(e instanceof ApiError ? e.message : 'Period lock failed.') });

  const [budgetForm, setBudgetForm] = useState({ approved_budget: '', expected_revenue: '', reason: '' });
  const updateBudget = useMutation({ mutationFn: () => api(`/api/v1/projects/${encodeURIComponent(projectId)}/finance/budget`, { method: 'PATCH', body: JSON.stringify(financeBudgetPayload(budgetForm, finance?.approved_budget)) }), onSuccess: () => { setNotice('Project budget and expected revenue updated.'); setBudgetForm({ approved_budget: '', expected_revenue: '', reason: '' }); void client.invalidateQueries({ queryKey: ['manager-project-finance', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Budget update failed.') });

  const [sharedForm, setSharedForm] = useState({ expense_category_id: '', expense_date: '', amount: '', description: '' });
  const submitSharedFixed = useMutation({ mutationFn: () => api('/api/v1/finance/expenses', { method: 'POST', body: JSON.stringify({ project_id: null, expense_category_id: Number(sharedForm.expense_category_id), expense_date: sharedForm.expense_date, amount: sharedForm.amount, description: sharedForm.description.trim() }) }), onSuccess: () => { setAdminNotice('Shared fixed expense submitted for approval.'); setSharedForm({ expense_category_id: '', expense_date: '', amount: '', description: '' }); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setAdminNoticeError(e instanceof ApiError ? e.message : 'Shared expense submission failed.') });

  const allocateEmployeeCosts = useMutation({ mutationFn: async (entryIds: number[]) => { for (let i = 0; i < entryIds.length; i += 100) { await api(`/api/v1/projects/${encodeURIComponent(projectId)}/finance/employee-cost-allocations`, { method: 'POST', body: JSON.stringify({ tcr_entry_ids: entryIds.slice(i, i + 100) }) }); } }, onSuccess: () => { setNotice('Employee TCR costs calculated and allocated.'); void client.invalidateQueries({ queryKey: ['manager-project-finance', projectId] }); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Employee cost allocation failed.') });

  const [splitProjectIds, setSplitProjectIds] = useState<string[]>([]);
  const allocateShared = useMutation({ mutationFn: (expenseId: string) => api(`/api/v1/finance/expenses/${encodeURIComponent(expenseId)}/allocations`, { method: 'POST', body: JSON.stringify({ allocations: splitProjectIds.map((pid) => ({ project_id: Number(pid) })) }) }), onSuccess: () => { setNotice('Shared fixed expense allocated across selected projects.'); setSplitProjectIds([]); void client.invalidateQueries({ queryKey: ['manager-project-finance', projectId] }); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Shared expense allocation failed.') });
  const rangeQs = `${fromDate ? `from=${encodeURIComponent(fromDate)}` : ''}${fromDate && toDate ? '&' : ''}${toDate ? `to=${encodeURIComponent(toDate)}` : ''}`;
  const rangeError = financeDateRangeError(fromDate, toDate);
  const report = useQuery({ queryKey: ['manager-project-finance', projectId, fromDate, toDate], enabled: Boolean(projectId) && !rangeError, queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/finance${rangeQs ? `?${rangeQs}` : ''}`) });
  const details = useQuery({ queryKey: ['manager-project-finance-details', projectId, fromDate, toDate], enabled: Boolean(projectId) && !rangeError, queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/finance/details${rangeQs ? `?${rangeQs}` : ''}`) });
  const finance = report.data?.data && typeof report.data.data === 'object' ? report.data.data as Row : null;
  const detailData = details.data?.data && typeof details.data.data === 'object' ? details.data.data as Record<string, unknown> : null;
  const currency = String(finance?.currency ?? 'INR');
  const projectInfo = finance?.project && typeof finance.project === 'object' ? finance.project as Row : null;
  const periodInfo = finance?.period && typeof finance.period === 'object' ? finance.period as Row : null;
  const aging = finance?.receivables_aging && typeof finance.receivables_aging === 'object' ? finance.receivables_aging as Row : null;

  const [revForm, setRevForm] = useState({ revenue_type: 'earned', amount: '', recognized_on: '', description: '' });
  const submitRev = useMutation({ mutationFn: () => api(`/api/v1/projects/${encodeURIComponent(projectId)}/finance/revenue-records`, { method: 'POST', body: JSON.stringify({ ...revForm, amount: revForm.amount.trim(), description: revForm.description.trim() }) }), onSuccess: () => { setNotice('Revenue record submitted for approval.'); setRevForm({ revenue_type: 'earned', amount: '', recognized_on: '', description: '' }); void client.invalidateQueries({ queryKey: ['manager-project-finance', projectId] }); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Revenue submission failed.') });

  const [invForm, setInvForm] = useState({ invoice_number: '', issued_on: '', due_on: '', amount_before_tax: '', tax_amount: '' });
  const submitInv = useMutation({ mutationFn: () => api(`/api/v1/projects/${encodeURIComponent(projectId)}/finance/invoices`, { method: 'POST', body: JSON.stringify({ ...invForm, invoice_number: invForm.invoice_number.trim(), amount_before_tax: invForm.amount_before_tax.trim(), due_on: invForm.due_on || null, ...(invForm.tax_amount ? { tax_amount: invForm.tax_amount } : {}) }) }), onSuccess: () => { setNotice('Invoice submitted for approval.'); setInvForm({ invoice_number: '', issued_on: '', due_on: '', amount_before_tax: '', tax_amount: '' }); void client.invalidateQueries({ queryKey: ['manager-project-finance', projectId] }); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Invoice submission failed.') });

  const [payForm, setPayForm] = useState({ invoice_id: '', amount: '', paid_on: '', payment_reference: '' });
  const submitPay = useMutation({ mutationFn: () => api(`/api/v1/projects/${encodeURIComponent(projectId)}/finance/invoices/${encodeURIComponent(payForm.invoice_id)}/payments`, { method: 'POST', body: JSON.stringify({ amount: payForm.amount, paid_on: payForm.paid_on, payment_reference: payForm.payment_reference.trim() || null, idempotency_key: `pay-${payForm.invoice_id}-${Date.now()}-${Math.random().toString(36).slice(2, 10)}` }) }), onSuccess: () => { setNotice('Payment recorded in invoice ledger.'); setPayForm({ invoice_id: '', amount: '', paid_on: '', payment_reference: '' }); void client.invalidateQueries({ queryKey: ['manager-project-finance', projectId] }); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Payment recording failed.') });

  const [expForm, setExpForm] = useState({ expense_category_id: '', vendor_id: '', vendor_invoice_number: '', expense_date: '', amount: '', description: '' });
  const submitExp = useMutation({ mutationFn: () => api('/api/v1/finance/expenses', { method: 'POST', body: JSON.stringify({ project_id: Number(projectId), expense_category_id: Number(expForm.expense_category_id), vendor_id: expForm.vendor_id ? Number(expForm.vendor_id) : null, vendor_invoice_number: expForm.vendor_id ? expForm.vendor_invoice_number.trim() || null : null, expense_date: expForm.expense_date, amount: expForm.amount, description: expForm.description.trim() }) }), onSuccess: () => { setNotice('Expense submitted for approval.'); setExpForm({ expense_category_id: '', vendor_id: '', vendor_invoice_number: '', expense_date: '', amount: '', description: '' }); void client.invalidateQueries({ queryKey: ['manager-project-finance', projectId] }); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Expense submission failed.') });

  const markVendorPaid = useMutation({ mutationFn: ({ expenseId, paid_on }: { expenseId: string; paid_on: string }) => api(`/api/v1/finance/expenses/${encodeURIComponent(expenseId)}/payment`, { method: 'PATCH', body: JSON.stringify({ payment_status: 'paid', paid_on, reason: 'Settled vendor bill' }) }), onSuccess: () => { setNotice('Vendor expense marked as paid.'); void client.invalidateQueries({ queryKey: ['manager-project-finance-details', projectId] }); }, onError: (e) => setNoticeError(e instanceof ApiError ? e.message : 'Vendor payment update failed.') });

  const moneyKeys: Array<[string, string]> = [
    ['contract_value', 'Contract value'],
    ['approved_budget', 'Approved budget'],
    ['earned_revenue', 'Revenue earned'],
    ['invoiced_revenue', 'Invoiced revenue'],
    ['cash_received', 'Cash received'],
    ['outstanding_receivables', 'Outstanding receivables'],
    ['employee_cost', 'Employee cost'],
    ['fixed_expenses', 'Fixed expenses'],
    ['vendor_expenses', 'Vendor cost'],
    ['other_expenses', 'Other expenses'],
    ['total_project_cost', 'Total project cost'],
    ['profit', 'Profit / Loss'],
  ];
  const invoiceList = rows(detailData?.invoices);
  const paymentList = rows(detailData?.payments);
  const expenseList = rows(detailData?.expenses);
  const empCostList = rows(detailData?.employee_costs);
  const unallocatedTcrList = rows(detailData?.unallocated_tcr_entries);
  const unallocatedSharedList = rows(detailData?.unallocated_shared_expenses);
  const revenueList = rows(detailData?.revenue_records);
  const detailRecordCount = revenueList.length + invoiceList.length + paymentList.length + expenseList.length + empCostList.length;
  const sumAmounts = (list: Row[], key: string) => list.reduce((total, row) => total + (Number(row[key]) || 0), 0);

  return <div className="role-task-workspace finance-page"><section className="glass-card"><h2>Project finance</h2><p>Select a project to inspect its financial metrics, drill down into revenue, invoices, payments and expenses, submit new records, or export the report.</p>
    {projects.isError && <p role="alert" className="status error">Project list is unavailable. <button type="button" className="secondary-button" onClick={() => void projects.refetch()}>Retry</button></p>}
    {categories.isError && <p role="alert" className="status error">Expense categories could not be loaded, so expense forms cannot be submitted. <button type="button" className="secondary-button" onClick={() => void categories.refetch()}>Retry</button></p>}
    {vendors.isError && <p role="alert" className="status error">Vendor list could not be loaded. <button type="button" className="secondary-button" onClick={() => void vendors.refetch()}>Retry</button></p>}
    <div className="role-form role-form-grid role-filter-bar"><label>Project<select value={projectId} disabled={projects.isPending} onChange={(event) => { setProjectId(event.target.value); setNoticeState({ text: '', error: false }); setSplitProjectIds([]); }}><option value="">{projects.isPending ? 'Loading projects…' : 'Select a project'}</option>{available.map((project) => <option key={String(project.id)} value={String(project.id)}>{String(project.name ?? project.code ?? project.id)}</option>)}</select></label><label>From<input type="date" value={fromDate} onChange={(e) => setFromDate(e.target.value)} /></label><label>To<input type="date" min={fromDate || undefined} value={toDate} onChange={(e) => setToDate(e.target.value)} /></label>{(fromDate || toDate) && <button type="button" className="secondary-button finance-clear-range" onClick={() => { setFromDate(''); setToDate(''); }}>Clear dates</button>}</div>
    {rangeError && <p role="alert" className="status error">{rangeError}</p>}
    {!projects.isPending && !projects.isError && available.length === 0 && <p className="dashboard-empty">No projects are available in this workspace yet. Create a project first, then its finance report will appear here.</p>}
    {!projectId && available.length > 0 && <p className="dashboard-empty">Choose a project above to see its revenue, invoices, expenses and employee cost.</p>}
    {report.isPending && projectId && <p role="status" className="status">Loading authorized project financial report…</p>}
    {report.isError && <p role="alert" className="status error">Financial report could not be loaded for this project or workspace. <button type="button" className="secondary-button" onClick={() => void report.refetch()}>Retry</button></p>}
    {finance && <div className="role-preview">
      {projectInfo && <p className="status"><strong>{String(projectInfo.name ?? 'Project')}</strong> ({String(projectInfo.code ?? '')}){periodInfo?.from || periodInfo?.to ? ` · ${periodInfo.from ? formatDateOnly(String(periodInfo.from)) : 'Start'} to ${periodInfo.to ? formatDateOnly(String(periodInfo.to)) : 'Present'}` : ''} · Work completed: <strong>{String(finance.work_completed_percent ?? 0)}%</strong> {finance.over_budget ? <span className="role-field role-status-badge status-rejected">OVER BUDGET</span> : null}</p>}
      <div className="employee-actions finance-export-actions"><span className="finance-export-label">Export report:</span>{(['csv', 'xlsx', 'pdf'] as const).map((format) => <a key={format} className="secondary-button" href={financeExportApi(projectId, fromDate, toDate, format)} target="_blank" rel="noreferrer">{format.toUpperCase()}</a>)}</div>
      <dl className="dashboard-metrics">
        {moneyKeys.map(([key, label]) => {
          const val = finance[key];
          if (val === undefined) return null;
          const isLoss = key === 'profit' && Number(val) < 0;
          return <div className="dashboard-metric" key={key}><dt>{label}</dt><dd className={isLoss ? 'status error' : undefined}>{val === null ? 'Not configured' : formatCurrencyAmount(val as string | number, currency)}</dd></div>;
        })}
        <div className="dashboard-metric"><dt>Profit margin</dt><dd>{finance.profit_margin_percent != null ? `${String(finance.profit_margin_percent)}%` : formatEnumText(String(finance.profit_margin_status ?? 'Unavailable'))}</dd></div>
        <div className="dashboard-metric"><dt>Budget utilization</dt><dd>{finance.budget_utilization_percent != null ? `${String(finance.budget_utilization_percent)}%` : formatEnumText(String(finance.budget_utilization_status ?? 'Unavailable'))}</dd></div>
        {aging && <div className="dashboard-metric finance-aging"><dt>Receivables aging</dt><dd><span>0–30 days<strong>{formatCurrencyAmount(String(aging.bucket_0_30 ?? '0'), currency)}</strong></span><span>31–60 days<strong>{formatCurrencyAmount(String(aging.bucket_31_60 ?? '0'), currency)}</strong></span><span>61+ days<strong>{formatCurrencyAmount(String(aging.bucket_61_plus ?? '0'), currency)}</strong></span></dd></div>}
      </dl>
      {notice.text && <p role={notice.error ? 'alert' : 'status'} className={notice.error ? 'status error finance-notice' : 'status finance-notice'}>{notice.text}</p>}
      {role === 'Admin' && <div className="role-form role-form-grid"><h3>Update budget &amp; expected revenue</h3><p className="finance-hint role-form-full">Current approved budget: {finance.approved_budget == null ? 'not configured' : formatCurrencyAmount(finance.approved_budget as string | number, currency)}. Leave a field blank to keep its current value — blank never clears the budget. A reason (3+ characters) is required.</p><label>Approved budget<input type="number" step="0.01" min="0" value={budgetForm.approved_budget} onChange={(e) => setBudgetForm((s) => ({ ...s, approved_budget: e.target.value }))} /></label><label>Expected revenue (optional)<input type="number" step="0.01" min="0" value={budgetForm.expected_revenue} onChange={(e) => setBudgetForm((s) => ({ ...s, expected_revenue: e.target.value }))} /></label><label className="role-form-full">Reason<input maxLength={1000} value={budgetForm.reason} onChange={(e) => setBudgetForm((s) => ({ ...s, reason: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={updateBudget.isPending || budgetForm.reason.trim().length < 3 || (!budgetForm.approved_budget.trim() && !budgetForm.expected_revenue.trim()) || (budgetForm.approved_budget.trim() !== '' && financeMoneyError(budgetForm.approved_budget, true) !== null) || (budgetForm.expected_revenue.trim() !== '' && financeMoneyError(budgetForm.expected_revenue, true) !== null)} onClick={() => updateBudget.mutate()}>Save budget</button></div>}
      {role === 'Admin' && <div className="role-form role-form-grid"><h3>Submit revenue record</h3><label>Type<select value={revForm.revenue_type} onChange={(e) => setRevForm((s) => ({ ...s, revenue_type: e.target.value }))}><option value="earned">Earned revenue</option><option value="contract_value">Contract value</option></select></label><label>Amount<input type="number" step="0.01" min="0.01" value={revForm.amount} onChange={(e) => setRevForm((s) => ({ ...s, amount: e.target.value }))} /></label><label>Date<input type="date" value={revForm.recognized_on} onChange={(e) => setRevForm((s) => ({ ...s, recognized_on: e.target.value }))} /></label><label className="role-form-full">Description (min 3 characters)<input maxLength={2000} value={revForm.description} onChange={(e) => setRevForm((s) => ({ ...s, description: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={submitRev.isPending || financeMoneyError(revForm.amount) !== null || !revForm.recognized_on || revForm.description.trim().length < 3} onClick={() => submitRev.mutate()}>Submit revenue</button></div>}
      {role === 'Admin' && <div className="role-form role-form-grid"><h3>Create invoice (auto-tax if blank)</h3><label>Invoice #<input maxLength={80} value={invForm.invoice_number} onChange={(e) => setInvForm((s) => ({ ...s, invoice_number: e.target.value }))} /></label><label>Issued on<input type="date" value={invForm.issued_on} onChange={(e) => setInvForm((s) => ({ ...s, issued_on: e.target.value }))} /></label><label>Amount before tax<input type="number" step="0.01" min="0.01" value={invForm.amount_before_tax} onChange={(e) => setInvForm((s) => ({ ...s, amount_before_tax: e.target.value }))} /></label><label>Tax amount (optional)<input type="number" step="0.01" min="0" value={invForm.tax_amount} onChange={(e) => setInvForm((s) => ({ ...s, tax_amount: e.target.value }))} /></label><label>Due on (optional)<input type="date" min={invForm.issued_on || undefined} value={invForm.due_on} onChange={(e) => setInvForm((s) => ({ ...s, due_on: e.target.value }))} /></label><p className="finance-hint role-form-full">Leave tax blank to auto-calculate it. Due date cannot be before the issued date.</p><button type="button" className="secondary-button" disabled={submitInv.isPending || !invForm.invoice_number.trim() || !invForm.issued_on || financeMoneyError(invForm.amount_before_tax) !== null || (invForm.tax_amount.trim() !== '' && financeMoneyError(invForm.tax_amount, true) !== null) || (invForm.due_on !== '' && invForm.due_on < invForm.issued_on)} onClick={() => submitInv.mutate()}>Submit invoice</button></div>}
      {role === 'Admin' && invoiceList.length > 0 && <div className="role-form role-form-grid"><h3>Record invoice payment</h3><label>Invoice<select value={payForm.invoice_id} onChange={(e) => setPayForm((s) => ({ ...s, invoice_id: e.target.value }))}><option value="">Select invoice</option>{invoiceList.filter((i) => ['issued', 'partially_paid', 'overdue'].includes(String(i.status))).map((i) => <option key={String(i.id)} value={String(i.id)}>{String(i.invoice_number)} ({formatCurrencyAmount(Number(i.amount_before_tax) + Number(i.tax_amount), currency)})</option>)}</select></label><label>Amount<input type="number" step="0.01" min="0.01" value={payForm.amount} onChange={(e) => setPayForm((s) => ({ ...s, amount: e.target.value }))} /></label><label>Paid on<input type="date" value={payForm.paid_on} onChange={(e) => setPayForm((s) => ({ ...s, paid_on: e.target.value }))} /></label><label>Reference (optional)<input maxLength={120} value={payForm.payment_reference} onChange={(e) => setPayForm((s) => ({ ...s, payment_reference: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={submitPay.isPending || !payForm.invoice_id || financeMoneyError(payForm.amount) !== null || !payForm.paid_on} onClick={() => submitPay.mutate()}>Record payment</button></div>}
      <div className="role-form role-form-grid"><h3>Submit expense / vendor bill</h3><label>Category<select value={expForm.expense_category_id} onChange={(e) => setExpForm((s) => ({ ...s, expense_category_id: e.target.value }))}><option value="">Choose category</option>{rows(categories.data?.data).filter((c) => c.cost_class !== 'employee').map((c) => <option key={String(c.id)} value={String(c.id)}>{String(c.name)} ({String(c.cost_class)})</option>)}</select></label><label>Vendor (for vendor bills)<select value={expForm.vendor_id} onChange={(e) => setExpForm((s) => ({ ...s, vendor_id: e.target.value, vendor_invoice_number: e.target.value ? s.vendor_invoice_number : '' }))}><option value="">None</option>{rows(vendors.data?.data).map((v) => <option key={String(v.id)} value={String(v.id)}>{String(v.name)}</option>)}</select></label><label>Vendor invoice #<input maxLength={100} disabled={!expForm.vendor_id} placeholder={expForm.vendor_id ? 'Vendor bill number' : 'Select a vendor first'} value={expForm.vendor_invoice_number} onChange={(e) => setExpForm((s) => ({ ...s, vendor_invoice_number: e.target.value }))} /></label><label>Date<input type="date" value={expForm.expense_date} onChange={(e) => setExpForm((s) => ({ ...s, expense_date: e.target.value }))} /></label><label>Amount<input type="number" step="0.01" min="0.01" value={expForm.amount} onChange={(e) => setExpForm((s) => ({ ...s, amount: e.target.value }))} /></label><label className="role-form-full">Description (min 3 characters)<input maxLength={500} value={expForm.description} onChange={(e) => setExpForm((s) => ({ ...s, description: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={submitExp.isPending || categories.isError || !expForm.expense_category_id || !expForm.expense_date || financeMoneyError(expForm.amount) !== null || expForm.description.trim().length < 3} onClick={() => submitExp.mutate()}>Submit expense</button></div>
      {details.isPending && <p role="status" className="status">Loading revenue, invoice, payment and expense records…</p>}
      {details.isError && <p role="alert" className="status error">Record details could not be loaded. <button type="button" className="secondary-button" onClick={() => void details.refetch()}>Retry</button></p>}
      {detailData && !details.isPending && detailRecordCount === 0 && unallocatedTcrList.length === 0 && unallocatedSharedList.length === 0 && <p className="dashboard-empty">No revenue, invoice, payment, expense or employee-cost records for this project in the selected period.</p>}
      {revenueList.length > 0 && <><h3>Revenue records ({revenueList.length})</h3><div className="employee-table-wrap finance-table-wrap"><table><thead><tr><th scope="col">Date</th><th scope="col">Type</th><th scope="col" className="finance-num">Amount</th><th scope="col">Description</th><th scope="col">Status</th></tr></thead><tbody>{revenueList.map((rev) => <tr key={String(rev.id)}><td>{formatDateOnly(String(rev.recognized_on))}</td><td>{formatEnumText(String(rev.revenue_type))}</td><td className="finance-num">{formatCurrencyAmount(String(rev.amount), currency)}</td><td>{String(rev.description ?? '—')}</td><td><span className={`role-field role-status-badge status-${String(rev.status).toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(rev.status))}</span></td></tr>)}</tbody></table></div></>}
      {invoiceList.length > 0 && <><h3>Invoices ({invoiceList.length}) · total {formatCurrencyAmount(sumAmounts(invoiceList, 'amount_before_tax') + sumAmounts(invoiceList, 'tax_amount'), currency)}</h3><div className="employee-table-wrap finance-table-wrap"><table><thead><tr><th scope="col">Invoice #</th><th scope="col">Issued</th><th scope="col">Due</th><th scope="col" className="finance-num">Before tax</th><th scope="col" className="finance-num">Tax</th><th scope="col" className="finance-num">Total</th><th scope="col">Status</th></tr></thead><tbody>{invoiceList.map((inv) => <tr key={String(inv.id)}><td>{String(inv.invoice_number)}</td><td>{formatDateOnly(String(inv.issued_on))}</td><td>{inv.due_on ? formatDateOnly(String(inv.due_on)) : '—'}</td><td className="finance-num">{formatCurrencyAmount(String(inv.amount_before_tax), currency)}</td><td className="finance-num">{formatCurrencyAmount(String(inv.tax_amount), currency)}</td><td className="finance-num"><strong>{formatCurrencyAmount((Number(inv.amount_before_tax) || 0) + (Number(inv.tax_amount) || 0), currency)}</strong></td><td><span className={`role-field role-status-badge status-${String(inv.status).toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(inv.status))}</span></td></tr>)}</tbody></table></div></>}
      {paymentList.length > 0 && <><h3>Payment ledger ({paymentList.length})</h3><div className="employee-table-wrap finance-table-wrap"><table><thead><tr><th>Invoice #</th><th>Date</th><th>Type</th><th>Amount</th><th>Reference</th></tr></thead><tbody>{paymentList.map((p) => <tr key={String(p.id)}><td>{String(p.invoice_number)}</td><td>{formatDateOnly(String(p.paid_on))}</td><td>{formatEnumText(String(p.entry_type))}</td><td className="finance-num">{formatCurrencyAmount(String(p.amount), currency)}</td><td>{String(p.payment_reference ?? '—')}</td></tr>)}</tbody></table></div></>}
      {expenseList.length > 0 && <><h3>Expenses &amp; vendor bills ({expenseList.length}) · total {formatCurrencyAmount(sumAmounts(expenseList, 'amount'), currency)}</h3><div className="employee-table-wrap finance-table-wrap"><table><thead><tr><th>Date</th><th>Category</th><th>Vendor / Desc</th><th>Amount</th><th>Approval</th><th>Payment</th></tr></thead><tbody>{expenseList.map((ex) => <tr key={String(ex.id)}><td>{formatDateOnly(String(ex.expense_date))}</td><td>{String(ex.category_name)}</td><td>{ex.vendor_name ? <strong>{String(ex.vendor_name)}: </strong> : null}{String(ex.description)}</td><td className="finance-num">{formatCurrencyAmount(String(ex.amount), currency)}</td><td><span className={`role-field role-status-badge status-${String(ex.approval_status).toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(ex.approval_status))}</span></td><td><span className={`role-field role-status-badge status-${String(ex.payment_status).toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(ex.payment_status))}</span> {ex.approval_status === 'approved' && ex.payment_status === 'unpaid' && ex.cost_class === 'vendor' ? <button type="button" className="secondary-button" disabled={markVendorPaid.isPending} onClick={() => { if (window.confirm(`Mark this vendor bill as paid today (${formatDateOnly(today())})?`)) markVendorPaid.mutate({ expenseId: String(ex.id), paid_on: today() }); }}>Mark paid today</button> : null}</td></tr>)}</tbody></table></div></>}
      {empCostList.length > 0 && <><h3>Employee cost allocations ({empCostList.length}) · total {formatCurrencyAmount(sumAmounts(empCostList, 'allocated_cost'), currency)}</h3><div className="employee-table-wrap finance-table-wrap"><table><thead><tr><th>Employee</th><th>Work date</th><th>Minutes</th><th>Hourly rate</th><th>Allocated cost</th></tr></thead><tbody>{empCostList.map((ec) => <tr key={String(ec.id)}><td>{String(ec.employee_name)}</td><td>{formatDateOnly(String(ec.work_date))}</td><td className="finance-num">{String(ec.approved_minutes)}</td><td className="finance-num">{formatCurrencyAmount(String(ec.hourly_cost_rate), currency)}</td><td className="finance-num">{formatCurrencyAmount(String(ec.allocated_cost), currency)}</td></tr>)}</tbody></table></div></>}
      {role === 'Admin' && unallocatedTcrList.length > 0 && <div className="role-form role-form-grid"><h3>Allocate approved TCR employee costs ({unallocatedTcrList.length} pending)</h3><p className="status role-form-full">Approved TCR entries awaiting salary-basis cost snapshot for this project.</p><button type="button" className="primary-button" disabled={allocateEmployeeCosts.isPending} onClick={() => allocateEmployeeCosts.mutate(unallocatedTcrList.map((t) => Number(t.id)))}>{allocateEmployeeCosts.isPending ? 'Allocating…' : `Allocate all ${unallocatedTcrList.length} approved TCR costs`}</button></div>}
      {role === 'Admin' && unallocatedSharedList.length > 0 && <div className="role-form role-form-grid"><h3>Allocate shared fixed expenses ({unallocatedSharedList.length} pending)</h3><label className="role-form-full">Select projects to split across (Ctrl/Cmd-click for multiple — {splitProjectIds.length} selected)<select multiple size={Math.min(8, Math.max(3, available.length))} value={splitProjectIds} onChange={(e) => setSplitProjectIds(Array.from(e.target.selectedOptions, (o) => o.value))}>{available.map((p) => <option key={String(p.id)} value={String(p.id)}>{String(p.name ?? p.project_code)}</option>)}</select></label><ul className="record-list role-form-full">{unallocatedSharedList.map((se) => <li key={String(se.id)}>{String(se.category_name)} ({String(se.allocation_method)}) · {formatCurrencyAmount(String(se.amount), currency)} · {String(se.description)} <button type="button" className="secondary-button" disabled={allocateShared.isPending || splitProjectIds.length === 0} onClick={() => allocateShared.mutate(String(se.id))}>Split across selected projects</button></li>)}</ul></div>}
    </div>}
  </section>
  {role === 'Admin' && <section className="glass-card"><h2>Admin finance governance &amp; cost setup</h2><p>Manage vendors, submit organization-wide fixed expenses, configure allocation methods, and lock closed financial months.</p>
    {adminNotice.text && <p role={adminNotice.error ? 'alert' : 'status'} className={adminNotice.error ? 'status error finance-notice' : 'status finance-notice'}>{adminNotice.text}</p>}
    <div className="role-form role-form-grid"><h3>Add vendor</h3><label>Vendor code (letters, numbers, - or _)<input maxLength={48} placeholder="e.g. VND-01" value={vendorForm.vendor_code} onChange={(e) => setVendorForm((s) => ({ ...s, vendor_code: e.target.value }))} /></label><label>Vendor name<input maxLength={190} value={vendorForm.name} onChange={(e) => setVendorForm((s) => ({ ...s, name: e.target.value }))} /></label><label>Email (optional)<input type="email" value={vendorForm.email} onChange={(e) => setVendorForm((s) => ({ ...s, email: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={createVendor.isPending || !/^[A-Za-z0-9_-]+$/.test(vendorForm.vendor_code.trim()) || !vendorForm.name.trim()} onClick={() => createVendor.mutate()}>Add vendor</button></div>
    <div className="role-form role-form-grid"><h3>Submit shared fixed expense (org-wide)</h3><label>Fixed category<select value={sharedForm.expense_category_id} onChange={(e) => setSharedForm((s) => ({ ...s, expense_category_id: e.target.value }))}><option value="">Choose fixed category</option>{rows(categories.data?.data).filter((c) => c.cost_class === 'fixed').map((c) => <option key={String(c.id)} value={String(c.id)}>{String(c.name)} ({String(c.allocation_method)})</option>)}</select></label><label>Date<input type="date" value={sharedForm.expense_date} onChange={(e) => setSharedForm((s) => ({ ...s, expense_date: e.target.value }))} /></label><label>Amount<input type="number" step="0.01" min="0.01" value={sharedForm.amount} onChange={(e) => setSharedForm((s) => ({ ...s, amount: e.target.value }))} /></label><label className="role-form-full">Description (min 3 characters)<input maxLength={500} value={sharedForm.description} onChange={(e) => setSharedForm((s) => ({ ...s, description: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={submitSharedFixed.isPending || categories.isError || !sharedForm.expense_category_id || !sharedForm.expense_date || financeMoneyError(sharedForm.amount) !== null || sharedForm.description.trim().length < 3} onClick={() => submitSharedFixed.mutate()}>Submit shared fixed expense</button></div>
    <div className="role-form role-form-grid"><h3>Fixed-expense allocation method</h3><label>Category<select value={allocForm.category_id} onChange={(e) => setAllocForm((s) => ({ ...s, category_id: e.target.value }))}><option value="">Choose fixed category</option>{rows(categories.data?.data).filter((c) => c.cost_class === 'fixed').map((c) => <option key={String(c.id)} value={String(c.id)}>{String(c.name)} ({String(c.allocation_method)})</option>)}</select></label><label>Method<select value={allocForm.method} onChange={(e) => setAllocForm((s) => ({ ...s, method: e.target.value }))}>{['direct','equal','by_project_hours','by_headcount','by_revenue_share','manual'].map((m) => <option key={m} value={m}>{formatEnumText(m)}</option>)}</select></label><label className="role-form-full">Reason<input maxLength={1000} value={allocForm.reason} onChange={(e) => setAllocForm((s) => ({ ...s, reason: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={updateAllocMethod.isPending || !allocForm.category_id || allocForm.reason.trim().length < 3} onClick={() => updateAllocMethod.mutate()}>Update method</button></div>
    <div className="role-form role-form-grid"><h3>Lock financial period</h3><label>Month (YYYY-MM)<input type="month" value={lockForm.period_month} onChange={(e) => setLockForm((s) => ({ ...s, period_month: e.target.value }))} /></label><label className="role-form-full">Reason<input maxLength={1000} value={lockForm.reason} onChange={(e) => setLockForm((s) => ({ ...s, reason: e.target.value }))} /></label><button type="button" className="secondary-button" disabled={lockPeriod.isPending || !/^\d{4}-\d{2}$/.test(lockForm.period_month) || lockForm.reason.trim().length < 3} onClick={() => lockPeriod.mutate()}>Lock period</button></div>
  </section>}
  </div>;
}

export function TaskManagement() {
  const client = useQueryClient();
  const projects = useQuery({ queryKey: ['workspace-task-projects'], queryFn: () => api<PagePayload>('/api/v1/projects?per_page=100') });
  const [projectId, setProjectId] = useState(''); const [form, setForm] = useState({ title: '', description: '', priority: 'normal', starts_on: '', due_on: '', milestone_id: '', assigned_employee_id: '', assigned_team_id: '' });
  const taskQuery = useQuery({ queryKey: ['workspace-project-tasks', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks?per_page=50`) });
  const projectMembers = useQuery({ queryKey: ['workspace-task-members', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/members?per_page=100`) });
  const projectMilestones = useQuery({ queryKey: ['workspace-task-milestones', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/milestones?per_page=100`) });
  const members = rows(projectMembers.data?.data).filter((member) => ['active','scheduled'].includes(String(member.status)));
  const memberTeams = [...new Map(members.filter((member) => member.team_id != null).map((member) => [String(member.team_id), member])).values()];
  const add = useMutation({ mutationFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks`, { method: 'POST', body: JSON.stringify({ title: form.title.trim(), description: form.description.trim() || null, priority: form.priority, starts_on: form.starts_on || null, due_on: form.due_on || null, milestone_id: form.milestone_id ? Number(form.milestone_id) : null, assigned_employee_id: form.assigned_employee_id ? Number(form.assigned_employee_id) : null, assigned_team_id: form.assigned_team_id ? Number(form.assigned_team_id) : null }) }), onSuccess: () => { setForm({ title: '', description: '', priority: 'normal', starts_on: '', due_on: '', milestone_id: '', assigned_employee_id: '', assigned_team_id: '' }); void client.invalidateQueries({ queryKey: ['workspace-project-tasks', projectId] }); } });
  const taskState = useMutation({ mutationFn: ({ id, status, reason }: { id: string; status: string; reason?: string }) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks/${encodeURIComponent(id)}/status`, { method: 'POST', body: JSON.stringify({ status, ...(reason ? { reason } : {}) }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['workspace-project-tasks', projectId] }); } });
  const [progress, setProgress] = useState<Record<string, string>>({});
  const taskProgress = useMutation({ mutationFn: ({ id, value }: { id: string; value: string }) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks/${encodeURIComponent(id)}/progress`, { method: 'PATCH', body: JSON.stringify({ completion_percent: Number(value) }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['workspace-project-tasks', projectId] }); } });
  const [editMeta, setEditMeta] = useState<Record<string, { priority: string; due_on: string }>>({});
  const taskUpdate = useMutation({ mutationFn: ({ id, priority, due_on }: { id: string; priority: string; due_on: string }) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify({ priority, due_on: due_on || null }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['workspace-project-tasks', projectId] }); } });
  const [reassignDraft, setReassignDraft] = useState<Record<string, { employee_id: string; team_id: string; reason: string }>>({});
  const taskReassign = useMutation({ mutationFn: ({ id, employee_id, team_id, reason }: { id: string; employee_id: string; team_id: string; reason: string }) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks/${encodeURIComponent(id)}/reassign`, { method: 'POST', body: JSON.stringify({ employee_id: Number(employee_id), team_id: Number(team_id), reason: reason.trim() }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['workspace-project-tasks', projectId] }); } });
  const tasks = rows(taskQuery.data?.data);
  const pendingReviewTasks = tasks.filter((t) => String(t.status) === 'pending_review');
  return <div className="role-task-workspace"><section className="glass-card"><h2>Project task management</h2><label className="role-form">Project<select value={projectId} onChange={(event) => setProjectId(event.target.value)}><option value="">Select an authorized project</option>{rows(projects.data?.data).map((project) => <option key={String(project.id)} value={String(project.id)}>{String(project.name ?? project.project_code ?? project.id)}</option>)}</select></label>
      {projects.isError && <p role="alert" className="status error">Project scope could not be loaded.</p>}
      {projectId && <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); add.mutate(); }}><h3>Create and assign task</h3><label>Title<input required maxLength={190} value={form.title} onChange={(e) => setForm((s) => ({ ...s, title: e.target.value }))} /></label><label className="role-form-full">Description<textarea maxLength={10000} value={form.description} onChange={(e) => setForm((s) => ({ ...s, description: e.target.value }))} /></label><label>Priority<select value={form.priority} onChange={(e) => setForm((s) => ({ ...s, priority: e.target.value }))}><option>low</option><option>normal</option><option>high</option><option>urgent</option></select></label><label>Milestone (optional)<select value={form.milestone_id} onChange={(e) => setForm((s) => ({ ...s, milestone_id: e.target.value }))} disabled={projectMilestones.isPending || projectMilestones.isError}><option value="">No milestone</option>{rows(projectMilestones.data?.data).map((milestone) => <option key={String(milestone.id)} value={String(milestone.id)}>{String(milestone.sequence_number)} · {String(milestone.title)}</option>)}</select></label><label>Employee assignee (optional)<select value={form.assigned_employee_id} onChange={(e) => setForm((s) => ({ ...s, assigned_employee_id: e.target.value }))} disabled={projectMembers.isPending || projectMembers.isError}><option value="">Unassigned</option>{members.filter((member) => member.employee_id != null).map((member) => <option key={String(member.id)} value={String(member.employee_id)}>{String(member.employee_name ?? `Employee ${member.employee_id}`)}</option>)}</select></label><label>Team assignee (optional)<select value={form.assigned_team_id} onChange={(e) => setForm((s) => ({ ...s, assigned_team_id: e.target.value }))} disabled={projectMembers.isPending || projectMembers.isError}><option value="">No team assignment</option>{memberTeams.map((member) => <option key={String(member.team_id)} value={String(member.team_id)}>{String(member.team_name ?? `Team ${member.team_id}`)}</option>)}</select></label><label>Start date<input type="date" value={form.starts_on} onChange={(e) => setForm((s) => ({ ...s, starts_on: e.target.value }))} /></label><label>Due date<input type="date" min={form.starts_on || undefined} value={form.due_on} onChange={(e) => setForm((s) => ({ ...s, due_on: e.target.value }))} /></label><button className="primary-button" disabled={add.isPending || projectMembers.isError || projectMembers.isPending}>Create task</button></form>}
      {add.isError && <p role="alert" className="status error">{add.error instanceof ApiError ? add.error.message : 'Task was not created.'}</p>}{add.isSuccess && <p role="status">Task created by the authorized project API.</p>}
    </section>
    {projectId && pendingReviewTasks.length > 0 && <section className="glass-card employee-data-card"><h2>Review queue ({pendingReviewTasks.length})</h2><div className="employee-table-wrap"><table><thead><tr><th>Task</th><th>Due</th><th>Action</th></tr></thead><tbody>{pendingReviewTasks.map((task) => { const id = String(task.id); return <tr key={id}><td><strong>{String(task.title)}</strong></td><td>{typeof task.due_on === 'string' && task.due_on ? formatDateOnly(task.due_on) : '—'}</td><td><div className="employee-actions"><button type="button" className="primary-button" disabled={taskState.isPending} onClick={() => taskState.mutate({ id, status: 'completed' })}>Approve</button><button type="button" className="secondary-button" disabled={taskState.isPending} onClick={() => { const reason = window.prompt('Reason for sending back to In Progress:') ?? ''; if (reason.trim().length >= 3) { taskState.mutate({ id, status: 'in_progress', reason: reason.trim() }); } }}>Send back</button></div></td></tr>; })}</tbody></table></div></section>}
    <section className="glass-card employee-data-card"><h2>Task progress</h2>{!projectId ? <p className="status">Select a project to load its authorized tasks.</p> : taskQuery.isPending ? <p role="status">Loading project tasks…</p> : taskQuery.isError ? <p role="alert" className="status error">Task list is unavailable for this project or workspace.</p> : tasks.length === 0 ? <p className="status">No tasks returned.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Task</th><th>Assignment &amp; deadline</th><th>Status</th><th>Progress</th><th>Reassign</th></tr></thead><tbody>{tasks.map((task, index) => { const id = String(task.id ?? index); const currentProgress = progress[id] ?? String(task.completion_percent ?? 0); const meta = editMeta[id] ?? { priority: String(task.priority ?? 'normal'), due_on: String(task.due_on ?? '') }; const draft = reassignDraft[id] ?? { employee_id: '', team_id: String(task.assigned_team_id ?? ''), reason: '' }; const taskMeta = cleanRecordFields(task).filter(([key]) => /Assign|Due|Start|Priority|Completion|Project/.test(key)).map(([key, value]) => `${key}: ${value}`).join(' · '); return <tr key={id}><td><strong>{String(task.title ?? 'Task')}</strong>{task.description ? <><br /><span>{String(task.description)}</span></> : null}</td><td><div>{taskMeta || '—'}</div><div className="employee-actions"><select aria-label={`Priority for ${String(task.title ?? id)}`} value={meta.priority} onChange={(e) => setEditMeta((m) => ({ ...m, [id]: { ...meta, priority: e.target.value } }))}>{['low','normal','high','urgent'].map((p) => <option key={p} value={p}>{formatEnumText(p)}</option>)}</select><input type="date" aria-label={`Deadline for ${String(task.title ?? id)}`} value={meta.due_on} onChange={(e) => setEditMeta((m) => ({ ...m, [id]: { ...meta, due_on: e.target.value } }))} /><button type="button" className="secondary-button" disabled={taskUpdate.isPending} onClick={() => taskUpdate.mutate({ id, priority: meta.priority, due_on: meta.due_on })}>Save</button></div></td><td><select aria-label={`Change status for ${String(task.title ?? id)}`} value={String(task.status ?? 'not_started')} onChange={(event) => taskState.mutate({ id, status: event.target.value })}>{['not_started','in_progress','pending_review','completed','on_hold'].map((status) => <option key={status} value={status}>{formatEnumText(status)}</option>)}</select></td><td><div className="role-inline"><label><span className="visually-hidden">Completion percent for {String(task.title ?? id)}</span><input type="number" min="0" max="99" value={currentProgress} onChange={(event) => setProgress((current) => ({ ...current, [id]: event.target.value }))} /></label><button type="button" className="secondary-button" disabled={taskProgress.isPending || !/^\d{1,2}$/.test(currentProgress)} onClick={() => taskProgress.mutate({ id, value: currentProgress })}>Save progress</button></div></td><td><div className="role-inline"><select aria-label={`Reassign employee for ${id}`} value={draft.employee_id} onChange={(e) => setReassignDraft((d) => ({ ...d, [id]: { ...draft, employee_id: e.target.value } }))}><option value="">Member</option>{members.filter((m) => m.employee_id != null).map((m) => <option key={String(m.id)} value={String(m.employee_id)}>{String(m.employee_name ?? `Emp ${m.employee_id}`)}</option>)}</select><select aria-label={`Reassign team for ${id}`} value={draft.team_id} onChange={(e) => setReassignDraft((d) => ({ ...d, [id]: { ...draft, team_id: e.target.value } }))}><option value="">Team</option>{memberTeams.map((m) => <option key={String(m.team_id)} value={String(m.team_id)}>{String(m.team_name ?? `Team ${m.team_id}`)}</option>)}</select><input type="text" placeholder="Mandatory reason" value={draft.reason} onChange={(e) => setReassignDraft((d) => ({ ...d, [id]: { ...draft, reason: e.target.value } }))} /><button type="button" className="secondary-button" disabled={taskReassign.isPending || !draft.employee_id || !draft.team_id || draft.reason.trim().length < 3} onClick={() => taskReassign.mutate({ id, ...draft })}>Reassign</button></div></td></tr>; })}</tbody></table></div>}{taskState.isError && <p role="alert" className="status error">{taskState.error instanceof ApiError ? taskState.error.message : 'Task status was not changed.'}</p>}{taskProgress.isError && <p role="alert" className="status error">Task progress was not saved.</p>}{taskUpdate.isError && <p role="alert" className="status error">{taskUpdate.error instanceof ApiError ? taskUpdate.error.message : 'Task update failed.'}</p>}{taskReassign.isError && <p role="alert" className="status error">{taskReassign.error instanceof ApiError ? taskReassign.error.message : 'Task reassignment failed.'}</p>}</section>
  </div>;
}

export function ProjectManagement({ role = 'Manager' }: { role?: Role }) {
  const client = useQueryClient();
  const [filterStatus, setFilterStatus] = useState(''); const [filterSearch, setFilterSearch] = useState('');
  const projectsQueryUrl = `/api/v1/projects?per_page=50${filterStatus ? `&status=${encodeURIComponent(filterStatus)}` : ''}${filterSearch.trim() ? `&search=${encodeURIComponent(filterSearch.trim())}` : ''}`;
  const projects = useQuery({ queryKey: ['workspace-project-list', filterStatus, filterSearch], queryFn: () => api<PagePayload>(projectsQueryUrl) });
  const employeeSource = role === 'HR' || role === 'Admin' ? '/api/v1/employee-directory?status=active&per_page=100' : '/api/v1/organization/chart?per_page=100';
  const employees = useQuery({ queryKey: ['workspace-project-managers', role], queryFn: () => api<PagePayload>(employeeSource) });
  const employeeList = rows(employees.data?.data).map((e): Row => ({ ...e, id: e.id ?? e.employee_id, name: e.name ?? e.employee_name }));
  const [form, setForm] = useState({ project_code: '', name: '', client_or_partner: '', description: '', project_manager_employee_id: '', priority: 'normal', starts_on: '', ends_on: '' });
  const create = useMutation({ mutationFn: () => api<PagePayload>('/api/v1/projects', { method: 'POST', body: JSON.stringify({ ...form, project_code: form.project_code.trim() || null, project_manager_employee_id: Number(form.project_manager_employee_id) }) }), onSuccess: () => { setForm({ project_code: '', name: '', client_or_partner: '', description: '', project_manager_employee_id: '', priority: 'normal', starts_on: '', ends_on: '' }); void client.invalidateQueries({ queryKey: ['workspace-project-list'] }); } });
  return <div className="role-task-workspace"><section className="glass-card"><h2>Create project</h2><p>Leave Project ID blank to auto-generate a unique code. Budget, revenue and project status are controlled by authorized workflows.</p><form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); create.mutate(); }}><label>Project ID (optional)<input maxLength={48} pattern="[A-Za-z0-9_-]*" placeholder="Auto-generated if empty" value={form.project_code} onChange={(e) => setForm((s) => ({ ...s, project_code: e.target.value }))} /></label><label>Name<input required maxLength={190} value={form.name} onChange={(e) => setForm((s) => ({ ...s, name: e.target.value }))} /></label><label>Client or partner<input required maxLength={190} value={form.client_or_partner} onChange={(e) => setForm((s) => ({ ...s, client_or_partner: e.target.value }))} /></label><label className="role-form-full">Description<textarea required maxLength={10000} value={form.description} onChange={(e) => setForm((s) => ({ ...s, description: e.target.value }))} /></label><label>Priority<select value={form.priority} onChange={(e) => setForm((s) => ({ ...s, priority: e.target.value }))}><option value="low">Low</option><option value="normal">Normal</option><option value="high">High</option><option value="urgent">Urgent</option></select></label><label>Project manager<select required value={form.project_manager_employee_id} onChange={(e) => setForm((s) => ({ ...s, project_manager_employee_id: e.target.value }))}><option value="">Select an employee</option>{employeeList.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)}</option>)}</select></label><label>Start date<input type="date" required value={form.starts_on} onChange={(e) => setForm((s) => ({ ...s, starts_on: e.target.value }))} /></label><label>End date<input type="date" required min={form.starts_on || undefined} value={form.ends_on} onChange={(e) => setForm((s) => ({ ...s, ends_on: e.target.value }))} /></label><button className="primary-button" disabled={create.isPending || employees.isError || employees.isPending}>Create project</button></form>{create.isError && <p role="alert" className="status error">{create.error instanceof ApiError ? create.error.message : 'Project was not created.'}</p>}{create.isSuccess && <p role="status">Project created by the server.</p>}</section>
    <section className="glass-card"><div className="hd"><h2>Filter projects</h2></div><div className="role-inline"><label>Search<input placeholder="Name or code" value={filterSearch} onChange={(e) => setFilterSearch(e.target.value)} /></label><label>Status<select value={filterStatus} onChange={(e) => setFilterStatus(e.target.value)}><option value="">All statuses</option>{['planning','active','on_hold','completed','cancelled','archived'].map((st) => <option key={st} value={st}>{formatEnumText(st)}</option>)}</select></label></div></section>
    <DataPanel panel={{ title: 'Authorized projects', endpoint: projectsQueryUrl }} data={projects.data} pending={projects.isPending} error={projects.isError} retry={() => void projects.refetch()} />
    <ProjectAllocationManager projects={rows(projects.data?.data)} onChanged={() => { void client.invalidateQueries({ queryKey: ['workspace-project-list'] }); }} />
    <ProjectExtensionPanel />
  </div>;
}

export function ProjectAllocationManager({ projects, onChanged }: { projects: Row[]; onChanged: () => void }) {
  const client = useQueryClient();
  const [projectId, setProjectId] = useState(''); const [teamId, setTeamId] = useState(''); const [employeeId, setEmployeeId] = useState('');
  const [projectRole, setProjectRole] = useState('Contributor'); const [responsibilities, setResponsibilities] = useState(''); const [allocationPercent, setAllocationPercent] = useState('100');
  const [effectiveFrom, setEffectiveFrom] = useState(''); const [membershipToReassign, setMembershipToReassign] = useState(''); const [sequenceNumber, setSequenceNumber] = useState('1');
  const [milestoneTitle, setMilestoneTitle] = useState(''); const [milestoneDueOn, setMilestoneDueOn] = useState('');
  const [delivTitle, setDelivTitle] = useState(''); const [delivDueOn, setDelivDueOn] = useState('');
  const [kpiName, setKpiName] = useState(''); const [kpiTarget, setKpiTarget] = useState('100'); const [kpiActual, setKpiActual] = useState('0'); const [kpiUnit, setKpiUnit] = useState('%');
  const [notice, setNoticeState] = useState<{ text: string; error: boolean }>({ text: '', error: false });
  const setNotice = (text: string) => setNoticeState({ text, error: false });
  const setNoticeError = (text: string) => setNoticeState({ text, error: true });
  const selectedProject = projects.find((p) => String(p.id) === projectId);
  const teams = useQuery({ queryKey: ['shared', 'teams-active'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?status=active&per_page=100') });
  const members = useQuery({ queryKey: ['project-members', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/members?per_page=100`) });
  const eligible = useQuery({ queryKey: ['project-eligible-employees', projectId, teamId], enabled: Boolean(projectId && teamId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/eligible-employees?team_id=${encodeURIComponent(teamId)}&per_page=100`) });
  const milestones = useQuery({ queryKey: ['project-milestones', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/milestones?per_page=100`) });
  const deliverables = useQuery({ queryKey: ['project-deliverables', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/deliverables?per_page=100`) });
  const kpis = useQuery({ queryKey: ['project-kpis', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/kpis?per_page=100`) });
  const transitionProject = useMutation({ mutationFn: (status: string) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/status`, { method: 'POST', body: JSON.stringify({ status }) }), onSuccess: () => { setNotice('Project status updated.'); onChanged(); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'Project status change rejected.') });
  const assignment = useMutation({ mutationFn: ({ membershipId, employee }: { membershipId?: string; employee: string }) => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/members${membershipId ? `/${encodeURIComponent(membershipId)}/reassign` : ''}`, { method: 'POST', body: JSON.stringify({ employee_id: Number(employee), team_id: Number(teamId), project_role: projectRole.trim(), responsibilities: responsibilities.trim() || null, allocation_percent: Number(allocationPercent), effective_from_utc: new Date(effectiveFrom).toISOString().replace(/\.\d{3}Z$/, '+00:00') }) }), onSuccess: (res) => { const warning = (res?.data as Row | undefined)?.leave_warning; setNotice(warning ? `Membership saved. Warning: ${String(warning)}` : 'Project membership saved with allocation capacity check.'); setEmployeeId(''); setResponsibilities(''); setAllocationPercent('100'); setMembershipToReassign(''); void client.invalidateQueries({ queryKey: ['project-members', projectId] }); onChanged(); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'Project membership was not saved.') });
  const end = useMutation({ mutationFn: (membershipId: string) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/members/${encodeURIComponent(membershipId)}/end`, { method: 'POST', body: '{}' }), onSuccess: () => { setNotice('Project membership ended; its history is preserved.'); void client.invalidateQueries({ queryKey: ['project-members', projectId] }); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'Membership was not ended.') });
  const createMilestone = useMutation({ mutationFn: () => api(`/api/v1/projects/${encodeURIComponent(projectId)}/milestones`, { method: 'POST', body: JSON.stringify({ sequence_number: Number(sequenceNumber), title: milestoneTitle.trim(), due_on: milestoneDueOn || null }) }), onSuccess: () => { setNotice('Milestone saved.'); setMilestoneTitle(''); setMilestoneDueOn(''); setSequenceNumber(String(Number(sequenceNumber) + 1)); void client.invalidateQueries({ queryKey: ['project-milestones', projectId] }); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'Milestone was not saved.') });
  const createDeliverable = useMutation({ mutationFn: () => api(`/api/v1/projects/${encodeURIComponent(projectId)}/deliverables`, { method: 'POST', body: JSON.stringify({ title: delivTitle.trim(), due_on: delivDueOn }) }), onSuccess: () => { setNotice('Deliverable added.'); setDelivTitle(''); setDelivDueOn(''); void client.invalidateQueries({ queryKey: ['project-deliverables', projectId] }); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'Deliverable was not saved.') });
  const delivStatus = useMutation({ mutationFn: ({ id, status }: { id: string; status: string }) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/deliverables/${encodeURIComponent(id)}/status`, { method: 'POST', body: JSON.stringify({ status }) }), onSuccess: () => { setNotice('Deliverable status updated.'); void client.invalidateQueries({ queryKey: ['project-deliverables', projectId] }); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'Deliverable update failed.') });
  const milestoneStatus = useMutation({ mutationFn: ({ id, status }: { id: string; status: string }) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/milestones/${encodeURIComponent(id)}/status`, { method: 'POST', body: JSON.stringify({ status }) }), onSuccess: () => { setNotice('Milestone status updated.'); void client.invalidateQueries({ queryKey: ['project-milestones', projectId] }); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'Milestone update failed.') });
  const createKpi = useMutation({ mutationFn: () => api(`/api/v1/projects/${encodeURIComponent(projectId)}/kpis`, { method: 'POST', body: JSON.stringify({ name: kpiName.trim(), metric_unit: kpiUnit.trim() || '%', target_value: Number(kpiTarget), actual_value: Number(kpiActual) || 0 }) }), onSuccess: () => { setNotice('Project KPI saved.'); setKpiName(''); setKpiTarget('100'); setKpiActual('0'); void client.invalidateQueries({ queryKey: ['project-kpis', projectId] }); }, onError: (error) => setNoticeError(error instanceof ApiError ? error.message : 'KPI was not saved.') });
  const allocError = allocationPercentError(allocationPercent);
  const activeMemberRows = rows(members.data?.data).filter((member) => ['active', 'scheduled'].includes(String(member.status)));
  const memberRows = rows(members.data?.data); const eligibleRows = rows(eligible.data?.data); const milestoneRows = rows(milestones.data?.data); const deliverableRows = rows(deliverables.data?.data); const kpiRows = rows(kpis.data?.data);
  return <section className="glass-card employee-data-card allocation-manager"><h2>Project allocation, milestones, deliverables &amp; KPIs</h2><p>Employee choices come from the backend’s eligible team scope; capacity &gt;100%, inactive, and out-of-scope assignments are rejected server-side.</p>
    <div className="role-form"><label>Project<select value={projectId} onChange={(event) => { setProjectId(event.target.value); setTeamId(''); setEmployeeId(''); setMembershipToReassign(''); }}><option value="">Choose an authorized project</option>{projects.map((project) => <option key={String(project.id)} value={String(project.id)}>{String(project.project_code ?? '')} · {String(project.name ?? project.id)} ({formatEnumText(String(project.status ?? 'planning'))})</option>)}</select></label></div>
    {projects.length === 0 && <p className="dashboard-empty">No projects to allocate yet — create a project above (or clear the project filter), then choose it here.</p>}
    {notice.text && <p role={notice.error ? 'alert' : 'status'} className={notice.error ? 'status error finance-notice' : 'status finance-notice'}>{notice.text}</p>}
    {projectId && <>
      {selectedProject && <div className="employee-actions"><span>Status: <span className={`role-field role-status-badge status-${String(selectedProject.status ?? 'planning').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(selectedProject.status ?? 'planning'))}</span></span>{['active','on_hold','completed','cancelled'].map((st) => <button key={st} type="button" className="secondary-button" disabled={transitionProject.isPending || String(selectedProject.status) === st} onClick={() => { if (!['completed', 'cancelled'].includes(st) || window.confirm(`Mark this project as ${formatEnumText(st)}?`)) transitionProject.mutate(st); }}>Mark {formatEnumText(st)}</button>)}</div>}
      {membershipToReassign && <p role="status" className="status finance-notice">Reassigning a membership: choose the new eligible employee below, then press “Reassign project member”. <button type="button" className="secondary-button" onClick={() => { setMembershipToReassign(''); setEmployeeId(''); }}>Cancel reassign</button></p>}
      {teams.isError && <p role="alert" className="status error">Teams could not be loaded. <button type="button" className="secondary-button" onClick={() => void teams.refetch()}>Retry</button></p>}
      <div className="role-form role-form-grid"><label>Team<select value={teamId} onChange={(event) => { setTeamId(event.target.value); setEmployeeId(''); }} disabled={teams.isPending || teams.isError}><option value="">Choose active team</option>{rows(teams.data?.data).map((team) => <option key={String(team.id)} value={String(team.id)}>{String(team.name ?? team.team_name ?? team.id)}</option>)}</select></label><label>Eligible employee<select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)} disabled={!teamId || eligible.isPending || eligible.isError}><option value="">Choose eligible employee</option>{eligibleRows.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.employee_number ?? employee.name ?? employee.id)}</option>)}</select></label><label>Project role<input required maxLength={80} value={projectRole} onChange={(event) => setProjectRole(event.target.value)} /></label><label className="role-form-full">Responsibilities<input maxLength={2000} placeholder="Key responsibilities on this project" value={responsibilities} onChange={(event) => setResponsibilities(event.target.value)} /></label><label>Allocation % (1–100)<input required type="number" min="1" max="100" step="1" value={allocationPercent} onChange={(event) => setAllocationPercent(event.target.value)} /></label><label>Effective from<input required type="datetime-local" value={effectiveFrom} onChange={(event) => setEffectiveFrom(event.target.value)} /></label></div><div className="role-action-row"><button className="primary-button" disabled={!employeeId || !teamId || !effectiveFrom || !projectRole.trim() || allocError !== null || assignment.isPending || eligible.isError} onClick={() => assignment.mutate({ employee: employeeId, ...(membershipToReassign ? { membershipId: membershipToReassign } : {}) })}>{membershipToReassign ? 'Reassign project member' : 'Add project member'}</button></div>
      {teamId && eligible.isPending && <p role="status" className="status">Loading eligible employees…</p>}
      {eligible.isError && <p role="alert" className="status error">Eligible employees could not be loaded for this project and team. <button type="button" className="secondary-button" onClick={() => void eligible.refetch()}>Retry</button></p>}
      {teamId && !eligible.isPending && !eligible.isError && eligibleRows.length === 0 && <p className="dashboard-empty">No eligible employees in this team for this project — they may already be allocated, inactive, or outside your scope. Try another team.</p>}
      {allocError && allocationPercent !== '' && <p role="alert" className="status error">{allocError}</p>}
      <h3>Membership history</h3>{memberRows.length > 0 && <p className="status">{activeMemberRows.length} active/scheduled allocation{activeMemberRows.length === 1 ? '' : 's'} · {activeMemberRows.reduce((total, member) => total + (Number(member.allocation_percent) || 0), 0)}% total allocated on this project</p>}{members.isPending ? <p role="status" className="status">Loading project members…</p> : members.isError ? <p role="alert" className="status error">Project membership list is unavailable.</p> : memberRows.length === 0 ? <p className="dashboard-empty">No visible project memberships.</p> : <div className="employee-table-wrap finance-table-wrap"><table><thead><tr><th>Employee</th><th>Team</th><th>Role &amp; Responsibilities</th><th>Allocation %</th><th>Status and dates</th><th>Action</th></tr></thead><tbody>{memberRows.map((member) => <tr key={String(member.id)}><td>{member.employee_name ? String(member.employee_name) : `Employee #${String(member.employee_id ?? '—')}`}</td><td>{member.team_name ? String(member.team_name) : `Team #${String(member.team_id ?? '—')}`}</td><td><strong>{String(member.project_role ?? '—')}</strong>{member.responsibilities ? <><br /><span>{String(member.responsibilities)}</span></> : null}</td><td className="finance-num"><span className="allocation-bar" aria-hidden="true"><span style={{ width: `${Math.min(100, Math.max(0, Number(member.allocation_percent) || 0))}%` }} /></span>{String(member.allocation_percent ?? 100)}%</td><td>{cleanRecordFields(member).filter(([key]) => /Status|Effective/.test(key)).map(([key, value]) => `${key}: ${value}`).join(' · ') || '—'}</td><td>{['active','scheduled'].includes(String(member.status)) && <div className="employee-actions"><button type="button" className="secondary-button" onClick={() => { setMembershipToReassign(String(member.id)); setTeamId(String(member.team_id ?? '')); setProjectRole(String(member.project_role ?? 'Contributor')); setResponsibilities(String(member.responsibilities ?? '')); setAllocationPercent(String(member.allocation_percent ?? 100)); setEmployeeId(''); }}>Select to reassign</button><button type="button" className="secondary-button" disabled={end.isPending} onClick={() => { if (window.confirm('End this project assignment? Its history is preserved.')) end.mutate(String(member.id)); }}>End assignment</button></div>}</td></tr>)}</tbody></table></div>}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); createMilestone.mutate(); }}><h3>Add milestone</h3><label>Sequence<input required type="number" min="1" value={sequenceNumber} onChange={(event) => setSequenceNumber(event.target.value)} /></label><label>Title<input required maxLength={190} value={milestoneTitle} onChange={(event) => setMilestoneTitle(event.target.value)} /></label><label>Due date<input type="date" value={milestoneDueOn} onChange={(event) => setMilestoneDueOn(event.target.value)} /></label><button className="secondary-button" disabled={createMilestone.isPending}>Add milestone</button></form>
      {milestones.isPending && <p role="status" className="status">Loading milestones…</p>}{milestones.isError && <p role="alert" className="status error">Milestones could not be loaded. <button type="button" className="secondary-button" onClick={() => void milestones.refetch()}>Retry</button></p>}{!milestones.isPending && !milestones.isError && milestoneRows.length === 0 && <p className="dashboard-empty">No milestones yet for this project.</p>}{milestoneRows.length > 0 && <ul className="record-list">{milestoneRows.map((milestone) => <li key={String(milestone.id)}><span>{String(milestone.sequence_number)}. {String(milestone.title)} · <span className={`role-field role-status-badge status-${String(milestone.status ?? 'pending').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(milestone.status ?? 'pending'))}</span> · {typeof milestone.due_on === 'string' && milestone.due_on ? formatDateOnly(milestone.due_on) : 'No due date'}</span> <select aria-label={`Status for milestone ${String(milestone.title)}`} value={String(milestone.status ?? 'planned')} disabled={milestoneStatus.isPending} onChange={(e) => milestoneStatus.mutate({ id: String(milestone.id), status: e.target.value })}>{['planned','in_progress','completed','on_hold','cancelled'].map((st) => <option key={st} value={st}>{formatEnumText(st)}</option>)}</select></li>)}</ul>}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); createDeliverable.mutate(); }}><h3>Add deliverable</h3><label>Title<input required maxLength={190} value={delivTitle} onChange={(e) => setDelivTitle(e.target.value)} /></label><label>Due date<input required type="date" value={delivDueOn} onChange={(e) => setDelivDueOn(e.target.value)} /></label><button className="secondary-button" disabled={createDeliverable.isPending}>Add deliverable</button></form>
      {deliverables.isPending && <p role="status" className="status">Loading deliverables…</p>}{deliverables.isError && <p role="alert" className="status error">Deliverables could not be loaded. <button type="button" className="secondary-button" onClick={() => void deliverables.refetch()}>Retry</button></p>}{!deliverables.isPending && !deliverables.isError && deliverableRows.length === 0 && <p className="dashboard-empty">No deliverables yet for this project.</p>}
      {deliverableRows.length > 0 && <ul className="record-list">{deliverableRows.map((d) => <li key={String(d.id)}><span>{String(d.title)} · {typeof d.due_on === 'string' ? formatDateOnly(d.due_on) : '—'} · <span className={`role-field role-status-badge status-${String(d.status ?? 'pending').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(d.status ?? 'pending'))}</span></span> <select aria-label={`Status for deliverable ${String(d.title)}`} value={String(d.status ?? 'pending')} disabled={delivStatus.isPending} onChange={(e) => delivStatus.mutate({ id: String(d.id), status: e.target.value })}>{['pending','in_progress','pending_review','completed','rejected'].map((st) => <option key={st} value={st}>{formatEnumText(st)}</option>)}</select></li>)}</ul>}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); createKpi.mutate(); }}><h3>Define project KPI</h3><label>KPI name<input required maxLength={190} value={kpiName} onChange={(e) => setKpiName(e.target.value)} /></label><label>Unit<input required maxLength={48} value={kpiUnit} onChange={(e) => setKpiUnit(e.target.value)} /></label><label>Target<input required type="number" step="0.01" min="0.01" value={kpiTarget} onChange={(e) => setKpiTarget(e.target.value)} /></label><label>Actual<input type="number" step="0.01" min="0" value={kpiActual} onChange={(e) => setKpiActual(e.target.value)} /></label><button className="secondary-button" disabled={createKpi.isPending}>Add KPI</button></form>
      {kpis.isPending && <p role="status" className="status">Loading project KPIs…</p>}{kpis.isError && <p role="alert" className="status error">Project KPIs could not be loaded. <button type="button" className="secondary-button" onClick={() => void kpis.refetch()}>Retry</button></p>}{!kpis.isPending && !kpis.isError && kpiRows.length === 0 && <p className="dashboard-empty">No project KPIs defined yet.</p>}
      {kpiRows.length > 0 && <ul className="record-list">{kpiRows.map((k) => <li key={String(k.id)}><span>{String(k.name)}: {String(k.actual_value)} / {String(k.target_value)} {String(k.metric_unit)}{k.achievement_percent != null ? ` (${String(k.achievement_percent)}% achieved)` : ''}</span></li>)}</ul>}
    </>}
  </section>;
}

export function NoticeManagement() {
  const client = useQueryClient();
  const noticesQuery = useQuery({ queryKey: ['hr-notices-management'], queryFn: () => api<PagePayload>('/api/v1/hr/notices?per_page=50') });
  const departmentsQuery = useQuery({ queryKey: ['shared', 'departments-all'], queryFn: () => api<PagePayload>('/api/v1/organization/departments?per_page=100') });
  const teamsQuery = useQuery({ queryKey: ['shared', 'teams-all'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?per_page=100') });
  const employeesQuery = useQuery({ queryKey: ['shared', 'employees-active'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?status=active&per_page=100') });
  const [form, setForm] = useState({ title: '', body: '', audience_type: 'all', department_id: '', team_id: '' });
  const [selectedEmployees, setSelectedEmployees] = useState<string[]>([]);
  const [notice, setNotice] = useState('');

  const createNotice = useMutation({
    mutationFn: () => api('/api/v1/notices', {
      method: 'POST',
      body: JSON.stringify({
        title: form.title.trim(),
        body: form.body.trim(),
        audience_type: form.audience_type,
        ...(form.audience_type === 'department' && form.department_id ? { department_id: Number(form.department_id) } : {}),
        ...(form.audience_type === 'team' && form.team_id ? { team_id: Number(form.team_id) } : {}),
        ...(form.audience_type === 'selected_employees' ? { employee_ids: selectedEmployees.map(Number) } : {}),
      }),
    }),
    onSuccess: () => {
      setForm({ title: '', body: '', audience_type: 'all', department_id: '', team_id: '' });
      setSelectedEmployees([]);
      setNotice('Notice draft created. Publish it to deliver to recipients.');
      void client.invalidateQueries({ queryKey: ['hr-notices-management'] });
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Could not create notice.'),
  });

  const transitionNotice = useMutation({
    mutationFn: ({ id, action }: { id: string; action: 'publish' | 'withdraw' }) => api(`/api/v1/notices/${encodeURIComponent(id)}/${action}`, {
      method: 'POST', body: '{}',
    }),
    onSuccess: (_, vars) => {
      setNotice(vars.action === 'publish' ? 'Notice published to recipients.' : 'Notice withdrawn.');
      void client.invalidateQueries({ queryKey: ['hr-notices-management'] });
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Notice update failed.'),
  });

  const noticeRows = rows(noticesQuery.data?.data);
  const departments = rows(departmentsQuery.data?.data);
  const teams = rows(teamsQuery.data?.data);
  const employees = rows(employeesQuery.data?.data);
  const audienceValid = form.audience_type === 'all'
    || (form.audience_type === 'department' && Boolean(form.department_id))
    || (form.audience_type === 'team' && Boolean(form.team_id))
    || (form.audience_type === 'selected_employees' && selectedEmployees.length > 0);

  return <div className="role-task-workspace">
    <section className="glass-card employee-action-form">
      <h2>Raise notice</h2>
      <p>Create announcements and publish them to the whole organization, a department, a team, or selected employees.</p>
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); createNotice.mutate(); }}>
        <label className="role-form-full">Title<input required minLength={3} maxLength={190} value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></label>
        <label className="role-form-full">Message<textarea required minLength={10} maxLength={10000} value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} /></label>
        <label>Audience<select value={form.audience_type} onChange={(e) => setForm({ ...form, audience_type: e.target.value, department_id: '', team_id: '' })}>
          <option value="all">All employees</option><option value="department">Department</option><option value="team">Team</option><option value="selected_employees">Selected employees</option>
        </select></label>
        {form.audience_type === 'department' && <label>Department<select required value={form.department_id} onChange={(e) => setForm({ ...form, department_id: e.target.value })}><option value="">Choose department</option>{departments.map((d) => <option key={String(d.id)} value={String(d.id)}>{String(d.name ?? d.id)}</option>)}</select></label>}
        {form.audience_type === 'team' && <label>Team<select required value={form.team_id} onChange={(e) => setForm({ ...form, team_id: e.target.value })}><option value="">Choose team</option>{teams.map((t) => <option key={String(t.id)} value={String(t.id)}>{String(t.name ?? t.id)}</option>)}</select></label>}
        {form.audience_type === 'selected_employees' && <label className="role-form-full">Recipients<select multiple value={selectedEmployees} onChange={(e) => setSelectedEmployees(Array.from(e.target.selectedOptions, (o) => o.value))}>{employees.map((emp) => <option key={String(emp.id)} value={String(emp.id)}>{String(emp.name ?? emp.employee_number ?? emp.id)}</option>)}</select></label>}
        <button className="primary-button" disabled={createNotice.isPending || !audienceValid || form.title.trim().length < 3 || form.body.trim().length < 10}>{createNotice.isPending ? 'Saving…' : 'Create draft notice'}</button>
      </form>
      {(createNotice.isError || transitionNotice.isError) && <p role="alert" className="status error">{notice || 'Notice action failed.'}</p>}
      {notice && !createNotice.isError && !transitionNotice.isError && <p role="status" className="status">{notice}</p>}
    </section>
    <section className="glass-card employee-data-card">
      <h2>Notices</h2>
      {noticesQuery.isPending ? <p role="status" className="status">Loading notices…</p>
        : noticesQuery.isError ? <p role="alert" className="status error">Notices are unavailable in this workspace.</p>
          : noticeRows.length === 0 ? <p className="dashboard-empty">No notices created yet.</p>
            : <div className="employee-table-wrap"><table><thead><tr><th>Title</th><th>Audience &amp; details</th><th>Status</th><th>Action</th></tr></thead><tbody>
              {noticeRows.map((item, idx) => {
                const id = String(item.id ?? '');
                const status = String(item.status ?? 'draft');
                return <tr key={id || idx}>
                  <td className="role-record-title">{String(item.title ?? 'Notice')}</td>
                  <td>{cleanSummaryText(item, ['title', 'status', 'id'])}</td>
                  <td><span className={`role-field role-status-badge status-${status.toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(status)}</span></td>
                  <td><div className="employee-actions">
                    {status === 'draft' && id && <button type="button" className="primary-button" disabled={transitionNotice.isPending} onClick={() => transitionNotice.mutate({ id, action: 'publish' })}>Publish</button>}
                    {status === 'published' && id && <button type="button" className="secondary-button" disabled={transitionNotice.isPending} onClick={() => transitionNotice.mutate({ id, action: 'withdraw' })}>Withdraw</button>}
                  </div></td>
                </tr>;
              })}
            </tbody></table></div>}
    </section>
  </div>;
}

export function AssetAssignments() {
  const client = useQueryClient();
  const employees = useQuery({ queryKey: ['shared', 'employees-all'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?per_page=100') });
  const offices = useQuery({ queryKey: ['shared', 'offices-all'], queryFn: () => api<PagePayload>('/api/v1/organization/offices?per_page=100') });
  const [employeeId, setEmployeeId] = useState(''); const [returned, setReturned] = useState<Record<string, string>>({});
  const [assetForm, setAssetForm] = useState({ asset_tag: '', asset_type: 'laptop', name: '', office_id: '', serial_number: '' });
  const [issueForm, setIssueForm] = useState({ asset_id: '', employee_id: '', issued_on: today(), condition_at_issue: 'good' });
  const [notice, setNotice] = useState('');
  const assignments = useQuery({ queryKey: ['asset-assignments', employeeId], enabled: Boolean(employeeId), queryFn: () => api<PagePayload>(`/api/v1/assets?employee_id=${encodeURIComponent(employeeId)}&per_page=50`) });
  const registerAsset = useMutation({
    mutationFn: () => api<{ data?: { id?: number } }>('/api/v1/assets', {
      method: 'POST',
      body: JSON.stringify({
        asset_tag: assetForm.asset_tag.trim(),
        asset_type: assetForm.asset_type.trim(),
        name: assetForm.name.trim(),
        ...(assetForm.office_id ? { office_id: Number(assetForm.office_id) } : {}),
        ...(assetForm.serial_number.trim() ? { serial_number: assetForm.serial_number.trim() } : {}),
      }),
    }),
    onSuccess: (res) => {
      const createdId = res.data?.id ? String(res.data.id) : '';
      setAssetForm({ asset_tag: '', asset_type: 'laptop', name: '', office_id: '', serial_number: '' });
      if (createdId) setIssueForm((c) => ({ ...c, asset_id: createdId }));
      setNotice(createdId ? `Asset registered (Asset ID ${createdId}). Ready to issue below.` : 'Asset registered.');
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Asset could not be registered.'),
  });
  const issueAsset = useMutation({
    mutationFn: () => api(`/api/v1/assets/${encodeURIComponent(issueForm.asset_id)}/issue`, {
      method: 'POST',
      body: JSON.stringify({
        employee_id: Number(issueForm.employee_id),
        issued_on: issueForm.issued_on,
        ...(issueForm.condition_at_issue.trim() ? { condition_at_issue: issueForm.condition_at_issue.trim() } : {}),
      }),
    }),
    onSuccess: () => {
      setNotice('Asset issued to employee.');
      if (issueForm.employee_id) setEmployeeId(issueForm.employee_id);
      void client.invalidateQueries({ queryKey: ['asset-assignments', issueForm.employee_id] });
      setIssueForm({ asset_id: '', employee_id: issueForm.employee_id, issued_on: today(), condition_at_issue: 'good' });
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Asset could not be issued.'),
  });
  const markReturned = useMutation({ mutationFn: ({ assignmentId, status }: { assignmentId: string; status: string }) => api(`/api/v1/asset-assignments/${encodeURIComponent(assignmentId)}/return`, { method: 'POST', body: JSON.stringify({ returned_on: returned[assignmentId], status }) }), onSuccess: () => { setNotice('Asset assignment updated.'); void client.invalidateQueries({ queryKey: ['asset-assignments', employeeId] }); }, onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Asset return was not saved.') });
  const employeeList = rows(employees.data?.data);
  return <div className="role-task-workspace">
    <section className="glass-card employee-action-form">
      <h2>Register and issue asset</h2>
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); registerAsset.mutate(); }}>
        <h3>1. Register asset</h3>
        <label>Asset tag<input required maxLength={64} pattern="[A-Za-z0-9._-]+" value={assetForm.asset_tag} onChange={(e) => setAssetForm({ ...assetForm, asset_tag: e.target.value })} /></label>
        <label>Asset type<select value={assetForm.asset_type} onChange={(e) => setAssetForm({ ...assetForm, asset_type: e.target.value })}><option value="laptop">Laptop</option><option value="desktop">Desktop</option><option value="monitor">Monitor</option><option value="access_card">Access card</option><option value="phone">Phone</option><option value="other">Other</option></select></label>
        <label>Asset name<input required maxLength={160} value={assetForm.name} onChange={(e) => setAssetForm({ ...assetForm, name: e.target.value })} /></label>
        <label>Serial number (optional)<input maxLength={120} value={assetForm.serial_number} onChange={(e) => setAssetForm({ ...assetForm, serial_number: e.target.value })} /></label>
        <label>Office (optional)<select value={assetForm.office_id} onChange={(e) => setAssetForm({ ...assetForm, office_id: e.target.value })}><option value="">No specific office</option>{rows(offices.data?.data).map((o) => <option key={String(o.id)} value={String(o.id)}>{String(o.name ?? o.id)}</option>)}</select></label>
        <button className="secondary-button" disabled={registerAsset.isPending}>{registerAsset.isPending ? 'Registering…' : 'Register asset'}</button>
      </form>
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); issueAsset.mutate(); }}>
        <h3>2. Issue asset to employee</h3>
        <label>Asset ID<input required type="number" min="1" value={issueForm.asset_id} onChange={(e) => setIssueForm({ ...issueForm, asset_id: e.target.value })} /></label>
        <label>Employee<select required value={issueForm.employee_id} onChange={(e) => setIssueForm({ ...issueForm, employee_id: e.target.value })}><option value="">Select an employee</option>{employeeList.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)}</option>)}</select></label>
        <label>Issued on<input required type="date" max={today()} value={issueForm.issued_on} onChange={(e) => setIssueForm({ ...issueForm, issued_on: e.target.value })} /></label>
        <label>Condition<input maxLength={80} value={issueForm.condition_at_issue} onChange={(e) => setIssueForm({ ...issueForm, condition_at_issue: e.target.value })} /></label>
        <button className="primary-button" disabled={issueAsset.isPending || !issueForm.asset_id || !issueForm.employee_id}>{issueAsset.isPending ? 'Issuing…' : 'Issue asset'}</button>
      </form>
      {(registerAsset.isError || issueAsset.isError || markReturned.isError) && <p role="alert" className="status error">{notice || 'Asset action failed.'}</p>}
      {notice && !registerAsset.isError && !issueAsset.isError && !markReturned.isError && <p role="status" className="status">{notice}</p>}
    </section>
    <section className="glass-card employee-data-card"><h2>Employee asset assignments</h2><label className="role-form">Employee<select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}><option value="">Select an employee</option>{employeeList.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)}</option>)}</select></label>
      {employees.isError && <p role="alert" className="status error">Employee directory is unavailable.</p>}{assignments.isPending && employeeId && <p role="status" className="status">Loading employee assignments…</p>}{assignments.isError && <p role="alert" className="status error">Assignment history is unavailable for this employee or workspace.</p>}
      {rows(assignments.data?.data).map((row, index) => { const id = String(row.id ?? ''); return <div className="role-lifecycle-row" key={id || index}><p className="status">{cleanSummaryText(row)}</p>{row.status === 'issued' && id && <><label>Return date<input type="date" value={returned[id] ?? today()} onChange={(event) => setReturned((current) => ({ ...current, [id]: event.target.value }))} /></label><div className="role-action-row">{['returned','lost','cleared'].map((status) => <button key={status} className="secondary-button" disabled={!returned[id] || markReturned.isPending} onClick={() => markReturned.mutate({ assignmentId: id, status })}>{formatEnumText(status)}</button>)}</div></>}</div>; })}
    </section>
  </div>;
}

export function BiometricSyncPanel({ compact = false }: { compact?: boolean }) {
  const client = useQueryClient(); const devices = useQuery({ queryKey: ['biometric-device-status'], queryFn: () => api<PagePayload>('/api/v1/biometric/devices?per_page=100') });
  const [deviceId, setDeviceId] = useState(''); const [file, setFile] = useState<File | null>(null);
  const batches = useQuery({ queryKey: ['biometric-ingestion-batches', deviceId], enabled: Boolean(deviceId), queryFn: () => api<PagePayload>(`/api/v1/biometric/devices/${encodeURIComponent(deviceId)}/ingestion-batches?per_page=30`) });
  const preview = useMutation({ mutationFn: (upload: File) => { const body = new FormData(); body.set('file', upload); return api<PagePayload>(`/api/v1/biometric/devices/${encodeURIComponent(deviceId)}/attendance-imports/preview`, { method: 'POST', body }); } });
  const confirm = useMutation({ mutationFn: () => { const data = preview.data?.data as Row | undefined; if (!file || typeof data?.preview_key !== 'string') throw new Error('Create a valid preview before confirming.'); const body = new FormData(); body.set('file', file); body.set('preview_key', data.preview_key); return api<PagePayload>(`/api/v1/biometric/devices/${encodeURIComponent(deviceId)}/attendance-imports/confirm`, { method: 'POST', body }); }, onSuccess: () => { void client.invalidateQueries({ queryKey: ['biometric-ingestion-batches', deviceId] }); } });
  const deviceRows = rows(devices.data?.data); const batchRows = rows(batches.data?.data); const selectedDevice = deviceRows.find((row) => String(row.id) === deviceId);
  return <section className={`glass-card employee-data-card ${compact ? 'biometric-compact' : ''}`}><h2>Biometric synchronization status</h2>
    <p className="status">Shows server-received ingestion status. It does not confirm a direct live connection to the terminal or its ADMS service.</p>
    {devices.isPending && <p role="status" className="status">Loading authorized biometric devices…</p>}{devices.isError && <p role="alert" className="status error">Biometric device status is unavailable for this workspace.</p>}
    {!devices.isPending && !devices.isError && deviceRows.length === 0 && <p className="dashboard-empty">No biometric devices registered.</p>}
    {deviceRows.length > 0 && <label className="role-form">Device<select value={deviceId} onChange={(event) => { setDeviceId(event.target.value); preview.reset(); confirm.reset(); }}><option value="">Select a registered device</option>{deviceRows.map((device) => <option key={String(device.id)} value={String(device.id)}>{String(device.name ?? device.code ?? device.id)} · {String(device.serial_number ?? 'serial unavailable')}</option>)}</select></label>}
    {selectedDevice && <p className="biometric-state">{cleanRecordFields(selectedDevice).filter(([key]) => /Status|Serial|Last seen|Last synced|Timezone|Office|Manufacturer|Model/.test(key)).map(([key,value]) => `${key}: ${value}`).join(' · ') || 'Device registered; no synchronization metadata returned.'}</p>}
    {deviceId && <>
      <div className="biometric-import"><h3>Authorized manual attendance import</h3><p>CSV/XLSX preview is validated by the server; only a reviewed preview can be confirmed.</p><form className="role-form" onSubmit={(event) => { event.preventDefault(); if (file) preview.mutate(file); }}><label>Attendance file<input type="file" accept=".csv,.xlsx,.xls" required onChange={(event) => { setFile(event.target.files?.[0] ?? null); preview.reset(); confirm.reset(); }} /></label><button className="secondary-button" disabled={!file || preview.isPending}>Preview import</button></form>
        {preview.isError && <p role="alert" className="status error">{preview.error instanceof ApiError ? preview.error.message : 'The file preview failed.'}</p>}
        {preview.data && (() => {
          const previewData = preview.data.data && typeof preview.data.data === 'object' ? preview.data.data as Row : null;
          const previewRows = Array.isArray(previewData?.preview_rows) ? previewData.preview_rows as Row[] : [];
          return <div className="role-preview"><p role="status" className="status">Review the server’s validation summary before confirming.</p>
            {previewData && <dl className="dashboard-metrics">
              <div className="dashboard-metric"><dt>Rows seen</dt><dd>{String(previewData.rows_seen ?? 0)}</dd></div>
              <div className="dashboard-metric"><dt>Valid rows</dt><dd>{String(previewData.rows_valid ?? 0)}</dd></div>
              <div className="dashboard-metric"><dt>Invalid rows</dt><dd>{String(previewData.rows_invalid ?? 0)}</dd></div>
              {previewData.expires_at ? <div className="dashboard-metric"><dt>Expires at</dt><dd>{formatTimestamp(String(previewData.expires_at))}</dd></div> : null}
            </dl>}
            {previewRows.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Row</th><th>Timestamp</th><th>Timezone</th><th>Event</th><th>Employee ID</th><th>Status</th></tr></thead><tbody>{previewRows.map((row, idx) => <tr key={String(row.row_number ?? idx)}><td>Row {String(row.row_number ?? idx + 1)}</td><td>{row.timestamp ? String(row.timestamp) : '—'}</td><td>{String(row.timezone ?? '—')}</td><td>{row.event_type ? formatEnumText(String(row.event_type)) : 'Auto'}</td><td>{row.employee_identifier_present ? 'Present' : 'Missing'}</td><td><span className={`role-field role-status-badge ${row.error_code ? 'status-rejected' : 'status-active'}`}>{row.error_code ? formatEnumText(String(row.error_code)) : 'Valid'}</span></td></tr>)}</tbody></table></div>}
            <button className="primary-button" disabled={confirm.isPending} onClick={() => confirm.mutate()}>Confirm this preview</button>
          </div>;
        })()}
        {confirm.isError && <p role="alert" className="status error">{confirm.error instanceof ApiError ? confirm.error.message : 'The import was not confirmed.'}</p>}{confirm.data && <p role="status" className="status">Import result returned by the server. Refreshing synchronization history…</p>}
      </div>
      <div className="biometric-batches"><h3>Recent ingestion batches</h3>{batches.isPending && <p role="status" className="status">Loading ingestion history…</p>}{batches.isError && <p role="alert" className="status error">Ingestion history is unavailable.</p>}{batchRows.length === 0 && !batches.isPending && !batches.isError && <p className="dashboard-empty">No ingestion batches are recorded for this device.</p>}{batchRows.map((batch, index) => <div className="role-lifecycle-row" key={String(batch.id ?? index)}><strong>Batch {index + 1} · <span className={`role-field role-status-badge status-${String(batch.status ?? 'unknown').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(batch.status ?? 'unknown'))}</span></strong><p className="status">{cleanSummaryText(batch, ['status', 'id'])}</p></div>)}</div>
    </>}
  </section>;
}

export function MySessionsPanel() {
  const client = useQueryClient();
  const sessions = useQuery({ queryKey: ['my-sessions'], queryFn: mySessions });
  const [notice, setNotice] = useState('');
  // Two-step confirm: first click arms, second click revokes. Applies
  // to web sessions, API tokens, desktop devices and revoke-all.
  const [confirming, setConfirming] = useState<string | null>(null);
  const refresh = () => { void client.invalidateQueries({ queryKey: ['my-sessions'] }); };
  const done = (message: string) => () => { setNotice(message); setConfirming(null); refresh(); };
  const revokeSession = useMutation({ mutationFn: revokeMyWebSession, onSuccess: done('Session revoked. That browser is signed out.') });
  const revokeToken = useMutation({ mutationFn: revokeMyApiToken, onSuccess: done('API token revoked. Calls with it are now rejected.') });
  const revokeDevice = useMutation({ mutationFn: revokeDesktopDevice, onSuccess: done('Desktop device revoked.') });
  const revokeAll = useMutation({ mutationFn: revokeAllMySessions, onSuccess: done('All other web sessions revoked. Only this browser stays signed in.') });
  const data = sessions.data;
  const mutationError = revokeSession.error ?? revokeToken.error ?? revokeDevice.error ?? revokeAll.error;
  const confirmButton = (key: string, label: string, pending: boolean, run: () => void) => (
    confirming === key
      ? <>
          <button type="button" className="primary-button" disabled={pending} onClick={run}>Confirm {label.toLowerCase()}?</button>
          <button type="button" className="text-button" disabled={pending} onClick={() => setConfirming(null)}>Cancel</button>
        </>
      : <button type="button" className="secondary-button" disabled={pending} onClick={() => setConfirming(key)}>{label}</button>
  );
  const closureReasonText = (reason?: string | null) => {
    if (!reason) return null;
    if (reason === 'revoked_by_user') return 'Closed: revoked by you';
    if (/replaced by a newer sign-in/i.test(reason)) return 'Closed: replaced by a newer sign-in (one-login rule)';
    return `Closed: ${formatEnumText(reason)}`;
  };
  return <section className="glass-card employee-data-card"><h2>Sessions &amp; devices</h2>
    <p className="status">Everywhere you are signed in, and the devices paired to your account. Revoking a session, token or device signs it out immediately — a revoked session or token is rejected on its next request.</p>
    <p className="status" role="note"><strong>One-login rule:</strong> your account can be signed in on only one browser at a time. Signing in on another device automatically signs this browser out, and the closed session below shows that reason.</p>
    {sessions.isPending && <p role="status" className="status">Loading your sessions…</p>}
    {sessions.isError && <p role="alert" className="status error">Your sessions could not be loaded.</p>}
    {notice && <p role="status" className="status">{notice}</p>}
    {mutationError && <p role="alert" className="status error">{mutationError instanceof ApiError ? mutationError.message : 'The revocation failed.'}</p>}
    {data && <>
      <h3>Web sessions</h3>
      {data.web_sessions.length === 0 && <p className="status">No web sessions.</p>}
      {data.web_sessions.map((session) => <div className="role-lifecycle-row" key={session.id}>
        <strong>{session.is_current ? 'This browser · ' : ''}{session.status === 'active' ? 'Active' : formatEnumText(session.status)}</strong>
        <p className="status">{session.browser_information ?? session.device_information ?? 'Browser session'} · {session.ip_address ?? 'IP unavailable'} · signed in {formatTimestamp(session.logged_in_at_utc)}{session.logged_out_at_utc ? ` · ended ${formatTimestamp(session.logged_out_at_utc)}` : ''}</p>
        {closureReasonText(session.closure_reason) && <p className="status">{closureReasonText(session.closure_reason)}</p>}
        {!session.is_current && session.status === 'active' && confirmButton(`web:${session.id}`, 'Revoke session', revokeSession.isPending, () => revokeSession.mutate(session.id))}
        {session.is_current && <p className="status">Sign out to end this session.</p>}
      </div>)}
      {data.web_sessions.some((session) => !session.is_current && session.status === 'active') && <div className="role-lifecycle-row">
        <strong>Sign out everywhere else</strong>
        <p className="status">Ends every other web session now; this browser stays signed in.</p>
        {confirmButton('web:all', 'Revoke all other sessions', revokeAll.isPending, () => revokeAll.mutate())}
      </div>}
      <h3>API tokens</h3>
      {data.api_tokens.length === 0 && <p className="status">No API tokens.</p>}
      {data.api_tokens.map((token) => <div className="role-lifecycle-row" key={token.id}>
        <strong>{token.name}{token.is_current ? ' · Current token' : ''}</strong>
        <p className="status">{token.abilities.length > 0 ? token.abilities.join(', ') : 'No abilities'} · created {token.created_at ? formatTimestamp(token.created_at) : 'unknown'}{token.last_used_at ? ` · last used ${formatTimestamp(token.last_used_at)}` : ' · never used'}</p>
        {confirmButton(`token:${token.id}`, 'Revoke token', revokeToken.isPending, () => revokeToken.mutate(token.id))}
      </div>)}
      <h3>Desktop devices</h3>
      {data.desktop_devices.length === 0 && <p className="status">No desktop devices paired.</p>}
      {data.desktop_devices.map((device) => <div className="role-lifecycle-row" key={device.id}>
        <strong>{device.device_name} · {formatEnumText(device.status)}</strong>
        <p className="status">{device.last_heartbeat_at_utc ? `Last heartbeat ${formatTimestamp(device.last_heartbeat_at_utc)}` : 'No heartbeat recorded.'}</p>
        {device.status !== 'revoked' && confirmButton(`device:${device.id}`, 'Disconnect this computer', revokeDevice.isPending, () => revokeDevice.mutate(device.id))}
      </div>)}
    </>}
  </section>;
}

const policyTypeOptions: Array<[string, string]> = [
  ['employee_handbook', 'Employee Handbook'],
  ['code_of_conduct', 'Code of Conduct'],
  ['nda', 'Non-Disclosure Agreement (NDA)'],
  ['privacy_policy', 'Privacy Policy'],
  ['leave_policy', 'Leave Policy'],
  ['attendance_tcr_policy', 'Attendance & TCR Policy'],
  ['it_asset_usage_policy', 'IT Asset Usage Policy'],
  ['disciplinary_policy', 'Disciplinary Policy'],
  ['offer_letter', 'Offer Letter Terms'],
];

function apiPathOnly(rawUrl: unknown): string {
  if (typeof rawUrl !== 'string' || !rawUrl) return '';
  try {
    const parsed = new URL(rawUrl, window.location.origin);
    return parsed.pathname.startsWith('/api/v1/') ? `${parsed.pathname}${parsed.search}` : '';
  } catch {
    return '';
  }
}

function detectVideoDurationSeconds(file: File): Promise<number | null> {
  return new Promise((resolve) => {
    const url = URL.createObjectURL(file);
    const probe = document.createElement('video');
    probe.preload = 'metadata';
    const done = (value: number | null) => {
      URL.revokeObjectURL(url);
      resolve(value);
    };
    probe.onloadedmetadata = () => {
      const secs = Number.isFinite(probe.duration) && probe.duration > 0 ? Math.max(1, Math.round(probe.duration)) : null;
      done(secs);
    };
    probe.onerror = () => done(null);
    probe.src = url;
  });
}

type YouTubeDurationPlayer = { cueVideoById: (videoId: string) => void; getDuration: () => number; destroy: () => void };
type YouTubePlayerApi = {
  Player: new (element: HTMLElement, options: {
    videoId: string;
    playerVars: Record<string, string | number>;
    events: { onReady: (event: { target: YouTubeDurationPlayer }) => void; onStateChange: () => void; onError: () => void };
  }) => YouTubeDurationPlayer;
};
type YouTubeWindow = Window & { YT?: YouTubePlayerApi; onYouTubeIframeAPIReady?: () => void };

let youTubePlayerApi: Promise<YouTubePlayerApi> | null = null;

function parseYouTubeVideoId(input: string): string | null {
  try {
    const url = new URL(input.trim());
    if (url.protocol !== 'https:') return null;
    const host = url.hostname.toLowerCase().replace(/^www\./, '');
    let candidate = '';
    if (host === 'youtu.be') candidate = url.pathname.split('/').filter(Boolean)[0] ?? '';
    else if (['youtube.com', 'youtube-nocookie.com', 'm.youtube.com', 'music.youtube.com'].includes(host)) {
      if (url.pathname === '/watch') candidate = url.searchParams.get('v') ?? '';
      else candidate = url.pathname.match(/^\/(?:embed|shorts|live)\/([A-Za-z0-9_-]{11})(?:\/|$)/)?.[1] ?? '';
    }
    return /^[A-Za-z0-9_-]{11}$/.test(candidate) ? candidate : null;
  } catch {
    return null;
  }
}

function loadYouTubePlayerApi(): Promise<YouTubePlayerApi> {
  const target = window as YouTubeWindow;
  if (target.YT?.Player) return Promise.resolve(target.YT);
  if (!youTubePlayerApi) {
    youTubePlayerApi = new Promise<YouTubePlayerApi>((resolve, reject) => {
      let settled = false;
      const previousReady = target.onYouTubeIframeAPIReady;
      const finish = (api: YouTubePlayerApi | null) => {
        if (settled) return;
        settled = true;
        window.clearTimeout(timeout);
        if (target.onYouTubeIframeAPIReady === readyHandler) target.onYouTubeIframeAPIReady = previousReady;
        if (api?.Player) resolve(api); else reject(new Error('YouTube video details could not be loaded.'));
      };
      const timeout = window.setTimeout(() => finish(null), 12000);
      const readyHandler = () => {
        try { previousReady?.(); } finally { finish(target.YT ?? null); }
      };
      target.onYouTubeIframeAPIReady = readyHandler;
      let script = document.querySelector<HTMLScriptElement>('script[data-eev-youtube-player-api]');
      if (!script) {
        script = document.createElement('script');
        script.src = 'https://www.youtube.com/iframe_api';
        script.async = true;
        script.dataset.eevYoutubePlayerApi = 'true';
        script.onerror = () => finish(null);
        document.head.append(script);
      }
    }).catch((error: unknown) => {
      youTubePlayerApi = null;
      throw error;
    });
  }
  return youTubePlayerApi;
}

function detectYouTubeDurationSeconds(videoId: string): Promise<number | null> {
  return loadYouTubePlayerApi().then((api) => new Promise<number | null>((resolve) => {
    const holder = document.createElement('div');
    holder.setAttribute('aria-hidden', 'true');
    holder.style.cssText = 'position:fixed;left:-10000px;top:0;width:200px;height:200px;overflow:hidden';
    document.body.append(holder);
    let player: YouTubeDurationPlayer | null = null;
    let poll: number | undefined;
    let done = false;
    const finish = (duration: number | null) => {
      if (done) return;
      done = true;
      window.clearTimeout(timeout);
      if (poll !== undefined) window.clearInterval(poll);
      try { player?.destroy(); } catch { /* The iframe may have failed before it was ready. */ }
      holder.remove();
      resolve(duration);
    };
    const check = () => {
      const seconds = Math.ceil(player?.getDuration() ?? 0);
      if (seconds >= 1 && seconds <= 14400) finish(seconds);
    };
    const timeout = window.setTimeout(() => finish(null), 15000);
    try {
      player = new api.Player(holder, {
        videoId,
        playerVars: { autoplay: 0, controls: 0, disablekb: 1, enablejsapi: 1, origin: window.location.origin, playsinline: 1 },
        events: {
          onReady: (event) => { player = event.target; player.cueVideoById(videoId); check(); poll = window.setInterval(check, 250); },
          onStateChange: check,
          onError: () => finish(null),
        },
      });
    } catch {
      finish(null);
    }
  })).catch(() => null);
}

function OnboardingContentManager({ showPolicyDocuments = true }: { showPolicyDocuments?: boolean } = {}) {
  const client = useQueryClient();
  const policiesQuery = useQuery({
    queryKey: ['onboarding-policies-manage'],
    queryFn: () => api<{ data?: { policies?: Row[] } }>('/api/v1/onboarding/policies/manage'),
    enabled: showPolicyDocuments,
  });
  const videosQuery = useQuery({
    queryKey: ['onboarding-orientation-manage'],
    queryFn: () => api<{ data?: { videos?: Row[]; fallback?: Row | null; voice?: { configured?: boolean; provider?: string | null; voice_id?: string | null; model?: string | null } } }>('/api/v1/onboarding/orientation/manage'),
  });

  const [policyForm, setPolicyForm] = useState({ title: '', policy_type: 'employee_handbook', version: 'v1', mandatory: true, publishNow: true });
  const [policyFile, setPolicyFile] = useState<File | null>(null);
  const policyFileRef = useRef<HTMLInputElement>(null);
  const [policyMessage, setPolicyMessage] = useState('');
  const [editingPolicyId, setEditingPolicyId] = useState<number | null>(null);
  const [editPolicyForm, setEditPolicyForm] = useState({ title: '', mandatory: true, version: '', originalVersion: '' });
  const [editPolicyFile, setEditPolicyFile] = useState<File | null>(null);

  const [videoForm, setVideoForm] = useState({ title: '', provider: 'private_file', duration_seconds: '', max_playback_rate: '1', youtube_url: '' });
  const [videoFile, setVideoFile] = useState<File | null>(null);
  const videoFileRef = useRef<HTMLInputElement>(null);
  const videoFileDurationLookup = useRef(0);
  const youtubeDurationLookup = useRef(0);
  const [youtubeDurationPending, setYoutubeDurationPending] = useState(false);
  const [youtubeDurationMessage, setYoutubeDurationMessage] = useState('');
  const [videoMessage, setVideoMessage] = useState('');
  const [editingVideoId, setEditingVideoId] = useState<number | null>(null);
  const [editVideoForm, setEditVideoForm] = useState({ title: '', duration_seconds: '', max_playback_rate: '1' });
  const [editVideoFile, setEditVideoFile] = useState<File | null>(null);
  const editVideoFileDurationLookup = useRef(0);
  const [previewVideoUrl, setPreviewVideoUrl] = useState<string | null>(null);
  const [previewYoutubeUrl, setPreviewYoutubeUrl] = useState<string | null>(null);

  const invalidatePolicies = () => {
    void client.invalidateQueries({ queryKey: ['onboarding-policies-manage'] });
    void client.invalidateQueries({ queryKey: ['employee-policy-library'] });
    void client.invalidateQueries({ queryKey: ['onboarding'] });
    void client.invalidateQueries({ queryKey: ['role-panels'] });
  };
  const invalidateVideos = () => {
    void client.invalidateQueries({ queryKey: ['onboarding-orientation-manage'] });
    void client.invalidateQueries({ queryKey: ['onboarding'] });
  };

  const uploadPolicy = useMutation({
    mutationFn: async () => {
      if (!policyFile) throw new Error('Select a valid PDF file before uploading.');
      const body = new FormData();
      body.set('title', policyForm.title.trim());
      body.set('policy_type', policyForm.policy_type);
      body.set('version', policyForm.version.trim());
      body.set('mandatory', policyForm.mandatory ? '1' : '0');
      body.set('file', policyFile);
      const created = await api<{ data?: { id?: number } }>('/api/v1/onboarding/policies', { method: 'POST', body });
      if (policyForm.publishNow && created.data?.id) {
        await api(`/api/v1/onboarding/policies/${created.data.id}/publish`, { method: 'POST', body: '{}' });
      }
      return created;
    },
    onSuccess: () => {
      setPolicyMessage(policyForm.publishNow ? 'New policy published and previous policy replaced cleanly.' : 'Policy PDF saved as a draft.');
      setPolicyForm((prev) => ({
        title: '',
        policy_type: prev.policy_type,
        version: /^v(\d+)$/i.test(prev.version.trim()) ? `v${Number(prev.version.trim().slice(1)) + 1}` : `v${Date.now().toString().slice(-4)}`,
        mandatory: true,
        publishNow: true,
      }));
      setPolicyFile(null);
      if (policyFileRef.current) policyFileRef.current.value = '';
      invalidatePolicies();
    },
    onError: (err) => setPolicyMessage(err instanceof ApiError || err instanceof Error ? err.message : 'Policy upload failed.'),
  });

  const publishDraftPolicy = useMutation({
    mutationFn: (id: number) => api(`/api/v1/onboarding/policies/${id}/publish`, { method: 'POST', body: '{}' }),
    onSuccess: () => { setPolicyMessage('Policy published. Previous published policy has been replaced automatically.'); invalidatePolicies(); },
    onError: (err) => setPolicyMessage(err instanceof ApiError ? err.message : 'Policy could not be published.'),
  });

  const savePolicyEdit = useMutation({
    mutationFn: async () => {
      if (!editingPolicyId) throw new Error('Select a policy to edit.');
      const trimmedVersion = editPolicyForm.version.trim();
      const versionChanged = trimmedVersion !== '' && trimmedVersion !== editPolicyForm.originalVersion;
      if (editPolicyFile) {
        const body = new FormData();
        body.set('title', editPolicyForm.title.trim());
        body.set('mandatory', editPolicyForm.mandatory ? '1' : '0');
        if (versionChanged) body.set('version', trimmedVersion);
        body.set('file', editPolicyFile);
        return api(`/api/v1/onboarding/policies/${editingPolicyId}/update`, { method: 'POST', body });
      }
      return api(`/api/v1/onboarding/policies/${editingPolicyId}`, {
        method: 'PATCH',
        body: JSON.stringify({
          title: editPolicyForm.title.trim(),
          mandatory: editPolicyForm.mandatory,
          ...(versionChanged ? { version: trimmedVersion } : {}),
        }),
      });
    },
    onSuccess: () => {
      setPolicyMessage('Policy updated and saved. The latest version is now active.');
      setEditingPolicyId(null);
      setEditPolicyFile(null);
      invalidatePolicies();
    },
    onError: (err) => setPolicyMessage(err instanceof ApiError || err instanceof Error ? err.message : 'Policy update failed.'),
  });

  const uploadVideo = useMutation({
    mutationFn: async () => {
      const durationSeconds = Number(videoForm.duration_seconds);
      if (!Number.isInteger(durationSeconds) || durationSeconds < 1 || durationSeconds > 14400) {
        throw new Error(videoForm.provider === 'youtube'
          ? 'Paste a playable YouTube link and wait for its duration to be detected.'
          : 'Choose a valid video file and wait for its duration to be detected.');
      }
      const body = new FormData();
      body.set('title', videoForm.title.trim());
      body.set('provider', videoForm.provider);
      body.set('duration_seconds', String(durationSeconds));
      body.set('max_playback_rate', videoForm.max_playback_rate);
      if (videoForm.provider === 'youtube') {
        const videoId = parseYouTubeVideoId(videoForm.youtube_url);
        if (!videoId) throw new Error('Enter a valid YouTube video link.');
        body.set('youtube_video_id', videoId);
      } else {
        if (!videoFile) throw new Error('Choose an MP4 or WebM video file.');
        body.set('file', videoFile);
      }
      return api('/api/v1/onboarding/orientation/manage', { method: 'POST', body });
    },
    onSuccess: () => {
      if (previewVideoUrl) { URL.revokeObjectURL(previewVideoUrl); setPreviewVideoUrl(null); }
      setPreviewYoutubeUrl(null);
      setEditingVideoId(null);
      setEditVideoFile(null);
      setVideoMessage('New orientation video uploaded and published. Previous orientation video has been replaced automatically.');
      setVideoForm({ title: '', provider: 'private_file', duration_seconds: '', max_playback_rate: '1', youtube_url: '' });
      setVideoFile(null);
      videoFileDurationLookup.current += 1;
      youtubeDurationLookup.current += 1;
      setYoutubeDurationPending(false);
      setYoutubeDurationMessage('');
      if (videoFileRef.current) videoFileRef.current.value = '';
      invalidateVideos();
    },
    onError: (err) => setVideoMessage(err instanceof ApiError || err instanceof Error ? err.message : 'Orientation video upload failed.'),
  });

  const changeYouTubeLink = (url: string) => {
    const lookupId = ++youtubeDurationLookup.current;
    setVideoForm((current) => ({ ...current, youtube_url: url, duration_seconds: '' }));
    setYoutubeDurationMessage('');
    setVideoMessage('');
    const videoId = parseYouTubeVideoId(url);
    if (!url.trim()) { setYoutubeDurationPending(false); return; }
    if (!videoId) { setYoutubeDurationPending(false); setYoutubeDurationMessage('Paste a YouTube video link to check it.'); return; }
    setYoutubeDurationPending(true);
    void detectYouTubeDurationSeconds(videoId).then((seconds) => {
      if (lookupId !== youtubeDurationLookup.current) return;
      if (!seconds) {
        setYoutubeDurationMessage('Could not read this video. Check that the YouTube link opens and the video is public or unlisted.');
        return;
      }
      setVideoForm((current) => ({ ...current, youtube_url: url, duration_seconds: String(seconds) }));
      setYoutubeDurationMessage('YouTube link checked; duration detected automatically.');
    }).finally(() => {
      if (lookupId === youtubeDurationLookup.current) setYoutubeDurationPending(false);
    });
  };

  const saveVideoEdit = useMutation({
    mutationFn: async () => {
      if (!editingVideoId) throw new Error('Select a video configuration to edit.');
      const body = new FormData();
      body.set('title', editVideoForm.title.trim());
      if (editVideoForm.duration_seconds) body.set('duration_seconds', editVideoForm.duration_seconds);
      if (editVideoForm.max_playback_rate) body.set('max_playback_rate', editVideoForm.max_playback_rate);
      if (editVideoFile) body.set('file', editVideoFile);
      return api(`/api/v1/onboarding/orientation/manage/${editingVideoId}/update`, { method: 'POST', body });
    },
    onSuccess: () => {
      if (previewVideoUrl) { URL.revokeObjectURL(previewVideoUrl); setPreviewVideoUrl(null); }
      setPreviewYoutubeUrl(null);
      setVideoMessage('Orientation video updated and active. Previous version has been replaced automatically.');
      setEditingVideoId(null);
      setEditVideoFile(null);
      invalidateVideos();
    },
    onError: (err) => setVideoMessage(err instanceof ApiError || err instanceof Error ? err.message : 'Orientation video update failed.'),
  });

  const openPolicyPreview = async (contentUrl: unknown) => {
    const path = apiPathOnly(contentUrl);
    if (!path) { setPolicyMessage('Preview path unavailable.'); return; }
    const popup = window.open('about:blank', '_blank');
    if (popup) { popup.opener = null; popup.document.body.textContent = 'Loading private policy PDF…'; }
    try {
      const blob = await apiBlob(path);
      const url = URL.createObjectURL(blob);
      if (popup) popup.location.replace(url);
    } catch (err) {
      if (popup) popup.close();
      setPolicyMessage(err instanceof ApiError ? err.message : 'Could not open policy PDF.');
    }
  };

  const openVideoPreview = async (video: Row) => {
    if (previewVideoUrl) { URL.revokeObjectURL(previewVideoUrl); setPreviewVideoUrl(null); }
    setPreviewYoutubeUrl(null);
    if (video.provider === 'youtube' && typeof video.content_url === 'string') {
      setPreviewYoutubeUrl(video.content_url);
      return;
    }
    const path = apiPathOnly(video.content_url);
    if (!path) { setVideoMessage('Video preview stream is unavailable.'); return; }
    try {
      const blob = await apiBlob(path);
      setPreviewVideoUrl(URL.createObjectURL(blob));
    } catch (err) {
      setVideoMessage(err instanceof ApiError ? err.message : 'Could not load orientation video preview.');
    }
  };

  const policies = policiesQuery.data?.data?.policies ?? [];
  const activePolicies = policies.filter((policy) => policy.status !== 'retired');
  const retiredPolicies = policies.filter((policy) => policy.status === 'retired');
  const videos = videosQuery.data?.data?.videos ?? [];
  const activeVideos = videos.filter((video) => video.status !== 'retired');
  const retiredVideos = videos.filter((video) => video.status === 'retired');
  const fallbackVideo = videosQuery.data?.data?.fallback ?? null;
  const orientationVoice = videosQuery.data?.data?.voice ?? null;

  // Reuses the shared active-employee directory (same query key as the admin
  // idle controls) for the one manual greeting-override upload. No new
  // picker was built for it.
  const greetingEmployeesQuery = useQuery({
    queryKey: ['shared', 'employees-active'],
    queryFn: () => api<PagePayload>('/api/v1/employee-directory?status=active&per_page=100'),
  });
  const greetingEmployees = rows(greetingEmployeesQuery.data?.data)
    .map((employee) => ({
      id: Number(employee.id),
      name: String(employee.full_name ?? employee.name ?? employee.employee_number ?? employee.id),
    }))
    .filter((employee) => Number.isInteger(employee.id) && employee.id > 0);

  return <>
    {showPolicyDocuments && <section className="glass-card employee-data-card">
      <h2>Onboarding Policy Documents (Upload &amp; Edit)</h2>
      <p className="status">Upload a company policy PDF for onboarding employees. Publishing a new or updated policy automatically replaces the previous published policy.</p>
      <form className="role-form role-form-grid" onSubmit={(event: FormEvent) => { event.preventDefault(); setPolicyMessage(''); uploadPolicy.mutate(); }}>
        <label>Policy title<input required maxLength={190} value={policyForm.title} onChange={(e) => setPolicyForm({ ...policyForm, title: e.target.value })} placeholder="e.g. Company Handbook & Code of Conduct" /></label>
        <label>Policy type<select value={policyForm.policy_type} onChange={(e) => setPolicyForm({ ...policyForm, policy_type: e.target.value })}>{policyTypeOptions.map(([val, label]) => <option key={val} value={val}>{label}</option>)}</select></label>
        <label>Version<input required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]{0,31}" value={policyForm.version} onChange={(e) => setPolicyForm({ ...policyForm, version: e.target.value })} placeholder="v1" /></label>
        <label className="role-form-full">Policy PDF (letters, digits, spaces, hyphen, underscore filename)<input ref={policyFileRef} type="file" accept="application/pdf" required onChange={(e) => setPolicyFile(e.target.files?.[0] ?? null)} /></label>
        <label className="role-checkbox"><input type="checkbox" checked={policyForm.mandatory} onChange={(e) => setPolicyForm({ ...policyForm, mandatory: e.target.checked })} /> Mandatory acceptance before dashboard/orientation</label>
        <label className="role-checkbox"><input type="checkbox" checked={policyForm.publishNow} onChange={(e) => setPolicyForm({ ...policyForm, publishNow: e.target.checked })} /> Publish immediately for onboarding employees</label>
        <button className="primary-button" disabled={uploadPolicy.isPending}>{uploadPolicy.isPending ? 'Uploading policy…' : policyForm.publishNow ? 'Upload & publish policy' : 'Save policy draft'}</button>
      </form>
      {policyMessage && <p role={uploadPolicy.isError || savePolicyEdit.isError ? 'alert' : 'status'} className={`status ${uploadPolicy.isError || savePolicyEdit.isError ? 'error' : ''}`}>{policyMessage}</p>}
      <h3>Active policy documents</h3>
      {policiesQuery.isPending && <p role="status" className="status">Loading policies…</p>}
      {!policiesQuery.isPending && activePolicies.length === 0 && <p className="dashboard-empty">No active onboarding policy PDFs have been uploaded yet.</p>}
      {activePolicies.map((policy) => {
        const id = Number(policy.id);
        const isEditing = editingPolicyId === id;
        return <div className="role-lifecycle-row" key={id}>
          <strong>{String(policy.title ?? policy.policy_type)} · Version {String(policy.version)} ({formatEnumText(String(policy.status ?? 'draft'))})</strong>
          <p className="status">{formatEnumText(String(policy.policy_type ?? ''))} · {policy.mandatory ? 'Mandatory' : 'Optional'}{policy.effective_from_utc ? ` · Published ${formatTimestamp(String(policy.effective_from_utc))}` : ''}</p>
          <div className="role-inline">
            <button type="button" className="secondary-button" onClick={() => void openPolicyPreview(policy.content_url)}>Preview PDF</button>
            {policy.status === 'draft' && <button type="button" className="primary-button" disabled={publishDraftPolicy.isPending} onClick={() => publishDraftPolicy.mutate(id)}>Publish</button>}
            <button type="button" className="secondary-button" onClick={() => {
              if (isEditing) { setEditingPolicyId(null); setEditPolicyFile(null); return; }
              const currentVersion = String(policy.version ?? '');
              setEditingPolicyId(id);
              setEditPolicyFile(null);
              setEditPolicyForm({ title: String(policy.title ?? ''), mandatory: Boolean(policy.mandatory), version: currentVersion, originalVersion: currentVersion });
            }}>{isEditing ? 'Close editor' : 'Edit policy'}</button>
          </div>
          {isEditing && <form className="role-form" onSubmit={(e) => { e.preventDefault(); setPolicyMessage(''); savePolicyEdit.mutate(); }}>
            <label>Updated title<input required maxLength={190} value={editPolicyForm.title} onChange={(e) => setEditPolicyForm({ ...editPolicyForm, title: e.target.value })} /></label>
            <label>Version<input maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]{0,31}" value={editPolicyForm.version} onChange={(e) => setEditPolicyForm({ ...editPolicyForm, version: e.target.value })} placeholder="Auto-versioned if unchanged" /></label>
            <label>Replacement PDF (optional — replaces &amp; publishes new version)<input type="file" accept="application/pdf" onChange={(e) => setEditPolicyFile(e.target.files?.[0] ?? null)} /></label>
            <label className="role-checkbox"><input type="checkbox" checked={editPolicyForm.mandatory} onChange={(e) => setEditPolicyForm({ ...editPolicyForm, mandatory: e.target.checked })} /> Mandatory</label>
            <button className="primary-button" disabled={savePolicyEdit.isPending}>{savePolicyEdit.isPending ? 'Saving…' : 'Save policy changes'}</button>
          </form>}
        </div>;
      })}
      {retiredPolicies.length > 0 && <details className="role-history-details" style={{ marginTop: 12 }}>
        <summary style={{ cursor: 'pointer', fontSize: 13, color: 'var(--mu)' }}>Previous replaced versions ({retiredPolicies.length})</summary>
        <div className="data-card-list">
          {retiredPolicies.map((policy) => <div className="role-lifecycle-row" key={Number(policy.id)} style={{ opacity: 0.78 }}>
            <strong>{String(policy.title ?? policy.policy_type)} · Version {String(policy.version)} (Replaced)</strong>
            <p className="status">{formatEnumText(String(policy.policy_type ?? ''))}{policy.retired_at_utc ? ` · Replaced ${formatTimestamp(String(policy.retired_at_utc))}` : ''}</p>
          </div>)}
        </div>
      </details>}
    </section>}

    <section className="glass-card employee-data-card">
      <h2>HR Policy &amp; Orientation Video</h2>
      <p className="status">Upload an MP4/WebM file or paste a YouTube link. Video length is detected automatically. Uploading or replacing a video automatically replaces the previously published orientation video.</p>
      <form className="role-form role-form-grid" onSubmit={(event: FormEvent) => { event.preventDefault(); setVideoMessage(''); uploadVideo.mutate(); }}>
        <label>Video title<input required maxLength={190} value={videoForm.title} onChange={(e) => setVideoForm({ ...videoForm, title: e.target.value })} placeholder="e.g. HR Policy & Culture Walkthrough" /></label>
        <label>Video source<select value={videoForm.provider} onChange={(e) => {
          videoFileDurationLookup.current += 1;
          youtubeDurationLookup.current += 1;
          setYoutubeDurationPending(false);
          setYoutubeDurationMessage('');
          setVideoMessage('');
          setVideoForm((current) => ({ ...current, provider: e.target.value, duration_seconds: '', youtube_url: '' }));
          setVideoFile(null);
          if (videoFileRef.current) videoFileRef.current.value = '';
        }}><option value="private_file">Upload video file (MP4 / WebM)</option><option value="youtube">YouTube video link</option></select></label>
        {videoForm.provider === 'private_file'
          ? <label>Orientation video file (.mp4 or .webm)<input ref={videoFileRef} type="file" accept="video/mp4,video/webm" required onChange={(e) => {
              const selected = e.target.files?.[0] ?? null;
              const lookupId = ++videoFileDurationLookup.current;
              setVideoFile(selected);
              setVideoForm((current) => ({ ...current, duration_seconds: '' }));
              setVideoMessage('');
              if (selected) {
                void detectVideoDurationSeconds(selected).then((secs) => {
                  if (lookupId !== videoFileDurationLookup.current) return;
                  if (secs) setVideoForm((cur) => ({ ...cur, duration_seconds: String(secs) }));
                  else setVideoMessage('The video duration could not be read. Choose a valid MP4 or WebM file.');
                });
              }
            }} /></label>
          : <label>YouTube video link<input required type="url" maxLength={2048} value={videoForm.youtube_url} onChange={(e) => changeYouTubeLink(e.target.value)} placeholder="https://youtu.be/… or https://youtube.com/watch?v=…" /></label>}
        {(youtubeDurationMessage || (videoForm.provider === 'youtube' && youtubeDurationPending)) && <p role={youtubeDurationMessage.startsWith('Could not') ? 'alert' : 'status'} className={youtubeDurationMessage.startsWith('Could not') ? 'status error' : 'status'}>{youtubeDurationPending ? 'Checking the YouTube link and detecting video length…' : youtubeDurationMessage}</p>}
        {videoForm.provider === 'private_file' && videoFile && !videoForm.duration_seconds && <p role="status" className="status">Detecting video length…</p>}
        <label>Maximum playback speed<select value={videoForm.max_playback_rate} onChange={(e) => setVideoForm({ ...videoForm, max_playback_rate: e.target.value })}><option value="1">1.0x (Standard real-time)</option><option value="1.5">1.5x</option><option value="2">2.0x</option></select></label>
        <button className="primary-button" disabled={uploadVideo.isPending || youtubeDurationPending || !videoForm.duration_seconds || (videoForm.provider === 'private_file' && !videoFile)}>{uploadVideo.isPending ? 'Uploading orientation video…' : 'Upload & publish orientation video'}</button>
      </form>
      <p className="status">Keep the YouTube video Unlisted — the link must not be public.</p>
      <p className="status">This lock works inside the portal only — anyone opening the YouTube link directly can skip ahead.</p>
      {videoMessage && <p role={uploadVideo.isError || saveVideoEdit.isError ? 'alert' : 'status'} className={`status ${uploadVideo.isError || saveVideoEdit.isError ? 'error' : ''}`}>{videoMessage}</p>}
      <h3>Active orientation video</h3>
      {videosQuery.isPending && <p role="status" className="status">Loading orientation videos…</p>}
      {!videosQuery.isPending && activeVideos.length === 0 && !fallbackVideo && <p className="dashboard-empty">No active orientation video uploaded yet.</p>}
      {!videosQuery.isPending && activeVideos.length === 0 && fallbackVideo && <div className="role-lifecycle-row"><strong>{String(fallbackVideo.title)}</strong><p className="status">Duration {formatDurationSeconds(Number(fallbackVideo.duration_seconds ?? 0))}</p></div>}
      {activeVideos.map((video) => {
        const id = Number(video.id);
        const isEditing = editingVideoId === id;
        return <div className="role-lifecycle-row" key={id}>
          <strong>{String(video.title)} · {formatEnumText(String(video.status ?? 'published'))}</strong>
          <p className="status">{video.provider === 'youtube' ? `YouTube (${String(video.youtube_video_id ?? '')})` : 'Uploaded Private Video'} · Duration {formatDurationSeconds(Number(video.duration_seconds ?? 0))} · Max {String(video.max_playback_rate ?? 1)}x{video.published_at_utc ? ` · Published ${formatTimestamp(String(video.published_at_utc))}` : ''}</p>
          <div className="role-inline">
            <button type="button" className="secondary-button" onClick={() => void openVideoPreview(video)}>Preview video</button>
            <button type="button" className="secondary-button" onClick={() => {
              if (isEditing) { editVideoFileDurationLookup.current += 1; setEditingVideoId(null); setEditVideoFile(null); return; }
              editVideoFileDurationLookup.current += 1;
              setEditingVideoId(id);
              setEditVideoFile(null);
              setEditVideoForm({ title: String(video.title ?? ''), duration_seconds: String(video.duration_seconds ?? 60), max_playback_rate: String(video.max_playback_rate ?? 1) });
            }}>{isEditing ? 'Close editor' : 'Edit video'}</button>
          </div>
          {isEditing && <form className="role-form" onSubmit={(e) => { e.preventDefault(); setVideoMessage(''); saveVideoEdit.mutate(); }}>
            <label>Updated title<input required maxLength={190} value={editVideoForm.title} onChange={(e) => setEditVideoForm({ ...editVideoForm, title: e.target.value })} /></label>
            <label>Replacement video file (optional .mp4 / .webm)<input type="file" accept="video/mp4,video/webm" onChange={(e) => {
              const selected = e.target.files?.[0] ?? null;
              const lookupId = ++editVideoFileDurationLookup.current;
              setEditVideoFile(selected);
              setVideoMessage('');
              setEditVideoForm((current) => ({ ...current, duration_seconds: selected ? '' : String(video.duration_seconds ?? 60) }));
              if (selected) {
                void detectVideoDurationSeconds(selected).then((secs) => {
                  if (lookupId !== editVideoFileDurationLookup.current) return;
                  if (secs) setEditVideoForm((cur) => ({ ...cur, duration_seconds: String(secs) }));
                  else setVideoMessage('The replacement video duration could not be read. Choose a valid MP4 or WebM file.');
                });
              }
            }} /></label>
            {editVideoFile && !editVideoForm.duration_seconds && <p role="status" className="status">Detecting replacement video length…</p>}
            <label>Max playback speed<select value={editVideoForm.max_playback_rate} onChange={(e) => setEditVideoForm({ ...editVideoForm, max_playback_rate: e.target.value })}><option value="1">1.0x</option><option value="1.5">1.5x</option><option value="2">2.0x</option></select></label>
            <button className="primary-button" disabled={saveVideoEdit.isPending || Boolean(editVideoFile && !editVideoForm.duration_seconds)}>{saveVideoEdit.isPending ? 'Saving…' : 'Save video changes'}</button>
          </form>}
        </div>;
      })}
      {retiredVideos.length > 0 && <details className="role-history-details" style={{ marginTop: 12 }}>
        <summary style={{ cursor: 'pointer', fontSize: 13, color: 'var(--mu)' }}>Previous replaced videos ({retiredVideos.length})</summary>
        <div className="data-card-list">
          {retiredVideos.map((video) => <div className="role-lifecycle-row" key={Number(video.id)} style={{ opacity: 0.78 }}>
            <strong>{String(video.title)} (Replaced)</strong>
            <p className="status">Duration {formatDurationSeconds(Number(video.duration_seconds ?? 0))}{video.retired_at_utc ? ` · Replaced ${formatTimestamp(String(video.retired_at_utc))}` : ''}</p>
          </div>)}
        </div>
      </details>}
      {previewVideoUrl && <div className="role-preview"><video controls src={previewVideoUrl} style={{ width: '100%', maxWidth: 640, borderRadius: 12 }} /></div>}
      {previewYoutubeUrl && <div className="role-preview"><iframe title="Orientation preview" src={previewYoutubeUrl} style={{ width: '100%', maxWidth: 640, height: 360, border: 0, borderRadius: 12 }} /></div>}
    </section>
    <OrientationVoiceSetup
      voice={orientationVoice ? {
        configured: Boolean(orientationVoice.configured),
        provider: orientationVoice.provider ?? null,
        voice_id: orientationVoice.voice_id ?? null,
        model: orientationVoice.model ?? null,
      } : null}
      employees={greetingEmployees}
      onSaved={() => void client.invalidateQueries({ queryKey: ['onboarding-orientation-manage'] })}
    />
  </>;
}

function LiveDesktopPresencePanel() {
  const client = useQueryClient();
  // SSE live updates: presence rows refresh as events arrive; the 15s
  // polling below stays as the fallback when the stream is down.
  const liveStatus = useLiveUpdates(client, [['desktop-live-presence']]);
  const query = useQuery({
    queryKey: ['desktop-live-presence'],
    queryFn: () => api<PagePayload>('/api/v1/desktop/presence?per_page=50'),
    retry: false,
    refetchInterval: (q) => (q.state.error instanceof ApiError && q.state.error.status === 426 ? false : 15_000),
    refetchIntervalInBackground: false,
  });
  const items = rows(query.data?.data);
  return <section className="glass-card employee-data-card">
    <div className="hd"><h2>Live desktop presence</h2><button type="button" className="gh" onClick={() => void query.refetch()}>Refresh</button></div>
    <p className="status">Shows connected desktop companions and current work state. {liveStatus === 'live' ? '● Live updates — counts refresh without reload.' : 'Updates every 15 seconds.'}</p>
    {query.isPending && <p role="status" className="status">Checking live desktop presence…</p>}
    {query.isError && <p role="alert" className="status error">{query.error instanceof ApiError && query.error.status === 426
      ? 'Desktop telemetry presence requires a verified HTTPS connection.'
      : 'Live desktop presence could not be loaded.'}</p>}
    {!query.isPending && !query.isError && items.length === 0 && <p className="dashboard-empty">No active paired desktop companions are reporting right now.</p>}
    {items.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Employee</th><th>Device</th><th>Connection</th><th>Work state</th><th>Active / Idle Today</th><th>Active Input Ratio</th><th>Last heartbeat</th></tr></thead><tbody>
      {items.map((row, idx) => {
        const activeSec = Number(row.today_active_seconds ?? 0);
        const idleSec = Number(row.today_idle_seconds ?? 0);
        const fmt = (s: number) => (s >= 60 ? `${Math.floor(s / 60)}m ${s % 60}s` : `${s}s`);
        const prod = row.today_productivity_percent;
        return <tr key={String(row.device_id ?? idx)}>
          <td>{String(row.employee_name ?? `Employee #${row.employee_id ?? '—'}`)}</td>
          <td>{String(row.device_name ?? (row.device_id != null ? `Device ${row.device_id}` : 'Unknown device'))}{row.platform ? ` (${String(row.platform)})` : ''}</td>
          <td><span className={`role-field role-status-badge status-${String(row.connection_state ?? 'unknown').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(row.connection_state ?? 'unknown'))}</span></td>
          <td><span className={`role-field role-status-badge status-${String(row.work_state ?? 'unknown').toLowerCase().replace(/[^a-z]+/g, '-')}`}>{formatEnumText(String(row.work_state ?? 'unknown'))}</span></td>
          <td>{`${fmt(activeSec)} / ${fmt(idleSec)}`}</td>
          <td>{prod === null || prod === undefined ? '—' : `${String(prod)}%`}</td>
          <td>{row.last_heartbeat_at_utc ? formatTimestamp(String(row.last_heartbeat_at_utc)) : 'Never'}</td>
        </tr>;
      })}
    </tbody></table></div>}
  </section>;
}
