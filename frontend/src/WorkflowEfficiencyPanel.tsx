import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AnimatedCounter } from './AnimatedCounter';
import { ApiError, api } from './api';
import { formatSecondsClock } from './format';

/**
 * Workflow efficiency panel (spec-compliance worker 3): task completion
 * (work tasks + project tasks) vs tracked time, from
 * GET /api/v1/analytics/workflow-efficiency. Hierarchy-scoped server
 * side — Employee self, TL team, Manager subtree, Admin/HR org. This is
 * an efficiency report, not KPI scoring (KPI rules still pending).
 */

export type EfficiencyTasks = {
  assigned: number;
  completed: number;
  on_time: number;
  on_time_eligible: number;
  overdue: number;
  completion_rate_percent: number | null;
  on_time_rate_percent: number | null;
  avg_completion_seconds: number | null;
};

export type EfficiencyRow = {
  employee_id: number | null;
  employee_number: string;
  full_name: string;
  tasks: EfficiencyTasks;
  work_tasks: EfficiencyTasks;
  project_tasks: EfficiencyTasks;
  tracked: {
    active_seconds: number;
    idle_seconds: number;
    productive_seconds: number;
    verified_productive_seconds: number;
    worked_days: number;
    productivity_percent: number | null;
  };
  efficiency: {
    completed_per_productive_hour: number | null;
    productive_seconds_per_completed_task: number | null;
  };
};

export type EfficiencyTeamRow = {
  team_id: number;
  team_name: string;
  member_count: number;
  tasks: EfficiencyTasks;
  tracked: EfficiencyRow['tracked'];
  efficiency: EfficiencyRow['efficiency'];
};

export type WorkflowEfficiencyData = {
  from: string;
  to: string;
  asOf: string | null;
  employeeCount: number | null;
  employees: EfficiencyRow[];
  teams: EfficiencyTeamRow[];
  totals: Omit<EfficiencyRow, 'employee_id' | 'employee_number' | 'full_name'> | null;
  notes: string[];
};

function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

function asNumber(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value;
  if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value);
  return null;
}

function tasksBlock(value: unknown): EfficiencyTasks {
  const record = asRecord(value);
  return {
    assigned: asNumber(record.assigned) ?? 0,
    completed: asNumber(record.completed) ?? 0,
    on_time: asNumber(record.on_time) ?? 0,
    on_time_eligible: asNumber(record.on_time_eligible) ?? 0,
    overdue: asNumber(record.overdue) ?? 0,
    completion_rate_percent: asNumber(record.completion_rate_percent),
    on_time_rate_percent: asNumber(record.on_time_rate_percent),
    avg_completion_seconds: asNumber(record.avg_completion_seconds),
  };
}

function trackedBlock(value: unknown): EfficiencyRow['tracked'] {
  const record = asRecord(value);
  return {
    active_seconds: asNumber(record.active_seconds) ?? 0,
    idle_seconds: asNumber(record.idle_seconds) ?? 0,
    productive_seconds: asNumber(record.productive_seconds) ?? 0,
    verified_productive_seconds: asNumber(record.verified_productive_seconds) ?? 0,
    worked_days: asNumber(record.worked_days) ?? 0,
    productivity_percent: asNumber(record.productivity_percent),
  };
}

function efficiencyBlock(value: unknown): EfficiencyRow['efficiency'] {
  const record = asRecord(value);
  return {
    completed_per_productive_hour: asNumber(record.completed_per_productive_hour),
    productive_seconds_per_completed_task: asNumber(record.productive_seconds_per_completed_task),
  };
}

function aggregateBlock(value: unknown): WorkflowEfficiencyData['totals'] {
  const record = asRecord(value);
  if (Object.keys(record).length === 0) return null;
  return {
    tasks: tasksBlock(record.tasks),
    work_tasks: tasksBlock(record.work_tasks),
    project_tasks: tasksBlock(record.project_tasks),
    tracked: trackedBlock(record.tracked),
    efficiency: efficiencyBlock(record.efficiency),
  };
}

export function workflowEfficiencyFromResponse(payload: unknown): WorkflowEfficiencyData | null {
  const data = asRecord(asRecord(payload).data ?? payload);
  if (Object.keys(data).length === 0) return null;
  const period = asRecord(data.period);
  const scope = asRecord(data.scope);
  const employeesRaw = Array.isArray(data.employees) ? data.employees : [];
  const teamsRaw = Array.isArray(data.teams) ? data.teams : [];
  return {
    from: typeof period.from === 'string' ? period.from : '',
    to: typeof period.to === 'string' ? period.to : '',
    asOf: typeof period.as_of === 'string' ? period.as_of : null,
    employeeCount: asNumber(scope.employee_count),
    employees: employeesRaw.map((entry) => {
      const record = asRecord(entry);
      const aggregate = aggregateBlock(record);
      return {
        employee_id: asNumber(record.employee_id),
        employee_number: typeof record.employee_number === 'string' ? record.employee_number : '',
        full_name: typeof record.full_name === 'string' && record.full_name !== ''
          ? record.full_name
          : `Employee #${record.employee_id ?? '—'}`,
        tasks: aggregate?.tasks ?? tasksBlock(null),
        work_tasks: aggregate?.work_tasks ?? tasksBlock(null),
        project_tasks: aggregate?.project_tasks ?? tasksBlock(null),
        tracked: aggregate?.tracked ?? trackedBlock(null),
        efficiency: aggregate?.efficiency ?? efficiencyBlock(null),
      };
    }),
    teams: teamsRaw.map((entry) => {
      const record = asRecord(entry);
      const aggregate = aggregateBlock(record);
      return {
        team_id: asNumber(record.team_id) ?? 0,
        team_name: typeof record.team_name === 'string' ? record.team_name : 'Team',
        member_count: asNumber(record.member_count) ?? 0,
        tasks: aggregate?.tasks ?? tasksBlock(null),
        tracked: aggregate?.tracked ?? trackedBlock(null),
        efficiency: aggregate?.efficiency ?? efficiencyBlock(null),
      };
    }),
    totals: aggregateBlock(data.totals),
    notes: (Array.isArray(data.notes) ? data.notes : []).filter(
      (note): note is string => typeof note === 'string',
    ),
  };
}

export function monthPeriod(month: string): { from: string; to: string } {
  const year = Number(month.slice(0, 4));
  const monthNumber = Number(month.slice(5, 7));
  const lastDay = new Date(Date.UTC(year, monthNumber, 0)).getUTCDate();
  return { from: `${month}-01`, to: `${month}-${String(lastDay).padStart(2, '0')}` };
}

export function workflowEfficiencyUrl(month: string, employeeId?: number | null): string {
  const { from, to } = monthPeriod(month);
  const params = new URLSearchParams({ from, to });
  if (typeof employeeId === 'number' && Number.isInteger(employeeId) && employeeId > 0) {
    params.set('employee_id', String(employeeId));
  }
  return `/api/v1/analytics/workflow-efficiency?${params.toString()}`;
}

export function workflowEfficiencyExportUrl(month: string, format: 'csv' | 'xlsx' | 'pdf', employeeId?: number | null): string {
  const { from, to } = monthPeriod(month);
  const params = new URLSearchParams({ from, to, format });
  if (typeof employeeId === 'number' && Number.isInteger(employeeId) && employeeId > 0) {
    params.set('employee_id', String(employeeId));
  }
  return `/api/v1/analytics/workflow-efficiency/export?${params.toString()}`;
}

export function formatAvgCompletion(seconds: number | null): string {
  if (seconds === null) return '—';
  if (seconds < 3600) return `${Math.round(seconds / 60)}m`;
  if (seconds < 86400) return `${(seconds / 3600).toFixed(1)}h`;
  return `${(seconds / 86400).toFixed(1)}d`;
}

function pct(value: number | null): string {
  return value === null ? '—' : `${value}%`;
}

export function WorkflowEfficiencyPanel({ month, employeeId }: { month: string; employeeId?: number | null }) {
  const query = useQuery({
    queryKey: ['workflow-efficiency', month, employeeId ?? 'scope'],
    queryFn: () => api<{ data?: unknown }>(workflowEfficiencyUrl(month, employeeId)),
    staleTime: 60_000,
    retry: false,
  });
  const report = useMemo(() => workflowEfficiencyFromResponse(query.data), [query.data]);
  const totals = report?.totals ?? null;

  return (
    <section className="c anim-card-in" aria-label="Workflow efficiency">
      <div className="hd">
        <h3>Workflow efficiency — tasks vs tracked time</h3>
        <span className="role-inline">
          <a className="secondary-button" href={workflowEfficiencyExportUrl(month, 'xlsx', employeeId)}>Export XLSX</a>
          <a className="secondary-button" href={workflowEfficiencyExportUrl(month, 'pdf', employeeId)}>Export PDF</a>
          <a className="secondary-button" href={workflowEfficiencyExportUrl(month, 'csv', employeeId)}>Export CSV</a>
        </span>
      </div>
      <p className="form-note">
        Assigned = task created in the month (work tasks + project tasks). Efficiency only — not a KPI score;
        KPI rules are still pending Director approval.
      </p>

      {query.isPending && <p role="status" className="dashboard-empty">Loading workflow efficiency…</p>}
      {query.isError && (
        <div role="alert" className="status error status-action-row">
          <span>
            {query.error instanceof ApiError && query.error.status === 404
              ? 'Workflow efficiency is not available for this scope.'
              : 'Workflow efficiency could not be loaded. Try again.'}
          </span>
          <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry</button>
        </div>
      )}
      {!query.isPending && !query.isError && report && report.employees.length === 0 && (
        <p className="dashboard-empty">No employees in scope for this period.</p>
      )}

      {totals && (
        <div className="r seconds-grid" aria-label="Workflow efficiency totals">
          <div className="gv gv--sm stat-card">
            <small>Tasks assigned</small>
            <b><AnimatedCounter value={totals.tasks.assigned} /></b>
            <small>{totals.work_tasks.assigned} work · {totals.project_tasks.assigned} project</small>
          </div>
          <div className="gv gv--sm stat-card">
            <small>Completed</small>
            <b><AnimatedCounter value={totals.tasks.completed} /></b>
            <small>{pct(totals.tasks.completion_rate_percent)} completion</small>
          </div>
          <div className="gv gv--sm stat-card">
            <small>On time</small>
            <b>{pct(totals.tasks.on_time_rate_percent)}</b>
            <small>{totals.tasks.on_time}/{totals.tasks.on_time_eligible} eligible</small>
          </div>
          <div className="gv gv--sm stat-card">
            <small>Overdue</small>
            <b><AnimatedCounter value={totals.tasks.overdue} /></b>
            <small>as of {report?.asOf ?? 'period end'}</small>
          </div>
          <div className="gv gv--sm stat-card">
            <small>Avg completion</small>
            <b>{formatAvgCompletion(totals.tasks.avg_completion_seconds)}</b>
            <small>created → completed</small>
          </div>
          <div className="gv gv--sm stat-card">
            <small>Productive time</small>
            <b><AnimatedCounter value={totals.tracked.productive_seconds} format={(n) => formatSecondsClock(Math.round(n))} /></b>
            <small>{totals.efficiency.completed_per_productive_hour ?? '—'} tasks / productive hour</small>
          </div>
        </div>
      )}

      {report && report.employees.length > 0 && (
        <div className="employee-table-wrap">
          <table>
            <thead>
              <tr>
                <th>Employee</th><th>Assigned</th><th>Completed</th><th>On time</th><th>Overdue</th>
                <th>Avg completion</th><th>Active</th><th>Productive</th><th>Tasks / prod. hour</th>
              </tr>
            </thead>
            <tbody>
              {report.employees.map((row) => (
                <tr key={String(row.employee_id ?? row.full_name)}>
                  <td>{row.full_name}{row.employee_number ? ` (${row.employee_number})` : ''}</td>
                  <td>{row.tasks.assigned}</td>
                  <td>{row.tasks.completed} ({pct(row.tasks.completion_rate_percent)})</td>
                  <td>{row.tasks.on_time}/{row.tasks.on_time_eligible} ({pct(row.tasks.on_time_rate_percent)})</td>
                  <td>{row.tasks.overdue}</td>
                  <td>{formatAvgCompletion(row.tasks.avg_completion_seconds)}</td>
                  <td>{formatSecondsClock(row.tracked.active_seconds)}</td>
                  <td>{formatSecondsClock(row.tracked.productive_seconds)}</td>
                  <td>{row.efficiency.completed_per_productive_hour ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {report && report.teams.length > 0 && (
        <>
          <h4>Team efficiency</h4>
          <div className="employee-table-wrap">
            <table>
              <thead>
                <tr><th>Team</th><th>Members</th><th>Assigned</th><th>Completed</th><th>Overdue</th><th>Productive</th><th>Tasks / prod. hour</th></tr>
              </thead>
              <tbody>
                {report.teams.map((team) => (
                  <tr key={team.team_id}>
                    <td>{team.team_name}</td>
                    <td>{team.member_count}</td>
                    <td>{team.tasks.assigned}</td>
                    <td>{team.tasks.completed} ({pct(team.tasks.completion_rate_percent)})</td>
                    <td>{team.tasks.overdue}</td>
                    <td>{formatSecondsClock(team.tracked.productive_seconds)}</td>
                    <td>{team.efficiency.completed_per_productive_hour ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </>
      )}
      {report?.notes.map((note) => <p key={note} className="status">{note}</p>)}
    </section>
  );
}
