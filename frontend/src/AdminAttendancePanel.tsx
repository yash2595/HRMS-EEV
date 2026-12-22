import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api, apiBlob, ApiError } from './api';
import { cleanRecordFields, formatDateOnly, formatEnumText, formatFieldLabel, formatTimestamp } from './format';

type AdminTab = 'records' | 'reconciliation' | 'login_logout' | 'login_activity' | 'desktop' | 'legacy' | 'exceptions' | 'missing' | 'overrides' | 'profile';

interface AttendanceRow {
  attendance_day_id: number | null;
  work_date: string;
  employee_id: number;
  employee_number: string;
  full_name: string;
  department_name: string | null;
  designation_name: string | null;
  status: string;
  work_mode: string | null;
  check_in_ist: string | null;
  check_out_ist: string | null;
  worked_minutes: number;
  break_minutes: number;
  biometric_status: string;
  system_session_status: string;
  tcr_status: string;
  system_status: string;
  final_status: string | null;
  override_reason: string | null;
  open_exceptions_count: number;
  resolved_exceptions_count: number;
  break_count?: number;
  idle_minutes?: number;
  policy_flags?: string[];
}

interface MissingReportRow {
  work_date: string;
  employee_id: number;
  employee_number: string;
  full_name: string;
  department_name: string | null;
  issues: string[];
  check_in_ist: string | null;
  check_out_ist: string | null;
  open_exceptions: string[];
}

interface RecordsResponse {
  data: AttendanceRow[];
  summary?: Record<string, number>;
  meta?: { current_page: number; per_page: number; total: number; last_page: number };
}

interface LegacyAttendanceSession {
  employee_id: number;
  employee: string;
  attendance_session_id: number;
  check_in_at_utc: string | null;
  mode: string | null;
  reason: string;
}

interface LegacyAttendanceResponse {
  data: LegacyAttendanceSession[];
  meta: { current_page: number; per_page: number; total: number; last_page: number };
}

function todayIst(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
}

function formatDurationSeconds(sec: number): string {
  const s = Math.max(0, Math.floor(sec));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  return `${h}h ${m}m`;
}

export function AdminAttendancePanel() {
  const [searchParams, setSearchParams] = useSearchParams();
  const requestedTab = searchParams.get('tab');
  const validTabs: AdminTab[] = ['records', 'reconciliation', 'login_logout', 'login_activity', 'desktop', 'legacy', 'exceptions', 'missing', 'overrides', 'profile'];
  const tab: AdminTab = validTabs.includes(requestedTab as AdminTab) ? requestedTab as AdminTab : 'records';
  const from = searchParams.get('from') ?? todayIst();
  const to = searchParams.get('to') ?? todayIst();
  const statusFilter = searchParams.get('status') ?? '';
  const [workModeFilter, setWorkModeFilter] = useState('');
  const [search, setSearch] = useState('');
  const [sortBy, setSortBy] = useState('work_date');
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('desc');
  const [page, setPage] = useState(1);
  const [selectedEmployeeId, setSelectedEmployeeId] = useState<number>(() => Number(searchParams.get('employee_id') ?? 0));
  const [profileMonth, setProfileMonth] = useState(() => new Date().getMonth() + 1);
  const [profileYear, setProfileYear] = useState(() => new Date().getFullYear());
  const [exportNotice, setExportNotice] = useState<string | null>(null);

  const switchTab = (next: AdminTab) => {
    setPage(1);
    const nextParams = new URLSearchParams(searchParams);
    nextParams.set('tab', next);
    setSearchParams(nextParams, { replace: true });
  };

  const updateFilter = (key: 'from' | 'to' | 'status', value: string) => {
    const nextParams = new URLSearchParams(searchParams);
    if (value) nextParams.set(key, value);
    else nextParams.delete(key);
    setSearchParams(nextParams, { replace: true });
    setPage(1);
  };

  const buildFilterQuery = (extra: Record<string, string | number> = {}): string => {
    const q = new URLSearchParams();
    q.set('from', from);
    q.set('to', to);
    if (statusFilter) q.set('status', statusFilter);
    if (workModeFilter) q.set('work_mode', workModeFilter);
    if (search.trim()) q.set('search', search.trim());
    q.set('sort_by', sortBy);
    q.set('sort_dir', sortDir);
    q.set('page', String(page));
    q.set('per_page', '25');
    for (const [k, v] of Object.entries(extra)) q.set(k, String(v));
    return q.toString();
  };

  const recordsQuery = useQuery({
    queryKey: ['admin-att-records', from, to, statusFilter, workModeFilter, search, sortBy, sortDir, page],
    queryFn: () => api<RecordsResponse>(`/api/v1/attendance/admin/records?${buildFilterQuery()}`),
    enabled: tab === 'records',
  });

  const reconciliationQuery = useQuery({
    queryKey: ['admin-att-recon', from, to, search, page],
    queryFn: () => api<RecordsResponse>(`/api/v1/attendance/admin/reconciliation?${buildFilterQuery()}`),
    enabled: tab === 'reconciliation',
  });

  const loginLogoutQuery = useQuery({
    queryKey: ['admin-att-logins', from, to, workModeFilter, search, page],
    queryFn: () => api<{ data: Array<Record<string, unknown>>; meta?: { total: number } }>(`/api/v1/attendance/admin/login-logout?${buildFilterQuery()}`),
    enabled: tab === 'login_logout',
  });

  // Group 7: dedicated login_activity table (every login/logout event with
  // IP, client and location result). Own query string — this endpoint only
  // accepts from/to/event/per_page/page.
  const [activityEvent, setActivityEvent] = useState('');
  const loginActivityQuery = useQuery({
    queryKey: ['admin-login-activity', from, to, activityEvent, page],
    queryFn: () => api<{ data: Array<Record<string, unknown>>; meta?: { total: number; current_page: number; last_page: number } }>(`/api/v1/admin/login-activity?from=${from}&to=${to}${activityEvent ? `&event=${activityEvent}` : ''}&page=${page}&per_page=25`),
    enabled: tab === 'login_activity',
  });

  const blockedQuery = useQuery({
    queryKey: ['admin-att-blocked', from, to],
    queryFn: () => api<{ data: Array<Record<string, unknown>>; meta?: { total: number } }>(`/api/v1/attendance/system-work/blocked-attempts?from=${from}&to=${to}&per_page=50`),
    enabled: tab === 'desktop',
  });

  const heartbeatLossQuery = useQuery({
    queryKey: ['admin-att-hb-loss', from, to],
    queryFn: () => api<{ data: Array<Record<string, unknown>>; meta?: { total: number } }>(`/api/v1/attendance/system-work/heartbeat-loss-closures?from=${from}&to=${to}&per_page=50`),
    enabled: tab === 'desktop',
  });

  const invalidCheckinsQuery = useQuery({
    queryKey: ['admin-att-invalid-ci', from, to],
    queryFn: () => api<{ data: { count: number; items: Array<Record<string, unknown>> } }>(`/api/v1/attendance/system-work/invalid-checkins?from=${from}&to=${to}&per_page=50`),
    enabled: tab === 'desktop',
  });

  const legacySessionsQuery = useQuery({
    queryKey: ['admin-att-legacy-unpaired', page],
    queryFn: () => api<LegacyAttendanceResponse>(`/api/v1/attendance/admin/legacy-unpaired-sessions?page=${page}&per_page=50`),
    enabled: tab === 'legacy',
  });

  const exceptionsQuery = useQuery({
    queryKey: ['admin-att-exceptions', from, to],
    queryFn: () => api<{ data: { exceptions: Array<Record<string, unknown>>; missing_tcr: Array<Record<string, unknown>>; pending_tcr: Array<Record<string, unknown>> } }>(`/api/v1/attendance/admin/exceptions?from=${from}&to=${to}`),
    enabled: tab === 'exceptions',
  });

  const [missingIssue, setMissingIssue] = useState('');
  const missingQuery = useQuery({
    queryKey: ['admin-att-missing', from, to, missingIssue, page],
    queryFn: () => api<{ data: MissingReportRow[]; summary?: Record<string, number>; meta?: { current_page: number; last_page: number; total: number } }>(`/api/v1/attendance/missing-report?from=${from}&to=${to}${missingIssue ? `&issue=${missingIssue}` : ''}&page=${page}&per_page=25`),
    enabled: tab === 'missing',
  });

  const overridesQuery = useQuery({
    queryKey: ['admin-att-overrides', from, to, page],
    queryFn: () => api<{ data: Array<Record<string, unknown>> }>(`/api/v1/attendance/admin/overrides?from=${from}&to=${to}&page=${page}`),
    enabled: tab === 'overrides',
  });

  const profileQuery = useQuery({
    queryKey: ['admin-att-profile', selectedEmployeeId, profileYear, profileMonth],
    queryFn: () => api<{ data: { employee: { id: number; employee_number: string; full_name: string }; totals: Record<string, number>; calendar: AttendanceRow[]; timeline: Array<{ at_ist: string; type: string; detail: string }> } }>(`/api/v1/attendance/admin/employees/${selectedEmployeeId}/profile?year=${profileYear}&month=${profileMonth}`),
    enabled: tab === 'profile' && selectedEmployeeId > 0,
  });

  const downloadCsv = async (endpoint: string, filename: string) => {
    setExportNotice(null);
    try {
      const blob = await apiBlob(endpoint);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      a.click();
      URL.revokeObjectURL(url);
      setExportNotice(`Downloaded ${filename}`);
    } catch (err) {
      setExportNotice(err instanceof ApiError ? err.message : 'Export failed.');
    }
  };

  const openProfile = (employeeId: number) => {
    setSelectedEmployeeId(employeeId);
    switchTab('profile');
  };

  return (
    <section className="glass-card admin-attendance-panel">
      <div className="admin-attendance-header">
        <div>
          <h2 style={{ margin: 0 }}>Organization Attendance Visibility</h2>
          <p className="admin-attendance-description">Org-wide attendance, 3-source reconciliation, desktop enforcement, exceptions, and employee profiles.</p>
        </div>
        <nav className="admin-attendance-tabs" aria-label="Attendance sections">
          {([
            ['records', 'Org Attendance'],
            ['reconciliation', '3-Source Reconciliation'],
            ['login_logout', 'Login / Logout'],
            ['login_activity', 'Login Activity'],
            ['desktop', 'Desktop Enforcement'],
            ['legacy', 'Legacy Unpaired Sessions'],
            ['exceptions', 'Exceptions & TCR'],
            ['missing', 'Missing Login/Logout'],
            ['overrides', 'Override History'],
            ['profile', 'Employee Profile'],
          ] as Array<[AdminTab, string]>).map(([id, label]) => (
            <button
              key={id}
              type="button"
              className={tab === id ? 'primary-button' : 'secondary-button'}
              onClick={() => switchTab(id)}
            >
              {label}
            </button>
          ))}
        </nav>
      </div>

      {/* Shared filter bar */}
      <div className="admin-attendance-filters">
        <label>From <input type="date" value={from} max={to || undefined} onChange={(e) => updateFilter('from', e.target.value)} /></label>
        <label>To <input type="date" value={to} min={from || undefined} onChange={(e) => updateFilter('to', e.target.value)} /></label>
        {tab === 'records' && (
          <>
            <label>Status
              <select value={statusFilter} onChange={(e) => updateFilter('status', e.target.value)}>
                <option value="">All statuses</option>
                {['Present', 'Absent', 'On Leave', 'WFH', 'On Duty', 'Half-day', 'Holiday', 'Weekend'].map((s) => <option key={s} value={s}>{s}</option>)}
              </select>
            </label>
            <label>Work mode
              <select value={workModeFilter} onChange={(e) => { setWorkModeFilter(e.target.value); setPage(1); }}>
                <option value="">All modes</option>
                <option value="office">Office</option>
                <option value="remote">Remote (WFH)</option>
                <option value="field">Field (On Duty)</option>
              </select>
            </label>
            <label>Sort
              <select value={`${sortBy}:${sortDir}`} onChange={(e) => { const [b, d] = e.target.value.split(':'); setSortBy(b); setSortDir(d as 'asc' | 'desc'); }}>
                <option value="work_date:desc">Date (Newest)</option>
                <option value="work_date:asc">Date (Oldest)</option>
                <option value="employee_name:asc">Employee (A-Z)</option>
                <option value="status:asc">Status</option>
                <option value="department:asc">Department</option>
              </select>
            </label>
          </>
        )}
        <label className="admin-attendance-search">Search <input type="search" placeholder="Name or EMP ID" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} /></label>
        {tab === 'records' && (
          <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/admin/records?${buildFilterQuery({ format: 'csv' })}`, `attendance-${from}-to-${to}.csv`)}>
            Export CSV
          </button>
        )}
      </div>
      {exportNotice && <p className="status">{exportNotice}</p>}

      {tab === 'records' && (
        <div>
          {recordsQuery.isError && <p className="status error">Failed to load attendance records. <button type="button" className="secondary-button" onClick={() => void recordsQuery.refetch()}>Retry</button></p>}
          {recordsQuery.isPending && <p className="status">Loading attendance records...</p>}
          {recordsQuery.data && (
            <>
              {recordsQuery.data.summary && (
                <div className="admin-attendance-summary">
                  {Object.entries(recordsQuery.data.summary).map(([k, v]) => (
                    <span key={k} className="pill">{formatFieldLabel(k)}: <strong>{v}</strong></span>
                  ))}
                </div>
              )}
              <div className="admin-attendance-table-wrap">
                <table className="admin-attendance-table">
                  <thead>
                    <tr>
                      <th>Date</th><th>Employee</th><th>Dept</th><th>Status</th><th>Mode</th><th>In (IST)</th><th>Out (IST)</th><th>Worked</th><th>Break</th><th>Policy flags</th><th>Profile</th>
                    </tr>
                  </thead>
                  <tbody>
                    {recordsQuery.data.data.length === 0 ? (
                      <tr><td colSpan={11}>No attendance records match the current filters.</td></tr>
                    ) : recordsQuery.data.data.map((r) => (
                      <tr key={`${r.employee_id}-${r.work_date}`}>
                        <td>{formatDateOnly(r.work_date)}</td>
                        <td>{r.full_name} ({r.employee_number})</td>
                        <td>{r.department_name ?? '-'}</td>
                        <td><span className={`role-field role-status-badge status-${String(r.status ?? 'unknown').toLowerCase().replaceAll(' ', '-')}`}>{r.status ? formatEnumText(r.status) : '-'}</span></td>
                        <td>{r.work_mode ? formatEnumText(r.work_mode) : '-'}</td>
                        <td>{r.check_in_ist ?? '-'}</td>
                        <td>{r.check_out_ist ?? '-'}</td>
                        <td>{Number.isFinite(r.worked_minutes) ? `${Math.floor(r.worked_minutes / 60)}h ${r.worked_minutes % 60}m` : '-'}</td>
                        <td>{Number.isFinite(r.break_minutes) ? `${r.break_minutes}m` : '-'}</td>
                        <td>{(r.policy_flags ?? []).length === 0 ? 'OK' : (r.policy_flags ?? []).map((flag) => formatEnumText(flag)).join(', ')}</td>
                        <td><button type="button" className="secondary-button" onClick={() => openProfile(r.employee_id)}>Profile</button></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {recordsQuery.data.meta && (
                <div className="admin-attendance-pagination">
                  <button type="button" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>Previous</button>
                  <span>Page {recordsQuery.data.meta.current_page} of {recordsQuery.data.meta.last_page} ({recordsQuery.data.meta.total} rows)</span>
                  <button type="button" disabled={page >= recordsQuery.data.meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</button>
                </div>
              )}
            </>
          )}
        </div>
      )}

      {tab === 'reconciliation' && (
        <div>
          {reconciliationQuery.isError && <p className="status error">Failed to load reconciliation view. <button type="button" className="secondary-button" onClick={() => void reconciliationQuery.refetch()}>Retry</button></p>}
          {reconciliationQuery.isPending && <p className="status">Loading 3-source reconciliation...</p>}
          {reconciliationQuery.data && (
            <div className="admin-attendance-table-wrap">
              <table className="admin-attendance-table">
                <thead>
                  <tr><th>Date</th><th>Employee</th><th>Biometric</th><th>System Login</th><th>TCR</th><th>System Status</th><th>HR Final Status</th><th>Alerts (Open / Resolved)</th></tr>
                </thead>
                <tbody>
                  {reconciliationQuery.data.data.map((r) => (
                    <tr key={`${r.employee_id}-${r.work_date}`}>
                      <td>{formatDateOnly(r.work_date)}</td>
                      <td>{r.full_name} ({r.employee_number})</td>
                      <td>{formatEnumText(r.biometric_status)}</td>
                      <td>{formatEnumText(r.system_session_status)}</td>
                      <td>{formatEnumText(r.tcr_status)}</td>
                      <td><strong>{formatEnumText(r.system_status)}</strong></td>
                      <td>{r.final_status ? formatEnumText(r.final_status) : '-'}</td>
                      <td>{r.open_exceptions_count} open / {r.resolved_exceptions_count} resolved</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {tab === 'login_logout' && (
        <div>
          {loginLogoutQuery.isError && <p className="status error">Failed to load login/logout sessions. <button type="button" className="secondary-button" onClick={() => void loginLogoutQuery.refetch()}>Retry</button></p>}
          {loginLogoutQuery.isPending && <p className="status">Loading sessions...</p>}
          {loginLogoutQuery.data && (
            <div className="admin-attendance-table-wrap">
              <table className="admin-attendance-table">
                <thead>
                  <tr><th>Date</th><th>Employee</th><th>Check-in (IST)</th><th>Check-out (IST)</th><th>Source</th><th>Work Mode</th><th>Activity Mode</th><th>Break</th><th>Workday Timer</th><th>Flags</th></tr>
                </thead>
                <tbody>
                  {loginLogoutQuery.data.data.length === 0 ? (
                    <tr><td colSpan={10}>No sessions found for this range.</td></tr>
                  ) : loginLogoutQuery.data.data.map((s) => (
                    <tr key={String(s.session_id)}>
                      <td>{formatDateOnly(String(s.work_date))}</td>
                      <td>{String(s.full_name)} ({String(s.employee_number)})</td>
                      <td>{String(s.check_in_ist ?? '-')}</td>
                      <td>{String(s.check_out_ist ?? '-')}</td>
                      <td>{s.check_in_source ? formatEnumText(String(s.check_in_source)) : '-'}</td>
                      <td>{s.work_mode ? formatEnumText(String(s.work_mode)) : '-'}</td>
                      <td>{s.activity_mode ? formatEnumText(String(s.activity_mode)) : '-'}</td>
                      <td>{String(s.break_minutes ?? 0)}m</td>
                      <td>{formatDurationSeconds(Number(s.workday_timer_seconds ?? 0))}</td>
                      <td>{[s.late_flag ? 'Late' : '', s.early_departure_flag ? 'Early' : '', s.missed_logout_flag ? 'Missed Logout' : ''].filter(Boolean).join(', ') || 'OK'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {tab === 'login_activity' && (
        <div>
          <div className="role-inline">
            <label>Event <select value={activityEvent} onChange={(e) => { setActivityEvent(e.target.value); setPage(1); }}>
              <option value="">All events</option>
              <option value="login">Logins</option>
              <option value="logout">Logouts</option>
            </select></label>
          </div>
          {loginActivityQuery.isError && <p className="status error">Failed to load login activity. <button type="button" className="secondary-button" onClick={() => void loginActivityQuery.refetch()}>Retry</button></p>}
          {loginActivityQuery.isPending && <p className="status">Loading login activity...</p>}
          {loginActivityQuery.data && (
            <>
              <div className="admin-attendance-table-wrap">
                <table className="admin-attendance-table">
                  <thead>
                    <tr><th>Time (UTC)</th><th>Employee</th><th>Event</th><th>IP Address</th><th>Client</th><th>Location Result</th></tr>
                  </thead>
                  <tbody>
                    {loginActivityQuery.data.data.length === 0 ? (
                      <tr><td colSpan={6}>No login activity in this range. Events are recorded from now on; there is no backfill.</td></tr>
                    ) : loginActivityQuery.data.data.map((row) => (
                      <tr key={String(row.id)}>
                        <td>{row.occurred_at_utc ? formatTimestamp(String(row.occurred_at_utc)) : '-'}</td>
                        <td>{String(row.user_name ?? '-')} ({String(row.employee_number ?? '-')})</td>
                        <td>{formatEnumText(String(row.event))}</td>
                        <td>{String(row.ip_address ?? '-')}</td>
                        <td>{row.client_type ? formatEnumText(String(row.client_type)) : '-'}</td>
                        <td>{row.location_result ? formatEnumText(String(row.location_result)) : '-'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {loginActivityQuery.data.meta && (
                <div className="admin-attendance-pagination">
                  <button type="button" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>Previous</button>
                  <span>Page {loginActivityQuery.data.meta.current_page} of {loginActivityQuery.data.meta.last_page} ({loginActivityQuery.data.meta.total} rows)</span>
                  <button type="button" disabled={page >= loginActivityQuery.data.meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</button>
                </div>
              )}
            </>
          )}
        </div>
      )}

      {tab === 'desktop' && (
        <div className="data-card-list">
          <div className="data-card-item">
            <div className="data-card-head">
              <h3>Blocked Desktop-Required Clock-ins</h3>
              <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/system-work/blocked-attempts?from=${from}&to=${to}&format=csv`, 'blocked-attempts.csv')}>Export CSV</button>
            </div>
            {blockedQuery.isPending && !blockedQuery.data && <p className="status">Loading blocked attempts...</p>}
            {blockedQuery.isError && <p role="alert" className="status error">Unable to load blocked attempts. <button type="button" className="secondary-button" onClick={() => void blockedQuery.refetch()}>Retry</button></p>}
            {blockedQuery.data && (
              <p className="status">{blockedQuery.data.meta?.total ?? blockedQuery.data.data.length} blocked attempt(s) in range.</p>
            )}
          </div>
          <div className="data-card-item">
            <div className="data-card-head">
              <h3>Heartbeat-Loss Closures</h3>
              <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/system-work/heartbeat-loss-closures?from=${from}&to=${to}&format=csv`, 'heartbeat-loss-closures.csv')}>Export CSV</button>
            </div>
            {heartbeatLossQuery.isPending && !heartbeatLossQuery.data && <p className="status">Loading heartbeat-loss closures...</p>}
            {heartbeatLossQuery.isError && <p role="alert" className="status error">Unable to load heartbeat-loss closures. <button type="button" className="secondary-button" onClick={() => void heartbeatLossQuery.refetch()}>Retry</button></p>}
            {heartbeatLossQuery.data && (
              <p className="status">{heartbeatLossQuery.data.meta?.total ?? heartbeatLossQuery.data.data.length} closure(s) in range.</p>
            )}
          </div>
          <div className="data-card-item">
            <div className="data-card-head">
              <h3>Invalid System Work Check-ins (Read-Only)</h3>
              <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/system-work/invalid-checkins?from=${from}&to=${to}&format=csv`, 'invalid-checkins.csv')}>Export CSV</button>
            </div>
            {invalidCheckinsQuery.isPending && !invalidCheckinsQuery.data && <p className="status">Loading invalid check-ins...</p>}
            {invalidCheckinsQuery.isError && <p role="alert" className="status error">Unable to load invalid check-ins. <button type="button" className="secondary-button" onClick={() => void invalidCheckinsQuery.refetch()}>Retry</button></p>}
            {invalidCheckinsQuery.data && (
              <p className="status">{invalidCheckinsQuery.data.data.count} flagged check-in(s).</p>
            )}
          </div>
        </div>
      )}

      {tab === 'legacy' && (
        <div>
          <h3>Legacy sessions without a paired device</h3>
          <p className="status">Read-only review of sessions that predate pairing enforcement. Attendance history and totals are not changed from this report.</p>
          {legacySessionsQuery.isError && <p role="alert" className="status error">Failed to load legacy sessions. <button type="button" className="secondary-button" onClick={() => void legacySessionsQuery.refetch()}>Retry</button></p>}
          {legacySessionsQuery.isPending && <p className="status">Loading legacy sessions...</p>}
          {legacySessionsQuery.data && (
            <>
              <div className="admin-attendance-table-wrap">
                <table className="admin-attendance-table">
                  <thead><tr><th>Employee</th><th>Employee ID</th><th>Check-in (UTC)</th><th>Mode</th><th>Reason</th><th>Session</th></tr></thead>
                  <tbody>
                    {legacySessionsQuery.data.data.length === 0 ? (
                      <tr><td colSpan={6}>No legacy unpaired sessions require review.</td></tr>
                    ) : legacySessionsQuery.data.data.map((session) => (
                      <tr key={session.attendance_session_id}>
                        <td>{session.employee}</td>
                        <td>{session.employee_id}</td>
                        <td>{session.check_in_at_utc ?? '-'}</td>
                        <td>{session.mode ?? '-'}</td>
                        <td>{session.reason}</td>
                        <td>#{session.attendance_session_id}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="admin-attendance-pagination">
                <button type="button" disabled={page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))}>Previous</button>
                <span>Page {legacySessionsQuery.data.meta.current_page} of {legacySessionsQuery.data.meta.last_page} ({legacySessionsQuery.data.meta.total} rows)</span>
                <button type="button" disabled={page >= legacySessionsQuery.data.meta.last_page} onClick={() => setPage((current) => current + 1)}>Next</button>
              </div>
            </>
          )}
        </div>
      )}

      {tab === 'exceptions' && (
        <div className="data-card-list">
          {exceptionsQuery.isPending && !exceptionsQuery.data && <p className="status">Loading exceptions &amp; TCR reports...</p>}
          {exceptionsQuery.isError && <p role="alert" className="status error">Failed to load exceptions &amp; TCR reports. <button type="button" className="secondary-button" onClick={() => void exceptionsQuery.refetch()}>Retry</button></p>}
          {exceptionsQuery.data && (
            <>
              <div className="data-card-item"><h3>Attendance & Login/Logout Exceptions ({exceptionsQuery.data.data.exceptions.length})</h3></div>
              <div className="data-card-item"><h3>Missing TCR ({exceptionsQuery.data.data.missing_tcr.length})</h3></div>
              <div className="data-card-item"><h3>Pending TCR ({exceptionsQuery.data.data.pending_tcr.length})</h3></div>
            </>
          )}
        </div>
      )}

      {tab === 'missing' && (
        <div>
          <p className="status">Missing clock-in, missing clock-out (open past shift end + grace) and missing TCR days in your scope. Report only — sessions are never auto-closed and no pay is deducted.</p>
          <div className="role-inline">
            <label>Issue <select value={missingIssue} onChange={(e) => { setMissingIssue(e.target.value); setPage(1); }}>
              <option value="">All issues</option>
              <option value="missing_clock_in">Missing clock-in</option>
              <option value="missing_clock_out">Missing clock-out</option>
              <option value="missing_tcr">Missing TCR</option>
            </select></label>
            <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/missing-report?from=${from}&to=${to}${missingIssue ? `&issue=${missingIssue}` : ''}&format=csv`, `missing-login-logout-${from}-to-${to}.csv`)}>Export CSV</button>
            <button type="button" className="secondary-button" onClick={() => void downloadCsv(`/api/v1/attendance/missing-report?from=${from}&to=${to}${missingIssue ? `&issue=${missingIssue}` : ''}&format=xlsx`, `missing-login-logout-${from}-to-${to}.xlsx`)}>Export XLSX</button>
          </div>
          {missingQuery.isError && <p className="status error">Failed to load missing login/logout report. <button type="button" className="secondary-button" onClick={() => void missingQuery.refetch()}>Retry</button></p>}
          {missingQuery.isPending && <p className="status">Loading missing login/logout report...</p>}
          {missingQuery.data && (
            <>
              {missingQuery.data.summary && (
                <div className="admin-attendance-summary">
                  {Object.entries(missingQuery.data.summary).map(([k, v]) => (
                    <span key={k} className="pill">{formatFieldLabel(k)}: <strong>{v}</strong></span>
                  ))}
                </div>
              )}
              <div className="admin-attendance-table-wrap">
                <table className="admin-attendance-table">
                  <thead><tr><th>Date</th><th>Employee</th><th>Dept</th><th>Issues</th><th>In (IST)</th><th>Out (IST)</th><th>Open exceptions</th></tr></thead>
                  <tbody>
                    {missingQuery.data.data.length === 0 ? (
                      <tr><td colSpan={7}>No missing login/logout or TCR days in this range.</td></tr>
                    ) : missingQuery.data.data.map((r) => (
                      <tr key={`${r.employee_id}-${r.work_date}`}>
                        <td>{formatDateOnly(r.work_date)}</td>
                        <td>{r.full_name} ({r.employee_number})</td>
                        <td>{r.department_name ?? '-'}</td>
                        <td>{r.issues.map((issue) => formatEnumText(issue)).join(', ')}</td>
                        <td>{r.check_in_ist ?? '-'}</td>
                        <td>{r.check_out_ist ?? '-'}</td>
                        <td>{r.open_exceptions.length === 0 ? '-' : r.open_exceptions.map((item) => formatEnumText(item)).join(', ')}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {missingQuery.data.meta && (
                <div className="admin-attendance-pagination">
                  <button type="button" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>Previous</button>
                  <span>Page {missingQuery.data.meta.current_page} of {missingQuery.data.meta.last_page} ({missingQuery.data.meta.total} rows)</span>
                  <button type="button" disabled={page >= missingQuery.data.meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</button>
                </div>
              )}
            </>
          )}
        </div>
      )}

      {tab === 'overrides' && (
        <div>
          {overridesQuery.isError && <p className="status error">Failed to load override history.</p>}
          {overridesQuery.data && (
            <div className="admin-attendance-table-wrap">
              <table className="admin-attendance-table">
                <thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Entity</th><th>Details</th></tr></thead>
                <tbody>
                  {overridesQuery.data.data.length === 0 ? (
                    <tr><td colSpan={5}>No override records found.</td></tr>
                  ) : overridesQuery.data.data.map((o) => (
                    <tr key={String(o.id)}>
                      <td>{o.created_at ? formatTimestamp(String(o.created_at)) : '-'}</td>
                      <td>{String(o.actor_name ?? o.actor_user_id ?? '-')}</td>
                      <td>{formatEnumText(String(o.action))}</td>
                      <td>{formatEnumText(String(o.entity_type))}</td>
                      <td>{o.after_state && typeof o.after_state === 'object' ? (cleanRecordFields(o.after_state as Record<string, unknown>).map(([label, value]) => `${label}: ${value}`).join(' · ') || '—') : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {tab === 'profile' && (
        <div>
          <div className="admin-attendance-profile-filters">
            <label>Employee ID <input type="number" min={1} value={selectedEmployeeId || ''} onChange={(e) => setSelectedEmployeeId(Number(e.target.value))} /></label>
            <label>Month <input type="number" min={1} max={12} value={profileMonth} onChange={(e) => setProfileMonth(Number(e.target.value))} /></label>
            <label>Year <input type="number" min={2020} max={2100} value={profileYear} onChange={(e) => setProfileYear(Number(e.target.value))} /></label>
          </div>
          {selectedEmployeeId <= 0 && <p className="dashboard-empty">Select an employee from Org Attendance or enter an Employee ID.</p>}
          {selectedEmployeeId > 0 && profileQuery.isPending && !profileQuery.data && <p className="status">Loading employee profile...</p>}
          {selectedEmployeeId > 0 && profileQuery.isError && <p role="alert" className="status error">Failed to load employee profile. <button type="button" className="secondary-button" onClick={() => void profileQuery.refetch()}>Retry</button></p>}
          {selectedEmployeeId > 0 && profileQuery.data && (
            <div>
              <h3>{profileQuery.data.data.employee.full_name} ({profileQuery.data.data.employee.employee_number})</h3>
              <div className="admin-attendance-summary">
                {Object.entries(profileQuery.data.data.totals).map(([k, v]) => (
                  <span key={k} className="pill">{formatFieldLabel(k)}: <strong>{v}</strong></span>
                ))}
              </div>
              <h4>Monthly Calendar ({profileQuery.data.data.calendar.length} days)</h4>
              <h4>Event Timeline ({profileQuery.data.data.timeline.length} events)</h4>
              <ul className="data-card-list">
                {profileQuery.data.data.timeline.slice(0, 20).map((ev, idx) => (
                  <li className="data-card-item" key={idx}><strong>{ev.at_ist}</strong> — {ev.detail}</li>
                ))}
              </ul>
            </div>
          )}
        </div>
      )}
    </section>
  );
}
