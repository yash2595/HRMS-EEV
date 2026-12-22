import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ActivityTimelinePanel } from './ActivityTimeline';
import { AnimatedCounter } from './AnimatedCounter';
import { ApiError, api, apiBlob } from './api';
import { WorkflowEfficiencyPanel } from './WorkflowEfficiencyPanel';
import { WeeklyHoursBars } from './charts';
import { formatMinutesCompact, formatSecondsClock } from './format';
import { navItemForPath } from './navigation';
import type { Role } from './workspace';

/**
 * Monthly performance analytics (audit #13c). Consumes
 * GET /api/v1/analytics/monthly?month=YYYY-MM[&employee_id=N|&team_id=N|&department_id=N]
 * as implemented by MonthlyAnalyticsService: days carry
 * gross/active/idle/productive/verified/break/unknown/lock seconds plus
 * productivity_percent; weekly score is `weekly.score`; the previous-month
 * delta is `previous_month.delta_percent.productive_seconds`; team /
 * department rows arrive as `employees.rows` when the scope is team or
 * department. Contract aliases (score_pct, delta_pct, team.rows) are still
 * accepted as fallbacks, and every block is optional — a partial backend
 * degrades to the sections it provides instead of failing the page.
 */

export function currentMonthIst(now = new Date()): string {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit' }).formatToParts(now);
  const year = parts.find((part) => part.type === 'year')?.value ?? String(now.getFullYear());
  const month = parts.find((part) => part.type === 'month')?.value ?? '01';
  return `${year}-${month}`;
}

export function isMonthParam(value: string): boolean {
  return /^\d{4}-(0[1-9]|1[0-2])$/.test(value);
}

export function monthlyAnalyticsUrl(month: string, employeeId?: number | null): string {
  const params = new URLSearchParams({ month });
  if (typeof employeeId === 'number' && Number.isInteger(employeeId) && employeeId > 0) {
    params.set('employee_id', String(employeeId));
  }
  return `/api/v1/analytics/monthly?${params.toString()}`;
}

export type MonthlyExportFormat = 'xlsx' | 'pdf' | 'csv';

export function monthlyExportUrl(month: string, employeeId: number, format: MonthlyExportFormat): string {
  const from = `${month}-01`;
  const lastDay = new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 0)).getUTCDate();
  const to = `${month}-${String(lastDay).padStart(2, '0')}`;
  const base = `/api/v1/attendance/employees/${employeeId}/activity-export?from=${from}&to=${to}`;
  return format === 'csv' ? base : `${base}&format=${format}`;
}

/** Clean user-facing export failure text — never the raw server body. */
export function monthlyExportErrorMessage(format: MonthlyExportFormat): string {
  return `The ${format.toUpperCase()} export could not be downloaded. Please try again; if it keeps failing, contact HR/Admin.`;
}

export function monthLabel(month: string): string {
  if (!isMonthParam(month)) return month;
  const date = new Date(`${month}-01T12:00:00Z`);
  if (!Number.isFinite(date.getTime())) return month;
  return new Intl.DateTimeFormat('en-US', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(date);
}

export function formatDeltaPct(delta: number | null | undefined): string {
  if (typeof delta !== 'number' || !Number.isFinite(delta)) return '—';
  const sign = delta > 0 ? '+' : delta < 0 ? '−' : '';
  return `${sign}${Math.abs(delta).toFixed(1)}%`;
}

function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

function asNumber(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value;
  if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value);
  return null;
}

function asString(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value : null;
}

export type MonthlySecondsBlock = {
  gross_seconds: number | null;
  active_seconds: number | null;
  idle_seconds: number | null;
  productive_seconds: number | null;
  verified_productive_seconds: number | null;
  break_seconds: number | null;
  unknown_seconds: number | null;
  lock_seconds: number | null;
  worked_days: number | null;
  productivity_percent: number | null;
};

export type MonthlyDay = MonthlySecondsBlock & { date: string; worked: boolean };

export type MonthlyTeamRow = {
  employee_id: number | null;
  employee_number: string;
  name: string;
  department_id: number | null;
  active_seconds: number | null;
  idle_seconds: number | null;
  productive_seconds: number | null;
  verified_productive_seconds: number | null;
  break_seconds: number | null;
  unknown_seconds: number | null;
  worked_days: number | null;
  productivity_percent: number | null;
  rank: number | null;
};

export type MonthlyAnalyticsData = {
  month: string;
  scopeType: string | null;
  scopeEmployeeCount: number | null;
  days: MonthlyDay[];
  totals: MonthlySecondsBlock | null;
  averagesPerWorkedDay: MonthlySecondsBlock | null;
  averagesPerCalendarDay: MonthlySecondsBlock | null;
  previousMonth: string | null;
  previousMonthTotals: MonthlySecondsBlock | null;
  previousMonthDeltaProductivePct: number | null;
  previousMonthDeltaPoints: number | null;
  weeklyScore: number | null;
  weeklyWeekStart: string | null;
  weeklyWeekEnd: string | null;
  weeklyProductiveSeconds: number | null;
  weeklyIdleSeconds: number | null;
  weeklyActiveSeconds: number | null;
  weeklyWorkedDays: number | null;
  teamRows: MonthlyTeamRow[];
  teamAverageProductivity: number | null;
  departmentAverageProductivity: number | null;
  employeesNote: string | null;
  basis: string | null;
  notes: string[];
};

function secondsBlock(value: unknown): MonthlySecondsBlock | null {
  const record = asRecord(value);
  if (Object.keys(record).length === 0) return null;
  return {
    gross_seconds: asNumber(record.gross_seconds),
    active_seconds: asNumber(record.active_seconds),
    idle_seconds: asNumber(record.idle_seconds),
    productive_seconds: asNumber(record.productive_seconds),
    verified_productive_seconds: asNumber(record.verified_productive_seconds ?? record.verified_productive),
    break_seconds: asNumber(record.break_seconds),
    unknown_seconds: asNumber(record.unknown_seconds ?? record.unknown_or_unverified_seconds),
    lock_seconds: asNumber(record.lock_seconds ?? record.system_lock_seconds),
    worked_days: asNumber(record.worked_days),
    productivity_percent: asNumber(record.productivity_percent ?? record.productivity_pct),
  };
}

function teamRows(value: unknown): MonthlyTeamRow[] {
  if (!Array.isArray(value)) return [];
  return value.map((row) => {
    const record = asRecord(row);
    return {
      employee_id: asNumber(record.employee_id),
      employee_number: asString(record.employee_number) ?? '',
      name: asString(record.full_name ?? record.name ?? record.employee_name) ?? `Employee #${record.employee_id ?? '—'}`,
      department_id: asNumber(record.department_id),
      active_seconds: asNumber(record.active_seconds),
      idle_seconds: asNumber(record.idle_seconds),
      productive_seconds: asNumber(record.productive_seconds),
      verified_productive_seconds: asNumber(record.verified_productive_seconds),
      break_seconds: asNumber(record.break_seconds),
      unknown_seconds: asNumber(record.unknown_seconds),
      worked_days: asNumber(record.worked_days),
      productivity_percent: asNumber(record.productivity_percent ?? record.productivity_pct),
      rank: asNumber(record.rank),
    };
  });
}

export function monthlyAnalyticsFromResponse(payload: unknown): MonthlyAnalyticsData | null {
  const data = asRecord(asRecord(payload).data ?? payload);
  if (Object.keys(data).length === 0) return null;
  const daysRaw = Array.isArray(data.days) ? data.days : [];
  const days: MonthlyDay[] = daysRaw.map((entry) => {
    const record = asRecord(entry);
    const block = secondsBlock(record);
    return {
      date: String(record.date ?? record.work_date ?? ''),
      gross_seconds: block?.gross_seconds ?? null,
      active_seconds: block?.active_seconds ?? null,
      idle_seconds: block?.idle_seconds ?? null,
      productive_seconds: block?.productive_seconds ?? null,
      verified_productive_seconds: block?.verified_productive_seconds ?? null,
      break_seconds: block?.break_seconds ?? null,
      unknown_seconds: block?.unknown_seconds ?? null,
      lock_seconds: block?.lock_seconds ?? null,
      worked_days: block?.worked_days ?? null,
      productivity_percent: block?.productivity_percent ?? null,
      worked: record.worked === true,
    };
  }).filter((day) => day.date !== '');
  const previous = asRecord(data.previous_month);
  const previousDelta = asRecord(previous.delta_percent);
  const weekly = asRecord(data.weekly);
  const employees = asRecord(data.employees);
  const team = asRecord(data.team);
  const department = asRecord(data.department);
  const scope = asRecord(data.scope);
  const averages = asRecord(data.averages);
  const notesRaw = Array.isArray(data.notes) ? data.notes : [];
  return {
    month: String(data.month ?? ''),
    scopeType: asString(scope.type),
    scopeEmployeeCount: asNumber(scope.employee_count),
    days,
    totals: secondsBlock(data.totals),
    averagesPerWorkedDay: secondsBlock(averages.per_worked_day) ?? secondsBlock(averages),
    averagesPerCalendarDay: secondsBlock(averages.per_calendar_day),
    previousMonth: asString(previous.month),
    previousMonthTotals: secondsBlock(previous.totals),
    previousMonthDeltaProductivePct: asNumber(previousDelta.productive_seconds ?? previous.delta_pct),
    previousMonthDeltaPoints: asNumber(previousDelta.productivity_percent_points),
    weeklyScore: asNumber(weekly.score ?? weekly.score_pct),
    weeklyWeekStart: asString(weekly.week_start),
    weeklyWeekEnd: asString(weekly.week_end),
    weeklyProductiveSeconds: asNumber(weekly.productive_seconds),
    weeklyIdleSeconds: asNumber(weekly.idle_seconds),
    weeklyActiveSeconds: asNumber(weekly.active_seconds),
    weeklyWorkedDays: asNumber(weekly.worked_days),
    teamRows: teamRows(employees.rows ?? team.rows),
    teamAverageProductivity: asNumber(employees.team_average_productivity_percent ?? asRecord(team.averages).productivity_percent),
    departmentAverageProductivity: asNumber(employees.department_average_productivity_percent ?? asRecord(department.averages).productivity_percent),
    employeesNote: asString(employees.note),
    basis: asString(data.basis),
    notes: notesRaw.filter((note): note is string => typeof note === 'string'),
  };
}

function SecondsCards({ title, block, caption }: { title: string; block: MonthlySecondsBlock; caption?: string }) {
  const seconds = (value: number) => (
    <AnimatedCounter value={value} format={(n) => formatSecondsClock(Math.round(n))} />
  );
  const cards: { label: string; value: React.ReactNode; hint?: string }[] = [];
  if (block.productive_seconds !== null) cards.push({ label: 'Productive', value: seconds(block.productive_seconds), hint: `${formatMinutesCompact(Math.round(block.productive_seconds / 60))}` });
  if (block.verified_productive_seconds !== null) cards.push({ label: 'Verified productive', value: seconds(block.verified_productive_seconds) });
  if (block.active_seconds !== null) cards.push({ label: 'Active', value: seconds(block.active_seconds) });
  if (block.idle_seconds !== null) cards.push({ label: 'Idle', value: seconds(block.idle_seconds) });
  if (block.break_seconds !== null) cards.push({ label: 'Break', value: seconds(block.break_seconds) });
  if (block.unknown_seconds !== null) cards.push({ label: 'Unverified', value: seconds(block.unknown_seconds), hint: 'never hidden' });
  if (block.lock_seconds !== null && block.lock_seconds > 0) cards.push({ label: 'System lock', value: seconds(block.lock_seconds) });
  if (block.productivity_percent !== null) cards.push({ label: 'Productivity', value: <AnimatedCounter value={block.productivity_percent} format={(n) => `${Math.round(n)}%`} /> });
  if (block.worked_days !== null) cards.push({ label: 'Worked days', value: <AnimatedCounter value={block.worked_days} /> });
  if (cards.length === 0) return null;
  return <section className="c" aria-label={title}>
    <div className="hd"><h3>{title}</h3>{caption ? <small>{caption}</small> : null}</div>
    <div className="r seconds-grid">
      {cards.map((card) => <div key={card.label} className="gv gv--sm stat-card">
        <small>{card.label}</small>
        <b>{card.value}</b>
        {card.hint ? <small>{card.hint}</small> : null}
      </div>)}
    </div>
  </section>;
}

export function MonthlyAnalyticsPage({ role, userId }: { role: Role; userId: number }) {
  const [month, setMonth] = useState(() => currentMonthIst());
  const [employeeFilter, setEmployeeFilter] = useState<number | null>(null);
  const [exporting, setExporting] = useState<MonthlyExportFormat | null>(null);
  const [exportError, setExportError] = useState('');
  const [failedExport, setFailedExport] = useState<MonthlyExportFormat | null>(null);
  const canViewTeam = role === 'Manager' || role === 'Team Leader' || role === 'Admin' || role === 'HR';

  const query = useQuery({
    queryKey: ['monthly-analytics', month, employeeFilter ?? userId],
    queryFn: () => api<{ data?: unknown }>(monthlyAnalyticsUrl(month, employeeFilter ?? userId)),
    staleTime: 60_000,
    refetchInterval: 120_000,
    refetchIntervalInBackground: false,
    retry: false,
  });
  const analytics = useMemo(() => monthlyAnalyticsFromResponse(query.data), [query.data]);
  const isNotAvailable = query.isError && query.error instanceof ApiError && (query.error.status === 404 || query.error.status === 501);

  const bars = useMemo(() => (analytics?.days ?? []).map((day) => {
    const date = new Date(`${day.date}T12:00:00Z`);
    const label = Number.isFinite(date.getTime()) ? String(date.getUTCDate()) : day.date;
    const productive = day.productive_seconds ?? 0;
    return {
      label,
      hours: Math.round((productive / 3600) * 100) / 100,
      caption: productive > 0 ? formatMinutesCompact(Math.round(productive / 60)) : '0h 00m',
      active: false,
    };
  }), [analytics?.days]);

  const teamRows = analytics?.teamRows ?? [];
  const workedDays = (analytics?.days ?? []).filter((day) => day.worked);
  const selectedEmployeeName = employeeFilter !== null
    ? teamRows.find((row) => row.employee_id === employeeFilter)?.name ?? `Employee #${employeeFilter}`
    : null;
  const teamTitle = analytics?.scopeType === 'department' ? 'Department comparison' : 'Team comparison';

  // Export via fetch/blob, never a plain link: a failed export used to
  // navigate the browser to the API URL and print the raw JSON error
  // on screen. Here any failure stays on this page as a clean message.
  const downloadExport = async (format: MonthlyExportFormat) => {
    if (exporting) return;
    setExporting(format);
    setExportError('');
    setFailedExport(null);
    try {
      const blob = await apiBlob(monthlyExportUrl(month, employeeFilter ?? userId, format));
      // A JSON body here is an error payload, not a file — do not save
      // or display it.
      if (blob.type.includes('application/json')) throw new Error('Export returned an error payload.');
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `activity-export-${month}.${format}`;
      document.body.append(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch {
      setFailedExport(format);
      setExportError(monthlyExportErrorMessage(format));
    } finally {
      setExporting(null);
    }
  };

  return <div className="resource-page role-workspace-page">
    <div className="hero compact"><div><div className="hero-kicker">Reporting · Monthly summary</div><h1>Monthly Summary</h1>{navItemForPath(role, '/monthly-analytics')?.description && <p>{navItemForPath(role, '/monthly-analytics')?.description}</p>}</div></div>

    <section className="c" aria-label="Month selector">
      <form className="role-inline" onSubmit={(event) => event.preventDefault()}>
        <label>Month
          <input type="month" value={month} max={currentMonthIst()} onChange={(event) => {
            const value = event.target.value;
            if (isMonthParam(value)) setMonth(value);
          }} />
        </label>
        {canViewTeam && teamRows.length > 0 && <label>View employee
          <select value={employeeFilter ?? ''} onChange={(event) => setEmployeeFilter(event.target.value === '' ? null : Number(event.target.value))}>
            <option value="">My month</option>
            {teamRows.map((row) => <option key={String(row.employee_id ?? row.name)} value={String(row.employee_id ?? '')}>{row.name}</option>)}
          </select>
        </label>}
        <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Refresh</button>
        <span className="role-inline">
          {(['xlsx', 'pdf', 'csv'] as MonthlyExportFormat[]).map((format) => (
            <button key={format} type="button" className="secondary-button" disabled={exporting !== null}
              onClick={() => void downloadExport(format)}>
              {exporting === format ? `Exporting ${format.toUpperCase()}…` : `Export ${format.toUpperCase()}`}
            </button>
          ))}
        </span>
      </form>
      {exportError && <div role="alert" className="status error status-action-row">
        <span>{exportError}</span>
        {failedExport && <button type="button" className="secondary-button" disabled={exporting !== null}
          onClick={() => void downloadExport(failedExport)}>Retry export</button>}
      </div>}
      <p className="form-note">
        {selectedEmployeeName ? `Showing ${selectedEmployeeName} · ${monthLabel(month)}` : `Showing ${monthLabel(month)}`}
        {analytics?.month && analytics.month !== month ? ` · server returned ${analytics.month}` : ''}
        {analytics?.scopeType ? ` · Scope: ${analytics.scopeType}${analytics.scopeEmployeeCount !== null ? ` (${analytics.scopeEmployeeCount} ${analytics.scopeEmployeeCount === 1 ? 'employee' : 'employees'})` : ''}` : ''}
      </p>
    </section>

    {query.isPending && <p role="status" className="dashboard-empty">Loading monthly analytics…</p>}
    {query.isError && <div role="alert" className="status error status-action-row">
      <span>{isNotAvailable
        ? 'Monthly analytics is not available on this server yet — the monthly endpoint is still being rolled out. Daily activity on the dashboard is unaffected.'
        : 'Monthly analytics could not be loaded. Try again.'}</span>
      <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry</button>
    </div>}
    {!query.isPending && !query.isError && !analytics && <p className="dashboard-empty">No monthly analytics data was returned for this month.</p>}
    {!query.isPending && !query.isError && analytics && analytics.days.length === 0 && !analytics.totals && (
      <p className="dashboard-empty">No activity was recorded in {monthLabel(month)}. Days with clock-ins will appear here.</p>
    )}

    {analytics && <>
      {analytics.totals && <SecondsCards title="Monthly totals" block={analytics.totals} caption={monthLabel(month)} />}
      {analytics.averagesPerWorkedDay && <SecondsCards title="Daily averages — per worked day" block={analytics.averagesPerWorkedDay} />}
      {analytics.averagesPerCalendarDay && <SecondsCards title="Daily averages — per calendar day" block={analytics.averagesPerCalendarDay} />}
      {(analytics.previousMonthDeltaProductivePct !== null || analytics.previousMonthDeltaPoints !== null) && <section className="c" aria-label="Previous month comparison">
        <div className="hd"><h3>Previous month{analytics.previousMonth ? ` (${monthLabel(analytics.previousMonth)})` : ''}</h3></div>
        <p className="form-note">
          Productive time vs last month: <b>{formatDeltaPct(analytics.previousMonthDeltaProductivePct)}</b>
          {analytics.previousMonthDeltaPoints !== null ? <> · productivity {analytics.previousMonthDeltaPoints > 0 ? '+' : ''}{analytics.previousMonthDeltaPoints} pts</> : null}
          {analytics.previousMonthTotals?.productive_seconds !== null && analytics.previousMonthTotals?.productive_seconds !== undefined
            ? <> (last month productive: {formatSecondsClock(analytics.previousMonthTotals.productive_seconds)})</> : null}
        </p>
      </section>}
      {analytics.weeklyScore !== null && <section className="c" aria-label="Weekly productivity score">
        <div className="hd"><h3>Weekly productivity score</h3>{analytics.weeklyWeekStart && analytics.weeklyWeekEnd ? <small>{analytics.weeklyWeekStart} – {analytics.weeklyWeekEnd}</small> : null}</div>
        <div className="r seconds-grid"><div className="gv gv--sm"><b>{analytics.weeklyScore}%</b></div></div>
        <p className="status">
          {analytics.weeklyProductiveSeconds !== null ? <>Productive {formatSecondsClock(analytics.weeklyProductiveSeconds)}</> : null}
          {analytics.weeklyIdleSeconds !== null ? <> · Idle {formatSecondsClock(analytics.weeklyIdleSeconds)}</> : null}
          {analytics.weeklyActiveSeconds !== null ? <> · Active {formatSecondsClock(analytics.weeklyActiveSeconds)}</> : null}
          {analytics.weeklyWorkedDays !== null ? <> · {analytics.weeklyWorkedDays} worked days</> : null}
        </p>
      </section>}

      {bars.length > 0 && <section className="c" aria-label="Productive hours per day">
        <div className="hd"><h3>Productive hours per day</h3><small>{monthLabel(month)}</small></div>
        <WeeklyHoursBars days={bars} />
      </section>}

      {workedDays.length > 0 && <section className="c" aria-label="Daily breakdown">
        <div className="hd"><h3>Daily breakdown</h3><small>{workedDays.length} worked days</small></div>
        <div className="employee-table-wrap"><table>
          <thead><tr><th>Date</th><th>Active</th><th>Idle</th><th>Productive</th><th>Verified</th><th>Break</th><th>Unverified</th><th>Lock</th><th>Productivity</th></tr></thead>
          <tbody>{workedDays.map((day) => <tr key={day.date}>
            <td>{day.date}</td>
            <td>{day.active_seconds !== null ? formatSecondsClock(day.active_seconds) : '—'}</td>
            <td>{day.idle_seconds !== null ? formatSecondsClock(day.idle_seconds) : '—'}</td>
            <td>{day.productive_seconds !== null ? formatSecondsClock(day.productive_seconds) : '—'}</td>
            <td>{day.verified_productive_seconds !== null ? formatSecondsClock(day.verified_productive_seconds) : '—'}</td>
            <td>{day.break_seconds !== null ? formatSecondsClock(day.break_seconds) : '—'}</td>
            <td>{day.unknown_seconds !== null ? formatSecondsClock(day.unknown_seconds) : '—'}</td>
            <td>{day.lock_seconds !== null ? formatSecondsClock(day.lock_seconds) : '—'}</td>
            <td>{day.productivity_percent !== null ? `${day.productivity_percent}%` : '—'}</td>
          </tr>)}</tbody>
        </table></div>
      </section>}

      {teamRows.length > 0 && <section className="c" aria-label={teamTitle}>
        <div className="hd"><h3>{teamTitle}</h3><small>{teamRows.length} {teamRows.length === 1 ? 'member' : 'members'}</small></div>
        <div className="employee-table-wrap"><table>
          <thead><tr><th>#</th><th>Employee</th><th>Productive</th><th>Verified</th><th>Productivity</th><th>Worked days</th></tr></thead>
          <tbody>{teamRows.map((row) => <tr key={String(row.employee_id ?? row.name)}>
            <td>{row.rank ?? '—'}</td>
            <td>{row.name}{row.employee_number ? ` (${row.employee_number})` : ''}</td>
            <td>{row.productive_seconds !== null ? formatSecondsClock(row.productive_seconds) : '—'}</td>
            <td>{row.verified_productive_seconds !== null ? formatSecondsClock(row.verified_productive_seconds) : '—'}</td>
            <td>{row.productivity_percent !== null ? `${row.productivity_percent}%` : '—'}</td>
            <td>{row.worked_days !== null ? String(row.worked_days) : '—'}</td>
          </tr>)}</tbody>
        </table></div>
        <p className="status">
          {analytics.teamAverageProductivity !== null ? <>Team average productivity: <b>{analytics.teamAverageProductivity}%</b></> : null}
          {analytics.teamAverageProductivity !== null && analytics.departmentAverageProductivity !== null ? ' · ' : null}
          {analytics.departmentAverageProductivity !== null ? <>Department average productivity: <b>{analytics.departmentAverageProductivity}%</b></> : null}
        </p>
        {analytics.employeesNote ? <p className="status">{analytics.employeesNote}</p> : null}
      </section>}
    </>}
    <WorkflowEfficiencyPanel month={month} employeeId={employeeFilter} />
    <ActivityTimelinePanel
      employeeId={employeeFilter}
      title={selectedEmployeeName ? `Activity timeline — ${selectedEmployeeName}` : 'My activity timeline'}
    />
    {analytics?.notes.map((note) => <p key={note} className="status">{note}</p>)}
    <p className="status">Monthly analytics reads the same work-mode buckets as the daily dashboard — productive = login − idle − break, unverified time is shown, never hidden.{analytics?.basis ? ` Basis: ${analytics.basis}.` : ''}</p>
  </div>;
}
