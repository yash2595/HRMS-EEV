import { useState, type CSSProperties } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ApiError, api, apiBlob } from './api';
import { AdminLivePanels, AnalyticsRangeSwitcher, DepartmentScores, TeamRanking } from './AdminLivePanels';
import { DonutChart } from './charts';
import { formatEnumText, formatSecondsClock, formatTimestamp } from './format';

type RecordValue = Record<string, unknown>;
type ApiPayload = { data?: unknown };
type Filters = Record<string, string>;
type FinanceRow = RecordValue & {
  project: RecordValue;
  currency: string;
  earned_revenue: string;
  employee_cost: string;
  fixed_expenses: string;
  vendor_expenses: string;
  other_expenses: string;
  total_project_cost: string;
  profit: string;
};
const CHART_COLORS = ['#1f9d63', '#8b6fd1', '#2f80c4', '#d98a1f', '#d1578b', '#7d8f89'];

function record(value: unknown): RecordValue {
  return value && typeof value === 'object' && !Array.isArray(value) ? value as RecordValue : {};
}

function records(value: unknown): RecordValue[] {
  return Array.isArray(value) ? value.filter((item): item is RecordValue => Boolean(item) && typeof item === 'object' && !Array.isArray(item)) : [];
}

function section(value: unknown): RecordValue | null {
  const item = record(value);
  return item.availability === 'available' ? record(item.data) : null;
}

function count(value: unknown): number {
  return typeof value === 'number' && Number.isFinite(value) ? value : 0;
}

function countMap(value: unknown): RecordValue {
  return record(value);
}

function decimalMinorUnits(value: unknown): bigint | null {
  const text = String(value ?? '');
  const match = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(text);
  if (!match) return null;
  const minor = BigInt(match[2]) * 100n + BigInt((match[3] ?? '').padEnd(2, '0'));
  return match[1] === '-' ? -minor : minor;
}

function formatMoney(value: unknown, currency = 'INR'): string {
  const text = String(value ?? '');
  const match = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(text);
  if (!match) return `${currency === 'INR' ? '₹' : `${currency} `}—`;
  const digits = match[2].replace(/^0+(?=\d)/, '');
  const lastThree = digits.slice(-3);
  const prefix = digits.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
  const grouped = prefix ? `${prefix},${lastThree}` : lastThree;
  const symbol = currency === 'INR' ? '₹' : `${currency} `;
  return `${match[1] === '-' ? '-' : ''}${symbol}${grouped}.${(match[3] ?? '').padEnd(2, '0')}`;
}

function percentWidth(value: unknown): string {
  const match = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(String(value ?? ''));
  if (!match || match[1] === '-') return '0.00%';
  const basisPoints = BigInt(match[2]) * 100n + BigInt((match[3] ?? '').padEnd(2, '0'));
  const bounded = basisPoints > 10000n ? 10000n : basisPoints;
  const whole = bounded / 100n;
  const fractional = String(bounded % 100n).padStart(2, '0');
  return `${whole}.${fractional}%`;
}

function percentBarWidth(minor: bigint, maximum: bigint): string {
  if (maximum <= 0n) return '0.00%';
  const basisPoints = (minor < 0n ? -minor : minor) * 10000n / maximum;
  const bounded = basisPoints > 10000n ? 10000n : basisPoints;
  return `${bounded / 100n}.${String(bounded % 100n).padStart(2, '0')}%`;
}

function StatusList({ title, values }: { title: string; values: RecordValue }) {
  const items = Object.entries(values);
  return <div>
    <h4>{title}</h4>
    {items.length === 0 ? <p className="dashboard-empty">No records in this period.</p> : <ul className="admin-dashboard-list">
      {items.map(([key, value]) => <li key={key}><span>{formatEnumText(key)}</span><strong>{count(value)}</strong></li>)}
    </ul>}
  </div>;
}

function DefinitionNeeded({ title, text }: { title: string; text: string }) {
  return <section className="c" aria-label={`${title} definition needed`}>
    <div className="hd"><h3>{title}</h3><span className="lv">Needs definition</span></div>
    <p className="admin-dashboard-muted">{text}</p>
  </section>;
}

function FinanceBars({ title, chart, currency }: { title: string; chart: unknown; currency: string }) {
  const chartData = record(chart);
  const items = records(chartData.data);
  const cents = items.map((item) => decimalMinorUnits(item.value));
  const maximum = cents.reduce<bigint>((max, item) => {
    if (item === null) return max;
    const absolute = item < 0n ? -item : item;
    return absolute > max ? absolute : max;
  }, 0n);

  if (chartData.availability === 'needs_management_definition') {
    return <DefinitionNeeded title={title} text={String(chartData.reason ?? 'Management has not approved the calculation basis yet.')} />;
  }
  return <section className="c">
    <h3>{title}</h3>
    {items.length === 0 ? <p className="dashboard-empty">No project values in this period.</p> : <ul className="admin-finance-bars">
      {items.map((item, index) => {
        const amount = cents[index];
        const negative = amount !== null && amount < 0n;
        return <li key={`${String(item.project_id ?? 'other')}:${String(item.label ?? index)}`} title={`${String(item.label ?? '')}: ${formatMoney(item.value, currency)}`}>
          <div className="admin-finance-bar-label"><span>{String(item.label ?? 'Project')}</span><strong>{formatMoney(item.value, currency)}</strong></div>
          <div className="admin-finance-bar-track" aria-hidden="true"><span className={negative ? 'is-negative' : ''} style={{ width: amount === null ? '0%' : percentBarWidth(amount, maximum) }} /></div>
        </li>;
      })}
    </ul>}
  </section>;
}

function UtilisationBars({ chart }: { chart: unknown }) {
  const chartSection = record(chart);
  if (chartSection.availability === 'needs_management_definition') {
    return <DefinitionNeeded title="Budget Utilisation" text={String(chartSection.reason ?? 'The chart is temporarily unavailable.')} />;
  }
  const items = records(chartSection.data);
  return <section className="c">
    <h3>Budget Utilisation</h3>
    {items.length === 0 ? <p className="dashboard-empty">No approved budgets are configured for the selected projects.</p> : <ul className="admin-finance-bars">
      {items.map((item, index) => <li key={`${String(item.project_id ?? index)}:${index}`} title={`${String(item.label ?? '')}: ${item.value ?? 'Not available'}%`}>
        <div className="admin-finance-bar-label"><span>{String(item.label ?? 'Project')}</span><strong>{item.value === null ? 'Budget not configured' : `${String(item.value)}%${item.over_budget ? ' · Over budget' : ''}`}</strong></div>
        <div className="admin-finance-bar-track" aria-hidden="true"><span className={item.over_budget ? 'is-negative' : ''} style={{ width: percentWidth(item.value) }} /></div>
      </li>)}
    </ul>}
  </section>;
}

function DataUnavailable({ name, message }: { name: string; message: string }) {
  return <section className="c" role="status"><h3>{name}</h3><p className="admin-dashboard-muted">{message || 'This section is not available in your current workspace.'}</p></section>;
}

function queryString(filters: Filters): string {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => { if (value.trim()) params.set(key, value.trim()); });
  return params.toString();
}

export function AdminOrganizationDashboard({ name }: { name: string }) {
  const [applied, setApplied] = useState<Filters>({});
  const [exportError, setExportError] = useState('');
  const [exporting, setExporting] = useState(false);
  const search = queryString(applied);
  const dashboard = useQuery({
    queryKey: ['admin-organization-dashboard', search],
    queryFn: () => api<ApiPayload>(`/api/v1/admin-dashboard${search ? `?${search}` : ''}`),
    staleTime: (query) => {
      const data = record(record(query.state.data).data);
      const interval = Number(data.refresh_interval_ms);
      return Number.isFinite(interval) && interval > 0 ? interval : 0;
    },
    refetchInterval: (query) => {
      const data = record(record(query.state.data).data);
      const interval = Number(data.refresh_interval_ms);
      return Number.isFinite(interval) && interval >= 1000 ? interval : false;
    },
    refetchIntervalInBackground: false,
  });

  const response = record(record(dashboard.data).data);
  const overview = record(response.overview);
  const projectsSection = record(response.projects);
  const projects = section(projectsSection);
  const financeSection = record(response.finance);
  const finance = section(financeSection);
  const filterOptions = section(response.filter_options);
  const headcount = section(overview.headcount);
  const notice = section(overview.notice_period);
  const offices = section(overview.offices);
  const attendance = section(overview.attendance);
  const tcr = section(overview.tcr);
  const leave = section(overview.leave);
  const performance = section(overview.performance);
  const approvals = section(overview.approvals);
  const pendingAppraisals = record(performance?.pending_appraisals);
  const projectRows = records(projects?.data);
  const managers = records(projects?.project_managers);
  const statusBuckets = record(projects?.status_buckets);
  const filterMeta = record(projects?.meta);
  const totalCount = count(filterMeta.total);
  const currentPage = count(filterMeta.current_page) || 1;
  const perPage = count(filterMeta.per_page) || 20;
  const exportSearch = search;
  const generatedAt = typeof response.generated_at_utc === 'string' ? formatTimestamp(response.generated_at_utc) : 'Waiting for data';

  function changePage(nextPage: number): void {
    setApplied((current) => ({ ...current, page: String(nextPage) }));
  }

  if (dashboard.isPending) return <p className="dashboard-empty" role="status">Loading Admin organization dashboard…</p>;
  if (dashboard.isError) return <div className="c status error" role="alert">
    <p>{dashboard.error instanceof ApiError && dashboard.error.status === 403
      ? 'This account is not authorized to view the Admin dashboard.'
      : 'The Admin dashboard could not load. Your other workspace pages are unaffected.'}</p>
    <button type="button" className="gh" onClick={() => void dashboard.refetch()}>Retry</button>
  </div>;

  const departmentRows = records(headcount?.department_headcount);
  const departmentTotal = count(headcount?.department_headcount_total);
  const activeDepartmentTotal = count(headcount?.active_department_headcount_total);
  const departmentProductivity = section(overview.department_productivity);
  const departmentProductivityRows = records(departmentProductivity?.departments);
  const leaveTypeRows = records(leave?.by_leave_type);
  const approvalRows = records(approvals?.by_category);
  const approvalTotal = count(approvals?.total);
  const tcrStatusCounts = countMap(tcr?.status_counts);
  const leaveStatusCounts = countMap(leave?.status_counts);
  const performanceStatusCounts = countMap(performance?.status_counts);
  const charts = record(finance?.charts);
  const totalFinance = record(finance?.totals);
  const currency = String(finance?.reporting_currency ?? 'INR');
  const financeTotalsAvailable = finance?.aggregation_status === 'available' && Object.keys(totalFinance).length > 0;
  const paginationTotalPages = Math.max(1, Math.ceil(totalCount / Math.max(1, perPage)));
  const financeTableRows = records(record(finance?.table).data) as FinanceRow[];
  const pageLimit = count(response.max_per_page) || 100;
  const configuredPageOptions = records(filterOptions?.page_size_options).map((item) => count(item.value)).filter((size) => size > 0 && size <= pageLimit);
  const pageOptions = configuredPageOptions.length > 0 ? configuredPageOptions : [pageLimit];
  if (pageOptions.length === 0) pageOptions.push(pageLimit);
  const chartData = (key: string): unknown => charts[key] ?? (charts.availability !== 'available' ? charts : undefined);

  return <div className="admin-dashboard">
    <div className="gr">
      <div><span className="lv">Admin Workspace</span><h1>Organization overview, <span style={{ color: 'var(--a)' }}>{name}</span></h1>
        <small>Live summaries from authorized employee, attendance, leave, approval, project and finance records.</small>
      </div>
      <div className="bt">
        <span className="gh" aria-live="polite">Updated {generatedAt}</span>
        <button type="button" className="gh" disabled={dashboard.isFetching} onClick={() => void dashboard.refetch()}>{dashboard.isFetching ? 'Refreshing…' : 'Refresh now'}</button>
      </div>
    </div>

    <div className="r r4">
      <MetricCard label="Total employee records" value={headcount ? String(count(headcount.total_employee_records)) : null} note="Includes every stored employee status; definition awaits management confirmation." />
      <MetricCard label="Active employees" value={headcount ? String(count(headcount.active_employees)) : null} note={`As of ${String(headcount?.as_of ?? 'selected end date')}`} />
      <MetricCard label="On probation" value={headcount ? String(count(headcount.probation_employees)) : null} note="Based on active status and effective probation end date." />
      <MetricCard label="Employees on notice" value={notice ? String(count(notice.employee_count)) : null} note={`As of ${String(notice?.as_of ?? 'selected end date')}`} />
      <MetricCard label="Active offices" value={offices ? String(count(offices.active_offices)) : null} note={`${count(offices?.total_offices)} non-deleted office records`} />
      <MetricCard label="Pending approvals" value={approvals ? String(approvalTotal) : null} note="Counts come from the shared, permission-scoped approval queues." />
      <MetricCard label="TCR reports" value={tcr ? String(count(tcr.report_count)) : null} note="Report counts are shown; compliance percent is withheld until the rule is approved." />
      <MetricCard label="Employees on approved leave" value={leave ? String(count(leave.employees_on_leave_as_of_end_date)) : null} note="As of selected end date; unpaid leave is reported separately." />
    </div>

    {/* Dec 2026 spec-gaps Group 4: live presence, late logins, overtime — 15s refresh. */}
    <AdminLivePanels />

    <section className="c" style={{ marginBottom: 14 }}>
      <div className="hd"><div><h3>Quick Actions</h3><div className="s">Jump directly to key organization workflows</div></div></div>
      <div className="r" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', margin: 0 }}>
        <Link className="qa" to="/employees"><span><b>Add Employee</b><small>Directory &amp; invites</small></span><i>›</i></Link>
        <Link className="qa" to="/organization"><span><b>Manage Teams</b><small>Departments &amp; roles</small></span><i>›</i></Link>
        <Link className="qa" to="/projects"><span><b>Assign Project</b><small>Projects &amp; tasks</small></span><i>›</i></Link>
        <Link className="qa" to="/attendance"><span><b>Attendance</b><small>Records &amp; biometric</small></span><i>›</i></Link>
        <Link className="qa" to="/approvals"><span><b>Approvals</b><small>Leave, WFH &amp; overtime</small></span><i>›</i></Link>
        <Link className="qa" to="/offices"><span><b>Offices</b><small>Locations &amp; geofence</small></span><i>›</i></Link>
      </div>
    </section>



    <div className="cl" style={{ '--w': '1fr 1fr' } as CSSProperties}>
      {!headcount ? <DataUnavailable name="Headcount" message={String(record(overview.headcount).message ?? '')} /> : <section className="c">
        <div className="hd"><h3>Department Headcount</h3><Link className="vd-link" to="/employees">Employee directory</Link></div>
        <p className="admin-dashboard-muted">All-status department sum: {departmentTotal} / {count(headcount.total_employee_records)} · Active department sum: {activeDepartmentTotal} / {count(headcount.active_employees)}</p>
        {headcount.department_headcount_reconciles === false || headcount.active_department_headcount_reconciles === false ? <p className="status error" role="alert">Department totals do not reconcile with the matching employee total.</p> : null}
        {departmentRows.length === 0 ? <p className="dashboard-empty">No department records match these filters.</p> : <DonutChart compact totalLabel={String(departmentTotal)} subtitle="Employee records" segments={departmentRows.map((item, index) => ({ label: String(item.department_name ?? 'Unassigned'), value: count(item.employee_count), color: CHART_COLORS[index % CHART_COLORS.length], displayValue: `${count(item.employee_count)} total · ${count(item.active_employee_count)} active` }))} />}
      </section>}

      {!attendance ? <DataUnavailable name="Attendance Summary" message={String(record(overview.attendance).message ?? '')} /> : <section className="c">
        <h3>Attendance Reconciliation</h3>
        <p className="admin-dashboard-muted">Saved reconciliation records only · {String(attendance.from ?? '')} to {String(attendance.to ?? '')}</p>
        <div className="admin-dashboard-two-col"><StatusList title="System status" values={countMap(attendance.system_status_counts)} /><StatusList title="HR final status" values={countMap(attendance.hr_final_status_counts)} /></div>
        <p className="admin-dashboard-muted">Recorded reconciliation day rows: {count(attendance.recorded_day_count)}</p>
      </section>}
    </div>

    {!departmentProductivity ? <DataUnavailable name="Department Productivity" message={String(record(overview.department_productivity).message ?? '')} /> : <section className="c">
      <div className="hd"><h3>Department Productivity</h3><Link className="vd-link" to="/team-comparison">Team &amp; department comparison</Link></div>
      <p className="admin-dashboard-muted">Performance scores use the same active / (active + idle) productivity formula as the daily work-mode summary — not a KPI. {String(departmentProductivity.from ?? '')} to {String(departmentProductivity.to ?? '')}
        {typeof departmentProductivity.organization_productivity_percent === 'number' ? <> · Organisation: <b>{departmentProductivity.organization_productivity_percent}%</b></> : null}
      </p>
      {departmentProductivity.note ? <p className="status">{String(departmentProductivity.note)}</p> : null}
      {departmentProductivityRows.length === 0 ? <p className="dashboard-empty">No department records match these filters.</p> : <div className="employee-table-wrap"><table>
        <thead><tr><th>#</th><th>Department</th><th>Employees</th><th>Worked hours</th><th>Idle hours</th><th>Productive</th><th>Productivity</th></tr></thead>
        <tbody>{departmentProductivityRows.map((item, index) => <tr key={`${String(item.department_id ?? item.department_name)}:${index}`}>
          <td>{item.rank === null || item.rank === undefined ? '—' : count(item.rank)}</td>
          <td>{String(item.department_name ?? 'Unassigned')}</td>
          <td>{count(item.employee_count)}</td>
          <td>{typeof item.worked_hours === 'number' ? `${item.worked_hours}h` : '—'}</td>
          <td>{typeof item.idle_hours === 'number' ? `${item.idle_hours}h` : '—'}</td>
          <td>{typeof item.productive_seconds === 'number' ? formatSecondsClock(item.productive_seconds) : '—'}</td>
          <td>{typeof item.productivity_percent === 'number' ? `${item.productivity_percent}%` : '—'}{item.skipped ? <><br /><small>{String(item.skipped)}</small></> : null}</td>
        </tr>)}</tbody>
      </table></div>}
    </section>}

    <div className="cl" style={{ '--w': '1fr 1fr 1fr' } as CSSProperties}>
      {!tcr ? <DataUnavailable name="TCR Summary" message={String(record(overview.tcr).message ?? '')} /> : <section className="c"><h3>TCR Summary</h3>
        <p className="admin-dashboard-muted">Reports by status, for the selected employee and work-date filters.</p><StatusList title="Report status" values={tcrStatusCounts} />
      </section>}
      {!leave ? <DataUnavailable name="Leave Summary" message={String(record(overview.leave).message ?? '')} /> : <section className="c"><h3>Leave Summary</h3>
        <p className="admin-dashboard-muted">Approved unpaid leave is included in the separate LOP count below.</p><StatusList title="Application status" values={leaveStatusCounts} />
        <p className="admin-dashboard-muted">Approved unpaid applications: {count(leave.approved_unpaid_application_count)} · approved LOP days: {String(leave.approved_unpaid_days ?? '0.000')} · pending unpaid applications: {count(leave.pending_unpaid_application_count)} · pending unpaid days: {String(leave.pending_unpaid_days ?? '0.000')}</p>
        {leaveTypeRows.length > 0 ? <div className="employee-table-wrap"><table><thead><tr><th>Leave type</th><th>Status</th><th>Requests</th><th>Paid days</th><th>Unpaid days</th></tr></thead><tbody>{leaveTypeRows.map((item, index) => <tr key={`${String(item.leave_type_id)}:${String(item.status)}:${index}`}><td>{String(item.name ?? item.code ?? '')}</td><td><span className={`role-field role-status-badge status-${String(item.status ?? '').replaceAll('_', '-')}`}>{formatEnumText(String(item.status ?? ''))}</span></td><td>{count(item.application_count)}</td><td>{String(item.paid_days ?? '0')}</td><td>{String(item.unpaid_days ?? '0')}</td></tr>)}</tbody></table></div> : null}
      </section>}
      {!performance ? <DataUnavailable name="Performance Overview" message={String(record(overview.performance).message ?? '')} /> : <section className="c"><h3>Performance Overview</h3>
        <StatusList title="Review status counts" values={performanceStatusCounts} />
        <h4>Pending appraisals · {count(pendingAppraisals.count)}</h4>
        {records(pendingAppraisals.rows).length === 0 ? <p className="dashboard-empty">No pending appraisals in this period.</p> : <ul className="admin-dashboard-list">{records(pendingAppraisals.rows).map((item, index) => <li key={`${String(item.employee_name)}:${String(item.created_at_utc)}:${index}`}><span>{String(item.employee_name)} · {String(item.cycle_name ?? item.cycle_code ?? 'Review')}</span><strong>{formatEnumText(String(item.status ?? ''))} · {count(item.age_days)} days</strong></li>)}</ul>}
      </section>}
    </div>

    {!approvals ? <DataUnavailable name="Pending Approvals" message={String(record(overview.approvals).message ?? '')} /> : <section className="c">
      <div className="hd"><h3>Pending Approvals by Type</h3><Link className="vd-link" to="/approvals">Open approval queue</Link></div>
      {approvalRows.length === 0 ? <p className="dashboard-empty">No pending approvals in the selected scope.</p> : <div className="r r4">{approvalRows.map((item) => <Link key={String(item.category)} className="ch admin-dashboard-approval" to={String(item.queue_path ?? '/approvals')}><small>{formatEnumText(String(item.category ?? ''))}</small><b>{count(item.count)}</b></Link>)}</div>}
      <p className="admin-dashboard-muted">Total: {approvalTotal}. The list is generated from existing authorized queues.</p>
    </section>}

    {/* Dec 2026 spec-gaps Group 4: daily/weekly/monthly analytics switcher + department scores + team ranking. */}
    <AnalyticsRangeSwitcher />
    <div className="cl" style={{ '--w': '1fr 1fr' } as CSSProperties}>
      <DepartmentScores />
      <TeamRanking />
    </div>

    {!projects ? <DataUnavailable name="Project Dashboard" message={String(projectsSection.message ?? '')} /> : <>
      <section className="c">
        <div className="hd"><h3>Organization Project Dashboard</h3><Link className="vd-link" to="/projects">Manage projects</Link></div>
        <p className="admin-dashboard-muted">Projects overlapping this date range: {count(projects.total_projects)} · Bucket total: {count(projects.bucket_total)} · Unique allocated employees during the range: {count(projects.employees_allocated_unique)}</p>
        {count(projects.bucket_total) !== count(projects.total_projects) ? <p className="status error" role="alert">Project status buckets do not reconcile with total projects.</p> : null}
        <div className="r r4" style={{ marginTop: 10, marginBottom: 12 }}>
          <div className="ch"><small>Active</small><b>{count(statusBuckets.active)}</b></div>
          <div className="ch"><small>Completed</small><b>{count(statusBuckets.completed)}</b></div>
          <div className="ch"><small>Delayed</small><b>{count(statusBuckets.delayed)}</b></div>
          <div className="ch"><small>On hold</small><b>{count(statusBuckets.on_hold)}</b></div>
          {Object.entries(countMap(statusBuckets.other)).map(([status, value]) => (
            <div className="ch" key={status}><small>{formatEnumText(status)}</small><b>{count(value)}</b></div>
          ))}
        </div>
        <h4>Project managers</h4>
        {managers.length === 0 ? <p className="dashboard-empty">No project managers assigned to matching projects.</p> : <ul className="admin-dashboard-list">{managers.map((item, index) => <li key={`${String(item.name)}:${index}`}><span>{String(item.name)}</span><strong>{count(item.project_count)} projects</strong></li>)}</ul>}
        {projectRows.length === 0 ? <p className="dashboard-empty">No projects match the current filters.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Project</th><th>Client/partner</th><th>Status</th><th>Progress</th><th>Allocated employees</th><th>Details</th></tr></thead><tbody>
          {projectRows.map((item) => <tr key={String(item.project_id)}><td>{String(item.project_code)} · {String(item.project_name)}</td><td>{String(item.client_or_partner ?? '—')}</td><td><span className={`role-field role-status-badge status-${String(item.status ?? '').replaceAll('_', '-')}`}>{formatEnumText(String(item.status ?? ''))}</span></td><td>{count(item.completion_percent)}%</td><td>{count(item.allocated_employee_count)}</td><td><Link className="vd-link" to={`/finance?project_id=${encodeURIComponent(String(item.project_id))}`}>Open project finance</Link></td></tr>)}
        </tbody></table></div>}
        <div className="bt admin-dashboard-pagination"><button type="button" className="gh" disabled={currentPage <= 1} onClick={() => changePage(currentPage - 1)}>Previous projects</button><span>Page {currentPage} · {totalCount} projects</span><button type="button" className="gh" disabled={currentPage >= paginationTotalPages} onClick={() => changePage(currentPage + 1)}>Next projects</button></div>
      </section>
    </>}

    {!finance ? <DataUnavailable name="Financial Dashboard" message={String(financeSection.message ?? 'Finance data is not authorized in this workspace.')} /> : <>
      <section className="c">
        <div className="hd"><h3>Financial Summary</h3>
          <button type="button" className="bk" disabled={exporting} onClick={() => {
            // apiBlob, not a plain anchor: a 401/403/500 must show an
            // in-app message, not land the user on a raw JSON error page.
            setExporting(true); setExportError('');
            void apiBlob(`/api/v1/admin-dashboard/export${exportSearch ? `?${exportSearch}` : ''}`).then((blob) => {
              const url = URL.createObjectURL(blob);
              const link = document.createElement('a');
              link.href = url; link.download = 'admin-dashboard-export.csv'; link.click();
              window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
            }).catch((failure) => {
              setExportError(failure instanceof ApiError ? failure.message : 'The export could not be downloaded. Try again.');
            }).finally(() => setExporting(false));
          }}>{exporting ? 'Exporting…' : 'Export filtered CSV'}</button>
        </div>
        {exportError ? <p className="status error" role="alert">{exportError}</p> : null}
        <p className="admin-dashboard-muted">Amounts below use the project currency. Company totals are shown only when every included project uses {currency}.</p>
        {financeTotalsAvailable ? <div className="r r4">{[
          ['Earned revenue', totalFinance.earned_revenue], ['Approved TCR project employee cost', totalFinance.employee_cost],
          ['Fixed expenses', totalFinance.fixed_expenses], ['Vendor expenses', totalFinance.vendor_expenses],
          ['Other expenses', totalFinance.other_expenses], ['Total project cost', totalFinance.total_project_cost],
          ['Profit / loss', totalFinance.profit], ['Outstanding invoices', totalFinance.outstanding_receivables],
        ].map(([label, value]) => <MetricCard key={String(label)} label={String(label)} value={formatMoney(value, currency)} note={String(label).includes('employee cost') ? 'This is the approved-TCR project cost from Section 9, not payroll salary.' : 'Selected projects and date range'} />)}</div>
          : <div role="status" className="status"><strong>Currency totals are not combined.</strong><p className="admin-dashboard-muted">{String(finance.aggregation_status ?? 'No totals are available.')} Each project remains in its recorded currency until an approved exchange-rate policy is provided.</p>
            {Object.entries(record(finance.totals_by_currency)).map(([code, values]) => <p className="admin-dashboard-muted" key={code}>{code}: {formatMoney(record(values).total_project_cost, code)} total project cost · {formatMoney(record(values).profit, code)} profit/loss</p>)}</div>}
      </section>

      <div className="cl" style={{ '--w': '1fr 1fr 1fr' } as CSSProperties}>
        <FinanceBars title="Project-wise Revenue (Earned)" chart={chartData('project_revenue')} currency={currency} />
        <FinanceBars title="Project-wise Expenses (Total Cost)" chart={chartData('project_expenses')} currency={currency} />
        <FinanceBars title="Project Profitability" chart={chartData('project_profitability')} currency={currency} />
        <FinanceBars title="Vendor Payments" chart={chartData('vendor_payments')} currency={currency} />
        <FinanceBars title="Outstanding Invoices" chart={chartData('outstanding_invoices')} currency={currency} />
        <UtilisationBars chart={chartData('budget_utilisation')} />
      </div>

      <section className="c">
        <div className="hd"><h3>Project Financial Table</h3><span className="lv">All monetary values use decimals</span></div>
        {financeTableRows.length === 0 ? <p className="dashboard-empty">No financial rows match these filters.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Project</th><th>Revenue (Earned)</th><th>Employee Cost</th><th>Fixed Cost</th><th>Vendor Cost</th><th>Other Expenses</th><th>Total Cost</th><th>Profit/Loss</th></tr></thead><tbody>
          {financeTableRows.map((row) => <tr key={String(record(row.project).id)}><td><Link className="vd-link" to={`/finance?project_id=${encodeURIComponent(String(record(row.project).id))}`}>{`${String(record(row.project).code ?? '')} · ${String(record(row.project).name ?? '')}`}</Link></td>
            <td>{formatMoney(row.earned_revenue, String(row.currency ?? currency))}</td><td>{formatMoney(row.employee_cost, String(row.currency ?? currency))}</td><td>{formatMoney(row.fixed_expenses, String(row.currency ?? currency))}</td><td>{formatMoney(row.vendor_expenses, String(row.currency ?? currency))}</td><td>{formatMoney(row.other_expenses, String(row.currency ?? currency))}</td><td>{formatMoney(row.total_project_cost, String(row.currency ?? currency))}</td><td>{formatMoney(row.profit, String(row.currency ?? currency))}</td></tr>)}
        </tbody>{financeTotalsAvailable ? <tfoot><tr><th>Totals · all filtered projects</th><th>{formatMoney(totalFinance.earned_revenue, currency)}</th><th>{formatMoney(totalFinance.employee_cost, currency)}</th><th>{formatMoney(totalFinance.fixed_expenses, currency)}</th><th>{formatMoney(totalFinance.vendor_expenses, currency)}</th><th>{formatMoney(totalFinance.other_expenses, currency)}</th><th>{formatMoney(totalFinance.total_project_cost, currency)}</th><th>{formatMoney(totalFinance.profit, currency)}</th></tr></tfoot> : null}</table></div>}
        <p className="admin-dashboard-muted">Employee Cost means approved-TCR project cost here. It is not individual salary or payroll data.</p>
      </section>
    </>}

    {dashboard.isFetching ? <p className="admin-dashboard-muted" role="status">Refreshing live data…</p> : null}
  </div>;
}

function MetricCard({ label, value, note }: { label: string; value: string | null; note: string }) {
  return <section className="c admin-dashboard-metric" aria-label={label}>
    <small>{label}</small><strong>{value ?? 'Unavailable'}</strong><span>{note}</span>
  </section>;
}
