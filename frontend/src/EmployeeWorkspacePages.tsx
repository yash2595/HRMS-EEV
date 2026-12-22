/* eslint-disable react-refresh/only-export-components -- exported pure TCR helpers have focused unit coverage. */
import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { isMonthLockedError, MONTH_LOCKED_MESSAGE } from './tcrMonthly';
import { workTasksFromResponse } from './workTasks';
import { ApiError, api, apiBlob, setSessionExpiryHold, type CurrentUser } from './api';
import { captureLoginLocation, formatLocationCaptureError } from './auth';
import {
  cleanRecordFields,
  extractRowTitle,
  formatDateOnly,
  formatDurationMinutes,
  formatDurationSeconds,
  formatEnumText,
  formatFieldLabel,
  formatReadableValue,
  formatTimestamp,
  isHiddenTechnicalKey,
  isInternalDisplayKey,
  notificationSelectOption,
} from './format';
import {
  ClockOutWorkSummaryForm,
  composeOvertimeReport,
  isOvertimeSessionFor,
  type LogoutWorkSummaryEntry,
  type OfficeHoursInfo,
} from './ClockOutWorkSummary';
import { EmployeePolicyLibrary } from './PolicyLibrary';
import { MySessionsPanel } from './RoleWorkspacePages';
import { useDesktopReadiness } from './desktopReadiness';
import { ProjectExtensionPanel } from './WorkTasksPage';
import { AssetDocumentsPanel, LocationNoticeBanner, OwnApprovedIncentives } from './SpecCompliancePanels';
import { navItemForPath } from './navigation';
import { roleFromWorkspace, type Role } from './workspace';
import { attendanceDaysFromResponse, type AttendanceDayOption } from './attendanceDays';

export { attendanceDaysFromResponse, type AttendanceDayOption };

type PageItem = { label: string; path: string };
type PageData = { data?: unknown; meta?: Record<string, unknown> };
type ProjectOption = { id: number; name: string; project_code: string };
type TaskOption = { id: number; project_id: number; title: string; task_code: string | null; status: string };
type TcrEntryDraft = { project_id: string; project_task_id: string; work_task_id: string; work_description: string; work_completed: string; start_time: string; hours: number; minutes: number; additional_allocation: string; remarks: string };
const date = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
const dateOffset = (days: number) => { const d = new Date(); d.setDate(d.getDate() + days); return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(d); };
export const attendanceHistoryEndpoint = () => `/api/v1/attendance/me/days?from=${dateOffset(-90)}&to=${date()}&per_page=100`;


const emptyTcrEntry = (): TcrEntryDraft => ({ project_id: '', project_task_id: '', work_task_id: '', work_description: '', work_completed: '', start_time: '', hours: 0, minutes: 0, additional_allocation: '', remarks: '' });

export function tcrEntriesFromResponse(value: unknown): TcrEntryDraft[] {
  if (!Array.isArray(value)) return [];
  return value.filter((entry): entry is Record<string, unknown> => Boolean(entry) && typeof entry === 'object').map((entry) => ({
    project_id: entry.project_id == null ? '' : String(entry.project_id),
    project_task_id: entry.project_task_id == null ? '' : String(entry.project_task_id),
    work_task_id: entry.work_task_id == null ? '' : String(entry.work_task_id),
    work_description: String(entry.work_description ?? ''), work_completed: String(entry.work_completed ?? ''),
    start_time: String(entry.start_time ?? ''), hours: Number(entry.hours ?? 0), minutes: Number(entry.minutes ?? 0),
    additional_allocation: String(entry.additional_allocation ?? ''), remarks: String(entry.remarks ?? ''),
  }));
}

export function tcrDraftFromResponse(value: unknown): { reportId: number | null; status: string; entries: TcrEntryDraft[] } {
  if (!value || typeof value !== 'object') return { reportId: null, status: '', entries: [] };
  const data = value as Record<string, unknown>;
  const report = data.report && typeof data.report === 'object' ? data.report as Record<string, unknown> : null;
  return { reportId: typeof report?.id === 'number' ? report.id : null, status: String(report?.status ?? ''), entries: tcrEntriesFromResponse(data.entries) };
}

export function tcrMinutesTotal(entries: TcrEntryDraft[]): number {
  return entries.reduce((total, entry) => total + entry.hours * 60 + entry.minutes, 0);
}

export function projectOptionsFromResponse(value: unknown): ProjectOption[] {
  return records(value).flatMap((item) => {
    if (!item || typeof item !== 'object') return [];
    const row = item as Record<string, unknown>;
    const id = Number(row.id);
    if (!Number.isSafeInteger(id) || id < 1 || row.status !== 'active' || typeof row.name !== 'string') return [];
    return [{ id, name: row.name, project_code: String(row.project_code ?? '') }];
  });
}

export function taskOptionsFromResponse(value: unknown, employeeId: number): TaskOption[] {
  return records(value).flatMap((item) => {
    if (!item || typeof item !== 'object') return [];
    const row = item as Record<string, unknown>;
    const id = Number(row.id);
    const projectId = Number(row.project_id);
    if (!Number.isSafeInteger(id) || id < 1 || !Number.isSafeInteger(projectId) || projectId < 1
      || Number(row.assigned_employee_id) !== employeeId
      || !['not_started', 'in_progress', 'pending_review'].includes(String(row.status))
      || typeof row.title !== 'string') return [];
    return [{ id, project_id: projectId, title: row.title, task_code: row.task_code == null ? null : String(row.task_code), status: String(row.status) }];
  });
}

export function employeeWorkspaceEndpoints(path: string, employeeId?: number): string[] {
  const id = employeeId;
  switch (path) {
    case '/attendance': return [`/api/v1/attendance/me/summary?work_date=${date()}`, attendanceHistoryEndpoint(), '/api/v1/attendance/me/corrections'];
    case '/tasks': return ['/api/v1/projects', '/api/v1/attendance/me/task-time/current', `/api/v1/attendance/me/task-time/days/${date()}`];
    case '/projects': return ['/api/v1/projects', '/api/v1/project-dashboard/employee'];
    case '/meetings': return [`/api/v1/meetings?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=Asia%2FKolkata`, `/api/v1/calendar?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=Asia%2FKolkata&visibility=personal`];
    case '/leave': return ['/api/v1/leave/types', '/api/v1/leave/applications?per_page=30', '/api/v1/leave/balances'];
    case '/wfh': return ['/api/v1/wfh-requests?per_page=30'];
    case '/overtime': return ['/api/v1/overtime/me/requests'];
    case '/on-duty': return ['/api/v1/official-duty-requests'];
    case '/work-summary': return [`/api/v1/attendance/me/days/${date()}/work-summary`, attendanceHistoryEndpoint()];
    case '/tcr': return [`/api/v1/tcr/daily/${date()}`, `/api/v1/tcr/history?from=${dateOffset(-90)}&to=${date()}&per_page=30`];
    case '/notifications': return ['/api/v1/notifications?per_page=30', '/api/v1/notifications/counts'];
    case '/policies': return ['/api/v1/notices'];
    case '/salary': return ['/api/v1/salary/history', ...(id ? [`/api/v1/employees/${id}/salary-documents`] : [])];
    case '/assets': return ['/api/v1/assets'];
    case '/profile': return id ? [`/api/v1/employees/${id}/profile`, `/api/v1/employees/${id}/addresses`, `/api/v1/employees/${id}/emergency-contacts`] : [];
    case '/security': return ['/api/v1/me/workspaces', '/api/v1/me/mfa', '/api/v1/me/login-geofence-exemptions'];
    case '/leave-calendar': return [`/api/v1/calendar?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=Asia%2FKolkata&visibility=personal`];
    default: return [];
  }
}

function records(value: unknown): unknown[] {
  if (Array.isArray(value)) return value;
  if (value && typeof value === 'object') {
    const r = value as Record<string, unknown>;
    // Laravel paginator wrapped in the API envelope:
    // { data: { current_page, data: [...rows], total, links, ... } }
    // Unwrap to the rows only — pagination metadata is never a record.
    if (r.data && typeof r.data === 'object' && !Array.isArray(r.data)) {
      const paginator = r.data as Record<string, unknown>;
      if (Array.isArray(paginator.data)) return paginator.data;
      if (Array.isArray(paginator.items)) return paginator.items;
    }
    if (Array.isArray(r.data)) return r.data;
    if (Array.isArray(r.items)) return r.items;
  }
  return value === undefined ? [] : [value];
}

function employeeCardTitle(path: string): string {
  const cleanPath = path.split('?')[0];
  if (cleanPath.endsWith('/attendance/me/summary')) return 'Today’s attendance summary';
  if (cleanPath.endsWith('/attendance/me/days')) return 'Attendance history';
  if (cleanPath.endsWith('/attendance/me/corrections')) return 'Attendance correction requests';
  if (cleanPath === '/api/v1/projects') return 'Projects';
  if (cleanPath.endsWith('/project-dashboard/employee')) return 'My project assignments & tasks';
  if (cleanPath.endsWith('/task-time/current')) return 'Current task timer';
  if (cleanPath.includes('/task-time/days/')) return 'Today’s task time';
  if (cleanPath === '/api/v1/meetings') return 'Meetings';
  if (cleanPath === '/api/v1/calendar') return 'Calendar events';
  if (cleanPath.endsWith('/leave/types')) return 'Leave types';
  if (cleanPath.endsWith('/leave/applications')) return 'Leave applications';
  if (cleanPath.endsWith('/leave/balances')) return 'Leave balances';
  if (cleanPath.endsWith('/wfh-requests')) return 'WFH requests';
  if (cleanPath.endsWith('/overtime/me/requests')) return 'Overtime requests';
  if (cleanPath.endsWith('/official-duty-requests')) return 'Official duty requests';
  if (cleanPath.endsWith('/work-summary')) return 'Today’s work summary';
  if (cleanPath.endsWith('/tcr/history')) return 'Submitted TCR history';
  if (cleanPath.includes('/tcr/daily/')) return 'Today’s TCR';
  if (cleanPath === '/api/v1/notifications') return 'Notifications';
  if (cleanPath.endsWith('/notifications/counts')) return 'Notification summary';
  if (cleanPath.endsWith('/onboarding/policies')) return 'Company policies';
  if (cleanPath === '/api/v1/notices') return 'Notices';
  if (cleanPath.endsWith('/salary/history')) return 'Salary records';
  if (cleanPath.endsWith('/assets')) return 'Assigned assets';
  if (cleanPath.endsWith('/profile')) return 'Personal profile';
  if (cleanPath.endsWith('/addresses')) return 'Saved addresses';
  if (cleanPath.endsWith('/emergency-contacts')) return 'Emergency contacts';
  if (cleanPath.endsWith('/me/workspaces')) return 'Authorized workspaces';
  if (cleanPath.endsWith('/me/mfa')) return 'MFA security status';
  if (cleanPath.endsWith('/login-geofence-exemptions')) return 'Login geofence exemptions';
  const last = cleanPath.split('/').filter(Boolean).slice(-1)[0] ?? 'Details';
  return formatFieldLabel(last);
}

export function normalizeDisplayRows(path: string, value: unknown): Array<{ id: string; title: string; fields: Array<[string, string]> }> {
  const cleanPath = path.split('?')[0];
  const payload = value && typeof value === 'object' && 'data' in (value as Record<string, unknown>)
    ? (value as Record<string, unknown>).data
    : value;
  if (payload === null || payload === undefined) return [];

  if (cleanPath.endsWith('/project-dashboard/employee') && payload && typeof payload === 'object' && !Array.isArray(payload)) {
    const obj = payload as Record<string, unknown>;
    const projectRows = Array.isArray(obj.projects) ? obj.projects : [];
    const taskRows = Array.isArray(obj.pending_tasks) ? obj.pending_tasks : [];
    return [
      ...projectRows.map((row, idx) => {
        const record = (row ?? {}) as Record<string, unknown>;
        return {
          id: `project-${String(record.project_id ?? idx)}`,
          title: `Project · ${extractRowTitle(record, idx)}`,
          fields: cleanRecordFields(record),
        };
      }),
      ...taskRows.map((row, idx) => {
        const record = (row ?? {}) as Record<string, unknown>;
        return {
          id: `task-${String(record.id ?? idx)}`,
          title: `Task · ${extractRowTitle(record, idx)}`,
          fields: cleanRecordFields(record),
        };
      }),
    ];
  }

  if (cleanPath.endsWith('/addresses') && payload && typeof payload === 'object' && !Array.isArray(payload)) {
    const obj = payload as Record<string, unknown>;
    const items: Array<{ id: string; title: string; fields: Array<[string, string]> }> = [];
    for (const key of ['current_address', 'permanent_address']) {
      const addr = obj[key];
      if (addr && typeof addr === 'object' && !Array.isArray(addr)) {
        items.push({
          id: key,
          title: key === 'current_address' ? 'Current address' : 'Permanent address',
          fields: cleanRecordFields(addr as Record<string, unknown>),
        });
      }
    }
    return items;
  }

  if (cleanPath.endsWith('/attendance/me/summary') && payload && typeof payload === 'object' && !Array.isArray(payload)) {
    const obj = payload as Record<string, unknown>;
    const summary = obj.summary && typeof obj.summary === 'object' ? obj.summary as Record<string, unknown> : {};
    const schedule = obj.schedule && typeof obj.schedule === 'object' ? obj.schedule as Record<string, unknown> : {};
    const duty = obj.official_duty && typeof obj.official_duty === 'object' ? obj.official_duty as Record<string, unknown> : {};
    const evidence = obj.evidence && typeof obj.evidence === 'object' ? obj.evidence as Record<string, unknown> : {};
    const fields: Array<[string, string]> = [];
    if (typeof obj.work_date === 'string') fields.push(['Work date', formatDateOnly(obj.work_date)]);
    fields.push(['Day status', obj.attendance_day_status ? formatEnumText(String(obj.attendance_day_status)) : 'Not recorded']);
    for (const [k, v] of Object.entries(summary)) {
      if (v !== null && v !== undefined && !isHiddenTechnicalKey(k) && !isInternalDisplayKey(k) && !(typeof v === 'string' && /^(?:https?:\/\/|www\.|\/api\/)/i.test(v.trim()))) {
        fields.push([formatFieldLabel(k), formatReadableValue(k, v)]);
      }
    }
    if (schedule.is_weekly_off === true) {
      fields.push(['Schedule', 'Weekly off']);
    } else if (schedule.shift_name) {
      fields.push(['Shift', String(schedule.shift_name)]);
    }
    if (duty.approval_status && duty.approval_status !== 'none') {
      fields.push(['Official duty', formatEnumText(String(duty.approval_status))]);
    }
    if (evidence.result_status) {
      fields.push(['Reconciliation', formatEnumText(String(evidence.result_status))]);
    }
    return [{ id: 'summary', title: typeof obj.work_date === 'string' ? formatDateOnly(obj.work_date) : 'Summary', fields }];
  }

  const list = records(value);
  return list.map((row, i) => {
    if (!row || typeof row !== 'object') {
      return { id: String(i), title: `Item ${i + 1}`, fields: [['Value', formatReadableValue('value', row)]] };
    }
    const record = row as Record<string, unknown>;
    if (cleanPath.endsWith('/login-geofence-exemptions')) {
      const fields: Array<[string, string]> = [];
      if (record.employee_name) fields.push(['Employee', String(record.employee_name)]);
      if (record.reason) fields.push(['Reason', String(record.reason)]);
      if (record.valid_from_utc) fields.push(['Valid from', formatTimestamp(String(record.valid_from_utc))]);
      if (record.valid_to_utc) fields.push(['Valid through', formatTimestamp(String(record.valid_to_utc))]);
      fields.push(['Status', formatEnumText(String(record.status ?? 'pending'))]);
      if (typeof record.decision_reason === 'string' && record.decision_reason !== '') {
        fields.push(['Decision reason', record.decision_reason]);
      }
      return {
        id: String(record.id ?? i),
        title: String(record.employee_name ?? record.reason ?? `Exemption ${i + 1}`),
        fields,
      };
    }
    if (cleanPath.endsWith('/me/workspaces')) {
      const perms = Array.isArray(record.permissions) ? record.permissions.length : 0;
      return {
        id: String(record.id ?? record.name ?? i),
        title: String(record.name ?? `Workspace ${i + 1}`),
        fields: [
          ['Status', record.active ? 'Active' : 'Available'],
          ['Access scopes', `${perms} capabilities`],
        ],
      };
    }
    return {
      id: String(record.id ?? i),
      title: extractRowTitle(record, i),
      fields: cleanRecordFields(record),
    };
  });
}

function formatShortTime(value: unknown): string {
  if (typeof value !== 'string' || !value) return '—';
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return String(value);
  return new Intl.DateTimeFormat('en-IN', { timeStyle: 'short', timeZone: 'Asia/Kolkata' }).format(parsed);
}

function formatMinutesLabel(value: unknown): string {
  const mins = Number(value);
  if (!Number.isFinite(mins)) return '0 min';
  if (mins < 60) return `${mins} min`;
  const h = Math.floor(mins / 60);
  const m = mins % 60;
  return m > 0 ? `${h}h ${m}m` : `${h}h`;
}

function AttendanceSummaryCard({ title, value }: { title: string; value: unknown }) {
  const raw = (value && typeof value === 'object' ? (Array.isArray(value) ? value[0] : (value as Record<string, unknown>).data ?? value) : null) as Record<string, unknown> | null;
  if (!raw || typeof raw !== 'object') {
    return <section className="glass-card employee-data-card"><h2>{title}</h2><p className="dashboard-empty">No summary available.</p></section>;
  }
  const dayStatus = String(raw.day_status ?? raw.status ?? '—');
  const statusSlug = dayStatus.toLowerCase().replace(/[^a-z]+/g, '-');
  const recon = String(raw.reconciliation_status ?? '—');
  const reconSlug = recon.toLowerCase().replace(/[^a-z]+/g, '-');
  return <section className="glass-card employee-data-card">
    <div className="att-card-header">
      <h2>{title}</h2>
      <span className={`role-field role-status-badge status-${statusSlug}`}>{formatEnumText(dayStatus)}</span>
    </div>
    <div className="att-summary-grid">
      <div className="att-stat-box"><span className="att-stat-label">Work date</span><strong className="att-stat-value">{raw.work_date ? formatDateOnly(String(raw.work_date)) : '—'}</strong></div>
      <div className="att-stat-box"><span className="att-stat-label">Working time</span><strong className="att-stat-value">{formatMinutesLabel(raw.actual_working_minutes)}</strong></div>
      <div className="att-stat-box"><span className="att-stat-label">Sessions</span><strong className="att-stat-value">{Number(raw.session_count ?? 0)} total{Number(raw.open_session_count ?? 0) > 0 ? ` · ${Number(raw.open_session_count)} open` : ''}</strong></div>
      <div className="att-stat-box"><span className="att-stat-label">Recorded break</span><strong className="att-stat-value">{formatMinutesLabel(raw.recorded_break_minutes)}</strong></div>
      <div className="att-stat-box"><span className="att-stat-label">Reconciliation</span><strong className={`att-stat-value att-recon-${reconSlug}`}>{formatEnumText(recon)}</strong></div>
    </div>
    <div className="att-summary-flags">
      <span className="att-flag-chip">Weekly off: <b>{raw.is_weekly_off ? 'Yes' : 'No'}</b></span>
      <span className="att-flag-chip">Missing boundary: <b>{Number(raw.missing_boundary_count ?? 0)}</b></span>
      <span className="att-flag-chip">Conflicting intervals: <b>{raw.has_conflicting_intervals ? 'Yes' : 'No'}</b></span>
    </div>
  </section>;
}

function AttendanceHistoryCard({ title, value, filter }: { title: string; value: unknown; filter: string }) {
  const days = records(value).filter((item): item is Record<string, unknown> => Boolean(item && typeof item === 'object'));
  const q = filter.trim().toLowerCase();
  const visibleDays = q
    ? days.filter((day) => {
      const dateStr = day.work_date ? formatDateOnly(String(day.work_date)).toLowerCase() : '';
      const statusStr = String(day.day_status ?? day.status ?? '').toLowerCase();
      const daySessions = Array.isArray(day.sessions) ? day.sessions as Array<Record<string, unknown>> : [];
      const sessionMatch = daySessions.some((s) => `${s.work_mode ?? ''} ${s.check_in_source ?? ''} ${s.check_out_source ?? ''}`.toLowerCase().includes(q));
      return dateStr.includes(q) || statusStr.includes(q) || sessionMatch;
    })
    : days;

  return <section className="glass-card employee-data-card">
    <h2>{title}</h2>
    {visibleDays.length === 0
      ? <p className="dashboard-empty">{days.length === 0 ? 'No records returned for this date range.' : 'No matching records for the current filter.'}</p>
      : <div className="att-history-list">{visibleDays.map((day, idx) => {
        const statusStr = String(day.day_status ?? day.status ?? 'open');
        const statusSlug = statusStr.toLowerCase().replace(/[^a-z]+/g, '-');
        const daySessions = Array.isArray(day.sessions) ? day.sessions as Array<Record<string, unknown>> : [];
        return <article className="att-history-day" key={String(day.id ?? idx)}>
          <header className="att-history-day-head">
            <div className="att-history-date-group">
              <strong>{day.work_date ? formatDateOnly(String(day.work_date)) : '—'}</strong>
              <span className={`role-field role-status-badge status-${statusSlug}`}>{formatEnumText(statusStr)}</span>
            </div>
            <span className="att-session-count">{daySessions.length} {daySessions.length === 1 ? 'session' : 'sessions'}</span>
          </header>
          {daySessions.length === 0
            ? <p className="att-no-sessions">No sessions recorded.</p>
            : <div className="att-session-list">{daySessions.map((session, sIdx) => (
              <div className="att-session-row" key={String(session.id ?? sIdx)}>
                <div className="att-session-times">
                  <span className="att-time-pill"><b>In:</b> {formatShortTime(session.check_in_at_utc)}</span>
                  <span className="att-time-arrow">→</span>
                  <span className={`att-time-pill${session.check_out_at_utc ? '' : ' active'}`}><b>Out:</b> {session.check_out_at_utc ? formatShortTime(session.check_out_at_utc) : 'Active'}</span>
                </div>
                <div className="att-session-meta">
                  {session.work_mode ? <span className="att-meta-tag">{formatEnumText(String(session.work_mode))}</span> : null}
                  {session.check_in_source ? <span className="att-meta-tag">In: {formatEnumText(String(session.check_in_source))}</span> : null}
                  {session.check_out_source ? <span className="att-meta-tag">Out: {formatEnumText(String(session.check_out_source))}</span> : null}
                </div>
              </div>
            ))}</div>}
        </article>;
      })}</div>}
  </section>;
}

function TaskTimeSummaryCard({ title, value }: { title: string; value: unknown }) {
  const raw = (value && typeof value === 'object' ? (Array.isArray(value) ? value[0] : (value as Record<string, unknown>).data ?? value) : null) as Record<string, unknown> | null;
  if (!raw || typeof raw !== 'object') {
    return <section className="glass-card employee-data-card"><h2>{title}</h2><p className="dashboard-empty">No task time recorded for this date.</p></section>;
  }
  const recordedSec = Number(raw.task_time_recorded_seconds ?? raw.recorded_seconds ?? 0);
  const recordedLabel = recordedSec < 60 ? `${recordedSec}s` : formatMinutesLabel(Math.round(recordedSec / 60));
  const intervals = Array.isArray(raw.intervals) ? raw.intervals : [];
  return <section className="glass-card employee-data-card">
    <div className="att-card-header">
      <h2>{title}</h2>
      <span className="att-flag-chip">Intervals: <b>{intervals.length}</b></span>
    </div>
    <div className="att-summary-grid">
      <div className="att-stat-box"><span className="att-stat-label">Work date</span><strong className="att-stat-value">{raw.work_date ? formatDateOnly(String(raw.work_date)) : '—'}</strong></div>
      <div className="att-stat-box"><span className="att-stat-label">Eligible work time</span><strong className="att-stat-value">{formatMinutesLabel(raw.eligible_work_minutes)}</strong></div>
      <div className="att-stat-box"><span className="att-stat-label">Task time recorded</span><strong className="att-stat-value">{recordedLabel}</strong></div>
      <div className="att-stat-box"><span className="att-stat-label">Unallocated work time</span><strong className="att-stat-value">{formatMinutesLabel(raw.unallocated_work_minutes)}</strong></div>
    </div>
  </section>;
}

function notificationPayload(n: Record<string, unknown>): Record<string, unknown> {
  // The API stores title/body inside the `data` JSON column; older
  // responses send it as a JSON string, newer ones also expose
  // title/body at the top level. Parse either shape so the real
  // message always shows instead of a bare "Notification".
  if (n.data && typeof n.data === 'object' && !Array.isArray(n.data)) return n.data as Record<string, unknown>;
  if (typeof n.data === 'string' && n.data.trim().startsWith('{')) {
    try {
      const parsed: unknown = JSON.parse(n.data);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) return parsed as Record<string, unknown>;
    } catch { /* fall through to top-level fields */ }
  }
  return {};
}

function NotificationsFeedCard({ title, value, filter }: { title: string; value: unknown; filter: string }) {
  const items = records(value).filter((item): item is Record<string, unknown> => Boolean(item && typeof item === 'object'));
  const q = filter.trim().toLowerCase();
  // Clean list: drop exact duplicate rows (same category + title + body)
  // left behind by older repeated alerts; keep the newest one.
  const seen = new Set<string>();
  const deduped = items.filter((n) => {
    const payload = notificationPayload(n);
    const key = `${n.category ?? ''}|${n.title ?? payload.title ?? ''}|${n.body ?? payload.body ?? ''}`;
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  });
  const visible = q
    ? deduped.filter((n) => {
      const payload = notificationPayload(n);
      return `${n.title ?? payload.title ?? ''} ${n.body ?? payload.body ?? ''} ${n.category ?? ''}`.toLowerCase().includes(q);
    })
    : deduped;

  return <section className="glass-card employee-data-card">
    <div className="att-card-header">
      <h2>{title}</h2>
      <span className="att-flag-chip">{visible.length} {visible.length === 1 ? 'item' : 'items'}</span>
    </div>
    {visible.length === 0
      ? <p className="dashboard-empty">{items.length === 0 ? 'You are all caught up.' : 'No matching notifications.'}</p>
      : <div className="notif-feed">{visible.map((n, idx) => {
        const unread = !n.read_at_utc && !n.read_at;
        const payload = notificationPayload(n);
        const category = n.category ? formatEnumText(String(n.category)) : 'Update';
        const heading = String(n.title ?? payload.title ?? n.subject ?? payload.subject ?? category);
        const body = String(n.body ?? payload.body ?? n.message ?? payload.message ?? '');
        const when = n.created_at_utc ?? n.created_at;
        return <article className={`notif-item${unread ? ' unread' : ''}`} key={String(n.id ?? idx)}>
          <div className="notif-dot" aria-hidden="true" />
          <div className="notif-content">
            <div className="notif-meta-row">
              <span className="notif-category">{category}</span>
              {typeof when === 'string' && when ? <span className="notif-time">{formatTimestamp(when)}</span> : null}
            </div>
            <strong className="notif-title">{heading}</strong>
            {body && <p className="notif-body">{body}</p>}
          </div>
        </article>;
      })}</div>}
  </section>;
}

function DataCard({ path, value, filter }: { path: string; value: unknown; filter: string }) {
  const title = employeeCardTitle(path);
  const cleanPath = path.split('?')[0];
  if (cleanPath.endsWith('/attendance/me/summary')) return <AttendanceSummaryCard title={title} value={value} />;
  if (cleanPath.endsWith('/attendance/me/days')) return <AttendanceHistoryCard title={title} value={value} filter={filter} />;
  if (cleanPath.includes('/task-time/days/')) return <TaskTimeSummaryCard title={title} value={value} />;
  if (cleanPath === '/api/v1/notifications') return <NotificationsFeedCard title={title} value={value} filter={filter} />;
  const allRows = normalizeDisplayRows(path, value);
  const queryText = filter.trim().toLowerCase();
  const visibleRows = queryText
    ? allRows.filter((row) => row.title.toLowerCase().includes(queryText)
      || row.fields.some(([label, val]) => label.toLowerCase().includes(queryText) || val.toLowerCase().includes(queryText)))
    : allRows;

  return <section className="glass-card employee-data-card"><h2>{title}</h2>{visibleRows.length === 0
    ? <p className="dashboard-empty">{allRows.length === 0 ? (cleanPath.endsWith('/login-geofence-exemptions') ? 'No exemptions yet.' : 'No records returned for this date range.') : 'No matching records for the current filter.'}</p>
    : <div className="data-card-list">{visibleRows.map((row) => {
      const cleanFields = row.fields.filter(([label, val]) => !(label === 'Name' && val === row.title) && !(label === 'Title' && val === row.title));
      const nonTimestamp = cleanFields.filter(([label]) => label !== 'Created' && label !== 'Updated');
      const displayFields = nonTimestamp.length > 0 ? nonTimestamp : cleanFields;
      const statusField = displayFields.find(([label]) => label === 'Status');
      const detailFields = displayFields.filter(([label]) => label !== 'Status');
      const statusSlug = statusField ? statusField[1].toLowerCase().replace(/[^a-z]+/g, '-') : '';
      return <article className="data-card-item" key={row.id}>
        <header className="data-card-head">
          <strong className="data-card-title">{row.title}</strong>
          {statusField && <span className={`role-field role-status-badge status-${statusSlug}`}>{formatEnumText(statusField[1])}</span>}
        </header>
        {detailFields.length > 0 && (
          <dl className="data-card-grid">
            {detailFields.map(([label, val], fieldIndex) => (
              <div className="data-card-kv" key={`${label}:${fieldIndex}`}>
                <dt>{label}</dt>
                <dd>{val}</dd>
              </div>
            ))}
          </dl>
        )}
      </article>;
    })}</div>}
  </section>;
}

function RequestForm({ kind, onDone }: { kind: 'leave' | 'wfh' | 'overtime' | 'official'; onDone: () => void }) {
  const [message, setMessage] = useState('');
  const [form, setForm] = useState<Record<string, string>>({ starts_on: date(), ends_on: date(), timezone: 'Asia/Kolkata', duty_date: date(), period_type: 'full_day', requested_minutes: '60' });
  const query = useQuery({ queryKey: ['employee-request-options', kind], enabled: kind === 'leave', queryFn: () => api<PageData>('/api/v1/leave/types') });
  const documentQuery = useQuery({ queryKey: ['employee-leave-supporting-documents'], enabled: kind === 'leave', queryFn: () => api<PageData>('/api/v1/onboarding/documents?per_page=100') });
  const attendanceQuery = useQuery({ queryKey: ['employee-attendance-option-days'], enabled: kind === 'overtime', queryFn: () => api<PageData>(attendanceHistoryEndpoint()) });
  const attendanceDays = attendanceDaysFromResponse(attendanceQuery.data?.data);
  const selectedAttendanceDay = attendanceDays.find((day) => String(day.id) === form.attendance_day_id);
  const selectedSessionIds = (form.attendance_session_ids ?? '').split(',').filter(Boolean);
  const toApiIso = (value: string) => new Date(value).toISOString().replace(/\.\d{3}Z$/, '+00:00');
  const mutation = useMutation({ mutationFn: async () => {
    if (kind === 'leave') return api('/api/v1/leave/applications', { method: 'POST', body: JSON.stringify({ leave_type_id: Number(form.leave_type_id), starts_on: form.starts_on, ends_on: form.ends_on, reason: form.reason, half_day: form.half_day === 'true', half_day_period: form.half_day === 'true' ? form.half_day_period : null, pay_classification: form.pay_classification || 'paid', supporting_document_id: form.supporting_document_id ? Number(form.supporting_document_id) : null }) });
    if (kind === 'wfh') return api('/api/v1/wfh-requests', { method: 'POST', body: JSON.stringify({ period_type: form.wfh_period_type || 'full_day', starts_at: toApiIso(form.starts_at), ends_at: toApiIso(form.ends_at), reason: form.reason }) });
    if (kind === 'overtime') return api('/api/v1/overtime/requests', { method: 'POST', body: JSON.stringify({ attendance_day_id: Number(form.attendance_day_id), attendance_session_ids: selectedSessionIds.map(Number), requested_minutes: Number(form.requested_minutes), reason: form.reason, regular_work_summary: form.regular_work_summary, overtime_work_summary: form.overtime_work_summary }) });
    return api('/api/v1/official-duty-requests', { method: 'POST', body: JSON.stringify({ duty_date: form.duty_date, period_type: form.period_type, work_timezone: form.timezone, purpose: form.purpose, work_description: form.work_description, intervals: [{ starts_at: toApiIso(form.starts_at), ends_at: toApiIso(form.ends_at), visit_location: form.visit_location, work_description: form.work_description }] }) });
  }, onSuccess: () => { setMessage('Request submitted to the server.'); onDone(); }, onError: (error) => setMessage(error instanceof ApiError ? error.message : 'Request failed. Your entries are still available to retry.') });
  const fields: Record<typeof kind, Array<[string, string, string]>> = {
    leave: [['starts_on','Start date','date'],['ends_on','End date','date'],['reason','Reason','textarea']],
    wfh: [['starts_at','Start time','datetime-local'],['ends_at','End time','datetime-local'],['reason','Reason','textarea']],
    overtime: [['requested_minutes','Requested minutes','number'],['regular_work_summary','Regular work summary','textarea'],['overtime_work_summary','Overtime work summary','textarea'],['reason','Reason','textarea']],
    official: [['duty_date','Duty date','date'],['starts_at','Start time','datetime-local'],['ends_at','End time','datetime-local'],['visit_location','Visit location','text'],['purpose','Purpose','textarea'],['work_description','Work description','textarea']],
  };
  const leaveTypes = records(query.data?.data).map((value) => value as Record<string, unknown>);
  const selectedLeaveType = leaveTypes.find((value) => String(value.id) === form.leave_type_id);
  const verifiedDocuments = records(documentQuery.data?.data).map((value) => value as Record<string, unknown>)
    .filter((value) => value.verification_status === 'verified');
  return <form className="employee-action-form role-form role-form-grid" onSubmit={(event: FormEvent) => { event.preventDefault(); setMessage(''); mutation.mutate(); }}>
    <h3>New {kind === 'official' ? 'official duty' : kind === 'wfh' ? 'WFH' : kind} request</h3>
    {kind === 'leave' && <>
      <label>Leave type<select required value={form.leave_type_id ?? ''} onChange={(e) => setForm({ ...form, leave_type_id: e.target.value })}><option value="">Choose a type</option>{records(query.data?.data).map((r) => <option key={String((r as Record<string, unknown>).id)} value={String((r as Record<string, unknown>).id)}>{String((r as Record<string, unknown>).name ?? (r as Record<string, unknown>).code)}</option>)}</select></label>
      <label>Pay classification<select value={form.pay_classification || 'paid'} onChange={(e) => setForm({ ...form, pay_classification: e.target.value })}><option value="paid">Paid leave</option><option value="unpaid">Unpaid leave (LWP)</option></select></label>
      <label style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}><input type="checkbox" style={{ width: 'auto' }} checked={form.half_day === 'true'} onChange={(e) => setForm((s) => ({ ...s, half_day: e.target.checked ? 'true' : 'false', half_day_period: e.target.checked ? (s.half_day_period || 'first_half') : '', ends_on: e.target.checked ? s.starts_on : s.ends_on }))} /> Half-day leave</label>
      {form.half_day === 'true' && <label>Half-day period<select required value={form.half_day_period ?? 'first_half'} onChange={(e) => setForm({ ...form, half_day_period: e.target.value })}><option value="first_half">First half</option><option value="second_half">Second half</option></select></label>}
      <label>Verified supporting document<select required={Boolean(selectedLeaveType?.requires_supporting_document)} disabled={Boolean(selectedLeaveType?.requires_supporting_document) && (documentQuery.isPending || documentQuery.isError)} value={form.supporting_document_id ?? ''} onChange={(e) => setForm({ ...form, supporting_document_id: e.target.value })}><option value="">{selectedLeaveType?.requires_supporting_document ? 'Choose verified document' : 'No document'}</option>{verifiedDocuments.map((document) => <option key={String(document.id)} value={String(document.id)}>{String(document.document_type)} · {String(document.id)}</option>)}</select></label>
      {documentQuery.isError && <p role="alert" className="status error role-form-full">Verified private documents could not be loaded. Upload and verify a document in the Documents section, then retry.</p>}
    </>}
    {kind === 'overtime' && <>
      {attendanceQuery.isError && <p role="alert" className="status error role-form-full">Your attendance sessions could not be loaded. Overtime submission is unavailable.</p>}
      {attendanceQuery.isPending && <p role="status" className="dashboard-empty role-form-full">Loading your attendance sessions…</p>}
      <label>Attendance day<select required value={form.attendance_day_id ?? ''} disabled={attendanceQuery.isPending || attendanceQuery.isError} onChange={(e) => setForm({ ...form, attendance_day_id: e.target.value, attendance_session_ids: '' })}><option value="">Choose a work date</option>{attendanceDays.map((day) => <option key={day.id} value={day.id}>{formatDateOnly(day.work_date)}</option>)}</select></label>
      <label>Attendance sessions<select required multiple value={selectedSessionIds} disabled={!selectedAttendanceDay} onChange={(e) => setForm({ ...form, attendance_session_ids: Array.from(e.target.selectedOptions, (option) => option.value).join(',') })}>{selectedAttendanceDay?.sessions.map((session) => <option key={session.id} value={session.id}>{session.check_in_at_utc ? formatTimestamp(session.check_in_at_utc) : `Session ${session.id}`}{session.check_out_at_utc ? ` – ${formatTimestamp(session.check_out_at_utc)}` : ' – in progress'}</option>)}</select></label>
      {selectedAttendanceDay && selectedAttendanceDay.sessions.length === 0 && <p className="dashboard-empty role-form-full">No sessions were recorded on this work date.</p>}
    </>}
    {kind === 'wfh' && <label>WFH period<select value={form.wfh_period_type || 'full_day'} onChange={(e) => setForm({ ...form, wfh_period_type: e.target.value })}><option value="full_day">Full day</option><option value="partial_day">Partial day (within one shift)</option><option value="multi_day">Multiple days</option></select></label>}
    {kind === 'official' && <><label>Period<select value={form.period_type} onChange={(e) => setForm({ ...form, period_type: e.target.value })}><option value="full_day">Full day</option><option value="partial_day">Partial day</option></select></label><label>Timezone<input value={form.timezone} onChange={(e) => setForm({ ...form, timezone: e.target.value })} /></label></>}
    {fields[kind].map(([key, label, type]) => <label key={key} className={type === 'textarea' ? 'role-form-full' : undefined}>{label}{type === 'textarea' ? <textarea required={key !== 'work_description'} minLength={3} value={form[key] ?? ''} onChange={(e) => setForm({ ...form, [key]: e.target.value })} /> : <input required type={type} min={kind === 'leave' && key === 'starts_on' ? date() : kind === 'leave' && key === 'ends_on' ? form.starts_on : undefined} disabled={kind === 'leave' && key === 'ends_on' && form.half_day === 'true'} value={form[key] ?? ''} onChange={(e) => setForm((s) => ({ ...s, [key]: e.target.value, ...(kind === 'leave' && key === 'starts_on' && s.half_day === 'true' ? { ends_on: e.target.value } : {}) }))} />}</label>)}
    {kind === 'leave' && <p className="status role-form-full">The server calculates working days from your shift, weekly offs, holidays and leave policy. A paid/unpaid split, if allowed by the policy, is shown after submission.</p>}
    <button className="primary-button" disabled={mutation.isPending || (kind === 'overtime' && (attendanceQuery.isPending || attendanceQuery.isError || attendanceDays.length === 0))}>{mutation.isPending ? 'Submitting…' : 'Submit request'}</button>{message && <p role={mutation.isError ? 'alert' : 'status'} className={mutation.isError ? 'status error role-form-full' : 'status role-form-full'}>{message}</p>}
  </form>;
}

export function EmployeeWorkspacePage({ item, user, role }: { item: PageItem; user: CurrentUser; role?: Role }) {
  // One-line "what is this page for" under the heading, from the same
  // nav metadata as the sidebar. Role comes from the caller when it
  // has one (profile/security render here for every role); otherwise
  // fall back to the active workspace, then Employee.
  const pageDescription = navItemForPath(role ?? roleFromWorkspace(user.active_workspace) ?? 'Employee', item.path)?.description;
  const paths = useMemo(() => employeeWorkspaceEndpoints(item.path, user.employee?.id), [item.path, user.employee?.id]);
  const liveInterval = item.path === '/notifications' ? 60_000 : ['/attendance', '/tasks'].includes(item.path) ? 45_000 : false;
  // Per-endpoint failure isolation (overnight audit 2026-12-14): one
  // failing endpoint must not blank the whole page — its section shows an
  // error card while the rest renders normally.
  const queries = useQuery({ queryKey: ['employee-page', item.path, paths], queryFn: async () => Promise.all(paths.map(async (path) => {
    try {
      return { path, payload: await api<PageData>(path), error: null as string | null };
    } catch (error) {
      if (error instanceof ApiError && error.status === 404 && (
        (item.path === '/work-summary' && path.endsWith('/work-summary'))
        || path.includes('/tcr/daily/')
        || path.includes('/salary-documents')
      )) {
        return { path, payload: { data: [] }, error: null as string | null };
      }
      return { path, payload: { data: [] }, error: error instanceof ApiError ? error.message : 'This section could not be loaded.' };
    }
  })), enabled: paths.length > 0, refetchInterval: liveInterval, refetchIntervalInBackground: false });
  const client = useQueryClient();
  const kind = item.path === '/leave' ? 'leave' : item.path === '/overtime' ? 'overtime' : item.path === '/on-duty' ? 'official' : item.path === '/wfh' ? 'wfh' : null;
  const [filter, setFilter] = useState('');
  const requestListPath = item.path === '/leave' ? '/api/v1/leave/applications'
    : item.path === '/wfh' ? '/api/v1/wfh-requests'
      : item.path === '/overtime' ? '/api/v1/overtime/me/requests'
        : item.path === '/on-duty' ? '/api/v1/official-duty-requests'
          : item.path === '/meetings' ? '/api/v1/meetings' : '';
  const requestList = queries.data?.find(({ path }) => path.split('?')[0] === requestListPath)?.payload;
  const notificationEntry = queries.data?.find(({ path }) => path.startsWith('/api/v1/notifications'));
  const notificationList = notificationEntry?.payload;
  const requestListEntry = queries.data?.find(({ path }) => path.split('?')[0] === requestListPath);
  const leaveTypesEntry = queries.data?.find(({ path }) => path.split('?')[0] === '/api/v1/leave/types');
  const salaryDocumentsEntry = queries.data?.find(({ path }) => path.includes('/salary-documents'));
  const cardPaths = queries.data?.filter(({ path }) => !path.includes('/salary-documents') && !path.includes('/tcr/daily/') && !path.endsWith('/me/mfa') && !path.endsWith('/me/login-geofence-exemptions') && !(item.path === '/leave-calendar' && path.split('?')[0] === '/api/v1/calendar') && !(item.path === '/leave' && path.split('?')[0] === '/api/v1/leave/types')) ?? [];
  return <main className="employee-module"><header className="hero compact"><div><div className="hero-kicker">Employee workspace</div><h1>{item.label}</h1>{pageDescription && <p>{pageDescription}</p>}</div><label className="employee-filter">Filter rows<input value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="Search visible results" /></label></header>
    <LocationNoticeBanner />
    {queries.isPending && <p role="status" className="dashboard-empty">Loading current records…</p>}{queries.isError && <div role="alert" className="inline-error">{queries.error instanceof ApiError && queries.error.status === 403 ? 'This account cannot access these records in the active workspace.' : 'The service is unavailable. Your current page data was not changed.'}<button onClick={() => void queries.refetch()}>Retry</button></div>}
    {item.path === '/leave-calendar' && <MonthlyCalendarCard filter={filter} />}
    {item.path === '/leave' && <LeaveTypesCard value={leaveTypesEntry?.payload} filter={filter} pending={queries.isPending} error={leaveTypesEntry?.error ?? null} onRetry={() => void queries.refetch()} />}
    {cardPaths.map(({ path, payload, error }) => error ? <section className="glass-card" key={path}><p role="alert" className="status error">This section could not be loaded: {error}</p><button type="button" className="secondary-button" onClick={() => void queries.refetch()}>Retry</button></section> : <DataCard key={path} path={path} value={payload} filter={filter} />)}
    {item.path === '/policies' && <EmployeePolicyLibrary />}
    {item.path === '/sessions' && <MySessionsPanel />}
    {item.path === '/notifications' && <NotificationActions notifications={notificationList} pending={queries.isPending} error={notificationEntry?.error ?? null} onRetry={() => void queries.refetch()} onChanged={() => void queries.refetch()} />}
    {item.path === '/profile' && user.employee?.id && <ProfileEditor employeeId={user.employee.id} onSaved={() => void queries.refetch()} />}
    {item.path === '/salary' && user.employee?.id && <SalaryDocumentDownloads employeeId={user.employee.id} documents={salaryDocumentsEntry?.payload.data} pending={queries.isPending} error={salaryDocumentsEntry?.error ?? null} onRetry={() => void queries.refetch()} />}
    {item.path === '/salary' && <OwnApprovedIncentives />}
    {item.path === '/assets' && <AssetDocumentsPanel assetIds={records(queries.data?.find(({ path }) => path.split('?')[0].endsWith('/assets'))?.payload.data).map((row) => Number((row as Record<string, unknown>).asset_id)).filter((id) => Number.isSafeInteger(id) && id > 0)} />}
    {item.path === '/security' && <MfaControls />}
    {item.path === '/security' && <EmployeeLocationExemption />}
    {['/leave','/wfh','/overtime','/on-duty','/meetings'].includes(item.path) && <ExistingRequestActions kind={item.path} requests={requestList} pending={queries.isPending} error={requestListEntry?.error ?? null} onRetry={() => void queries.refetch()} onDone={() => void queries.refetch()} />}
    {paths.length === 0 && item.path === '/profile' && !user.employee?.id && <section className="glass-card"><p role="alert" className="status error">No employee record is linked to this account yet, so there is no profile to show. Ask HR or Admin to link your employee record, then sign in again.</p></section>}
    {paths.length === 0 && item.path !== '/sessions' && item.path !== '/profile' && <section className="glass-card"><p className="dashboard-empty">No records are available for this section.</p></section>}
    {kind && <section className="glass-card"><RequestForm kind={kind} onDone={() => { void queries.refetch(); void client.invalidateQueries({ queryKey: ['workspace-dashboard'] }); }} /></section>}
    {item.path === '/tasks' && user.employee?.id && <TaskTimer
      employeeId={user.employee.id}
      onChanged={() => void queries.refetch()}
    />}
    {(item.path === '/projects' || item.path === '/tasks') && <EmployeeProjectDashboardPanel onChanged={() => { void queries.refetch(); void client.invalidateQueries({ queryKey: ['workspace-dashboard'] }); }} />}
    {item.path === '/projects' && <ProjectExtensionPanel />}
    {item.path === '/attendance' && <AttendanceCorrection onDone={() => void queries.refetch()} />}
    {item.path === '/attendance' && <AttendanceControls employeeId={user.employee?.id ?? null} assignedOfficeId={user.employee?.office_id ?? null} assignedOfficeName={user.employee?.office ?? null} onChanged={() => void queries.refetch()} />}
    {item.path === '/work-summary' && <SessionSummaryEditor />}
    {item.path === '/tcr' && user.employee?.id && <TcrEditor employeeId={user.employee.id} onSaved={() => void queries.refetch()} />}
  </main>;
}

async function pagedRecords(path: string): Promise<{ rows: unknown[]; truncated: boolean }> {
  const first = await api<PageData>(`${path}${path.includes('?') ? '&' : '?'}per_page=100&page=1`);
  const items = records(first.data);
  const meta = first.meta;
  const perPageValue = Number(meta?.per_page ?? 100);
  const perPage = Number.isSafeInteger(perPageValue) && perPageValue > 0 ? perPageValue : 100;
  const totalValue = Number(meta?.total ?? items.length);
  const total = Number.isSafeInteger(totalValue) && totalValue >= 0 ? totalValue : items.length;
  const pages = Math.min(10, Math.ceil(total / perPage));
  for (let page = 2; page <= pages; page += 1) {
    const next = await api<PageData>(`${path}${path.includes('?') ? '&' : '?'}per_page=100&page=${page}`);
    items.push(...records(next.data));
  }
  return { rows: items, truncated: total > items.length };
}

function EmployeeProjectDashboardPanel({ onChanged }: { onChanged: () => void }) {
  const queryClient = useQueryClient();
  const [projectStatus, setProjectStatus] = useState<'active' | 'completed' | 'all'>('active');
  const [taskStatus, setTaskStatus] = useState<string>('');
  const [taskPriority, setTaskPriority] = useState<string>('');
  const [taskSearch, setTaskSearch] = useState('');
  const [sortBy, setSortBy] = useState<'due_on' | 'priority' | 'completion_percent'>('due_on');
  const [taskPage, setTaskPage] = useState(1);
  const [holdReasons, setHoldReasons] = useState<Record<number, string>>({});
  const [progressDrafts, setProgressDrafts] = useState<Record<number, number>>({});
  const [notice, setNotice] = useState('');

  const queryParams = new URLSearchParams({
    project_status: projectStatus,
    task_page: String(taskPage),
    task_per_page: '20',
  });
  if (taskStatus) queryParams.set('task_status', taskStatus);
  if (taskPriority) queryParams.set('task_priority', taskPriority);
  if (taskSearch.trim()) queryParams.set('task_search', taskSearch.trim());

  const dash = useQuery({
    queryKey: ['employee-project-dashboard-8-1', projectStatus, taskStatus, taskPriority, taskSearch.trim(), taskPage],
    queryFn: () => api<{
      data?: {
        reporting_manager?: { id: number; name: string; designation?: string | null; official_email?: string | null } | null;
        summary?: { total_projects: number; total_tasks: number; pending_count: number; overdue_count: number; completed_count: number };
        projects?: Array<{
          project_id: number; project_code?: string; name: string; client_or_partner?: string | null;
          status: string; starts_on?: string | null; ends_on?: string | null; completion_percent: number;
          responsibilities?: string | null; project_role?: string | null;
          project_manager?: { id: number; name: string; designation?: string | null; official_email?: string | null } | null;
        }>;
        pending_tasks?: Array<{
          id: number; project_id: number; title: string; description?: string | null;
          priority: string; status: string; effective_status: string;
          due_on?: string | null; deadline_flag?: string | null; completion_percent: number;
          assigned_at_utc?: string | null;
        }>;
        deliverables?: Array<{ id: number; project_id: number; title: string; description?: string | null; due_on?: string | null; status: string }>;
      };
      meta?: { tasks_meta?: { current_page: number; per_page: number; total: number } };
    }>(`/api/v1/project-dashboard/employee?${queryParams.toString()}`),
    refetchInterval: 45_000,
    refetchIntervalInBackground: false,
  });

  const changeStatus = useMutation({
    mutationFn: ({ projectId, taskId, status, reason }: { projectId: number; taskId: number; status: string; reason?: string }) =>
      api(`/api/v1/projects/${projectId}/tasks/${taskId}/status`, {
        method: 'POST',
        body: JSON.stringify({ status, ...(reason ? { reason } : {}) }),
      }),
    onSuccess: () => {
      setNotice('Task status updated.');
      void queryClient.invalidateQueries({ queryKey: ['employee-project-dashboard-8-1'] });
      onChanged();
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Status update failed.'),
  });

  const updateProgress = useMutation({
    mutationFn: ({ projectId, taskId, completion_percent }: { projectId: number; taskId: number; completion_percent: number }) =>
      api(`/api/v1/projects/${projectId}/tasks/${taskId}/progress`, {
        method: 'PATCH',
        body: JSON.stringify({ completion_percent }),
      }),
    onSuccess: () => {
      setNotice('Task completion percentage updated.');
      void queryClient.invalidateQueries({ queryKey: ['employee-project-dashboard-8-1'] });
      onChanged();
    },
    onError: (err) => setNotice(err instanceof ApiError ? err.message : 'Progress update failed.'),
  });

  const d = dash.data?.data;
  const summary = d?.summary;
  const projects = d?.projects ?? [];
  const deliverables = d?.deliverables ?? [];
  const projectMap = new Map(projects.map((p) => [p.project_id, p.name]));
  const rawTasks = d?.pending_tasks ?? [];
  const priorityOrder: Record<string, number> = { urgent: 0, high: 1, normal: 2, low: 3 };
  const tasks = [...rawTasks].sort((a, b) => {
    if (sortBy === 'priority') return (priorityOrder[a.priority] ?? 9) - (priorityOrder[b.priority] ?? 9);
    if (sortBy === 'completion_percent') return b.completion_percent - a.completion_percent;
    return String(a.due_on ?? '9999-12-31').localeCompare(String(b.due_on ?? '9999-12-31'));
  });
  const tasksMeta = dash.data?.meta?.tasks_meta;
  const totalTaskPages = tasksMeta ? Math.max(1, Math.ceil(tasksMeta.total / Math.max(1, tasksMeta.per_page))) : 1;

  return (
    <section className="glass-card employee-data-card">
      <div className="att-card-header">
        <div>
          <h2>Employee Project Dashboard</h2>
          <p className="status">
            Reporting Manager:{' '}
            <strong>{d?.reporting_manager ? `${d.reporting_manager.name}${d.reporting_manager.designation ? ` (${d.reporting_manager.designation})` : ''}` : 'Not assigned'}</strong>
          </p>
        </div>
        <button type="button" className="secondary-button" onClick={() => void dash.refetch()}>Refresh</button>
      </div>

      {dash.isPending && <p role="status" className="dashboard-empty">Loading project dashboard…</p>}
      {dash.isError && <div role="alert" className="status error">Unable to load project dashboard. <button type="button" className="secondary-button" onClick={() => void dash.refetch()}>Retry</button></div>}

      {summary && (
        <dl className="dashboard-metrics">
          <div className="dashboard-metric"><dt>Assigned projects</dt><dd>{summary.total_projects}</dd></div>
          <div className="dashboard-metric"><dt>Total tasks</dt><dd>{summary.total_tasks}</dd></div>
          <div className="dashboard-metric"><dt>Pending work</dt><dd>{summary.pending_count}</dd></div>
          <div className="dashboard-metric"><dt>Overdue</dt><dd>{summary.overdue_count}</dd></div>
          <div className="dashboard-metric"><dt>Completed</dt><dd>{summary.completed_count}</dd></div>
        </dl>
      )}

      <div className="role-form role-filter-bar">
        <label>Projects<select value={projectStatus} onChange={(e) => setProjectStatus(e.target.value as 'active' | 'completed' | 'all')}><option value="active">Active</option><option value="completed">Completed</option><option value="all">All</option></select></label>
        <label>Task status<select value={taskStatus} onChange={(e) => { setTaskStatus(e.target.value); setTaskPage(1); }}><option value="">All pending (excl. Completed)</option><option value="not_started">Not Started</option><option value="in_progress">In Progress</option><option value="pending_review">Pending Review</option><option value="completed">Completed</option><option value="on_hold">On Hold</option><option value="delayed">Delayed</option></select></label>
        <label>Priority<select value={taskPriority} onChange={(e) => { setTaskPriority(e.target.value); setTaskPage(1); }}><option value="">All priorities</option><option value="urgent">Urgent</option><option value="high">High</option><option value="normal">Normal</option><option value="low">Low</option></select></label>
        <label>Sort tasks<select value={sortBy} onChange={(e) => setSortBy(e.target.value as 'due_on' | 'priority' | 'completion_percent')}><option value="due_on">Deadline</option><option value="priority">Priority</option><option value="completion_percent">Completion %</option></select></label>
        <label>Search tasks<input type="search" placeholder="Filter by title…" value={taskSearch} onChange={(e) => { setTaskSearch(e.target.value); setTaskPage(1); }} /></label>
      </div>

      <h3>Assigned Projects</h3>
      {projects.length === 0 ? <p className="dashboard-empty">No projects match this filter.</p> : (
        <div className="role-panel-grid">
          {projects.map((proj) => (
            <article key={proj.project_id} className="data-card-item">
              <div className="data-card-head">
                <strong className="data-card-title">{proj.project_code ? `${proj.project_code} · ` : ''}{proj.name}</strong>
                <span className={`role-field role-status-badge status-${String(proj.status).replaceAll('_', '-')}`}>{formatEnumText(proj.status)}</span>
              </div>
              {proj.client_or_partner && <span className="att-flag-chip">Client: <b>{proj.client_or_partner}</b></span>}
              <p>
                <strong>PM:</strong> {proj.project_manager ? `${proj.project_manager.name}${proj.project_manager.official_email ? ` (${proj.project_manager.official_email})` : ''}` : 'Not assigned'}
              </p>
              <p><strong>Responsibilities:</strong> {proj.responsibilities || proj.project_role || 'Team Member'}</p>
              <p><strong>Timeline:</strong> {proj.starts_on ? formatDateOnly(proj.starts_on) : '—'} – {proj.ends_on ? formatDateOnly(proj.ends_on) : '—'}</p>
              <div className="role-inline">
                <progress max={100} value={proj.completion_percent} style={{ flex: 1 }} />
                <span>{proj.completion_percent}%</span>
              </div>
            </article>
          ))}
        </div>
      )}

      <h3>Deliverables</h3>
      {deliverables.length === 0 ? <p className="dashboard-empty">No deliverables configured for your assigned projects.</p> : (
        <div className="employee-table-wrap"><table><thead><tr><th>Deliverable</th><th>Project</th><th>Due date</th><th>Status</th></tr></thead><tbody>
          {deliverables.map((del) => (
            <tr key={del.id}><td><strong className="role-record-title">{del.title}</strong></td><td>{projectMap.get(del.project_id) ?? `Project ${del.project_id}`}</td><td>{del.due_on ? formatDateOnly(del.due_on) : '—'}</td><td><span className={`role-field role-status-badge status-${String(del.status).replaceAll('_', '-')}`}>{formatEnumText(del.status)}</span></td></tr>
          ))}
        </tbody></table></div>
      )}

      <h3>Tasks &amp; Pending Work</h3>
      {tasks.length === 0 ? <p className="dashboard-empty">No tasks match your current filters.</p> : (
        <div className="data-card-list">
          {tasks.map((task) => {
            const draftPct = progressDrafts[task.id] ?? task.completion_percent;
            const isOverdue = task.deadline_flag === 'overdue' || task.effective_status === 'delayed';
            return (
              <article key={task.id} className="data-card-item" style={isOverdue ? { borderColor: 'rgba(239, 68, 68, .45)' } : undefined}>
                <div className="data-card-head">
                  <div>
                    <strong className="data-card-title">{task.title}</strong> · <small>{projectMap.get(task.project_id) ?? `Project ${task.project_id}`}</small>
                    {task.description && <p className="notif-body">{task.description}</p>}
                  </div>
                  <div className="role-inline">
                    <span>Priority: <strong className={`role-field role-status-badge status-${String(task.priority).replaceAll('_', '-')}`}>{formatEnumText(task.priority)}</strong></span>
                    <span>Status: <strong className={`role-field role-status-badge status-${String(task.effective_status).replaceAll('_', '-')}`}>{formatEnumText(task.effective_status)}</strong></span>
                    {task.due_on && <span>Due: <strong>{formatDateOnly(task.due_on)}</strong>{task.deadline_flag && task.deadline_flag !== 'on_track' ? ` (${formatEnumText(task.deadline_flag)})` : ''}</span>}
                  </div>
                </div>
                <div className="role-inline">
                  <progress max={100} value={task.completion_percent} style={{ flex: 1, minWidth: 120 }} />
                  <span>{task.completion_percent}%</span>
                  {['not_started', 'in_progress', 'pending_review'].includes(task.status) && (
                    <>
                      <input type="number" min={0} max={99} aria-label={`Progress for ${task.title}`} value={draftPct} onChange={(e) => setProgressDrafts((c) => ({ ...c, [task.id]: Number(e.target.value) }))} style={{ width: 72 }} />
                      <button type="button" className="secondary-button" disabled={updateProgress.isPending} onClick={() => updateProgress.mutate({ projectId: task.project_id, taskId: task.id, completion_percent: Math.max(0, Math.min(99, draftPct)) })}>Update %</button>
                    </>
                  )}
                </div>
                {task.status !== 'completed' && (
                  <div className="employee-actions">
                    {['not_started', 'on_hold', 'delayed'].includes(task.status) && (
                      <button type="button" className="secondary-button" disabled={changeStatus.isPending} onClick={() => changeStatus.mutate({ projectId: task.project_id, taskId: task.id, status: 'in_progress' })}>Start / Resume</button>
                    )}
                    {['in_progress', 'delayed'].includes(task.status) && (
                      <button type="button" className="primary-button" disabled={changeStatus.isPending} onClick={() => changeStatus.mutate({ projectId: task.project_id, taskId: task.id, status: 'pending_review' })}>Submit for review</button>
                    )}
                    {task.status !== 'on_hold' && (
                      <>
                        <input placeholder="Hold reason (required)" value={holdReasons[task.id] ?? ''} onChange={(e) => setHoldReasons((c) => ({ ...c, [task.id]: e.target.value }))} />
                        <button type="button" className="secondary-button" disabled={changeStatus.isPending || !(holdReasons[task.id]?.trim())} onClick={() => changeStatus.mutate({ projectId: task.project_id, taskId: task.id, status: 'on_hold', reason: holdReasons[task.id]?.trim() })}>Put on hold</button>
                      </>
                    )}
                  </div>
                )}
              </article>
            );
          })}
          {totalTaskPages > 1 && (
            <div className="employee-actions">
              <button type="button" className="secondary-button" disabled={taskPage <= 1} onClick={() => setTaskPage((p) => Math.max(1, p - 1))}>Previous</button>
              <span className="att-flag-chip">Page <b>{taskPage}</b> of <b>{totalTaskPages}</b></span>
              <button type="button" className="secondary-button" disabled={taskPage >= totalTaskPages} onClick={() => setTaskPage((p) => p + 1)}>Next</button>
            </div>
          )}
        </div>
      )}
      {notice && <p role={changeStatus.isError || updateProgress.isError ? 'alert' : 'status'} className={changeStatus.isError || updateProgress.isError ? 'status error' : 'status'}>{notice}</p>}
    </section>
  );
}

function TaskTimer({ employeeId, onChanged }: { employeeId: number; onChanged: () => void }) {
  const [project, setProject] = useState(''); const [task, setTask] = useState(''); const [notice, setNotice] = useState('');
  const projects = useQuery({ queryKey: ['employee-task-timer-projects'], queryFn: async () => { const page = await pagedRecords('/api/v1/projects'); return { options: projectOptionsFromResponse(page.rows), truncated: page.truncated }; } });
  const tasks = useQuery({ queryKey: ['employee-task-timer-tasks', project, employeeId], enabled: Boolean(project), queryFn: async () => { const page = await pagedRecords(`/api/v1/projects/${Number(project)}/tasks?assignee_employee_id=${employeeId}`); return { options: taskOptionsFromResponse(page.rows, employeeId), truncated: page.truncated }; } });
  const current = useQuery({ queryKey: ['employee-task-timer'], queryFn: () => api<{data?: Record<string, unknown> | null}>('/api/v1/attendance/me/task-time/current'), refetchInterval: 15_000 });
  // Shared readiness truth — same resolver as App banner/topbar and the
  // EmployeeWorkspace clock-in gate.
  const { query: desktopReadinessQuery, readiness: desktopReadiness } = useDesktopReadiness({ enabled: employeeId > 0 });
  const desktopHeartbeatFresh = desktopReadiness.connected;
  const active = current.data?.data;
  const currentProject = Number(active?.project_id ?? 0);
  const currentTask = Number(active?.project_task_id ?? 0);
  const rawStarted = typeof active?.started_at_utc === 'string' ? active.started_at_utc.trim() : '';
  const startedIso = rawStarted ? (rawStarted.includes('T') ? rawStarted : `${rawStarted.replace(' ', 'T')}Z`) : '';
  const startedAtMs = startedIso ? Date.parse(startedIso) : Number.NaN;
  const isRunning = Boolean(active && !active.ended_at_utc && Number.isFinite(startedAtMs));
  const [nowMs, setNowMs] = useState(() => Date.now());
  useEffect(() => {
    if (!isRunning) return;
    const id = window.setInterval(() => setNowMs(Date.now()), 1000);
    return () => window.clearInterval(id);
  }, [isRunning, startedAtMs]);
  const liveElapsed = isRunning ? ` · Live elapsed: ${formatDurationSeconds(Math.max(0, Math.floor((nowMs - startedAtMs) / 1000)))}` : '';
  const act = useMutation({ mutationFn: ({ action, projectId, taskId }: { action: 'start'|'resume'|'pause'|'stop'|'switch'; projectId: number; taskId: number }) => {
    const body: Record<string, unknown> = { event_id: crypto.randomUUID() };
    if (action === 'switch') { body.next_project_id = Number(project); body.next_task_id = Number(task); }
    return api(`/api/v1/projects/${projectId}/tasks/${taskId}/task-time/${action}`, { method: 'POST', body: JSON.stringify(body) });
  }, onSuccess: () => { setNotice('Timer updated by the server.'); void current.refetch(); onChanged(); }, onError: (e) => setNotice(e instanceof ApiError ? e.message : 'Timer action failed.') });
  const selectedProject = Number(project);
  const selectedTask = Number(task);
  const canSelect = selectedProject > 0 && selectedTask > 0 && !act.isPending;
  const canStartOrResume = canSelect && !current.isPending && !current.isError && desktopReadinessQuery.isSuccess && desktopHeartbeatFresh;
  const canCurrent = currentProject > 0 && currentTask > 0 && !act.isPending;
  const selectedProjectName = projects.data?.options.find((item) => item.id === currentProject)?.name;
  const activeTaskTitle = typeof active?.task_title === 'string'
    ? active.task_title
    : tasks.data?.options.find((item) => item.id === currentTask)?.title;
  const timerStatusText = typeof active?.status === 'string' ? formatEnumText(active.status) : 'Running';
  const activeTimerSummary = active
    ? `${selectedProjectName ?? (typeof active.project_name === 'string' ? active.project_name : `Project ${currentProject || '—'}`)} · ${activeTaskTitle ?? (currentTask ? `Task ${currentTask}` : 'Active task')} · ${timerStatusText}${rawStarted ? ` · Started ${formatTimestamp(rawStarted)}` : ''}${liveElapsed}`
    : 'No running timer';
  return <section className="glass-card employee-action-form">
    <div className="att-card-header">
      <h2>Task timer</h2>
      {desktopReadinessQuery.isError
        ? <span className="role-field role-status-badge status-rejected">Desktop unavailable</span>
        : !desktopHeartbeatFresh
          ? <span className="role-field role-status-badge status-pending">Desktop offline</span>
          : <span className="role-field role-status-badge status-approved">Desktop online</span>}
    </div>
    <p className="status" style={{ margin: 0 }}>Select an assigned project and task to track your work time.</p>
    <p className="task-timer-tab-close-note">Closing this portal tab automatically pauses the running task timer. Resume it when you return.</p>
    <div className="att-stat-box">
      <span className="att-stat-label">Timer status</span>
      <strong className="att-stat-value">{current.isPending ? 'Loading timer…' : current.isError ? 'Current timer could not be verified.' : activeTimerSummary}</strong>
    </div>
    {current.isError && <p role="alert" className="inline-error">Timer state is unavailable; start, resume, pause and stop are disabled until it can be checked. <button onClick={() => void current.refetch()}>Retry</button></p>}
    {desktopReadinessQuery.isError && <p role="alert" className="inline-error">E2V Workforce Desktop status could not be verified. Start, resume and switch stay disabled until status is available. <button onClick={() => void desktopReadinessQuery.refetch()}>Retry</button></p>}
    {!desktopReadinessQuery.isError && !desktopHeartbeatFresh && <p role="status" className="form-note">{desktopReadiness.reason === 'device_mismatch'
      ? 'A different E2V desktop is connected, not the one bound to this browser. Connect this device from the desktop banner to start, resume or switch a task timer. Pause and stop remain available for a running timer.'
      : desktopReadiness.message ?? 'To start, resume or switch a task timer, pair and connect E2V Workforce Desktop. Pause and stop remain available for a running timer.'}</p>}
    {projects.isError && <p role="alert" className="inline-error">Assigned projects could not be loaded. <button onClick={() => void projects.refetch()}>Retry</button></p>}
    <div className="att-controls-row">
      <label>Active project<select value={project} onChange={(e) => { setProject(e.target.value); setTask(''); }} disabled={projects.isPending || act.isPending}><option value="">Choose a project</option>{projects.data?.options.map((item) => <option key={item.id} value={item.id}>{item.project_code ? `${item.project_code} · ` : ''}{item.name}</option>)}</select></label>
      <label>Assigned task<select value={task} onChange={(e) => setTask(e.target.value)} disabled={!project || tasks.isPending || act.isPending}><option value="">{!project ? 'Select a project first' : tasks.isPending ? 'Loading assigned tasks…' : 'Choose an assigned task'}</option>{tasks.data?.options.map((item) => <option key={item.id} value={item.id}>{item.task_code ? `${item.task_code} · ` : ''}{item.title} ({formatEnumText(item.status)})</option>)}</select></label>
    </div>
    {tasks.isError && <p role="alert" className="inline-error">Tasks for this project could not be loaded. <button onClick={() => void tasks.refetch()}>Retry</button></p>}
    <div className="employee-actions"><button className="primary-button" disabled={!canStartOrResume} onClick={() => act.mutate({ action: 'start', projectId: selectedProject, taskId: selectedTask })}>Start</button><button className="secondary-button" disabled={!canStartOrResume} onClick={() => act.mutate({ action: 'resume', projectId: selectedProject, taskId: selectedTask })}>Resume</button>
      <button className="secondary-button" disabled={!canCurrent} onClick={() => act.mutate({ action: 'pause', projectId: currentProject, taskId: currentTask })}>Pause</button><button className="secondary-button" disabled={!canCurrent} onClick={() => act.mutate({ action: 'stop', projectId: currentProject, taskId: currentTask })}>Stop</button>
      <button className="secondary-button" disabled={!canCurrent || !canStartOrResume || (currentProject === selectedProject && currentTask === selectedTask)} onClick={() => act.mutate({ action: 'switch', projectId: currentProject, taskId: currentTask })}>Switch task</button></div>
    {projects.data?.truncated && <p className="form-note">Showing the first 1,000 visible projects. Ask an authorized manager to narrow your active assignments.</p>}
    {tasks.data?.truncated && <p className="form-note">Showing the first 1,000 eligible tasks in this project. Ask an authorized manager to narrow task assignments.</p>}
    {projects.data?.options.length === 0 && !projects.isPending && <p className="dashboard-empty">No active assigned projects are available.</p>}{tasks.data?.options.length === 0 && project && !tasks.isPending && <p className="dashboard-empty">No eligible employee-assigned tasks are available in this project.</p>}{notice && <p role={act.isError ? 'alert' : 'status'} className={act.isError ? 'status error' : 'status'}>{notice}</p>}</section>;
}

function AttendanceCorrection({ onDone }: { onDone: () => void }) {
  const [fields, setFields] = useState({ attendance_day_id: '', attendance_session_id: '', boundary: 'check_in', action: 'change', proposed_at_utc: '', reason: '' });
  const [notice, setNotice] = useState('');
  const history = useQuery({ queryKey: ['employee-attendance-option-days'], queryFn: () => api<PageData>(attendanceHistoryEndpoint()) });
  const days = attendanceDaysFromResponse(history.data?.data);
  const selectedDay = days.find((day) => String(day.id) === fields.attendance_day_id);
  const queryClient = useQueryClient();
  const mutation = useMutation({ mutationFn: () => {
    const { proposed_at_utc, ...rest } = fields;
    return api('/api/v1/attendance/corrections', { method: 'POST', body: JSON.stringify({
      ...rest,
      attendance_day_id: Number(fields.attendance_day_id),
      attendance_session_id: Number(fields.attendance_session_id),
      ...(proposed_at_utc ? { proposed_at_utc: new Date(proposed_at_utc).toISOString() } : {}),
    }) });
  }, onSuccess: () => { setNotice('Correction request submitted.'); void queryClient.invalidateQueries({ queryKey: ['employee-attendance-option-days'] }); onDone(); }, onError: (e) => setNotice(e instanceof ApiError ? e.message : 'Correction request failed.') });
  const formatTime = (value: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kolkata' }).format(new Date(value)) : 'Time not recorded';
  return <section className="glass-card employee-action-form"><h2>Request attendance correction</h2>
    {history.isError && <p role="alert" className="inline-error">Your attendance history could not be loaded. A correction request cannot be linked to a valid session.</p>}
    {history.isPending && <p role="status" className="dashboard-empty">Loading your attendance days…</p>}
    <form onSubmit={(e) => { e.preventDefault(); mutation.mutate(); }}>
      <label>Attendance day<select required value={fields.attendance_day_id} disabled={history.isPending || history.isError} onChange={(e) => setFields({ ...fields, attendance_day_id: e.target.value, attendance_session_id: '' })}><option value="">Choose a work date</option>{days.map((day) => <option key={day.id} value={day.id}>{formatDateOnly(day.work_date)}</option>)}</select></label>
      <label>Attendance session<select required value={fields.attendance_session_id} disabled={!selectedDay} onChange={(e) => setFields({ ...fields, attendance_session_id: e.target.value })}><option value="">Choose a session</option>{selectedDay?.sessions.map((session) => <option key={session.id} value={session.id}>{formatTime(session.check_in_at_utc)}</option>)}</select></label>
      <label>Boundary<select value={fields.boundary} onChange={(e) => setFields({ ...fields, boundary: e.target.value })}><option value="check_in">Check in</option><option value="check_out">Check out</option></select></label>
      <label>Action<select value={fields.action} onChange={(e) => setFields({ ...fields, action: e.target.value })}><option value="change">Change</option><option value="add">Add</option><option value="remove">Remove</option></select></label>
      {fields.action !== 'remove' && <label>Proposed time (Asia/Kolkata)<input required type="datetime-local" value={fields.proposed_at_utc} onChange={(e) => setFields({ ...fields, proposed_at_utc: e.target.value })} /></label>}
      <label>Reason<textarea required minLength={3} value={fields.reason} onChange={(e) => setFields({ ...fields, reason: e.target.value })} /></label>
      <div className="employee-actions"><button className="primary-button" disabled={mutation.isPending || history.isPending || history.isError || !selectedDay?.sessions.length}>{mutation.isPending ? 'Submitting…' : 'Submit correction request'}</button></div>
    </form>{notice && <p role={mutation.isError ? 'alert' : 'status'} className={mutation.isError ? 'status error' : 'status'}>{notice}</p>}</section>;
}

function AttendanceControls({ employeeId, assignedOfficeId, assignedOfficeName, onChanged }: { employeeId: number | null; assignedOfficeId: number | null; assignedOfficeName: string | null; onChanged: () => void }) {
  const [mode, setMode] = useState(() => (assignedOfficeId ? 'office' : 'remote')); const [sessionId, setSessionId] = useState(''); const [breakId, setBreakId] = useState(''); const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false); const [workMode, setWorkMode] = useState('SYSTEM_WORK'); const [category, setCategory] = useState(''); const [description, setDescription] = useState('');
  // Mandatory logout work summary: ending a session first opens the
  // task-wise summary form; the server rejects clock-out without it.
  const [summaryOpen, setSummaryOpen] = useState(false); const [summaryError, setSummaryError] = useState<string | null>(null);
  const [summaryFieldErrors, setSummaryFieldErrors] = useState<Record<string, string[]> | null>(null);
  const [noticeError, setNoticeError] = useState(false);
  const queryClient = useQueryClient();
  const { readiness: desktopReadiness, refetchReadiness } = useDesktopReadiness();
  const history = useQuery({ queryKey: ['employee-attendance-option-days'], queryFn: () => api<PageData>(attendanceHistoryEndpoint()) });
  const officeHoursQuery = useQuery({
    queryKey: ['office-hours'],
    queryFn: () => api<{ data?: OfficeHoursInfo }>('/api/v1/office-hours'),
    staleTime: 60_000,
    refetchInterval: 60_000,
    retry: false,
  });
  const days = attendanceDaysFromResponse(history.data?.data);
  const activeSessions = days.flatMap((day) => day.sessions.filter((session) => session.check_in_at_utc !== null && session.check_out_at_utc === null)
    .map((session) => ({ ...session, work_date: day.work_date, day_id: day.id })));
  const selectedSession = activeSessions.find((session) => String(session.id) === sessionId);
  const isOvertimeSession = isOvertimeSessionFor(selectedSession?.check_in_at_utc, officeHoursQuery.data?.data);
  const activeBreaks = selectedSession?.breaks.filter((item) => item.ended_at_utc === null) ?? [];
  useEffect(() => {
    if (!sessionId && activeSessions.length === 1) setSessionId(String(activeSessions[0].id));
  }, [sessionId, activeSessions]);
  useEffect(() => {
    if (!breakId && activeBreaks.length === 1) setBreakId(String(activeBreaks[0].id));
  }, [breakId, activeBreaks]);
  async function location() {
    try {
      return await captureLoginLocation();
    } catch (error) {
      throw new Error(formatLocationCaptureError(error), { cause: error });
    }
  }
  async function act(action: 'start'|'end'|'break'|'end-break', workSummary?: LogoutWorkSummaryEntry[], overtimeNote = '') {
    setBusy(true); setNotice(''); setNoticeError(false);
    try {
      let outcomeNote = '';
      if (action === 'start') {
        // Shared clock-in gate with a fresh recheck before POST (same
        // as the dashboard): mismatch/stale/error blocks with a reason.
        const freshReadiness = await refetchReadiness();
        if (!freshReadiness.connected) {
          throw new Error(freshReadiness.reason === 'device_mismatch'
            ? 'Clock-in blocked — a different desktop is connected, not the one bound to this browser. Connect this device from the desktop banner, then clock in.'
            : `Clock-in blocked — ${freshReadiness.message ?? 'E2V Workforce Desktop is not connected. Connect it from the desktop banner, then clock in.'}`);
        }
        // Mirror the dashboard flow (overnight audit 2026-12-14): POST
        // without location first — outside the shift the server needs
        // none and the browser must not prompt — capture only on a 422
        // location validation error (inside shift).
        const postStart = (loc?: Awaited<ReturnType<typeof location>>) =>
          api<{ data?: { id?: number } }>('/api/v1/attendance/work-sessions', {
            method: 'POST',
            body: JSON.stringify({
              work_mode: mode,
              activity_mode: 'SYSTEM_WORK',
              ...(mode === 'office' && assignedOfficeId ? { office_id: assignedOfficeId } : {}),
              ...(loc ? { location: loc } : {}),
            }),
          });
        let result: Awaited<ReturnType<typeof postStart>>;
        try {
          result = await postStart();
        } catch (error) {
          const needsLocation = error instanceof ApiError && error.status === 422
            && Array.isArray(error.errors?.location) && error.errors.location.length > 0;
          if (!needsLocation) throw error;
          result = await postStart(await location());
        }
        if (result.data?.id) setSessionId(String(result.data.id));
      } else if (action === 'end') {
        // The task-wise work summary is mandatory (server 422s without it
        // and adds the entries to the day's TCR draft). Clock-out NEVER
        // requires location (whoever clocked in can always clock out) —
        // no location capture or retry here.
        const result = await api<{ data?: { work_summary_outcome?: { note?: string } } }>(`/api/v1/attendance/work-sessions/${Number(sessionId)}/end`, {
          method: 'POST',
          body: JSON.stringify({ work_summary: workSummary ?? [] }),
        });
        outcomeNote = result.data?.work_summary_outcome?.note ? ` ${result.data.work_summary_outcome.note}` : '';
        setSummaryOpen(false); setSummaryError(null); setSummaryFieldErrors(null);
        // After-hours overtime logout (dashboard parity): the session just
        // closed, so the collected work description becomes the overtime
        // request sent to the Team Lead (fallback: direct manager).
        // Local pending report: only sent after a successful end, and
        // discarded (cleared) if the end is rejected — see catch below.
        const pendingOvertimeReport = isOvertimeSession && selectedSession
          ? {
            dayId: selectedSession.day_id,
            sessionId: selectedSession.id,
            workSummary: composeOvertimeReport(workSummary ?? [], overtimeNote),
          }
          : null;
        if (pendingOvertimeReport) {
          try {
            await api('/api/v1/overtime/requests/logout-report', {
              method: 'POST',
              body: JSON.stringify({
                attendance_day_id: pendingOvertimeReport.dayId,
                attendance_session_ids: [pendingOvertimeReport.sessionId],
                work_summary: pendingOvertimeReport.workSummary,
              }),
            });
            outcomeNote = `${outcomeNote} Your overtime report was sent to your Team Lead for approval — it counts as overtime once approved.`;
          } catch (reportError) {
            outcomeNote = `${outcomeNote} The overtime report could not be sent (${reportError instanceof ApiError ? reportError.message : 'unknown error'}). Submit it from the Overtime page.`;
          }
        }
      } else if (action === 'break') {
        const result = await api<{ data?: { id?: number } }>(`/api/v1/attendance/work-sessions/${Number(sessionId)}/breaks`, { method: 'POST', body: JSON.stringify({ break_type: 'unscheduled' }) });
        if (result.data?.id) setBreakId(String(result.data.id));
      } else await api(`/api/v1/attendance/work-sessions/${Number(sessionId)}/breaks/${Number(breakId)}/end`, { method: 'POST', body: '{}' });
      await history.refetch();
      await queryClient.invalidateQueries({ queryKey: ['employee-attendance-option-days'] });
      setNotice(`Attendance change recorded by the server.${outcomeNote}`); onChanged();
    } catch (error) {
      const message = error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Attendance action failed.';
      // A rejected clock-out keeps the summary form open with the server's
      // message inside it (row errors mapped onto entries); the session is
      // still open on the server and no overtime report may linger.
      if (action === 'end') {
        setSummaryError(message);
        setSummaryFieldErrors(error instanceof ApiError ? error.errors ?? null : null);
      }
      setNotice(message); setNoticeError(true);
    }
    finally { setBusy(false); }
  }
  async function switchMode() {
    setBusy(true);
    try {
      await api(`/api/v1/attendance/work-sessions/${Number(sessionId)}/work-mode`, { method: 'POST', body: JSON.stringify({ mode: workMode, ...(workMode === 'NON_SYSTEM_WORK' ? { non_system_category: category, description } : {}) }) });
      setNotice('Work mode changed by the server.'); onChanged();
    } catch (error) { setNotice(error instanceof ApiError ? error.message : 'Work mode change failed.'); }
    finally { setBusy(false); }
  }
  return <section className="glass-card employee-action-form">
    <div className="att-card-header">
      <h2>Attendance controls</h2>
      {mode === 'office' && <span className="att-flag-chip">Office: <b>{assignedOfficeName ?? (assignedOfficeId ? `Office ${assignedOfficeId}` : 'Unassigned')}</b></span>}
    </div>
    <p className="status" style={{ margin: 0 }}>Location is captured only when an attendance action is submitted. Server geofence and WFH checks remain authoritative.</p>
    {history.isError && <p role="alert" className="inline-error">Active attendance could not be verified; session actions are disabled. <button type="button" onClick={() => void history.refetch()}>Retry</button></p>}
    {activeSessions.length === 0 ? (
      <div className="att-controls-row">
        <label>Work mode<select value={mode} onChange={(e) => setMode(e.target.value)}><option value="office">Office</option><option value="remote">Remote</option><option value="field">Field</option></select></label>
        <button type="button" className="primary-button" disabled={busy || history.isPending || history.isError || !desktopReadiness.connected || (mode === 'office' && assignedOfficeId === null)} title={!desktopReadiness.connected ? 'Connect E2V Workforce Desktop before clocking in.' : undefined} onClick={() => void act('start')}>Start work session</button>
        {!desktopReadiness.connected && <p role="status" className="form-note">Clock-in is blocked — {desktopReadiness.reason === 'device_mismatch' ? 'a different desktop is connected, not the one bound to this browser. Connect this device from the desktop banner.' : desktopReadiness.message ?? 'E2V Workforce Desktop must be paired, open and connected before clock-in.'}</p>}
      </div>
    ) : (
      <div className="att-controls-stack">
        <div className="att-controls-row">
          <label>Active session<select value={sessionId} onChange={(e) => { setSessionId(e.target.value); setBreakId(''); }} disabled={history.isPending || history.isError}><option value="">Choose an active session</option>{activeSessions.map((session) => <option key={session.id} value={session.id}>{formatDateOnly(session.work_date)} · {session.check_in_at_utc ? new Date(session.check_in_at_utc).toLocaleTimeString('en-IN', { timeZone: 'Asia/Kolkata' }) : `Session ${session.id}`}</option>)}</select></label>
          <div className="employee-actions">
            <button type="button" className="secondary-button" disabled={busy || !selectedSession} onClick={() => { setSummaryError(null); setSummaryFieldErrors(null); setSummaryOpen(true); }}>End session</button>
            <button type="button" className="secondary-button" disabled={busy || !selectedSession || activeBreaks.length > 0} onClick={() => void act('break')}>Start break</button>
          </div>
        </div>
        {summaryOpen && selectedSession && (
          <div className="att-controls-subcard">
            <ClockOutWorkSummaryForm
              key={selectedSession.id}
              title={isOvertimeSession ? 'Overtime logout — work summary' : 'End session — work summary'}
              workDate={selectedSession.work_date}
              sessionId={selectedSession.id}
              sessionStartedAtUtc={selectedSession.check_in_at_utc}
              employeeId={employeeId}
              overtime={isOvertimeSession}
              submitLabel={isOvertimeSession ? 'End session & send overtime report' : 'End session'}
              submitting={busy}
              serverError={summaryError}
              serverFieldErrors={summaryFieldErrors}
              onClearServerError={() => setSummaryError(null)}
              onSubmit={(entries, overtimeNote) => {
                setSummaryError(null); setSummaryFieldErrors(null);
                void act('end', entries, overtimeNote);
              }}
              onCancel={() => { setSummaryOpen(false); setSummaryError(null); setSummaryFieldErrors(null); }}
            />
          </div>
        )}
        {activeBreaks.length > 0 && (
          <div className="att-controls-row">
            <label>Active break<select value={breakId} onChange={(e) => setBreakId(e.target.value)} disabled={!selectedSession}><option value="">Choose an active break</option>{activeBreaks.map((item) => <option key={item.id} value={item.id}>Break {item.id}</option>)}</select></label>
            <button type="button" className="secondary-button" disabled={busy || !selectedSession || !breakId} onClick={() => void act('end-break')}>End break</button>
          </div>
        )}
        <div className="att-controls-subcard">
          <h3>Work Activity Mode</h3>
          <div className="att-controls-row">
            <label>Mode<select value={workMode} onChange={(e) => setWorkMode(e.target.value)}><option value="SYSTEM_WORK">System Work</option><option value="NON_SYSTEM_WORK">Non-System Work</option></select></label>
            <button type="button" className="secondary-button" disabled={busy || !selectedSession || (workMode === 'NON_SYSTEM_WORK' && (!category || description.trim().length < 3))} onClick={() => void switchMode()}>Change work mode</button>
          </div>
          {workMode === 'NON_SYSTEM_WORK' && <div className="att-controls-non-system"><label>Category<input value={category} onChange={(e) => setCategory(e.target.value)} /></label><label>Description<textarea value={description} onChange={(e) => setDescription(e.target.value)} /></label></div>}
        </div>
      </div>
    )}
    {notice && <p role={noticeError ? 'alert' : 'status'} className={noticeError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

function ProfileEditor({ employeeId, onSaved }: { employeeId: number; onSaved: () => void }) {
  const [values, setValues] = useState({ personal_email: '', mobile_number: '', alternate_number: '' }); const [notice, setNotice] = useState('');
  const mutation = useMutation({ mutationFn: () => api(`/api/v1/employees/${employeeId}/profile`, { method: 'PATCH', body: JSON.stringify(Object.fromEntries(Object.entries(values).filter(([,v])=>v.trim()!==''))) }), onSuccess: () => { setNotice('Permitted profile fields updated.'); onSaved(); }, onError: (e) => setNotice(e instanceof ApiError ? e.message : 'Profile update failed.') });
  return <section className="glass-card employee-action-form"><h2>Update permitted profile details</h2><form onSubmit={(e)=>{e.preventDefault();mutation.mutate();}}>{([['personal_email','Personal email','email'],['mobile_number','Mobile number','tel'],['alternate_number','Alternate number','tel']] as const).map(([key,label,type])=><label key={key}>{label}<input type={type} maxLength={type==='tel'?10:undefined} pattern={type==='tel'?'[0-9]{10}':undefined} placeholder={type==='tel'?'10-digit phone number':undefined} value={values[key]} onChange={(e)=>setValues({...values,[key]:type==='tel'?e.target.value.replace(/\D/g,'').slice(0,10):e.target.value})}/></label>)}<div className="employee-actions"><button className="primary-button" disabled={mutation.isPending}>Save profile</button></div></form>{notice&&<p role={mutation.isError?'alert':'status'} className={mutation.isError?'status error':'status'}>{notice}</p>}</section>;
}

function SalaryDocumentDownloads({ employeeId, documents, pending, error, onRetry }: { employeeId: number; documents: unknown; pending: boolean; error: string | null; onRetry: () => void }) {
  const [busy, setBusy] = useState(''); const [notice, setNotice] = useState('');
  const value = documents && typeof documents === 'object' ? documents as Record<string, unknown> : {};
  const slips = Array.isArray(value.salary_slips) ? value.salary_slips as Record<string, unknown>[] : [];
  const forms = Array.isArray(value.form16_documents) ? value.form16_documents as Record<string, unknown>[] : [];
  async function download(kind: 'slip' | 'form16', id: unknown) {
    const documentId = Number(id);
    if (!Number.isSafeInteger(documentId) || documentId < 1) return;
    const key = `${kind}:${documentId}`; setBusy(key); setNotice('');
    try {
      const blob = await apiBlob(`/api/v1/employees/${employeeId}/salary-documents/${kind}/${documentId}/download`);
      const url = URL.createObjectURL(blob); const link = document.createElement('a');
      link.href = url; link.download = `salary-document-${documentId}`; link.rel = 'noopener';
      document.body.appendChild(link); link.click(); link.remove(); window.setTimeout(() => URL.revokeObjectURL(url), 1000);
      setNotice('The protected document download was requested from the server.');
    } catch (error) { setNotice(error instanceof ApiError ? error.message : 'The document could not be downloaded.'); }
    finally { setBusy(''); }
  }
  // Pending/error must never read as "no documents": the empty state
  // below is only for a successful response with nothing in it.
  if (pending) return <section className="glass-card"><h2>Salary documents</h2><p role="status" className="dashboard-empty">Loading salary documents…</p></section>;
  if (error) return <section className="glass-card"><h2>Salary documents</h2><p role="alert" className="status error">Salary documents could not be loaded: {error}</p><button type="button" className="secondary-button" onClick={onRetry}>Retry</button></section>;
  if (slips.length === 0 && forms.length === 0) return <section className="glass-card"><h2>Salary documents</h2><p className="dashboard-empty">No available salary slips or Form 16 documents were returned for this account.</p></section>;
  return <section className="glass-card employee-action-form"><h2>Download salary documents</h2><p className="status">Files are fetched through the authenticated private API; no public storage URL is exposed.</p>
    {slips.map((slip) => <div className="employee-actions" key={`slip:${String(slip.id)}`}><span className="att-flag-chip">Salary slip · <b>{String(slip.period_year)}-{String(slip.period_month).padStart(2, '0')}</b></span><button type="button" className="secondary-button" disabled={Boolean(busy)} onClick={() => void download('slip', slip.id)}>{busy === `slip:${String(slip.id)}` ? 'Downloading…' : 'Download slip'}</button></div>)}
    {forms.map((form) => <div className="employee-actions" key={`form16:${String(form.id)}`}><span className="att-flag-chip">Form 16 · AY <b>{String(form.assessment_year)}</b></span><button type="button" className="secondary-button" disabled={Boolean(busy)} onClick={() => void download('form16', form.id)}>{busy === `form16:${String(form.id)}` ? 'Downloading…' : 'Download Form 16'}</button></div>)}
    {notice && <p role="status" className="status">{notice}</p>}
  </section>;
}

function NotificationActions({ notifications, onChanged, pending = false, error = null, onRetry }: { notifications: unknown; onChanged: () => void; pending?: boolean; error?: string | null; onRetry?: () => void }) {
  const client = useQueryClient();
  const [id, setId] = useState(''); const [notice, setNotice] = useState('');
  const options = records(notifications).flatMap((value) => {
    if (!value || typeof value !== 'object') return [];
    const option = notificationSelectOption(value as Record<string, unknown>);
    return option ? [option] : [];
  });
  const mutation = useMutation({
    mutationFn: () => api(`/api/v1/notifications/${encodeURIComponent(id)}/read`, { method: 'POST', body: '{}' }),
    onSuccess: () => {
      setNotice('Notification marked read.');
      setId('');
      void client.invalidateQueries({ queryKey: ['portal-access'] });
      onChanged();
    },
    onError: (e) => setNotice(e instanceof ApiError ? e.message : 'Could not update notification.'),
  });
  if (pending) return <section className="glass-card employee-action-form"><h2>Mark notification read</h2><p role="status" className="dashboard-empty">Loading notifications…</p></section>;
  if (error) return <section className="glass-card employee-action-form"><h2>Mark notification read</h2><p role="alert" className="status error">Notifications could not be loaded, so none can be marked read yet. {onRetry && <button type="button" className="secondary-button" onClick={onRetry}>Retry</button>}</p></section>;
  if (options.length === 0) return <section className="glass-card employee-action-form"><h2>Mark notification read</h2><p className="dashboard-empty">No notifications available to update.</p></section>;
  return <section className="glass-card employee-action-form"><h2>Mark notification read</h2><label>Notification<select required value={id} onChange={(e) => setId(e.target.value)}><option value="">Choose a notification</option>{options.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}</select></label><div className="employee-actions"><button className="primary-button" disabled={!id || mutation.isPending} onClick={() => mutation.mutate()}>{mutation.isPending ? 'Saving…' : 'Mark read'}</button></div>{notice && <p role={mutation.isError ? 'alert' : 'status'} className={mutation.isError ? 'status error' : 'status'}>{notice}</p>}</section>;
}

export type MfaStatusResponse = {
  enabled: boolean;
  confirmed_at: string | null;
  recovery_codes_remaining: number;
  // Grace-mode requirement reported on every status read: a required
  // Admin/HR account without MFA enrolled is `missing` until it
  // enrols; enforcement (hard block) is reported separately.
  required?: boolean;
  missing?: boolean;
  enforcement_enabled?: boolean;
  mfa_enrol_url?: string | null;
};

/**
 * Recovery codes from an enrolment-confirm (or regeneration)
 * response. Confirm returns the initial set exactly once, in the
 * same response that logs the session out — dropping it here loses
 * the codes forever. Tolerates a `data` wrapper defensively.
 */
export function mfaRecoveryCodesFromResponse(value: unknown): string[] {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return [];
  const record = value as Record<string, unknown>;
  const codes = Array.isArray(record.recovery_codes)
    ? record.recovery_codes
    : record.data && typeof record.data === 'object' && !Array.isArray(record.data)
      ? (record.data as Record<string, unknown>).recovery_codes
      : null;
  return Array.isArray(codes)
    ? codes.filter((code): code is string => typeof code === 'string' && code.trim().length > 0)
    : [];
}

/** Grace-nag copy for a required-but-not-enrolled account, else null. */
export function mfaMissingNag(value: MfaStatusResponse | undefined): string | null {
  if (!value?.missing) return null;
  return value.enforcement_enabled
    ? 'MFA is required for your Admin/HR account and enforcement is on. Enrol an authenticator app now to keep access.'
    : 'Your Admin/HR account must use MFA. You are signed in for now, but enrol an authenticator app before enforcement begins.';
}

export type MfaEnrollmentResponse = {
  enabled: false;
  confirmed: false;
  secret: string;
  qr_code_svg: string;
  message: string;
};

export function mfaEnrollmentResult(value: unknown): { secret: string; qrCodeSvg: string } | null {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
  const response = value as Record<string, unknown>;
  return typeof response.secret === 'string' && response.secret.length > 0
    && typeof response.qr_code_svg === 'string' && response.qr_code_svg.startsWith('<svg')
    ? { secret: response.secret, qrCodeSvg: response.qr_code_svg }
    : null;
}

export function mfaEnrollmentRequestBody(currentPassword: string): string {
  return JSON.stringify({ current_password: currentPassword });
}

export function mfaConfirmationRequestBody(currentPassword: string, code: string): string {
  return JSON.stringify({ current_password: currentPassword, code });
}

export function mfaProofPayload(currentPassword: string, proof: string): { current_password: string; code: string } | { current_password: string; recovery_code: string } | null {
  const value = proof.trim();
  if (!currentPassword || !value) return null;
  return /^\d{6}$/.test(value)
    ? { current_password: currentPassword, code: value }
    : { current_password: currentPassword, recovery_code: value };
}

export function mfaStatusSummary(value: MfaStatusResponse): string {
  if (!value || typeof value.enabled !== 'boolean') return 'MFA status unavailable.';
  if (!value.enabled) return 'Not enabled';
  const count = Number.isSafeInteger(value.recovery_codes_remaining) && value.recovery_codes_remaining >= 0
    ? value.recovery_codes_remaining
    : 0;
  return `Enabled · ${count} recovery code${count === 1 ? '' : 's'} remaining`;
}

function EmployeeLocationExemption() {
  const client = useQueryClient();
  const [reason, setReason] = useState('');
  const [validFrom, setValidFrom] = useState('');
  const [validTo, setValidTo] = useState('');
  const [notice, setNotice] = useState('');
  const endpoint = '/api/v1/me/login-geofence-exemptions';
  const query = useQuery({ queryKey: ['employee-location-exemptions'], queryFn: () => api<PageData>(endpoint) });
  const entries = records(query.data?.data).filter((entry): entry is Record<string, unknown> => Boolean(entry) && typeof entry === 'object');
  const request = useMutation({
    mutationFn: () => api(endpoint.replace('/me/', '/') , { method: 'POST', body: JSON.stringify({
      reason: reason.trim(), valid_from_utc: new Date(validFrom).toISOString(), valid_to_utc: new Date(validTo).toISOString(),
    }) }),
    onSuccess: () => { setReason(''); setNotice('Request submitted for HR review. It will not apply until approved.'); void client.invalidateQueries({ queryKey: ['employee-location-exemptions'] }); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'The exemption request could not be submitted.'),
  });

  return <section className="glass-card employee-data-card">
    <h2>Location exemption request</h2>
    <p className="status">Requests need HR or Admin approval. An approval applies only during the dates you provide.</p>
    <form className="employee-action-form role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); request.mutate(); }}>
      <label className="role-form-full">Reason<textarea required minLength={10} maxLength={2000} value={reason} onChange={(event) => setReason(event.target.value)} /></label>
      <label>Valid from<input type="datetime-local" required value={validFrom} onChange={(event) => setValidFrom(event.target.value)} /></label>
      <label>Valid through<input type="datetime-local" required min={validFrom || undefined} value={validTo} onChange={(event) => setValidTo(event.target.value)} /></label>
      <button className="primary-button" type="submit" disabled={request.isPending || reason.trim().length < 10 || !validFrom || !validTo}>{request.isPending ? 'Submitting…' : 'Request exemption'}</button>
    </form>
    {notice && <p role={request.isError ? 'alert' : 'status'} className={request.isError ? 'status error' : 'status'}>{notice}</p>}
    <h3>Your exemption requests</h3>
    {query.isPending && <p role="status" className="dashboard-empty">Loading requests…</p>}
    {query.isError && <div role="alert" className="inline-error">Requests could not be loaded.<button type="button" onClick={() => void query.refetch()}>Retry</button></div>}
    {!query.isPending && !query.isError && entries.length === 0 && <p className="dashboard-empty">No location exemption requests yet.</p>}
    {entries.length > 0 && <div className="data-card-list">{entries.map((entry) => <article className="data-card-item" key={String(entry.id)}>
      <div className="data-card-head"><strong className="data-card-title">{formatTimestamp(String(entry.valid_from_utc ?? ''))} – {formatTimestamp(String(entry.valid_to_utc ?? ''))}</strong><span className={`role-field role-status-badge status-${String(entry.status ?? 'pending').replaceAll('_', '-')}`}>{formatEnumText(String(entry.status ?? 'pending'))}</span></div>
      <p>{String(entry.reason ?? '')}</p>
      {typeof entry.decision_reason === 'string' && entry.decision_reason !== '' && <p className="status">Decision: {entry.decision_reason}</p>}
    </article>)}</div>}
  </section>;
}

function MfaControls() {
  const query = useQuery({ queryKey: ['employee-mfa'], queryFn: () => api<MfaStatusResponse>('/api/v1/me/mfa') });
  const [currentPassword, setCurrentPassword] = useState('');
  const [proof, setProof] = useState('');
  const [notice, setNotice] = useState('');
  const [secret, setSecret] = useState('');
  const [qrCodeSvg, setQrCodeSvg] = useState('');
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
  const qrCodeUrl = useMemo(() => qrCodeSvg
    ? URL.createObjectURL(new Blob([qrCodeSvg], { type: 'image/svg+xml' }))
    : '', [qrCodeSvg]);
  useEffect(() => () => { if (qrCodeUrl) URL.revokeObjectURL(qrCodeUrl); }, [qrCodeUrl]);
  // Enrolment confirm logs this session out server-side; without the
  // hold, background polling would flip to the login screen and the
  // one-time recovery codes below would vanish before being saved.
  useEffect(() => {
    if (recoveryCodes.length === 0) return;
    setSessionExpiryHold(true);
    return () => setSessionExpiryHold(false);
  }, [recoveryCodes.length]);

  const begin = useMutation({
    mutationFn: () => api<MfaEnrollmentResponse>('/api/v1/me/mfa/enrollment', {
      method: 'POST',
      body: mfaEnrollmentRequestBody(currentPassword),
    }),
    onSuccess: (response) => {
      const enrollment = mfaEnrollmentResult(response);
      if (!enrollment) {
        setNotice('The server returned incomplete authenticator setup details. Try again or contact your administrator.');
        return;
      }
      setSecret(enrollment.secret);
      setQrCodeSvg(enrollment.qrCodeSvg);
      setNotice('Scan the QR code or enter the setup key in your authenticator app. Confirm with its current six-digit code.');
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'MFA setup failed.'),
  });

  const confirm = useMutation({
    mutationFn: () => api('/api/v1/me/mfa/enrollment/confirm', {
      method: 'POST',
      body: mfaConfirmationRequestBody(currentPassword, proof),
    }),
    onSuccess: (response) => {
      const codes = mfaRecoveryCodesFromResponse(response);
      setRecoveryCodes(codes);
      setNotice(codes.length > 0
        ? 'MFA enrollment confirmed. Save the recovery codes below now — they are shown only once. Your sessions were signed out; after saving them, sign in again with your authenticator code.'
        : 'MFA enrollment confirmed. Your sessions were signed out; sign in again with your authenticator code.');
      setCurrentPassword('');
      setProof('');
      setSecret('');
      setQrCodeSvg('');
      // No status refetch: confirm logged this session out, so it
      // would 401 and replace this page (and the codes) with login.
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'MFA confirmation failed.'),
  });

  const regenerate = useMutation({
    mutationFn: () => {
      const payload = mfaProofPayload(currentPassword, proof);
      if (!payload) throw new Error('Enter your current password and authenticator or recovery code.');
      return api<{ recovery_codes: string[] }>('/api/v1/me/mfa/recovery-codes', {
        method: 'POST',
        body: JSON.stringify(payload),
      });
    },
    onSuccess: (response) => {
      setRecoveryCodes(mfaRecoveryCodesFromResponse(response));
      setCurrentPassword('');
      setProof('');
      setNotice('New recovery codes are ready. Store them somewhere private; previous codes no longer work.');
      void query.refetch();
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Recovery codes could not be regenerated.'),
  });

  const disable = useMutation({
    mutationFn: () => {
      const payload = mfaProofPayload(currentPassword, proof);
      if (!payload) throw new Error('Enter your current password and authenticator or recovery code.');
      return api('/api/v1/me/mfa', { method: 'DELETE', body: JSON.stringify(payload) });
    },
    onSuccess: () => {
      setNotice('MFA was disabled and your sessions were signed out. Sign in again to continue.');
      setCurrentPassword('');
      setProof('');
      setSecret('');
      setQrCodeSvg('');
      setRecoveryCodes([]);
      void query.refetch();
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'MFA could not be disabled.'),
  });

  const busy = begin.isPending || confirm.isPending || regenerate.isPending || disable.isPending;
  const enabled = query.data?.enabled === true;
  const recoveryProof = mfaProofPayload(currentPassword, proof);

  return <section className="glass-card employee-action-form">
    <h2>Multi-factor authentication</h2>
    {query.isPending ? <p role="status" className="dashboard-empty">Loading MFA status…</p> : query.isError ? <p role="alert" className="status error">MFA status unavailable.</p> : <p className="status">{mfaStatusSummary(query.data)}</p>}
    {!query.isPending && !query.isError && mfaMissingNag(query.data) && <p role="alert" className="status error">{mfaMissingNag(query.data)}</p>}
    <label htmlFor="employee-mfa-current-password">Current password</label>
    <input id="employee-mfa-current-password" type="password" autoComplete="current-password" value={currentPassword} onChange={(event) => setCurrentPassword(event.target.value)} />
    {!enabled && !secret && <div className="employee-actions"><button className="primary-button" disabled={!currentPassword || busy || query.isPending} onClick={() => begin.mutate()}>{begin.isPending ? 'Starting…' : 'Start enrollment'}</button></div>}
    {secret && <>
      <div className="data-card-item">
        {qrCodeUrl && <img src={qrCodeUrl} alt="Authenticator app setup QR code" width="180" height="180" />}
        <p className="invitation-code-line">Setup key: <code>{secret}</code></p>
      </div>
      <label htmlFor="employee-mfa-confirm-code">Authenticator code</label>
      <input id="employee-mfa-confirm-code" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={proof} onChange={(event) => setProof(event.target.value.replace(/\D/g, '').slice(0, 6))} />
      <div className="employee-actions">
        <button className="primary-button" disabled={!currentPassword || !/^\d{6}$/.test(proof) || busy} onClick={() => confirm.mutate()}>{confirm.isPending ? 'Confirming…' : 'Confirm enrollment'}</button>
        <button className="secondary-button" disabled={busy} onClick={() => { setSecret(''); setQrCodeSvg(''); setProof(''); setNotice('MFA setup cancelled.'); }}>Cancel setup</button>
      </div>
    </>}
    {enabled && <>
      <label htmlFor="employee-mfa-proof">Authenticator or recovery code</label>
      <input id="employee-mfa-proof" autoComplete="one-time-code" maxLength={64} value={proof} onChange={(event) => setProof(event.target.value)} />
      <div className="employee-actions">
        <button className="primary-button" disabled={!recoveryProof || busy} onClick={() => regenerate.mutate()}>{regenerate.isPending ? 'Generating…' : 'Regenerate recovery codes'}</button>
        <button className="secondary-button" disabled={!recoveryProof || busy} onClick={() => disable.mutate()}>{disable.isPending ? 'Disabling…' : 'Disable MFA'}</button>
      </div>
    </>}
    {recoveryCodes.length > 0 && <div role="group" aria-label="New recovery codes" className="data-card-item">
      <p className="status" role="alert">Save these {recoveryCodes.length} recovery codes now, somewhere private. They are shown only once — each code can sign you in one time if you lose your authenticator, and anyone with a code can use it.</p>
      <div className="role-fields-wrap">{recoveryCodes.map((code) => <span className="role-field" key={code}><code>{code}</code></span>)}</div>
      <div className="employee-actions">
        <button className="secondary-button" type="button" onClick={() => { void navigator.clipboard?.writeText(recoveryCodes.join('\n')).catch(() => undefined); }}>Copy all codes</button>
        <button className="primary-button" type="button" onClick={() => setRecoveryCodes([])}>I have saved these codes</button>
      </div>
    </div>}
    {notice && <p role={begin.isError || confirm.isError || regenerate.isError || disable.isError ? 'alert' : 'status'} className={begin.isError || confirm.isError || regenerate.isError || disable.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

function ExistingRequestActions({kind,requests,onDone,pending=false,error=null,onRetry}:{kind:string;requests:unknown;onDone:()=>void;pending?:boolean;error?:string|null;onRetry?:()=>void}){
  const [id,setId]=useState('');const [reason,setReason]=useState('');const [response,setResponse]=useState('');const [notice,setNotice]=useState('');
  const [leaveForm,setLeaveForm]=useState<Record<string,string>>({starts_on:date(),ends_on:date(),half_day:'false',pay_classification:'paid'});
  const options = records(requests).flatMap((value) => {
    if (!value || typeof value !== 'object') return [];
    const row = value as Record<string, unknown>;
    const itemId = row.id === undefined || row.id === null ? '' : String(row.id);
    return itemId ? [{ id: itemId, status: String(row.status ?? 'current'), label: String(row.starts_on ?? row.duty_date ?? row.work_date ?? row.title ?? row.subject ?? `Request ${itemId}`), row }] : [];
  });
  const selected = options.find((item) => item.id === id);
  const timeline = Array.isArray(selected?.row.status_timeline)
    ? selected.row.status_timeline as Array<Record<string, unknown>> : [];
  const isLeave = kind === '/leave';
  const requestKindLabel = kind === '/leave' ? 'leave' : kind === '/wfh' ? 'work-from-home' : kind === '/overtime' ? 'overtime' : kind === '/on-duty' ? 'official-duty' : 'meeting';
  const canEdit = isLeave && selected?.status === 'pending';
  const canRespond = isLeave && selected?.status === 'clarification_required';
  const leaveTypesQuery = useQuery({ queryKey: ['employee-request-options','leave'], enabled: isLeave && Boolean(id) && (canEdit || canRespond), queryFn: () => api<PageData>('/api/v1/leave/types') });
  const documentQuery = useQuery({ queryKey: ['employee-leave-supporting-documents'], enabled: isLeave && Boolean(id) && (canEdit || canRespond), queryFn: () => api<PageData>('/api/v1/onboarding/documents?per_page=100') });
  const leaveTypes = records(leaveTypesQuery.data?.data).map((value) => value as Record<string,unknown>);
  const selectedLeaveType = leaveTypes.find((value) => String(value.id) === leaveForm.leave_type_id);
  const documents = records(documentQuery.data?.data).map((value) => value as Record<string,unknown>).filter((value) => value.verification_status === 'verified');
  const mutation=useMutation({mutationFn:async(action:string)=>{
    const base=kind==='/leave'?`/api/v1/leave/applications/${Number(id)}`:kind==='/wfh'?`/api/v1/wfh-requests/${Number(id)}`:kind==='/overtime'?`/api/v1/overtime/requests/${Number(id)}`:kind==='/on-duty'?`/api/v1/official-duty-requests/${Number(id)}`:`/api/v1/meetings/${Number(id)}`;
    if(action==='edit') return api(base,{method:'PATCH',body:JSON.stringify({...leavePayload(),expected_version:Number(selected?.row.request_version)})});
    if(action==='clarification') return api(`${base}/clarification-response`,{method:'POST',body:JSON.stringify({response,expected_version:Number(selected?.row.request_version),...leavePayload()})});
    return api(`${base}/cancel`,{method:'POST',body:JSON.stringify({reason})});
  },onSuccess:()=>{setNotice('Request updated.');setReason('');setResponse('');onDone()},onError:(e)=>setNotice(e instanceof ApiError?e.message:'Request action failed.')});
  function leavePayload(): Record<string,unknown> {
    return {leave_type_id:Number(leaveForm.leave_type_id),starts_on:leaveForm.starts_on,ends_on:leaveForm.ends_on,
      half_day:leaveForm.half_day==='true',half_day_period:leaveForm.half_day==='true'?leaveForm.half_day_period:null,
      pay_classification:leaveForm.pay_classification,reason:leaveForm.reason,
      supporting_document_id:leaveForm.supporting_document_id?Number(leaveForm.supporting_document_id):null};
  }
  function chooseRequest(value:string) {
    setId(value);setReason('');setResponse('');setNotice('');
    const row=options.find((item)=>item.id===value)?.row;
    if(row) setLeaveForm({leave_type_id:String(row.leave_type_id??''),starts_on:String(row.starts_on??date()),ends_on:String(row.ends_on??date()),
      reason:String(row.reason??''),half_day:row.half_day?'true':'false',half_day_period:String(row.half_day_period??'first_half'),
      pay_classification:String(row.pay_classification??'paid'),supporting_document_id:String(row.supporting_document_id??'')});
  }
  if (pending) return <section className="glass-card employee-action-form"><h2>Update an existing request</h2><p role="status" className="dashboard-empty">Loading your {requestKindLabel} requests…</p></section>;
  if (error) return <section className="glass-card employee-action-form"><h2>Update an existing request</h2><p role="alert" className="status error">Your {requestKindLabel} request history could not be loaded, so no request can be updated yet. {onRetry && <button type="button" className="secondary-button" onClick={onRetry}>Retry</button>}</p></section>;
  if (options.length === 0) return null;
  return <section className="glass-card employee-action-form"><h2>Update an existing request</h2><label>Request<select required value={id} onChange={(e)=>chooseRequest(e.target.value)}><option value="">Choose a request</option>{options.map((item)=><option key={item.id} value={item.id}>{formatDateOnly(item.label)} · {formatEnumText(item.status)}</option>)}</select></label>{id && <>
    {(canEdit||canRespond)&&<>
      <label>Leave type<select required value={leaveForm.leave_type_id??''} onChange={(e)=>setLeaveForm({...leaveForm,leave_type_id:e.target.value})}><option value="">Choose a type</option>{leaveTypes.map((type)=><option key={String(type.id)} value={String(type.id)}>{String(type.name??type.code)}</option>)}</select></label>
      <label>Start date<input type="date" required min={date()} value={leaveForm.starts_on??''} onChange={(e)=>setLeaveForm({...leaveForm,starts_on:e.target.value,...(leaveForm.half_day==='true'?{ends_on:e.target.value}:{})})}/></label>
      <label>End date<input type="date" required min={leaveForm.starts_on||date()} disabled={leaveForm.half_day==='true'} value={leaveForm.ends_on??''} onChange={(e)=>setLeaveForm({...leaveForm,ends_on:e.target.value})}/></label>
      <label>Reason<textarea required minLength={5} value={leaveForm.reason??''} onChange={(e)=>setLeaveForm({...leaveForm,reason:e.target.value})}/></label>
      <label>Pay classification<select value={leaveForm.pay_classification??'paid'} onChange={(e)=>setLeaveForm({...leaveForm,pay_classification:e.target.value})}><option value="paid">Paid</option><option value="unpaid">Unpaid leave</option></select></label>
      <label style={{flexDirection:'row',alignItems:'center',gap:8}}><input type="checkbox" style={{width:'auto'}} checked={leaveForm.half_day==='true'} onChange={(e)=>setLeaveForm({...leaveForm,half_day:e.target.checked?'true':'false',half_day_period:e.target.checked?(leaveForm.half_day_period||'first_half'):'',ends_on:e.target.checked?leaveForm.starts_on:leaveForm.ends_on})}/> Half-day leave</label>
      {leaveForm.half_day==='true'&&<label>Half-day period<select required value={leaveForm.half_day_period??'first_half'} onChange={(e)=>setLeaveForm({...leaveForm,half_day_period:e.target.value})}><option value="first_half">First half</option><option value="second_half">Second half</option></select></label>}
      <label>Verified supporting document<select required={Boolean(selectedLeaveType?.requires_supporting_document)} value={leaveForm.supporting_document_id??''} onChange={(e)=>setLeaveForm({...leaveForm,supporting_document_id:e.target.value})}><option value="">No document</option>{documents.map((doc)=><option key={String(doc.id)} value={String(doc.id)}>{String(doc.document_type)} · {String(doc.id)}</option>)}</select></label>
      {documentQuery.isError&&<p role="alert" className="status error">Verified documents could not be loaded.</p>}
    </>}
    {canRespond&&<label>Response to the Team Lead<textarea required minLength={5} value={response} onChange={(e)=>setResponse(e.target.value)}/></label>}
    {timeline.length>0&&<div className="dashboard-group"><h3>Request status history</h3><ul>{timeline.map((event,index)=><li key={`${String(event.step_number)}-${index}`}>{formatEnumText(String(event.event_type??event.to_decision??'updated'))} · {String(event.occurred_at_utc??'')}{event.reason?` · ${String(event.reason)}`:''}</li>)}</ul></div>}
    {selected?.status==='approved'&&<p className="form-note">This approved {requestKindLabel} request can only be cancelled through a Team Lead review{isLeave ? ' and balance reversal' : ''}.</p>}
    {['pending','clarification_required','approved'].includes(selected?.status??'')&&<label>Cancellation reason<textarea value={reason} onChange={(e)=>setReason(e.target.value)}/></label>}
    <div className="employee-actions">
      {canEdit&&<button type="button" className="primary-button" disabled={mutation.isPending||!leaveForm.leave_type_id||!leaveForm.reason?.trim()} onClick={()=>mutation.mutate('edit')}>Save and resubmit</button>}
      {['pending','clarification_required'].includes(selected?.status??'')&&<button type="button" className="secondary-button" disabled={!reason.trim()||mutation.isPending} onClick={()=>{if(window.confirm(`Cancel this pending ${requestKindLabel} request?`)) mutation.mutate('cancel')}}>Cancel request</button>}
      {selected?.status==='approved'&&<button type="button" className="secondary-button" disabled={!reason.trim()||mutation.isPending} onClick={()=>{if(window.confirm(`Request cancellation of this approved ${requestKindLabel} request? Your Team Lead must review it.`)) mutation.mutate('cancel')}}>Request cancellation</button>}
      {canRespond&&<button type="button" className="primary-button" disabled={response.trim().length<5||mutation.isPending||!leaveForm.leave_type_id||!leaveForm.reason?.trim()} onClick={()=>mutation.mutate('clarification')}>Edit and resubmit</button>}
    </div>
  </>}{notice&&<p role={mutation.isError?'alert':'status'} className={mutation.isError?'status error':'status'}>{notice}</p>}</section>;
}

function TcrEditor({ employeeId, onSaved }: { employeeId: number; onSaved: () => void }) {
  const client = useQueryClient();
  const [workDate, setWorkDate] = useState(date());
  const [entries, setEntries] = useState<TcrEntryDraft[]>([]);
  const [reportId, setReportId] = useState<number | null>(null);
  const [reportStatus, setReportStatus] = useState('');
  const [revisionReason, setRevisionReason] = useState('');
  const [notice, setNotice] = useState('');
  const projects = useQuery({ queryKey: ['employee-tcr-project-options'], queryFn: async () => { const page = await pagedRecords('/api/v1/projects'); return { options: projectOptionsFromResponse(page.rows), truncated: page.truncated }; } });
  const projectIds = [...new Set(entries.map((entry) => entry.project_id).filter(Boolean))];
  const projectTasks = useQueries({ queries: projectIds.map((projectId) => ({ queryKey: ['employee-tcr-task-options', projectId, employeeId], queryFn: async () => { const page = await pagedRecords(`/api/v1/projects/${Number(projectId)}/tasks?assignee_employee_id=${employeeId}`); return { options: taskOptionsFromResponse(page.rows, employeeId), truncated: page.truncated }; } })) });
  const tasksByProject = new Map(projectIds.map((projectId, index) => [projectId, projectTasks[index]?.data?.options ?? []]));
  const history = useQuery({ queryKey: ['employee-tcr-history'], queryFn: () => api<PageData>(`/api/v1/tcr/history?from=${dateOffset(-90)}&to=${date()}&per_page=50`) });
  // Auto-pull: work tasks assigned to me that are active on the chosen
  // date, offered as one-click pre-filled entries carrying work_task_id.
  const assignedWorkTasks = useQuery({
    queryKey: ['employee-tcr-work-tasks-for-date', workDate],
    enabled: /^\d{4}-\d{2}-\d{2}$/.test(workDate),
    queryFn: async () => workTasksFromResponse(await api(`/api/v1/work-tasks/for-date/${encodeURIComponent(workDate)}`)),
    retry: false,
  });
  const dataOf = (response: PageData) => response.data && typeof response.data === 'object' ? response.data as Record<string, unknown> : {};
  const setFromResponse = (data: Record<string, unknown>) => {
    const draft = tcrDraftFromResponse(data);
    const report = data.report && typeof data.report === 'object' ? data.report as Record<string, unknown> : null;
    setEntries(draft.entries);
    setReportId(draft.reportId);
    setReportStatus(draft.status);
    return report;
  };
  const load = useMutation({
    mutationFn: (targetDate?: string) => api<PageData>(`/api/v1/tcr/daily/${encodeURIComponent(targetDate ?? workDate)}`),
    onSuccess: (response, targetDate) => {
      const dateLabel = formatDateOnly(targetDate ?? workDate);
      const report = setFromResponse(dataOf(response));
      setNotice(report ? `Loaded ${formatEnumText(String(report.status))} (version ${String(report.version)}) for ${dateLabel}.` : `No TCR is saved for ${dateLabel}.`);
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'TCR could not be loaded for this date.'),
  });
  const mutation = useMutation({
    mutationFn: () => api<PageData>(`/api/v1/tcr/daily/${encodeURIComponent(workDate)}`, { method: 'PUT', body: JSON.stringify({ entries: entries.map((entry) => ({
      project_id: entry.project_id ? Number(entry.project_id) : null,
      project_task_id: entry.project_task_id ? Number(entry.project_task_id) : null,
      work_task_id: entry.work_task_id ? Number(entry.work_task_id) : null,
      work_description: entry.work_description.trim(), work_completed: entry.work_completed.trim() || null,
      start_time: entry.start_time || null, hours: Number(entry.hours), minutes: Number(entry.minutes),
      additional_allocation: entry.additional_allocation.trim() || null, remarks: entry.remarks.trim() || null,
    })) }) }),
    onSuccess: (response) => { const draft = tcrDraftFromResponse(dataOf(response)); setEntries(draft.entries); setReportId(draft.reportId); setReportStatus(draft.status || 'draft'); setNotice('Draft saved by the server.'); void client.invalidateQueries({ queryKey: ['employee-tcr-history'] }); onSaved(); },
    onError: (error) => setNotice(isMonthLockedError(error) ? MONTH_LOCKED_MESSAGE : error instanceof ApiError ? error.message : 'Draft could not be saved. Your edits are still present.'),
  });
  const prepare = useMutation({
    mutationFn: () => api<PageData>(`/api/v1/tcr/daily/${encodeURIComponent(workDate)}/prepare`, { method: 'POST', body: '{}' }),
    onSuccess: (response) => { const data = dataOf(response); setFromResponse(data); const prep = data.preparation && typeof data.preparation === 'object' ? data.preparation as Record<string, unknown> : {}; setNotice(prep.created === true ? 'Evidence-based draft prepared. Review and edit before saving.' : `Existing report preserved: ${String(prep.reason ?? 'no new draft was created')}.`); void client.invalidateQueries({ queryKey: ['employee-tcr-history'] }); onSaved(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Evidence could not be prepared. No draft was changed.'),
  });
  const submit = useMutation({ mutationFn: () => api(`/api/v1/tcr/reports/${reportId}/submit`, { method: 'POST', body: '{}' }), onSuccess: () => { setReportStatus('submitted'); setNotice('TCR submitted for review.'); void client.invalidateQueries({ queryKey: ['employee-tcr-history'] }); onSaved(); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'TCR submission failed.') });
  const revise = useMutation({
    mutationFn: () => api<PageData>(`/api/v1/tcr/reports/${reportId}/revisions`, { method: 'POST', body: JSON.stringify({ reason: revisionReason.trim() }) }),
    onSuccess: (response) => { const data = dataOf(response); const report = data.report && typeof data.report === 'object' ? data.report as Record<string, unknown> : data; setReportId(typeof report.id === 'number' ? report.id : null); setReportStatus(String(report.status ?? 'draft')); setRevisionReason(''); setNotice('A new revision draft was created from the reviewed report.'); void client.invalidateQueries({ queryKey: ['employee-tcr-history'] }); onSaved(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Revision draft was not created.'),
  });
  const totalMinutes = tcrMinutesTotal(entries);
  const overlapError = (() => {
    const timed = entries
      .map((entry, idx) => {
        const match = /^(\d{2}):(\d{2})$/.exec(entry.start_time.trim());
        const mins = entry.hours * 60 + entry.minutes;
        if (!match || mins <= 0) return null;
        const start = Number(match[1]) * 60 + Number(match[2]);
        return { idx: idx + 1, start, end: start + mins };
      })
      .filter((item): item is { idx: number; start: number; end: number } => item !== null)
      .sort((a, b) => a.start - b.start);
    for (let i = 1; i < timed.length; i += 1) {
      if (timed[i].start < timed[i - 1].end) {
        return `Work entry ${timed[i - 1].idx} and Work entry ${timed[i].idx} have overlapping times. Adjust start times or durations.`;
      }
    }
    return null;
  })();
  const editable = reportStatus === '' || reportStatus === 'draft';
  const revisionAllowed = ['rejected', 'clarification_requested', 'approved', 'locked'].includes(reportStatus);
  const valid = entries.length > 0 && totalMinutes > 0 && totalMinutes <= 1440 && !overlapError && entries.every((entry) => entry.work_description.trim() !== '' && entry.hours >= 0 && entry.hours <= 24 && entry.minutes >= 0 && entry.minutes <= 59 && entry.hours * 60 + entry.minutes > 0);
  const edit = (index: number, key: keyof TcrEntryDraft, value: string | number) => setEntries((current) => current.map((entry, entryIndex) => entryIndex === index ? { ...entry, [key]: value } : entry));
  const historyRows = records(history.data?.data) as Record<string, unknown>[];
  return <section className="glass-card employee-action-form">
    <h2>Daily TCR</h2><p>Prepare and review your daily task completion report from submitted work summaries. Daily reports stay in your account — at month end they compile into the <Link to="/tcr-monthly">TCR Monthly</Link> report you submit to your Team Lead, Manager and Admin.</p>
    <div className="att-controls-row"><label>Work date<input type="date" max={date()} value={workDate} onChange={(event) => { setWorkDate(event.target.value); setReportId(null); setReportStatus(''); setEntries([]); setNotice(''); }} /></label>
      <div className="employee-actions"><button type="button" className="secondary-button" disabled={!workDate || load.isPending} onClick={() => load.mutate(workDate)}>{load.isPending ? 'Loading…' : 'Load saved report'}</button><button type="button" className="secondary-button" disabled={!workDate || prepare.isPending} onClick={() => prepare.mutate()}>{prepare.isPending ? 'Preparing…' : 'Prepare from evidence'}</button></div></div>
    {reportId !== null && <p className="status">Report · {formatEnumText(reportStatus || 'draft')} · {formatDurationMinutes(totalMinutes)} allocated</p>}
    {editable && <>
      <div className="form-note" aria-label="Assigned work tasks for this date">
        <strong>Assigned work tasks active on {formatDateOnly(workDate)}</strong>
        {assignedWorkTasks.isPending && <p role="status" className="status">Loading your assigned tasks…</p>}
        {assignedWorkTasks.isError && <p role="alert" className="status error">Your assigned work tasks could not be loaded. Entries can still be added manually below. <button type="button" className="text-button" onClick={() => void assignedWorkTasks.refetch()}>Retry</button></p>}
        {assignedWorkTasks.data && assignedWorkTasks.data.length === 0 && <p className="status">No assigned work tasks are active on this date.</p>}
        {(assignedWorkTasks.data ?? []).length > 0 && <div className="employee-actions">
          {(assignedWorkTasks.data ?? []).map((task) => {
            const alreadyAdded = entries.some((entry) => entry.work_task_id === String(task.id));
            return <button key={task.id} type="button" className="secondary-button" disabled={alreadyAdded || entries.length >= 50}
              onClick={() => setEntries((current) => [...current, { ...emptyTcrEntry(), work_task_id: String(task.id), work_description: task.title }])}>
              {alreadyAdded ? `Added: ${task.title}` : `Add entry: ${task.title}`}
            </button>;
          })}
        </div>}
      </div>
      {entries.map((entry, index) => <fieldset className="tcr-entry" key={index}><legend>Work entry {index + 1}</legend>
        <label>Work description<input maxLength={1000} required value={entry.work_description} onChange={(event) => edit(index, 'work_description', event.target.value)} /></label>
        <label>Work completed<textarea maxLength={10000} value={entry.work_completed} onChange={(event) => edit(index, 'work_completed', event.target.value)} /></label>
        <div className="role-form role-filter-bar"><label>Project (optional, allocated projects only)<select value={entry.project_id} disabled={projects.isPending || projects.isError || !editable} onChange={(event) => { edit(index, 'project_id', event.target.value); edit(index, 'project_task_id', ''); }}><option value="">No project allocation</option>{projects.data?.options.map((project) => <option key={project.id} value={project.id}>{project.project_code ? `${project.project_code} · ` : ''}{project.name}</option>)}</select></label><label>Task (optional, assigned tasks only)<select value={entry.project_task_id} disabled={!entry.project_id || projectTasks[projectIds.indexOf(entry.project_id)]?.isPending || projectTasks[projectIds.indexOf(entry.project_id)]?.isError || !editable} onChange={(event) => edit(index, 'project_task_id', event.target.value)}><option value="">No task</option>{(tasksByProject.get(entry.project_id) ?? []).map((task) => <option key={task.id} value={task.id}>{task.task_code ? `${task.task_code} · ` : ''}{task.title}</option>)}</select></label>
          <label>Assigned work task (optional)<select value={entry.work_task_id} disabled={assignedWorkTasks.isPending || assignedWorkTasks.isError || !editable} onChange={(event) => edit(index, 'work_task_id', event.target.value)}><option value="">No work task</option>{(assignedWorkTasks.data ?? []).map((task) => <option key={task.id} value={task.id}>{task.title}</option>)}{entry.work_task_id && !(assignedWorkTasks.data ?? []).some((task) => String(task.id) === entry.work_task_id) && <option value={entry.work_task_id}>Work task #{entry.work_task_id}</option>}</select></label>
          <label>Start time in work timezone<input type="time" value={entry.start_time} onChange={(event) => edit(index, 'start_time', event.target.value)} /></label><label>Hours<input type="number" min={0} max={24} value={entry.hours} onChange={(event) => edit(index, 'hours', Number(event.target.value))} /></label><label>Minutes<input type="number" min={0} max={59} value={entry.minutes} onChange={(event) => edit(index, 'minutes', Number(event.target.value))} /></label></div>
        {projects.isError && <p role="alert">Authorized projects could not be loaded; project selection is disabled.</p>}
        {entry.project_id && projectTasks[projectIds.indexOf(entry.project_id)]?.isError && <p role="alert">Assigned tasks for this project could not be loaded; task selection is disabled.</p>}
        <label>Additional allocation<input maxLength={190} value={entry.additional_allocation} onChange={(event) => edit(index, 'additional_allocation', event.target.value)} /></label><label>Remarks<textarea maxLength={5000} value={entry.remarks} onChange={(event) => edit(index, 'remarks', event.target.value)} /></label>
        <button className="text-button" type="button" onClick={() => setEntries((current) => current.filter((_, entryIndex) => entryIndex !== index))}>Remove entry</button></fieldset>)}
      <div className="employee-actions"><button type="button" className="secondary-button" disabled={entries.length >= 50} onClick={() => setEntries((current) => [...current, emptyTcrEntry()])}>Add work entry</button><button className="secondary-button" type="button" disabled={mutation.isPending || !valid} onClick={() => mutation.mutate()}>{mutation.isPending ? 'Saving…' : 'Save draft'}</button><button className="primary-button" type="button" disabled={!reportId || !valid || submit.isPending || reportStatus !== 'draft'} onClick={() => submit.mutate()}>{submit.isPending ? 'Submitting…' : 'Submit report'}</button></div>
      {totalMinutes > 1440 && <p role="alert" className="status error">Daily allocation exceeds 24 hours. Review entries before saving.</p>}
      {overlapError && <p role="alert" className="status error">{overlapError}</p>}
    </>}
    {!editable && <><p className="status">This report is {formatEnumText(reportStatus).toLowerCase()}. Submitted records are read-only; use a controlled revision when the backend permits it.</p>{revisionAllowed && <><label>Revision reason<textarea minLength={3} maxLength={2000} value={revisionReason} onChange={(event) => setRevisionReason(event.target.value)} /></label><button type="button" disabled={!reportId || revisionReason.trim().length < 3 || revise.isPending} onClick={() => revise.mutate()}>{revise.isPending ? 'Creating…' : 'Create revision draft'}</button></>}</>}
    {history.isPending && <p role="status">Loading recent TCR history…</p>}{history.isError && <p role="alert" className="status error">TCR history is unavailable.</p>}
    {historyRows.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Work date</th><th>Version</th><th>Status</th><th>Allocated time</th><th>Action</th></tr></thead><tbody>{historyRows.map((row, index) => <tr key={String(row.id ?? index)}><td>{typeof row.work_date === 'string' ? formatDateOnly(row.work_date) : '—'}</td><td>{String(row.version ?? '—')}</td><td>{row.status ? formatEnumText(String(row.status)) : '—'}</td><td>{typeof row.total_minutes === 'number' ? formatDurationMinutes(row.total_minutes) : '—'}</td><td><button type="button" className="secondary-button" disabled={load.isPending} onClick={() => { if (typeof row.work_date === 'string') { setWorkDate(row.work_date); setReportId(null); setEntries([]); setReportStatus(''); load.mutate(row.work_date); } }}>Open report</button></td></tr>)}</tbody></table></div>}
    {notice && <p role={mutation.isError || load.isError || prepare.isError || submit.isError || revise.isError ? 'alert' : 'status'} className={mutation.isError || load.isError || prepare.isError || submit.isError || revise.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}
function SessionSummaryEditor(){
  const [session,setSession]=useState('');const [version,setVersion]=useState('0');const [notice,setNotice]=useState('');const [fields,setFields]=useState({completed_work:'',pending_work:'',progress_outcome:'',challenges:'',remarks:'',regular_minutes:'0',after_hours_minutes:'0'});
  const history=useQuery({queryKey:['employee-attendance-option-days'],queryFn:()=>api<PageData>(attendanceHistoryEndpoint())});
  const days=attendanceDaysFromResponse(history.data?.data);
  const sessionOptions=days.flatMap((day)=>day.sessions.map((item)=>({ ...item, work_date:day.work_date })));
  const load=useMutation({mutationFn:()=>api<{data?:Record<string,unknown>}>(`/api/v1/attendance/me/work-sessions/${Number(session)}/work-summary`),onSuccess:(r)=>{const d=r.data??{};setVersion(String(d.version??0));setFields({completed_work:String(d.completed_work??''),pending_work:String(d.pending_work??''),progress_outcome:String(d.progress_outcome??''),challenges:String(d.challenges??''),remarks:String(d.remarks??''),regular_minutes:String(d.regular_minutes??0),after_hours_minutes:String(d.after_hours_minutes??0)});setNotice('Existing server draft loaded.')},onError:(e)=>setNotice(e instanceof ApiError?e.message:'Summary could not be loaded.')});
  const save=useMutation({mutationFn:(submit:boolean)=>api(`/api/v1/attendance/me/work-sessions/${Number(session)}/work-summary${submit?'/submit':''}`,{method:submit?'POST':'PUT',body:JSON.stringify({version:Number(version),...fields,regular_minutes:Number(fields.regular_minutes),after_hours_minutes:Number(fields.after_hours_minutes)})}),onSuccess:(_,submit)=>setNotice(submit?'Summary submitted.':'Draft saved.'),onError:(e)=>setNotice(e instanceof ApiError?e.message:'Summary could not be saved.')});
  const keys=[['completed_work','Completed work'],['pending_work','Pending work'],['progress_outcome','Progress / outcome'],['challenges','Challenges'],['remarks','Remarks'],['regular_minutes','Regular minutes'],['after_hours_minutes','After-hours minutes']] as const;
  return <section className="glass-card employee-action-form"><h2>Session work summary</h2><p>Save a draft or submit your work summary for any recorded attendance session.</p>
    {history.isError&&<p role="alert">Your attendance sessions could not be loaded. Summary actions are unavailable.</p>}
    <label>Attendance session<select required value={session} onChange={(e)=>setSession(e.target.value)} disabled={history.isPending||history.isError}><option value="">Choose a session</option>{sessionOptions.map((item)=><option key={item.id} value={item.id}>{formatDateOnly(item.work_date)} · {item.check_in_at_utc ? formatTimestamp(item.check_in_at_utc) : `Session ${item.id}`}</option>)}</select></label>
    <button type="button" className="secondary-button" disabled={!session||load.isPending||history.isPending||history.isError} onClick={()=>load.mutate()}>Load existing draft</button>
    <form onSubmit={(e)=>{e.preventDefault();save.mutate(false)}}>{keys.map(([key,label])=><label key={key}>{label}{key.endsWith('minutes')?<input type="number" min={0} max={1440} value={fields[key]} onChange={(e)=>setFields({...fields,[key]:e.target.value})}/>:<textarea value={fields[key]} onChange={(e)=>setFields({...fields,[key]:e.target.value})}/>}</label>)}<div className="employee-actions"><button className="secondary-button" disabled={!session||save.isPending||history.isError}>Save draft</button><button type="button" className="primary-button" disabled={!session||save.isPending||history.isError||fields.completed_work.trim().length<3} onClick={()=>save.mutate(true)}>Submit summary</button></div></form>
    {(notice||load.isError||save.isError)&&<p role={load.isError||save.isError?'alert':'status'}>{notice}</p>}</section>
}


function MonthlyCalendarCard({ filter }: { filter: string }) {
  const [monthOffset, setMonthOffset] = useState(0);
  const [selectedDate, setSelectedDate] = useState(date());
  const base = new Date();
  const viewDate = new Date(base.getFullYear(), base.getMonth() + monthOffset, 1);
  const year = viewDate.getFullYear();
  const month = viewDate.getMonth();
  const pad = (n: number) => String(n).padStart(2, '0');
  const from = `${year}-${pad(month + 1)}-01`;
  const daysInMonth = new Date(year, month + 1, 0).getDate();
  const to = `${year}-${pad(month + 1)}-${pad(daysInMonth)}`;
  const startWeekday = new Date(year, month, 1).getDay();
  const monthLabel = viewDate.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
  const todayStr = date();

  const calQuery = useQuery({
    queryKey: ['employee-monthly-calendar', from, to],
    queryFn: () => api<PageData>(`/api/v1/calendar?from=${from}&to=${to}&timezone=Asia%2FKolkata&visibility=personal`),
  });

  const queryText = filter.trim().toLowerCase();
  const rawEvents = records(calQuery.data?.data) as Array<Record<string, unknown>>;
  const eventsByDay = new Map<string, Array<{ id: string; title: string; source: string; status: string }>>();
  for (const ev of rawEvents) {
    const title = String(ev.title ?? 'Event');
    const source = String(ev.source ?? 'event');
    const status = String(ev.status ?? '');
    if (queryText && !title.toLowerCase().includes(queryText) && !source.toLowerCase().includes(queryText)) continue;
    const rawStart = String(ev.starts_at_local ?? ev.starts_at ?? ev.starts_on ?? ev.date ?? '').slice(0, 10);
    const rawEnd = String(ev.ends_at_local ?? ev.ends_at ?? ev.ends_on ?? rawStart).slice(0, 10);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(rawStart)) continue;
    for (let d = 1; d <= daysInMonth; d++) {
      const dayIso = `${year}-${pad(month + 1)}-${pad(d)}`;
      if (dayIso >= rawStart && dayIso <= (rawEnd || rawStart)) {
        const list = eventsByDay.get(dayIso) ?? [];
        list.push({ id: String(ev.id ?? `${dayIso}-${list.length}`), title, source, status });
        eventsByDay.set(dayIso, list);
      }
    }
  }

  const selectedEvents = eventsByDay.get(selectedDate) ?? [];
  const selectedIsSunday = new Date(`${selectedDate}T00:00:00`).getDay() === 0;

  return <section className="glass-card employee-calendar-card">
    <div className="employee-cal-header">
      <div><h2>{monthLabel}</h2><p className="status">Office hours: 9:00 AM – 6:00 PM (Mon–Sat)</p></div>
      <div className="employee-cal-nav">
        <button type="button" className="secondary-button" onClick={() => setMonthOffset((m) => m - 1)}>Previous</button>
        <button type="button" className="secondary-button" onClick={() => { setMonthOffset(0); setSelectedDate(todayStr); }}>Today</button>
        <button type="button" className="secondary-button" onClick={() => setMonthOffset((m) => m + 1)}>Next</button>
      </div>
    </div>
    {/* Pending/error replace the grid + day detail: an unloaded month
        must not read as a month with no leave or events. */}
    {calQuery.isPending && <p role="status" className="dashboard-empty">Loading calendar…</p>}
    {calQuery.isError && <><p role="alert" className="status error">The leave calendar could not be loaded{calQuery.error instanceof ApiError ? `: ${calQuery.error.message}` : '.'}</p><button type="button" className="secondary-button" onClick={() => void calQuery.refetch()}>Retry</button></>}
    {!calQuery.isPending && !calQuery.isError && <>
    <div className="employee-cal-grid" role="grid" aria-label={monthLabel}>
      {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map((w) => <div key={w} className="employee-cal-weekday">{w}</div>)}
      {Array.from({ length: startWeekday }).map((_, i) => <div key={`empty-${i}`} className="employee-cal-cell empty" />)}
      {Array.from({ length: daysInMonth }).map((_, idx) => {
        const dayNum = idx + 1;
        const iso = `${year}-${pad(month + 1)}-${pad(dayNum)}`;
        const isSunday = (startWeekday + idx) % 7 === 0;
        const dayEvents = eventsByDay.get(iso) ?? [];
        return <button key={iso} type="button" onClick={() => setSelectedDate(iso)}
          className={`employee-cal-cell${iso === todayStr ? ' today' : ''}${iso === selectedDate ? ' selected' : ''}${isSunday ? ' sunday' : ''}`}>
          <span className="employee-cal-num">{dayNum}</span>
          {isSunday && dayEvents.length === 0 && <span className="employee-cal-chip off">Weekly off</span>}
          {dayEvents.slice(0, 2).map((ev) => <span key={ev.id} className={`employee-cal-chip src-${ev.source}`}>{ev.title}</span>)}
          {dayEvents.length > 2 && <span className="employee-cal-more">+{dayEvents.length - 2} more</span>}
        </button>;
      })}
    </div>
    <div className="employee-cal-detail">
      <strong>{formatDateOnly(selectedDate)}</strong>
      {selectedEvents.length === 0
        ? <p className="status">{selectedIsSunday ? 'Sunday weekly off.' : 'No scheduled events or leaves on this date.'}</p>
        : <ul className="employee-cal-list">{selectedEvents.map((ev) => <li key={ev.id}><strong>{ev.title}</strong> <span>· {formatEnumText(ev.source)}{ev.status ? ` (${formatEnumText(ev.status)})` : ''}</span></li>)}</ul>}
    </div>
    </>}
  </section>;
}


function LeaveTypesCard({ value, filter, pending, error, onRetry }: { value: unknown; filter: string; pending: boolean; error: string | null; onRetry: () => void }) {
  const queryText = filter.trim().toLowerCase();
  const rows = (records(value) as Array<Record<string, unknown>>).filter((row) => {
    if (!queryText) return true;
    const text = `${String(row.name ?? '')} ${String(row.code ?? '')} ${String(row.description ?? '')}`.toLowerCase();
    return text.includes(queryText);
  });

  return <section className="glass-card employee-data-card">
    <h2>Leave Types</h2>
    {/* Pending/error must never read as "no leave types": the empty
        state below is only for a successful response. */}
    {pending ? <p role="status" className="dashboard-empty">Loading leave types…</p>
      : error ? <><p role="alert" className="status error">Leave types could not be loaded: {error}</p><button type="button" className="secondary-button" onClick={onRetry}>Retry</button></>
      : rows.length === 0 ? <p className="dashboard-empty">No leave types available.</p> : <div className="leave-types-grid">
      {rows.map((row, idx) => {
        const paid = Boolean(Number(row.is_paid ?? 1));
        return <article className="leave-type-item" key={String(row.id ?? row.code ?? idx)}>
          <div className="leave-type-head">
            <strong>{String(row.name ?? row.code ?? 'Leave')}</strong>
            <span className={`leave-pay-pill ${paid ? 'paid' : 'unpaid'}`}>{paid ? 'Paid' : 'Unpaid'}</span>
          </div>
          {row.description ? <p>{String(row.description)}</p> : null}
        </article>;
      })}
    </div>}
  </section>;
}
