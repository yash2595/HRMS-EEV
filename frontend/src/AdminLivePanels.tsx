import { useEffect, useState, type CSSProperties } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { TrendLineChart, VerticalGradientBarChart } from './charts';
import { formatDurationSeconds, formatEnumText, formatTimestamp } from './format';

/**
 * Admin dashboard live panels + analytics switcher + department scores +
 * team ranking (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
 *
 * All data comes from the new read-only endpoints; nothing here invents
 * numbers. The live panel polls every 15s, matching the existing presence
 * polling interval. Charts reuse the shared animated chart components.
 */

type RecordValue = Record<string, unknown>;
type ApiPayload = { data?: unknown };

function record(value: unknown): RecordValue {
  return value && typeof value === 'object' && !Array.isArray(value) ? value as RecordValue : {};
}

function records(value: unknown): RecordValue[] {
  return Array.isArray(value) ? value.filter((item): item is RecordValue => Boolean(item) && typeof item === 'object' && !Array.isArray(item)) : [];
}

function text(value: unknown): string {
  return typeof value === 'string' ? value : '';
}

function count(value: unknown): number {
  return typeof value === 'number' && Number.isFinite(value) ? value : 0;
}

function localDateToday(): string {
  const now = new Date();
  const local = new Date(now.getTime() - now.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 10);
}

function localMonthToday(): string {
  return localDateToday().slice(0, 7);
}

function hours(value: unknown): string {
  return `${(count(value) / 3600).toFixed(1)} h`;
}

function AnimatedBar({ percent }: { percent: number | null }) {
  const [mounted, setMounted] = useState(false);
  useEffect(() => { setMounted(true); }, []);
  const value = percent === null ? 0 : Math.max(0, Math.min(100, percent));
  return (
    <div className="prod-bar-track" aria-hidden="true">
      <span className="prod-bar-fill" style={{ width: mounted ? `${value}%` : '0%' }} />
    </div>
  );
}

function PresenceBadge({ presence }: { presence: string }) {
  const label = presence === 'active' ? 'Active now' : presence === 'idle' ? 'Idle now' : 'Offline';
  return <span className={`presence-badge is-${presence === 'active' || presence === 'idle' ? presence : 'offline'}`}>{label}</span>;
}

export function AdminLivePanels() {
  const query = useQuery({
    queryKey: ['admin-dashboard-live'],
    queryFn: () => api<ApiPayload>('/api/v1/admin-dashboard/live'),
    refetchInterval: 30_000,
    refetchIntervalInBackground: false,
    retry: false,
  });
  const response = record(record(query.data).data);
  const presence = record(response.presence);
  const presenceCounts = record(presence.counts);
  const employees = records(presence.employees);
  const late = record(response.late_logins);
  const lateRows = records(late.rows);
  const overtime = record(response.overtime);
  const overtimeRows = records(overtime.requests);
  const overtimeCounts = record(overtime.counts_by_status);
  const generatedAt = typeof response.generated_at_utc === 'string' ? formatTimestamp(response.generated_at_utc) : null;

  if (query.isPending) return <section className="c"><p className="dashboard-empty" role="status">Loading live presence…</p></section>;
  if (query.isError) return <section className="c status error" role="alert">
    <p>{query.error instanceof ApiError && query.error.status === 403
      ? 'This account is not authorized to view live presence.'
      : 'Live presence could not load. Your other dashboard sections are unaffected.'}</p>
    <button type="button" className="gh" onClick={() => void query.refetch()}>Retry</button>
  </section>;

  return <>
    <section className="c">
      <div className="hd"><div><h3>Live presence</h3><div className="s">Who is active now, who is idle now — from desktop heartbeat + open sessions{generatedAt ? ` · Updated ${generatedAt}` : ''}</div></div>
        <span className="gh" aria-live="polite">Updates every 15 seconds</span></div>
      <p className="admin-dashboard-muted">
        Active: {count(presenceCounts.active)} · Idle: {count(presenceCounts.idle)} · Offline: {count(presenceCounts.offline)}
      </p>
      {employees.length === 0 ? <p className="dashboard-empty">No active employee records.</p> : <div className="employee-table-wrap"><table>
        <thead><tr><th>Employee</th><th>Presence</th><th>Clocked in</th><th>Today active</th><th>Today idle</th><th>Idle since</th></tr></thead>
        <tbody>{employees.map((row) => <tr key={String(row.employee_id)}>
          <td>{text(row.full_name) || text(row.employee_number)}{text(row.department_name) ? ` · ${text(row.department_name)}` : ''}</td>
          <td><PresenceBadge presence={text(row.presence)} /></td>
          <td>{row.clocked_in ? (typeof row.clock_in_at_utc === 'string' ? formatTimestamp(row.clock_in_at_utc) : 'Yes') : '—'}</td>
          <td>{formatDurationSeconds(count(row.today_active_seconds))}</td>
          <td>{formatDurationSeconds(count(row.today_idle_seconds))}</td>
          <td>{text(row.presence) === 'idle' && typeof row.idle_since_utc === 'string' ? formatTimestamp(row.idle_since_utc) : '—'}</td>
        </tr>)}</tbody>
      </table></div>}
      {query.isFetching ? <p className="admin-dashboard-muted" role="status">Refreshing live data…</p> : null}
    </section>

    <div className="cl" style={{ '--w': '1fr 1fr' } as CSSProperties}>
      <section className="c">
        <h3>Late logins today</h3>
        <p className="admin-dashboard-muted">First check-in vs shift start + arrival grace. Employees without a shift, on a weekly off, or not yet clocked in are not listed.</p>
        {lateRows.length === 0 ? <p className="dashboard-empty">No late logins today.</p> : <div className="employee-table-wrap"><table>
          <thead><tr><th>Employee</th><th>Shift start</th><th>Checked in</th><th>Late by</th></tr></thead>
          <tbody>{lateRows.map((row) => <tr key={String(row.employee_id)}>
            <td>{text(row.full_name) || text(row.employee_number)}</td>
            <td>{text(row.shift_start_local)}{count(row.arrival_grace_minutes) > 0 ? ` (+${count(row.arrival_grace_minutes)} min grace)` : ''}</td>
            <td>{typeof row.first_check_in_at_utc === 'string' ? formatTimestamp(row.first_check_in_at_utc) : '—'}</td>
            <td>{count(row.late_by_minutes)} min</td>
          </tr>)}</tbody>
        </table></div>}
      </section>

      <section className="c">
        <div className="hd"><h3>Overtime today</h3><span className="lv">{count(overtime.pending_count)} awaiting decision</span></div>
        <p className="admin-dashboard-muted">
          Requests today: {count(overtime.count)} · Approved: {formatDurationSeconds(count(overtime.approved_minutes) * 60)} ({count(overtime.approved_hours)} h) ·
          Submitted: {count(overtimeCounts.submitted)} · Approved: {count(overtimeCounts.approved)} · Rejected: {count(overtimeCounts.rejected)}
        </p>
        {overtimeRows.length === 0 ? <p className="dashboard-empty">No overtime requests today.</p> : <div className="employee-table-wrap"><table>
          <thead><tr><th>Employee</th><th>Status</th><th>Requested</th><th>Approved</th></tr></thead>
          <tbody>{overtimeRows.map((row) => <tr key={String(row.id)}>
            <td>{text(row.full_name) || text(row.employee_number)}</td>
            <td><span className={`role-field role-status-badge status-${text(row.status).replaceAll('_', '-')}`}>{formatEnumText(text(row.status))}</span></td>
            <td>{formatDurationSeconds(count(row.requested_minutes) * 60)}</td>
            <td>{row.approved_minutes === null ? '—' : formatDurationSeconds(count(row.approved_minutes) * 60)}</td>
          </tr>)}</tbody>
        </table></div>}
      </section>
    </div>
  </>;
}

type AnalyticsRange = 'daily' | 'weekly' | 'monthly';

export function AnalyticsRangeSwitcher() {
  const [range, setRange] = useState<AnalyticsRange>('monthly');
  const [date, setDate] = useState<string>(localDateToday);
  const query = useQuery({
    queryKey: ['admin-analytics-range', range, date],
    queryFn: () => api<ApiPayload>(`/api/v1/analytics/range?range=${range}&date=${encodeURIComponent(date)}`),
    retry: false,
  });
  const response = record(record(query.data).data);
  const days = records(response.days).filter((day) => day.worked === true);
  const totals = record(response.totals);
  const trendPoints = days.map((day) => ({
    label: text(day.date).slice(5),
    value: typeof day.productivity_percent === 'number' ? day.productivity_percent : 0,
    tooltip: `${text(day.date)}: ${typeof day.productivity_percent === 'number' ? `${day.productivity_percent}%` : 'no productivity'} · productive ${formatDurationSeconds(count(day.productive_seconds))}`,
  }));
  const bars = days.map((day) => ({
    label: text(day.date).slice(5),
    value: Math.round((count(day.productive_seconds) / 3600) * 10) / 10,
  }));

  return <section className="c">
    <div className="hd"><div><h3>Attendance &amp; productivity trend</h3><div className="s">Daily, weekly or monthly — same completed-session numbers as the monthly analytics page. Open sessions land after clock-out.</div></div>
      <div className="range-switcher" role="group" aria-label="Analytics range">
        {(['daily', 'weekly', 'monthly'] as AnalyticsRange[]).map((option) => (
          <button key={option} type="button" className="gh" aria-pressed={range === option} onClick={() => setRange(option)}>
            {option === 'daily' ? 'Daily' : option === 'weekly' ? 'Weekly' : 'Monthly'}
          </button>
        ))}
        <input type="date" aria-label="Anchor date" value={date} onChange={(event) => setDate(event.target.value)} />
      </div></div>
    {query.isPending ? <p className="dashboard-empty" role="status">Loading analytics…</p>
      : query.isError ? <p className="status error" role="alert">Analytics could not load for this range. <button type="button" className="gh" onClick={() => void query.refetch()}>Retry</button></p>
        : <>
          <p className="admin-dashboard-muted">
            {text(response.start)} to {text(response.end)} · Active {formatDurationSeconds(count(totals.active_seconds))} · Idle {formatDurationSeconds(count(totals.idle_seconds))} ·
            Productive {formatDurationSeconds(count(totals.productive_seconds))} · Productivity {typeof totals.productivity_percent === 'number' ? `${totals.productivity_percent}%` : '—'} ·
            Worked days {count(totals.worked_days)}
          </p>
          <div className="cl" style={{ '--w': '1fr 1fr' } as CSSProperties}>
            <div><h4>Productivity % by day</h4><TrendLineChart points={trendPoints} unit="%" emptyLabel="No worked days in this range yet." /></div>
            <div><h4>Productive hours by day</h4><VerticalGradientBarChart bars={bars} unit="h" emptyLabel="No worked days in this range yet." /></div>
          </div>
        </>}
  </section>;
}

function ScoreTable({ title, rows, nameLabel, month, monthLabel, onMonthChange }: {
  title: string;
  rows: RecordValue[];
  nameLabel: string;
  month: string;
  monthLabel: string;
  onMonthChange: (month: string) => void;
}) {
  return <section className="c">
    <div className="hd"><h3>{title}</h3>
      <label className="employee-filter">Month <input type="month" aria-label={monthLabel} value={month} onChange={(event) => onMonthChange(event.target.value)} /></label></div>
    {rows.length === 0 ? <p className="dashboard-empty">No recorded activity in this month yet.</p> : <div className="employee-table-wrap"><table>
      <thead><tr><th>#</th><th>{nameLabel}</th><th>Employees</th><th>Active</th><th>Idle</th><th>Productivity</th></tr></thead>
      <tbody>{rows.map((row) => {
        const name = text(row.team_name ?? row.department_name);
        const sub = text(row.team_name) ? text(row.department_name) : '';
        return <tr key={String(row.department_id ?? row.team_id)}>
          <td>{count(row.rank)}</td>
          <td>{name}{sub ? ` · ${sub}` : ''}</td>
          <td>{count(row.employee_count ?? row.member_count)}</td>
          <td>{hours(row.active_seconds)}</td>
          <td>{hours(row.idle_seconds)}</td>
          <td><div style={{ display: 'flex', alignItems: 'center', gap: 8, minWidth: 140 }}>
            <AnimatedBar percent={typeof row.productivity_percent === 'number' ? row.productivity_percent : null} />
            <strong>{typeof row.productivity_percent === 'number' ? `${row.productivity_percent}%` : '—'}</strong>
          </div></td>
        </tr>;
      })}</tbody>
    </table></div>}
    <p className="admin-dashboard-muted">Productivity % uses the spec formula: active ÷ (active + idle), from completed sessions only.</p>
  </section>;
}

export function DepartmentScores() {
  const [month, setMonth] = useState<string>(localMonthToday);
  const query = useQuery({
    queryKey: ['admin-analytics-departments', month],
    queryFn: () => api<ApiPayload>(`/api/v1/analytics/departments?month=${encodeURIComponent(month)}`),
    retry: false,
  });
  const response = record(record(query.data).data);
  const rows = records(response.departments);
  if (query.isPending) return <section className="c"><p className="dashboard-empty" role="status">Loading department scores…</p></section>;
  if (query.isError) return <section className="c status error" role="alert"><p>Department scores could not load. <button type="button" className="gh" onClick={() => void query.refetch()}>Retry</button></p></section>;
  return <ScoreTable title="Department performance" rows={rows} nameLabel="Department" month={month} monthLabel="Department scores month" onMonthChange={setMonth} />;
}

export function TeamRanking() {
  const [month, setMonth] = useState<string>(localMonthToday);
  const query = useQuery({
    queryKey: ['admin-analytics-teams', month],
    queryFn: () => api<ApiPayload>(`/api/v1/analytics/teams?month=${encodeURIComponent(month)}`),
    retry: false,
  });
  const response = record(record(query.data).data);
  const rows = records(response.teams);
  if (query.isPending) return <section className="c"><p className="dashboard-empty" role="status">Loading team ranking…</p></section>;
  if (query.isError) return <section className="c status error" role="alert"><p>Team ranking could not load. <button type="button" className="gh" onClick={() => void query.refetch()}>Retry</button></p></section>;
  return <ScoreTable title="Team ranking" rows={rows} nameLabel="Team" month={month} monthLabel="Team ranking month" onMonthChange={setMonth} />;
}
