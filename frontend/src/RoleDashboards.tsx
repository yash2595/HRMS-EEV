import { type CSSProperties } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ApiError, api } from './api';
import { AdminOrganizationDashboard } from './AdminOrganizationDashboard';
import {
  ClipboardIllustration,
  DonutChart,
  DualAttendanceLeaveChart,
  PortalIcon,
  type PortalIconName,
  SkylineIllustration,
  SparklineSvg,
  StackedWorkBars,
  TrendLineChart,
  VerticalGradientBarChart,
} from './charts';
import { formatEnumText, formatMinutesCompact, formatTimestamp, initialsFromName, isSectionAvailable } from './format';
import type { Role } from './workspace';

type PagePayload = { data?: unknown; meta?: Record<string, unknown> };
type Row = Record<string, unknown>;

const G = '#1f9d63';
const B = '#2f80c4';
const Y = '#d98a1f';
const R = '#c0392b';
const P = '#8b6fd1';
const PK = '#d1578b';
const GY = '#7d8f89';
const AV_COLORS = ['#2f80c4', '#1f9d63', '#d98a1f', '#8b6fd1', '#5b6bd1'];

function asObj(val: unknown): Row {
  return val && typeof val === 'object' && !Array.isArray(val) ? (val as Row) : {};
}

function asArr(val: unknown): Row[] {
  if (Array.isArray(val)) return val.filter((x): x is Row => Boolean(x) && typeof x === 'object' && !Array.isArray(x));
  if (val && typeof val === 'object') {
    const inner = (val as Row).data;
    if (Array.isArray(inner)) return inner.filter((x): x is Row => Boolean(x) && typeof x === 'object' && !Array.isArray(x));
    if (inner && typeof inner === 'object') return asArr(inner);
  }
  return [];
}

function countMapTotal(value: unknown): number {
  if (!value || typeof value !== 'object') return 0;
  return Object.values(value as Record<string, unknown>).reduce<number>(
    (acc, v) => acc + (typeof v === 'number' && Number.isFinite(v) ? v : 0),
    0,
  );
}

function shortDateLabel(workDate: string): string {
  const dt = new Date(`${workDate}T12:00:00Z`);
  if (!Number.isFinite(dt.getTime())) return workDate.slice(5);
  return dt.toLocaleDateString('en-US', { day: '2-digit', month: 'short' });
}

function weekdayShort(workDate: string): string {
  const dt = new Date(`${workDate}T12:00:00Z`);
  if (!Number.isFinite(dt.getTime())) return workDate.slice(5);
  return dt.toLocaleDateString('en-US', { weekday: 'short' });
}

function extractNotificationHeadline(n: Row): string {
  const raw = n.data;
  let nd = asObj(raw);
  if (typeof raw === 'string' && raw.trim().startsWith('{')) {
    try {
      const parsed: unknown = JSON.parse(raw);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) nd = parsed as Row;
    } catch { /* Ignore non-JSON notification data */ }
  }
  const candidate = n.title ?? n.subject ?? nd.title ?? nd.subject ?? nd.message ?? n.message ?? n.category ?? 'Workspace update';
  return String(candidate).includes('_') ? formatEnumText(String(candidate)) : String(candidate);
}

function CardTitle({ icon, title }: { icon: PortalIconName; title: string }) {
  return (
    <span style={{ display: 'inline-flex', gap: 9, alignItems: 'center' }}>
      <span style={{ color: 'var(--a)', display: 'inline-flex' }}><PortalIcon name={icon} size={20} /></span>
      <span>{title}</span>
    </span>
  );
}

function DashboardMetricsNotice({
  active,
  role,
  error,
  onRetry,
}: {
  active: boolean;
  role: Role;
  error: unknown;
  onRetry: () => void;
}) {
  if (!active) return null;

  const message = error instanceof ApiError && error.status === 403
    ? `Your account is not authorized for the ${role} workspace.`
    : `${role} dashboard metrics are temporarily unavailable. Summary values may be incomplete until they load successfully.`;

  return (
    <div role="alert" className="c status error" style={{ marginBottom: 16 }}>
      <p style={{ margin: '0 0 10px' }}>{message}</p>
      <button type="button" className="gh" onClick={onRetry}>Retry metrics</button>
    </div>
  );
}

function useSectionHelpers(sectionMap: Record<string, unknown>) {
  const rawReady = (key: string): unknown => {
    const sec = sectionMap[key];
    if (!sec || typeof sec !== 'object' || Array.isArray(sec)) return null;
    const rec = sec as Row;
    return isSectionAvailable(rec) ? rec.data ?? null : null;
  };
  const readyObj = (key: string): Row => asObj(rawReady(key));
  const readyArr = (key: string): Row[] => asArr(rawReady(key));
  return { readyObj, readyArr };
}

export function RoleDashboardRouter(props: { role: Role; name: string; unread?: number }) {
  if (props.role === 'Admin') return <AdminOrganizationDashboard name={props.name} />;

  return <WorkspaceRoleDashboard {...props} />;
}

function WorkspaceRoleDashboard({ role, name, unread = 0 }: { role: Role; name: string; unread?: number }) {
  const dashboardQuery = useQuery({
    queryKey: ['role-dashboard', role],
    queryFn: () => api<PagePayload>('/api/v1/dashboard'),
    staleTime: 120_000,
    refetchInterval: 120_000,
    refetchIntervalInBackground: false,
  });

  const payload = asObj(dashboardQuery.data?.data);
  const sectionMap = asObj(payload.sections);
  const { readyObj, readyArr } = useSectionHelpers(sectionMap);

  const notificationsQuery = useQuery({
    queryKey: ['role-dashboard-notifications', role],
    queryFn: () => api<PagePayload>('/api/v1/notifications?per_page=8'),
    staleTime: 60_000,
  });

  const officesQuery = useQuery({
    queryKey: ['role-dashboard-offices'],
    queryFn: () => api<PagePayload>('/api/v1/organization/offices?per_page=50'),
    enabled: role === 'Admin',
    staleTime: 180_000,
  });

  const teamProjectQuery = useQuery({
    queryKey: ['role-dashboard-team-projects'],
    queryFn: () => api<PagePayload>('/api/v1/project-dashboard/team'),
    enabled: role === 'Manager' || role === 'Team Leader',
    staleTime: 120_000,
  });

  const orgChartQuery = useQuery({
    queryKey: ['role-dashboard-org-chart'],
    queryFn: () => api<PagePayload>('/api/v1/organization/chart?per_page=50'),
    enabled: role === 'Manager' || role === 'Team Leader',
    staleTime: 180_000,
  });

  const greetingHour = new Date().getHours();
  const greeting = greetingHour < 12 ? 'Good Morning' : greetingHour < 17 ? 'Good Afternoon' : 'Good Evening';
  const todayFormatted = new Intl.DateTimeFormat('en-US', {
    weekday: 'short', month: 'short', day: 'numeric', year: 'numeric',
  }).format(new Date());

  if (dashboardQuery.isPending) {
    return <p role="status" className="dashboard-empty">Loading {role} workspace dashboard…</p>;
  }
  if (dashboardQuery.isError) {
    return <section className="glass-card employee-data-card"><h2>{role} Dashboard</h2>
      <p role="alert" className="status error">Dashboard could not be loaded, so no summary numbers are shown. Please retry.</p>
      <button type="button" className="secondary-button" onClick={() => void dashboardQuery.refetch()}>Retry</button>
    </section>;
  }
  const overview = asObj(sectionMap.workspace_overview);
  const dashboardMetricsUnavailable = dashboardQuery.isError || overview.availability === 'unavailable';
  const retryDashboardMetrics = () => { void dashboardQuery.refetch(); };

  const notificationsList = asArr(notificationsQuery.data?.data);

  // Common dashboard data extraction
  const workforce = readyObj('workforce');
  const workforceStatus = asObj(workforce.status_counts);
  const departments = asArr(workforce.departments);
  const trendRows = readyArr('attendance_trend');
  const approvals = readyObj('approvals');
  const approvalsByCat = asObj(approvals.by_category);
  const totalApprovals = typeof approvals.total === 'number'
    ? approvals.total
    : typeof approvals.total_pending === 'number'
      ? approvals.total_pending
      : countMapTotal(approvalsByCat);

  const onboarding = readyObj('onboarding');
  const onboardingCounts = asObj(onboarding.status_counts);
  const onboardingPendingCount = Object.entries(onboardingCounts).reduce(
    (acc, [status, count]) => (status !== 'approved' && typeof count === 'number' ? acc + count : acc),
    0,
  );
  const policyCompliance = readyObj('policy_compliance');
  const invitations = readyObj('invitations');
  const docs = readyObj('documents');
  const desktopConn = readyObj('desktop_connectivity');
  const tcrData = readyObj('tcr');
  const tcrStatusCounts = asObj(tcrData.status_counts);
  const leaveData = readyObj('leave');
  const leaveCounts = asObj(leaveData.status_counts);
  const assetsData = readyObj('assets');
  const performanceData = readyObj('performance');
  const exitData = readyObj('employee_exits');

  /* ==================== ADMIN DASHBOARD ==================== */
  if (role === 'Admin') {
    const totalEmployees = countMapTotal(workforceStatus);
    const activeEmployees = Number(workforceStatus.active ?? 0);
    const archivedEmployees = Number(workforceStatus.archived ?? 0);
    const offices = asArr(officesQuery.data?.data);
    const activeOffices = offices.filter((o) => String(o.status ?? 'active') === 'active').length || offices.length;
    const todaySummary = readyObj('attendance_today_summary');
    const latestTrend = trendRows[trendRows.length - 1];
    const todayPresent = typeof todaySummary.present_count === 'number'
      ? todaySummary.present_count
      : Number(latestTrend?.recorded_days ?? 0);
    const presentPct = activeEmployees > 0 ? Math.round((todayPresent / activeEmployees) * 1000) / 10 : 0;
    const trendSpark = trendRows.map((r) => Number(r.recorded_days ?? 0));
    const hasTrendVariation = trendSpark.length > 1 && Math.max(...trendSpark) !== Math.min(...trendSpark);

    const deptSegments = departments.length > 0
      ? departments.slice(0, 5).map((d, i) => {
          const count = Number(d.employee_count ?? 0);
          const pct = activeEmployees > 0 ? Math.round((count / activeEmployees) * 1000) / 10 : 0;
          return {
            label: String(d.name ?? `Department ${i + 1}`),
            value: count,
            color: [G, P, B, Y, PK][i % 5],
            displayValue: `${count} (${pct}%)`,
          };
        })
      : [
          { label: 'Active Staff', value: activeEmployees, color: G, displayValue: String(activeEmployees) },
          { label: 'Archived', value: archivedEmployees, color: GY, displayValue: String(archivedEmployees) },
        ];

    const adminTrendPoints = trendRows.map((row) => {
      const daysCount = Number(row.recorded_days ?? 0);
      const val = activeEmployees > 0 ? Math.min(100, Math.round((daysCount / activeEmployees) * 1000) / 10) : daysCount;
      return {
        label: shortDateLabel(String(row.work_date ?? '')),
        value: val,
        tooltip: `${row.work_date}: ${daysCount} employee(s), ${row.recorded_sessions ?? 0} session(s)`,
      };
    });

    const timelineItems = notificationsList.length > 0
      ? notificationsList.slice(0, 4).map((n, i) => {
          const nd = asObj(n.data);
          const rawSub = String(nd.body ?? n.type ?? '').split('\\').pop() ?? '';
          return {
            title: extractNotificationHeadline(n),
            sub: rawSub.replaceAll('_', ' ').trim().slice(0, 48),
            time: n.created_at ? formatTimestamp(String(n.created_at)) : 'Recent',
            color: [B, G, P, Y][i % 4],
            icon: (['mail', 'cal', 'uadd', 'gear'] as const)[i % 4],
          };
        })
      : [
          { title: 'Pending invitations', sub: `${Number(invitations.pending_count ?? 0)} open invite(s)`, time: 'Queue', color: B, icon: 'mail' as const },
          { title: 'Desktop connectivity', sub: `${Number(desktopConn.recent_heartbeat_devices ?? 0)} online · ${Number(desktopConn.active_devices ?? 0)} paired`, time: 'Queue', color: G, icon: 'mon' as const },
          { title: 'Policy compliance', sub: `${Number(policyCompliance.employee_acceptances ?? 0)} acceptance(s)`, time: 'Queue', color: P, icon: 'shield' as const },
        ];

    const pendingInvitesOrOnboarding = Number(invitations.pending_count ?? 0) + onboardingPendingCount;
    const adminKpis: {
      label: string;
      to: string;
      value: string;
      sub: string;
      tone: string;
      icon: PortalIconName;
      spark?: number[];
    }[] = [
      {
        label: 'Total Employees',
        to: '/employees',
        value: String(totalEmployees),
        sub: `${activeEmployees} active · ${archivedEmployees} archived`,
        tone: G,
        icon: 'users',
      },
      {
        label: 'Pending Approvals',
        to: '/approvals',
        value: String(totalApprovals),
        sub: `${Number(approvalsByCat.leave ?? 0)} leave · ${Number(approvalsByCat.wfh ?? 0)} WFH · ${Number(approvalsByCat.overtime ?? 0)} OT`,
        tone: P,
        icon: 'clip',
      },
      {
        label: 'Active Offices',
        to: '/offices',
        value: String(activeOffices),
        sub: `${offices.length} configured`,
        tone: G,
        icon: 'building',
      },
      {
        label: 'Attendance Today',
        to: '/attendance?tab=records&status=Present',
        value: `${todayPresent} / ${activeEmployees}`,
        sub: `${presentPct}% present today`,
        tone: B,
        icon: 'cal',
        spark: hasTrendVariation ? trendSpark : undefined,
      },
    ];

    return (
      <div className="admin-dash">
        <DashboardMetricsNotice active={dashboardMetricsUnavailable} role={role} error={dashboardQuery.error} onRetry={retryDashboardMetrics} />
        <div className="gr">
          <div>
            <span className="lv"><i /> Admin Workspace</span>
            <h1>{greeting}, <span style={{ color: 'var(--a)' }}>{name}</span></h1>
            <small className="admin-sub">Organization overview &amp; live operations</small>
          </div>
          <div className="bt">
            <span className="gh"><PortalIcon name="cal" size={16} />{todayFormatted}</span>
            <Link className="bk" to="/reports">Open Reports</Link>
          </div>
        </div>

        {/* 4 Clean Admin KPI cards (clickable drill-downs) */}
        <div className="admin-kpi-grid">
          {adminKpis.map((k) => (
            <Link to={k.to} className="c admin-kpi-card" key={k.label} style={{ '--k': k.tone } as CSSProperties}>
              <div className="admin-kpi-head">
                <span className="ic admin-kpi-icon" style={{ color: k.tone }}><PortalIcon name={k.icon} size={20} /></span>
                <span className="admin-kpi-label">{k.label}</span>
                {k.spark ? (
                  <span className="admin-kpi-spark">
                    <SparklineSvg values={k.spark} color={k.tone} />
                  </span>
                ) : (
                  <span className="admin-kpi-arrow" aria-hidden="true">↗</span>
                )}
              </div>
              <b className="admin-kpi-val">{k.value}</b>
              <div className="admin-kpi-sub">
                <i className="admin-kpi-dot" style={{ background: k.tone }} aria-hidden="true" />
                <span>{k.sub}</span>
              </div>
            </Link>
          ))}
        </div>

        {/* Row of 3 cards: Workforce Distribution | Attendance Trend | Recent Activity */}
        <div className="admin-mid-grid">
          <section className="c admin-mid-card">
            <div className="hd">
              <h3><CardTitle icon="users" title="Workforce Distribution" /></h3>
              <Link className="vd-link" to="/employees">View Details →</Link>
            </div>
            <DonutChart
              compact
              totalLabel={String(activeEmployees)}
              subtitle="Active Staff"
              segments={deptSegments}
            />
          </section>

          <section className="c admin-mid-card">
            <div className="hd">
              <h3><CardTitle icon="bars" title="Attendance Trend" /></h3>
              <Link className="vd-link" to="/reports">View Report →</Link>
            </div>
            <TrendLineChart points={adminTrendPoints} unit={activeEmployees > 0 ? '%' : ''} />
          </section>

          <section className="c admin-mid-card">
            <div className="hd">
              <h3><CardTitle icon="clock" title="Recent Activity" /></h3>
              <Link className="vd-link" to="/notifications">View All →</Link>
            </div>
            <div className="tl">
              {timelineItems.map((item, idx) => (
                <div className="it2" key={idx} style={{ '--c': item.color } as CSSProperties}>
                  <span className="kt2" style={{ color: item.color, width: 34, height: 34 }}><PortalIcon name={item.icon} size={16} /></span>
                  <span className="f1">
                    <b>{item.title}</b>
                    {item.sub ? <small>{item.sub}</small> : null}
                  </span>
                  <small>{item.time}</small>
                </div>
              ))}
            </div>
          </section>
        </div>

        {/* Compliance Gate Banner */}
        <div className="bn2 admin-banner">
          <span className="ic" style={{ width: 52, height: 52, color: 'var(--a)' }}><PortalIcon name="shield" size={26} /></span>
          <div style={{ flex: 1, minWidth: 220 }}>
            <h3 style={{ fontSize: 16.5, margin: 0 }}>
              <span style={{ color: 'var(--a)' }}>Compliance Required</span> for Candidate Onboarding
            </h3>
            <div className="s" style={{ marginTop: 4 }}>
              Candidates unlock dashboard access after accepting HR policies and completing orientation.
            </div>
            <div className="bt" style={{ marginTop: 12 }}>
              <Link className="chp" to="/policies"><PortalIcon name="vid" size={14} /> Orientation Videos</Link>
              <Link className="chp" to="/policies"><PortalIcon name="doc" size={14} /> HR Policies ({Number(policyCompliance.active_required_policies ?? 0)})</Link>
              <Link className="chp" to="/employees"><PortalIcon name="ok" size={14} /> Directory</Link>
            </div>
          </div>
          <div className="cr">
            <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
              <span className="kt2" style={{ width: 42, height: 42 }}><PortalIcon name="usr" size={19} /></span>
              <span>
                <small>Pending Onboarding</small>
                <b style={{ display: 'block', fontSize: 18, color: 'var(--a)' }}>{pendingInvitesOrOnboarding} Account(s)</b>
              </span>
            </div>
            <Link className="bk" to="/employees" style={{ width: '100%' }}>Manage Employees →</Link>
          </div>
        </div>

        {/* 6 Quick Actions */}
        <section className="c admin-qa-card">
          <div className="hd">
            <h3><CardTitle icon="bolt" title="Quick Actions" /></h3>
            <Link className="vd-link" to="/settings"><PortalIcon name="gear" size={14} /> Settings →</Link>
          </div>
          <div className="r q6" style={{ margin: 0 }}>
            {[
              { label: 'Add Employee', icon: 'uadd' as const, to: '/employees' },
              { label: 'Manage Offices', icon: 'building' as const, to: '/offices' },
              { label: 'Organization', icon: 'users' as const, to: '/organization' },
              { label: 'Policies & Video', icon: 'vid' as const, to: '/policies' },
              { label: 'Configure Shifts', icon: 'clock' as const, to: '/shifts' },
              { label: 'Generate Report', icon: 'bars' as const, to: '/reports' },
            ].map((q) => (
              <Link key={q.label} to={q.to} className="qa admin-qa-tile">
                <span className="ic"><PortalIcon name={q.icon} size={20} /></span>
                <b>{q.label}</b>
              </Link>
            ))}
          </div>
        </section>
      </div>
    );
  }

  /* ==================== HR DASHBOARD ==================== */
  if (role === 'HR') {
    const totalEmp = countMapTotal(workforceStatus);
    const activeEmp = Number(workforceStatus.active ?? 0);
    const activePct = totalEmp > 0 ? Math.round((activeEmp / totalEmp) * 1000) / 10 : 0;
    const leaveTotal = countMapTotal(leaveCounts);
    const tcrTotal = Number(tcrData.report_count ?? 0);
    const perfTotal = Number(performanceData.review_count ?? 0);
    const assetTotal = Number(assetsData.active_assignment_count ?? 0);
    const exitTotal = countMapTotal(asObj(exitData.status_counts));

    const hrDeptSegments = departments.length > 0
      ? departments.slice(0, 5).map((d, i) => ({
          label: String(d.name ?? `Dept ${i + 1}`),
          value: Number(d.employee_count ?? 0),
          color: [P, B, G, Y, GY][i % 5],
        }))
      : [
          { label: 'Active', value: activeEmp, color: G },
          { label: 'Archived', value: Number(workforceStatus.archived ?? 0), color: GY },
        ];

    const hrTrendPoints = trendRows.map((row) => ({
      label: shortDateLabel(String(row.work_date ?? '')),
      primary: Number(row.recorded_days ?? 0),
      secondary: Number(row.recorded_sessions ?? 0),
    }));

    const hrTimeline = notificationsList.length > 0
      ? notificationsList.slice(0, 5).map((n, i) => {
          const nd = asObj(n.data);
          return {
            title: extractNotificationHeadline(n),
            sub: (() => { const body = String(nd.body ?? n.body ?? ''); return body.length > 60 ? `${body.slice(0, 60)}…` : body; })(),
            time: n.created_at ? formatTimestamp(String(n.created_at)) : 'Recent',
            color: [G, P, B, Y, P][i % 5],
            icon: (['ok', 'doc', 'clip', 'box', 'mail'] as const)[i % 5],
          };
        })
      : [
          { title: 'Onboarding queue', sub: `${onboardingPendingCount} awaiting review`, time: 'Queue', color: P, icon: 'uadd' as const },
          { title: 'Document verification', sub: `${Number(docs.pending_verification_count ?? 0)} document(s) pending`, time: 'Queue', color: Y, icon: 'doc' as const },
          { title: 'Active invitations', sub: `${Number(invitations.pending_count ?? 0)} open invite(s)`, time: 'Queue', color: B, icon: 'mail' as const },
        ];

    return (
      <div>
        <DashboardMetricsNotice active={dashboardMetricsUnavailable} role={role} error={dashboardQuery.error} onRetry={retryDashboardMetrics} />
        <div className="gr">
          <div>
            <span className="lv">♛ Human Resources</span>
            <h1><span style={{ color: 'var(--a)' }}>HR</span> Dashboard</h1>
            <small>Manage people, onboarding, policies and workforce operations effortlessly.</small>
          </div>
          <SkylineIllustration />
          <div className="bt">
            <span className="gh hdw">
              <PortalIcon name="cal" size={18} />
              <span><b>{todayFormatted}</b></span>
              <i />
              <PortalIcon name="bell" size={18} />
              <span><b>{unread}</b><small>Alerts</small></span>
            </span>
          </div>
        </div>

        {/* 5 HR KPIs */}
        <div className="r h5">
          {[
            { label: 'Total Employees', value: String(totalEmp), sub: `${departments.length} active dept(s)`, tone: P, icon: 'users' as const },
            { label: 'Active Employees', value: String(activeEmp), sub: `${activePct}% of total`, tone: G, icon: 'shok' as const },
            { label: 'Onboarding', value: String(onboardingPendingCount), sub: `${Number(invitations.pending_count ?? 0)} open invites`, tone: Y, icon: 'uadd' as const },
            { label: 'Leave Requests', value: String(leaveTotal), sub: `${Number(leaveCounts.pending ?? 0)} pending`, tone: PK, icon: 'calok' as const },
            { label: 'Pending Approvals', value: String(totalApprovals), sub: 'Scoped review queue', tone: B, icon: 'doc' as const },
          ].map((k) => (
            <div className="c kc" key={k.label} style={{ '--k': k.tone } as CSSProperties}>
              <span className="ic" style={{ width: 46, height: 46, color: k.tone }}><PortalIcon name={k.icon} size={23} /></span>
              <div style={{ minWidth: 0 }}>
                <small>{k.label}</small>
                <b style={{ display: 'block', fontSize: 26, fontWeight: 800, lineHeight: 1.1 }}>{k.value}</b>
                <small style={{ color: k.tone }}>{k.sub}</small>
              </div>
            </div>
          ))}
        </div>

        {/* Prototype CSS Grid Areas */}
        <div className="hrg">
          <div className="ga" style={{ gridArea: 'wo' }}>
            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="bars" title="Workforce Overview" /></h3>
                <Link className="vd-link" to="/directory">Directory →</Link>
              </div>
              <DonutChart mode="hr" totalLabel={String(totalEmp)} subtitle="Employees" segments={hrDeptSegments} />
            </section>
          </div>

          <div className="ga" style={{ gridArea: 'tr' }}>
            <section className="c">
              <div className="hd">
                <div>
                  <h3><CardTitle icon="trend" title="Attendance & Session Trend" /></h3>
                  <div className="s">Recorded workdays &amp; sessions across recent reporting window</div>
                </div>
                <div className="lg" style={{ margin: 0 }}>
                  <span><i style={{ background: 'var(--a)' }} />Attendance Days</span>
                  <span><i style={{ background: PK }} />Sessions</span>
                </div>
              </div>
              <DualAttendanceLeaveChart points={hrTrendPoints} />
            </section>
          </div>

          <div className="ga" style={{ gridArea: 'ra' }}>
            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="pulse" title="Recent Activities" /></h3>
                <Link className="vd-link" to="/notifications">View All →</Link>
              </div>
              <div className="htl">
                {hrTimeline.map((item, idx) => (
                  <div className="hti2" key={idx} style={{ '--c': item.color } as CSSProperties}>
                    <span className="hdt"><PortalIcon name={item.icon} size={14} /></span>
                    <span className="f1">
                      <b>{item.title}</b>
                      {item.sub ? <small>{item.sub}</small> : null}
                    </span>
                    <small>{item.time}</small>
                  </div>
                ))}
              </div>
            </section>
          </div>

          <div className="ga" style={{ gridArea: 'qa' }}>
            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="bolt" title="Quick Actions" /></h3>
              </div>
              <div className="r" style={{ gridTemplateColumns: 'repeat(3,minmax(0,1fr))', gap: 10, margin: 0 }}>
                {[
                  { label: 'Add Employee', icon: 'uadd' as const, tone: P, to: '/employees' },
                  { label: 'Bulk Import', icon: 'cloud' as const, tone: B, to: '/import' },
                  { label: 'Leave Policies', icon: 'shok' as const, tone: G, to: '/leave' },
                  { label: 'Raise Notice', icon: 'mega' as const, tone: Y, to: '/notices' },
                  { label: 'Assign Assets', icon: 'box' as const, tone: P, to: '/assets' },
                  { label: 'Policies & Video', icon: 'vid' as const, tone: B, to: '/policies' },
                ].map((q) => (
                  <Link key={q.label} to={q.to} className="ht" style={{ '--k': q.tone } as CSSProperties}>
                    <span className="hti"><PortalIcon name={q.icon} size={24} /></span>
                    <b>{q.label}</b>
                  </Link>
                ))}
              </div>
            </section>
          </div>

          <div className="ga" style={{ gridArea: 'pa' }}>
            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="clock" title="Pending Approvals" /></h3>
                <Link className="vd-link" to="/leave">View All →</Link>
              </div>
              {[
                { label: 'Leave Requests', count: Number(approvalsByCat.leave ?? leaveCounts.pending ?? 0), color: Y, icon: 'calok' as const, to: '/leave' },
                { label: 'Onboarding Queue', count: onboardingPendingCount, color: P, icon: 'uadd' as const, to: '/onboarding' },
                { label: 'Document Review', count: Number(docs.pending_verification_count ?? 0), color: B, icon: 'doc' as const, to: '/onboarding' },
                { label: 'TCR & Attendance', count: Number(approvalsByCat.tcr ?? 0), color: G, icon: 'clip' as const, to: '/attendance' },
              ].map((row) => (
                <Link key={row.label} to={row.to} className="li pap" style={{ '--c': row.color } as CSSProperties}>
                  <span className="kt2" style={{ width: 30, height: 30, color: row.color, background: `color-mix(in srgb,${row.color} 20%,transparent)` }}>
                    <PortalIcon name={row.icon} size={16} />
                  </span>
                  <b>{row.label}</b>
                  <span className="pill">{row.count}</span>
                </Link>
              ))}
            </section>
          </div>

          <div className="ga" style={{ gridArea: 'mg' }}>
            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="grid" title="Modules at a Glance" /></h3>
              </div>
              <div className="r" style={{ gridTemplateColumns: 'repeat(auto-fit,minmax(84px,1fr))', gap: 10, margin: 0 }}>
                {[
                  { label: 'Leave', icon: 'calok' as const, tone: P, sub: `${leaveTotal} Records`, to: '/leave' },
                  { label: 'TCR', icon: 'doc' as const, tone: B, sub: `${tcrTotal} Reports`, to: '/attendance' },
                  { label: 'Performance', icon: 'bars' as const, tone: G, sub: `${perfTotal} Records`, to: '/performance' },
                  { label: 'Assets', icon: 'box' as const, tone: Y, sub: `${assetTotal} Assigned`, to: '/assets' },
                  { label: 'Exits', icon: 'exit' as const, tone: R, sub: `${exitTotal} Exit(s)`, to: '/exit' },
                ].map((m) => (
                  <Link key={m.label} to={m.to} className="ht" style={{ '--k': m.tone } as CSSProperties}>
                    <span className="hti"><PortalIcon name={m.icon} size={24} /></span>
                    <b>{m.label}</b>
                    <small>{m.sub}</small>
                  </Link>
                ))}
              </div>
            </section>
          </div>

          <div className="ga" style={{ gridArea: 'ob' }}>
            <div className="bn2 hob">
              <span className="ic" style={{ width: 60, height: 60, color: 'var(--a)' }}><PortalIcon name="uadd" size={28} /></span>
              <div style={{ flex: 1, minWidth: 0 }}>
                <h3 style={{ fontSize: 19, margin: 0 }}>Employee Onboarding</h3>
                <div className="s" style={{ margin: '4px 0 14px' }}>
                  Review candidate profiles, verify IDs, and manage mandatory policies &amp; orientation videos.
                </div>
                <div className="bt">
                  <Link className="bk" to="/onboarding">View Onboarding →</Link>
                  <Link className="gh" to="/policies">Policies &amp; Video</Link>
                </div>
              </div>
              <span className="hcl"><ClipboardIllustration /></span>
            </div>
          </div>
        </div>
      </div>
    );
  }

  /* ==================== MANAGER & TEAM LEADER SHARED DATA ==================== */
  const teamData = readyObj('team');
  const teamCount = Number(teamData.employee_count ?? 0);
  const currentWorkArr = readyArr('current_work_status');
  const todayWork = currentWorkArr[0] ?? {};
  const inSessionCount = Number(todayWork.in_session ?? 0);
  const onBreakCount = Number(todayWork.on_break ?? 0);
  const presentTotal = inSessionCount + onBreakCount;
  const attendancePct = teamCount > 0 ? Math.min(100, Math.round((presentTotal / teamCount) * 100)) : 0;

  const workload = readyObj('project_task_workload');
  const taskStatusCounts = asObj(workload.task_status_counts);
  const activeTaskCount = Number(workload.active_task_count ?? 0);
  const pendingReviewTasks = Number(workload.pending_review_count ?? 0);
  const overdueTaskCount = Number(workload.overdue_task_count ?? 0);
  const projectCount = Number(workload.project_count ?? 0);
  const recordedTaskObj = readyObj('recorded_task_duration');
  const recordedTaskSec = Number(recordedTaskObj.recorded_seconds ?? 0);
  const discrepancies = readyObj('attendance_discrepancies');
  const workSummaries = readyObj('work_summaries');
  const teamProjectPayload = asObj(teamProjectQuery.data?.data);
  const teamProjects = asArr(teamProjectPayload.projects);
  const orgChartMembers = asArr(orgChartQuery.data?.data).filter((m) => Boolean(m.employee_name || m.name));
  const tcrPending = Number(tcrData.pending_review_count ?? approvalsByCat.tcr ?? 0);
  const sparkTrend = trendRows.map((r) => Number(r.recorded_days ?? 0));

  /* ==================== TEAM LEADER DASHBOARD ==================== */
  if (role === 'Team Leader') {
    const prodBars = trendRows.slice(-7).map((r) => {
      const daysVal = Number(r.recorded_days ?? 0);
      const pct = teamCount > 0 ? Math.min(100, Math.round((daysVal / teamCount) * 100)) : Math.min(100, daysVal * 20);
      return { label: weekdayShort(String(r.work_date ?? '')), value: pct };
    });

    return (
      <div>
        <DashboardMetricsNotice active={dashboardMetricsUnavailable} role={role} error={dashboardQuery.error} onRetry={retryDashboardMetrics} />
        <div className="gr">
          <div>
            <h1>{greeting}, <span style={{ color: 'var(--a)' }}>{name}</span></h1>
            <small>Team Lead Dashboard • Manage your team&apos;s work, attendance and reviews.</small>
          </div>
          <div className="bt">
            <span className="gh"><PortalIcon name="users" size={16} /> My Team ({teamCount})</span>
            <span className="gh"><PortalIcon name="cal" size={16} /> {todayFormatted}</span>
          </div>
        </div>

        {/* 4 Watermarked Team Leader KPIs */}
        <div className="r r4">
          {[
            { label: 'Team Members Present', value: `${presentTotal} / ${teamCount}`, sub: `${attendancePct}% active today`, tone: G, icon: 'users' as const },
            { label: 'Active Assignments', value: String(activeTaskCount), sub: `Across ${projectCount} visible project(s)`, tone: B, icon: 'layers' as const },
            { label: 'TCRs Awaiting Review', value: String(tcrPending), sub: `${Number(tcrData.report_count ?? 0)} total reports in range`, tone: Y, icon: 'clip' as const },
            { label: 'Pending Approvals', value: String(totalApprovals), sub: `Discrepancies: ${Number(discrepancies.open_count ?? 0)}`, tone: R, icon: 'ok' as const },
          ].map((k) => (
            <div className="c kl" key={k.label} style={{ '--k': k.tone } as CSSProperties}>
              <span className="kt"><PortalIcon name={k.icon} size={26} /></span>
              <div style={{ minWidth: 0 }}>
                <small>{k.label}</small>
                <b>{k.value}</b>
                <small style={{ color: k.tone }}>{k.sub}</small>
              </div>
              <span className="wm"><PortalIcon name={k.icon} size={88} /></span>
            </div>
          ))}
        </div>

        <div className="cl" style={{ '--w': '1.75fr 1fr' } as CSSProperties}>
          <div className="sk">
            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="cal" title="Team Scope &amp; Reporting Structure" /></h3>
                <Link className="vd-link" to="/attendance">View Full Attendance →</Link>
              </div>
              {orgChartMembers.length === 0 ? (
                <p className="dashboard-empty">{orgChartQuery.isPending ? 'Loading team members…' : orgChartQuery.isError ? 'Team members could not be loaded. Please retry from the Team page.' : 'No reporting team members found in the current Team Leader scope.'}</p>
              ) : (
                <div className="tw">
                  <table>
                    <thead>
                      <tr>
                        <th>#</th>
                        <th>Employee</th>
                        <th>Designation</th>
                        <th>Department</th>
                        <th>Reports To</th>
                      </tr>
                    </thead>
                    <tbody>
                      {orgChartMembers.slice(0, 6).map((m, i) => {
                        const empName = String(m.employee_name ?? m.name ?? `Member ${i + 1}`);
                        return (
                          <tr key={`${empName}-${i}`}>
                            <td>{i + 1}</td>
                            <td>
                              <div className="nm">
                                <span className="av" style={{ background: AV_COLORS[i % AV_COLORS.length] }}>{initialsFromName(empName)}</span>
                                <b>{empName}</b>
                              </div>
                            </td>
                            <td>{String(m.designation_name ?? 'Team Member')}</td>
                            <td>{String(m.department_name ?? '—')}</td>
                            <td>{String(m.reports_to_employee_name ?? 'Self')}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
              <div className="hd" style={{ margin: '12px 0 0', alignItems: 'center' }}>
                <Link className="vd-link" to="/team">Open Team Directory →</Link>
                <div className="lg" style={{ margin: 0 }}>
                  <span><i style={{ background: G }} />In Session ({inSessionCount})</span>
                  <span><i style={{ background: Y }} />On Break ({onBreakCount})</span>
                </div>
              </div>
            </section>

            <div className="cl" style={{ '--w': '1fr 1fr' } as CSSProperties}>
              <section className="c">
                <div className="hd">
                  <h3><CardTitle icon="bars" title="Team Workload (Today)" /></h3>
                </div>
                <DonutChart
                  mode="lead"
                  totalLabel={formatMinutesCompact(Math.round(recordedTaskSec / 60))}
                  subtitle="Task Timer Total"
                  segments={[
                    { label: 'In Session', value: inSessionCount, color: G, displayValue: String(inSessionCount), secondaryValue: `${attendancePct}%` },
                    { label: 'On Break', value: onBreakCount, color: Y, displayValue: String(onBreakCount) },
                    { label: 'Active Tasks', value: activeTaskCount, color: B, displayValue: String(activeTaskCount) },
                    { label: 'Pending Review', value: pendingReviewTasks, color: P, displayValue: String(pendingReviewTasks) },
                  ]}
                />
              </section>

              <section className="c">
                <div className="hd">
                  <h3><CardTitle icon="trend" title="Team Attendance Rate" /></h3>
                  <span className="gh" style={{ padding: '4px 12px', fontSize: 12 }}>Last 7 Days</span>
                </div>
                <VerticalGradientBarChart bars={prodBars} unit="%" />
              </section>
            </div>
          </div>

          <div className="sk">
            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="layers" title="Assignment Progress" /></h3>
                <Link className="vd-link" to="/assignments">View All →</Link>
              </div>
              {teamProjects.length === 0 ? (
                <p className="dashboard-empty">{teamProjectQuery.isPending ? 'Loading projects…' : teamProjectQuery.isError ? 'Projects could not be loaded. Please retry from the Projects page.' : 'No assigned projects currently active in your team scope.'}</p>
              ) : (
                teamProjects.slice(0, 4).map((proj, idx) => {
                  const pct = Math.min(100, Math.max(0, Number(proj.completion_percent ?? 0)));
                  return (
                    <div
                      key={`${proj.id ?? idx}`}
                      style={{
                        display: 'grid',
                        gridTemplateColumns: 'auto minmax(0,1fr) 110px',
                        gap: 12,
                        alignItems: 'center',
                        padding: '10px 12px',
                        marginBottom: 8,
                        borderRadius: 12,
                        background: 'rgba(255,255,255,.04)',
                        border: '1px solid var(--ln)',
                      }}
                    >
                      <span className="kt2"><PortalIcon name={(['code', 'layers', 'mon'] as const)[idx % 3]} size={18} /></span>
                      <span>
                        <b>{String(proj.name ?? `Project #${proj.id ?? idx + 1}`)}</b>
                        <small style={{ display: 'block' }}>{String(proj.project_code ?? '')} · {formatEnumText(String(proj.status ?? 'active'))}</small>
                      </span>
                      <span style={{ textAlign: 'right' }}>
                        <b>{pct}%</b>
                        <span className="bar" style={{ width: '100%', display: 'block', marginTop: 6 }}>
                          <i style={{ width: `${pct}%` }} />
                        </span>
                      </span>
                    </div>
                  );
                })
              )}
            </section>

            <section className="c">
              <div className="hd">
                <h3><CardTitle icon="bolt" title="Quick Actions" /></h3>
              </div>
              <div className="r" style={{ gridTemplateColumns: 'repeat(3,1fr)', margin: 0 }}>
                {[
                  { label: 'Assign Task', icon: 'uadd' as const, to: '/assignments' },
                  { label: 'Approvals', icon: 'ok' as const, to: '/approvals' },
                  { label: 'Review TCRs', icon: 'doc' as const, to: '/tcr' },
                  { label: 'Meetings', icon: 'cal' as const, to: '/meetings' },
                  { label: 'Summaries', icon: 'bars' as const, to: '/work-summary' },
                  { label: 'View Team', icon: 'usr' as const, to: '/team' },
                ].map((q) => (
                  <Link
                    key={q.label}
                    to={q.to}
                    className="qa"
                    style={{ flexDirection: 'column', textAlign: 'center', justifyContent: 'center', gap: 8, padding: '14px 6px' }}
                  >
                    <span style={{ color: 'var(--a)' }}><PortalIcon name={q.icon} size={24} /></span>
                    <b style={{ fontSize: 12 }}>{q.label}</b>
                  </Link>
                ))}
              </div>
            </section>
          </div>
        </div>

        <div className="bn2">
          <span style={{ color: Y, flex: 'none' }}><PortalIcon name="shield" size={38} /></span>
          <div style={{ flex: 1, minWidth: 240 }}>
            <h3 style={{ fontSize: 17, margin: 0 }}>Compliance Required – Employee Access Control</h3>
            <div className="s" style={{ marginTop: 4 }}>
              Team members remain gated from regular dashboard access until HR policy acceptance and mandatory onboarding training videos are completed.
            </div>
          </div>
          <Link className="gh" to="/approvals" style={{ borderColor: Y, color: Y }}>
            Review Approvals ({totalApprovals}) →
          </Link>
        </div>
      </div>
    );
  }

  /* ==================== MANAGER DASHBOARD ==================== */
  const stackedWeekDays = trendRows.slice(-7).map((r) => ({
    label: weekdayShort(String(r.work_date ?? '')),
    title: shortDateLabel(String(r.work_date ?? '')),
    primary: Number(r.recorded_days ?? 0),
    secondary: Number(r.recorded_sessions ?? 0),
  }));

  const completedTasks = Number(taskStatusCounts.completed ?? 0);
  const inProgressTasks = Number(taskStatusCounts.in_progress ?? 0);
  const openTasks = Number(taskStatusCounts.open ?? 0) + Number(taskStatusCounts.pending ?? 0);
  const totalTasksForDonut = completedTasks + inProgressTasks + openTasks + overdueTaskCount;

  const tcrApproved = Number(tcrStatusCounts.approved ?? 0);
  const tcrSubmitted = Number(tcrStatusCounts.submitted ?? 0);
  const tcrDraft = Number(tcrStatusCounts.draft ?? 0);
  const tcrRejected = Number(tcrStatusCounts.rejected ?? 0);
  const tcrTotalCount = tcrApproved + tcrSubmitted + tcrDraft + tcrRejected;

  return (
    <div>
      <DashboardMetricsNotice active={dashboardMetricsUnavailable} role={role} error={dashboardQuery.error} onRetry={retryDashboardMetrics} />
      <div className="gr">
        <div>
          <h1>{greeting}, <span style={{ color: 'var(--a)' }}>{name}</span></h1>
          <small>Here&apos;s your department team, projects and approvals overview for today.</small>
        </div>
        <div className="bt">
          <span className="gh"><PortalIcon name="cal" size={16} />{todayFormatted}</span>
          <Link className="bk" to="/approvals">Approvals ({totalApprovals})</Link>
        </div>
      </div>

      {/* Top Compliance / Operations Gate Banner */}
      <div className="bn2">
        <span className="ic" style={{ width: 52, height: 52, color: 'var(--a)' }}><PortalIcon name="shield" size={28} /></span>
        <div style={{ flex: 1, minWidth: 240 }}>
          <h3 style={{ fontSize: 17, margin: 0 }}>Department Compliance &amp; Work Summary Review</h3>
          <div className="s" style={{ marginTop: 3 }}>
            {Number(workSummaries.submitted_count ?? 0)} submitted work summary(s) and {Number(discrepancies.open_count ?? 0)} attendance discrepancy(s) in current window.
          </div>
        </div>
        <div style={{ minWidth: 190 }}>
          <div className="hd" style={{ margin: '0 0 6px' }}>
            <small>Team Present Today</small>
            <b>{attendancePct}% ({presentTotal}/{teamCount})</b>
          </div>
          <span className="bar"><i style={{ width: `${attendancePct}%` }} /></span>
        </div>
        <Link className="bk" to="/work-summary">Review Work Summaries →</Link>
      </div>

      {/* 4 Manager KPI cards */}
      <div className="r r4">
        <div className="c kc" style={{ '--k': G } as CSSProperties}>
          <span className="ic" style={{ width: 48, height: 48, color: G }}><PortalIcon name="users" size={24} /></span>
          <div style={{ minWidth: 0 }}>
            <small>Team Attendance</small>
            <b style={{ display: 'block', fontSize: 28, fontWeight: 800, lineHeight: 1.1 }}>{attendancePct}%</b>
            <small style={{ color: G }}>{presentTotal} of {teamCount} active today</small>
          </div>
          {sparkTrend.length >= 2 && (
            <div style={{ marginLeft: 'auto', width: 58, height: 34, flex: 'none' }}>
              <SparklineSvg values={sparkTrend} color={G} />
            </div>
          )}
        </div>

        <div className="c kc" style={{ '--k': B } as CSSProperties}>
          <span className="ic" style={{ width: 48, height: 48, color: B }}><PortalIcon name="folder" size={24} /></span>
          <div style={{ minWidth: 0 }}>
            <small>Active Projects</small>
            <b style={{ display: 'block', fontSize: 28, fontWeight: 800, lineHeight: 1.1 }}>{projectCount}</b>
            <small style={{ color: B }}>{Number(workload.assigned_employee_count ?? 0)} assigned member(s)</small>
          </div>
          <div style={{ marginLeft: 'auto', width: 52, height: 34, flex: 'none' }}>
            <svg viewBox="0 0 60 40" aria-hidden="true">
              {[14, 24, 34].map((h, i) => <rect key={h} x={4 + i * 20} y={40 - h} width="14" height={h} rx="3" fill={B} />)}
            </svg>
          </div>
        </div>

        <div className="c kc" style={{ '--k': R } as CSSProperties}>
          <span className="ic" style={{ width: 48, height: 48, color: R }}><PortalIcon name="ok" size={24} /></span>
          <div style={{ minWidth: 0 }}>
            <small>Overdue Tasks</small>
            <b style={{ display: 'block', fontSize: 28, fontWeight: 800, lineHeight: 1.1 }}>{overdueTaskCount}</b>
            <small style={{ color: R }}>{pendingReviewTasks} pending review</small>
          </div>
        </div>

        <div className="c kc" style={{ '--k': Y } as CSSProperties}>
          <span className="ic" style={{ width: 48, height: 48, color: Y }}><PortalIcon name="hourglass" size={24} /></span>
          <div style={{ minWidth: 0 }}>
            <small>Pending Approvals</small>
            <b style={{ display: 'block', fontSize: 28, fontWeight: 800, lineHeight: 1.1 }}>{totalApprovals}</b>
            <small>Leave ({Number(approvalsByCat.leave ?? 0)}) · WFH ({Number(approvalsByCat.wfh ?? 0)}) · OT ({Number(approvalsByCat.overtime ?? 0)})</small>
          </div>
        </div>
      </div>

      {/* 3-Column Manager Mosaic */}
      <div className="cl" style={{ '--w': '1.25fr 1fr 1fr' } as CSSProperties}>
        <div className="sk">
          <section className="c">
            <div className="hd">
              <h3><CardTitle icon="layers" title="Projects Overview" /></h3>
              <Link className="vd-link" to="/projects">View All Projects →</Link>
            </div>
            {teamProjects.length === 0 ? (
              <p className="dashboard-empty">{teamProjectQuery.isPending ? 'Loading projects…' : teamProjectQuery.isError ? 'Projects could not be loaded. Please retry from the Projects page.' : 'No projects currently visible in your Manager scope.'}</p>
            ) : (
              teamProjects.slice(0, 4).map((p, i) => {
                const pct = Math.min(100, Math.max(0, Number(p.completion_percent ?? 0)));
                const status = String(p.status ?? 'active');
                const tone = status === 'completed' || status === 'active' ? G : status === 'on_hold' ? Y : GY;
                return (
                  <div className="li" key={`${p.id ?? i}`} style={{ gridTemplateColumns: 'auto minmax(0,1fr) 68px auto', '--c': tone } as CSSProperties}>
                    <span className="ic" style={{ width: 32, height: 32 }}><PortalIcon name="layers" size={16} /></span>
                    <span>
                      <b>{String(p.name ?? `Project #${p.id ?? i + 1}`)}</b>
                      <small>{String(p.project_code ?? 'Scoped')}</small>
                    </span>
                    <span className="bar" style={{ width: '100%' }}><i style={{ width: `${pct}%` }} /></span>
                    <span className="pill">{formatEnumText(status)}</span>
                  </div>
                );
              })
            )}
          </section>

          <section className="c">
            <div className="hd">
              <h3><CardTitle icon="users" title={`My Team (${orgChartMembers.length > 0 ? orgChartMembers.length : teamCount})`} /></h3>
              <Link className="vd-link" to="/team">View Team →</Link>
            </div>
            {orgChartMembers.length === 0 ? (
              <p className="dashboard-empty">{orgChartQuery.isPending ? 'Loading team…' : orgChartQuery.isError ? 'Team could not be loaded. Please retry from the Team page.' : 'No direct or indirect reporting lines returned yet.'}</p>
            ) : (
              orgChartMembers.slice(0, 5).map((m, i) => {
                const empName = String(m.employee_name ?? m.name ?? `Employee ${i + 1}`);
                return (
                  <div className="li" key={`${empName}-${i}`} style={{ gridTemplateColumns: 'auto minmax(0,1fr) auto', '--c': G } as CSSProperties}>
                    <span className="av pr" style={{ background: AV_COLORS[i % AV_COLORS.length] }}>{initialsFromName(empName)}</span>
                    <span>
                      <b>{empName}</b>
                      <small>{String(m.designation_name ?? 'Team Member')}</small>
                    </span>
                    {typeof m.status === 'string' && m.status ? <span className="pill"><i />{formatEnumText(m.status)}</span> : null}
                  </div>
                );
              })
            )}
          </section>
        </div>

        <div className="sk">
          <section className="c">
            <div className="hd">
              <h3><CardTitle icon="bars" title="Team Attendance & Sessions" /></h3>
              <span className="gh" style={{ padding: '4px 12px', fontSize: 12 }}>Last 7 Days</span>
            </div>
            <StackedWorkBars days={stackedWeekDays} />
          </section>

          <section className="c">
            <div className="hd">
              <h3><CardTitle icon="bolt" title="Today's Highlights" /></h3>
            </div>
            {[
              { label: `${presentTotal} of ${teamCount} team members checked in`, tone: B, to: '/attendance' },
              { label: `${pendingReviewTasks} task(s) awaiting review`, tone: G, to: '/tasks' },
              { label: `${Number(approvalsByCat.overtime ?? 0)} overtime request(s) pending`, tone: Y, to: '/overtime' },
              { label: `${Number(approvalsByCat.leave ?? 0)} leave request(s) pending`, tone: P, to: '/leave' },
              { label: `${tcrPending} TCR submission(s) waiting for review`, tone: B, to: '/tcr' },
            ].map((h, i) => (
              <Link className="li" key={i} to={h.to} style={{ '--c': h.tone, textDecoration: 'none', color: 'var(--ink)' } as CSSProperties}>
                <span className="dot"><i /></span>
                <span><b>{h.label}</b></span>
                <small>›</small>
              </Link>
            ))}
          </section>
        </div>

        <div className="sk">
          <section className="c">
            <div className="hd">
              <h3><CardTitle icon="ok" title="Task Status" /></h3>
              <Link className="vd-link" to="/tasks">Tasks →</Link>
            </div>
            <DonutChart
              compact
              totalLabel={String(totalTasksForDonut)}
              subtitle="Tasks"
              segments={[
                { label: 'Completed', value: completedTasks, color: G },
                { label: 'In Progress', value: inProgressTasks, color: B },
                { label: 'Open / Pending', value: openTasks, color: Y },
                { label: 'Overdue', value: overdueTaskCount, color: R },
              ]}
            />
          </section>

          <section className="c">
            <div className="hd">
              <h3><CardTitle icon="clock" title="TCR Status" /></h3>
              <Link className="vd-link" to="/tcr">TCRs →</Link>
            </div>
            <DonutChart
              compact
              totalLabel={String(tcrTotalCount)}
              subtitle="TCRs"
              segments={[
                { label: 'Approved', value: tcrApproved, color: G },
                { label: 'Submitted', value: tcrSubmitted, color: B },
                { label: 'Draft', value: tcrDraft, color: Y },
                { label: 'Rejected', value: tcrRejected, color: R },
              ]}
            />
          </section>
        </div>
      </div>
    </div>
  );
}
