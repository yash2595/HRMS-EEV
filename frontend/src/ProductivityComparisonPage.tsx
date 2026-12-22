import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { formatSecondsClock } from './format';
import { currentMonthIst, isMonthParam, monthLabel } from './MonthlyAnalyticsPage';
import { navItemForPath } from './navigation';
import type { Role } from './workspace';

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

function ComparisonTable({ title, caption, data, memberLabel }: { title: string; caption: string; data: ComparisonData; memberLabel: string }) {
  return <section className="c" aria-label={title}>
    <div className="hd"><h3>{title}</h3><small>{caption}</small></div>
    {data.organizationProductivityPercent !== null && <p className="form-note">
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
            <div className="prod-bar-track" aria-hidden="true">
              <span className="prod-bar-fill" style={{ width: `${Math.max(0, Math.min(100, row.productivityPercent))}%` }} />
            </div></> : '—'}
          {row.skipped ? <><br /><small>{row.skipped}</small></> : null}
        </td>
      </tr>)}</tbody>
    </table></div>}
    {data.note && data.rows.length > 0 ? <p className="status">{data.note}</p> : null}
  </section>;
}

type ComparisonQueryState = {
  isPending: boolean;
  isError: boolean;
  error: unknown;
  refetch: () => unknown;
};

/**
 * One comparison half (teams or departments) with its own loading / error /
 * empty state, so a failure in one half never blanks or zeroes the other.
 */
function ComparisonSection({ title, caption, data, memberLabel, query }: {
  title: string;
  caption: string;
  data: ComparisonData | null;
  memberLabel: string;
  query: ComparisonQueryState;
}) {
  const notAvailable = query.isError && query.error instanceof ApiError
    && (query.error.status === 404 || query.error.status === 501);
  return <>
    {query.isPending && !data && <section className="c" aria-label={title}>
      <div className="hd"><h3>{title}</h3><small>{caption}</small></div>
      <p role="status" className="dashboard-empty">Loading {title.toLowerCase()}…</p>
    </section>}
    {query.isError && <div role="alert" className="status error status-action-row">
      <span>{notAvailable
        ? `${title} is not available on this server yet — this comparison endpoint is still being rolled out.`
        : `${title} could not be loaded.${data ? ' Showing the last loaded data.' : ''} Try again.`}</span>
      <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry {title.toLowerCase()}</button>
    </div>}
    {data && <ComparisonTable title={title} caption={caption} data={data} memberLabel={memberLabel} />}
    {!query.isPending && !query.isError && !data && <section className="c" aria-label={title}>
      <div className="hd"><h3>{title}</h3><small>{caption}</small></div>
      <p className="dashboard-empty">No {title.toLowerCase()} data was returned for this month.</p>
    </section>}
  </>;
}

export function ProductivityComparisonPage({ role = 'Manager' }: { role?: Role } = {}) {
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

  return <div className="resource-page role-workspace-page">
    <div className="hero compact"><div><div className="hero-kicker">Reporting · Compare team members</div><h1>Compare Team Members</h1>{navItemForPath(role, '/team-comparison')?.description && <p>{navItemForPath(role, '/team-comparison')?.description}</p>}</div></div>

    <section className="c" aria-label="Month selector">
      <form className="role-inline" onSubmit={(event) => event.preventDefault()}>
        <label>Month
          <input type="month" value={month} max={currentMonthIst()} onChange={(event) => {
            const value = event.target.value;
            if (isMonthParam(value)) setMonth(value);
          }} />
        </label>
        <button type="button" className="secondary-button" onClick={() => { void teamsQuery.refetch(); void departmentsQuery.refetch(); }}>Refresh</button>
      </form>
      <p className="form-note">Showing {monthLabel(month)} · Team-vs-team and department productivity use the same active / (active + idle) formula as the daily work-mode summary.</p>
    </section>

    <ComparisonSection title="Team comparison" caption={`${monthLabel(month)} · ranked by productivity`} data={teams} memberLabel="Members" query={teamsQuery} />
    <ComparisonSection title="Department comparison" caption={`${monthLabel(month)} · ranked by productivity`} data={departments} memberLabel="Employees" query={departmentsQuery} />
    <p className="status">Comparison reads completed (clocked-out) sessions only; productive = login − idle − break. Managers and Team Leaders see only the teams they lead and the departments of employees they may view.</p>
  </div>;
}
