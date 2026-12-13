import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { formatSecondsClock } from './format';
import { currentMonthIst, isMonthParam, monthLabel } from './MonthlyAnalyticsPage';

/**
 * Team-wise and department-wise productivity comparison (spec-gaps G1,
 * PDF §3 + §9). Consumes GET /api/v1/analytics/teams?month=YYYY-MM and
 * GET /api/v1/analytics/departments?month=YYYY-MM as implemented by
 * ProductivityComparisonService: per-team / per-department productivity %
 * aggregated from members' active/idle seconds (same formula as the daily
 * work-mode summary — active / (active+idle) — not a KPI), ranked, with
 * an organisation aggregate. Employees see an empty list with a note;
 * Managers / Team Leaders see only what their visibility allows.
 */

export function teamsComparisonUrl(month: string): string {
  return `/api/v1/analytics/teams?month=${encodeURIComponent(month)}`;
}

export function departmentsComparisonUrl(month: string): string {
  return `/api/v1/analytics/departments?month=${encodeURIComponent(month)}`;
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

export type ComparisonRow = {
  id: number | null;
  name: string;
  code: string | null;
  departmentName: string | null;
  memberCount: number | null;
  activeSeconds: number | null;
  idleSeconds: number | null;
  productiveSeconds: number | null;
  verifiedProductiveSeconds: number | null;
  breakSeconds: number | null;
  workedDays: number | null;
  productivityPercent: number | null;
  rank: number | null;
  skipped: string | null;
};

export type ComparisonData = {
  month: string;
  rows: ComparisonRow[];
  organizationProductivityPercent: number | null;
  organizationActiveSeconds: number | null;
  organizationIdleSeconds: number | null;
  note: string | null;
};

export function comparisonFromResponse(payload: unknown): ComparisonData | null {
  const data = asRecord(asRecord(payload).data ?? payload);
  if (Object.keys(data).length === 0) return null;
  const rowsRaw = Array.isArray(data.rows) ? data.rows : [];
  const rows: ComparisonRow[] = rowsRaw.map((entry) => {
    const record = asRecord(entry);
    return {
      id: asNumber(record.team_id ?? record.department_id),
      name: asString(record.team_name ?? record.department_name) ?? '—',
      code: asString(record.team_code ?? record.department_code),
      departmentName: asString(record.department_name),
      memberCount: asNumber(record.member_count ?? record.employee_count),
      activeSeconds: asNumber(record.active_seconds),
      idleSeconds: asNumber(record.idle_seconds),
      productiveSeconds: asNumber(record.productive_seconds),
      verifiedProductiveSeconds: asNumber(record.verified_productive_seconds),
      breakSeconds: asNumber(record.break_seconds),
      workedDays: asNumber(record.worked_days),
      productivityPercent: asNumber(record.productivity_percent ?? record.productivity_pct),
      rank: asNumber(record.rank),
      skipped: asString(record.skipped),
    };
  });
  return {
    month: String(data.month ?? ''),
    rows,
    organizationProductivityPercent: asNumber(data.organization_productivity_percent),
    organizationActiveSeconds: asNumber(data.organization_active_seconds),
    organizationIdleSeconds: asNumber(data.organization_idle_seconds),
    note: asString(data.note),
  };
}

function ComparisonTable({ title, caption, data, memberLabel }: { title: string; caption: string; data: ComparisonData | null | undefined; memberLabel: string }) {
  if (!data) return null;
  return <section className="c" aria-label={title}>
    <div className="hd"><h3>{title}</h3><small>{caption}</small></div>
    {data.organizationProductivityPercent !== null && <p>
      Organisation productivity: <b>{data.organizationProductivityPercent}%</b>
      {data.organizationActiveSeconds !== null ? <> · Active {formatSecondsClock(data.organizationActiveSeconds)}</> : null}
      {data.organizationIdleSeconds !== null ? <> · Idle {formatSecondsClock(data.organizationIdleSeconds)}</> : null}
    </p>}
    {data.rows.length === 0 && <p className="dashboard-empty">{data.note ?? 'No rows are visible for this account.'}</p>}
    {data.rows.length > 0 && <div className="employee-table-wrap"><table>
      <thead><tr><th>#</th><th>Name</th><th>{memberLabel}</th><th>Productive</th><th>Active</th><th>Idle</th><th>Worked days</th><th>Productivity</th></tr></thead>
      <tbody>{data.rows.map((row) => <tr key={String(row.id ?? row.name)}>
        <td>{row.rank ?? '—'}</td>
        <td>{row.name}{row.code ? ` (${row.code})` : ''}{row.departmentName && title.startsWith('Team') ? ` · ${row.departmentName}` : ''}</td>
        <td>{row.memberCount !== null ? String(row.memberCount) : '—'}</td>
        <td>{row.productiveSeconds !== null ? formatSecondsClock(row.productiveSeconds) : '—'}</td>
        <td>{row.activeSeconds !== null ? formatSecondsClock(row.activeSeconds) : '—'}</td>
        <td>{row.idleSeconds !== null ? formatSecondsClock(row.idleSeconds) : '—'}</td>
        <td>{row.workedDays !== null ? String(row.workedDays) : '—'}</td>
        <td>
          {row.productivityPercent !== null ? <><b>{row.productivityPercent}%</b>
            <span style={{ display: 'block', height: 6, background: 'var(--tk)', borderRadius: 3, marginTop: 4, overflow: 'hidden' }}>
              <span style={{ display: 'block', height: '100%', width: `${Math.max(0, Math.min(100, row.productivityPercent))}%`, background: 'var(--a)' }} />
            </span></> : '—'}
          {row.skipped ? <><br /><small>{row.skipped}</small></> : null}
        </td>
      </tr>)}</tbody>
    </table></div>}
    {data.note && data.rows.length > 0 ? <small>{data.note}</small> : null}
  </section>;
}

export function ProductivityComparisonPage() {
  const [month, setMonth] = useState(() => currentMonthIst());

  const teamsQuery = useQuery({
    queryKey: ['productivity-comparison-teams', month],
    queryFn: () => api<{ data?: unknown }>(teamsComparisonUrl(month)),
    staleTime: 60_000,
    refetchInterval: 120_000,
    refetchIntervalInBackground: false,
    retry: false,
  });
  const departmentsQuery = useQuery({
    queryKey: ['productivity-comparison-departments', month],
    queryFn: () => api<{ data?: unknown }>(departmentsComparisonUrl(month)),
    staleTime: 60_000,
    refetchInterval: 120_000,
    refetchIntervalInBackground: false,
    retry: false,
  });
  const teams = useMemo(() => comparisonFromResponse(teamsQuery.data), [teamsQuery.data]);
  const departments = useMemo(() => comparisonFromResponse(departmentsQuery.data), [departmentsQuery.data]);
  const isNotAvailable = (query: { isError: boolean; error: unknown }) => query.isError && query.error instanceof ApiError && (query.error.status === 404 || query.error.status === 501);
  const loading = teamsQuery.isPending || departmentsQuery.isPending;

  return <div className="resource-page role-workspace-page">
    <div className="hero compact"><div><div className="hero-kicker">Reporting · Productivity comparison</div><h1>Team &amp; Department Comparison</h1></div></div>

    <section className="c" aria-label="Month selector">
      <form className="role-form" style={{ display: 'flex', gap: 12, alignItems: 'flex-end', flexWrap: 'wrap' }} onSubmit={(event) => event.preventDefault()}>
        <label style={{ minWidth: 180 }}>Month
          <input type="month" value={month} max={currentMonthIst()} onChange={(event) => {
            const value = event.target.value;
            if (isMonthParam(value)) setMonth(value);
          }} />
        </label>
        <button type="button" className="secondary-button" onClick={() => { void teamsQuery.refetch(); void departmentsQuery.refetch(); }}>Refresh</button>
      </form>
      <small>Showing {monthLabel(month)} · Team-vs-team and department productivity use the same active / (active + idle) formula as the daily work-mode summary.</small>
    </section>

    {loading && <p role="status" className="status">Loading productivity comparison…</p>}
    {(teamsQuery.isError || departmentsQuery.isError) && <div role="alert" className="status error" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
      <span>{isNotAvailable(teamsQuery) || isNotAvailable(departmentsQuery)
        ? 'Productivity comparison is not available on this server yet — the comparison endpoints are still being rolled out.'
        : 'Productivity comparison could not be loaded. Try again.'}</span>
      <button type="button" className="secondary-button" onClick={() => { void teamsQuery.refetch(); void departmentsQuery.refetch(); }}>Retry</button>
    </div>}

    {!loading && !teamsQuery.isError && !departmentsQuery.isError && <>
      <ComparisonTable title="Team comparison" caption={`${monthLabel(month)} · ranked by productivity`} data={teams} memberLabel="Members" />
      <ComparisonTable title="Department comparison" caption={`${monthLabel(month)} · ranked by productivity`} data={departments} memberLabel="Employees" />
    </>}
    <p className="status">Comparison reads completed (clocked-out) sessions only; productive = login − idle − break. Managers and Team Leaders see only the teams they lead and the departments of employees they may view.</p>
  </div>;
}
