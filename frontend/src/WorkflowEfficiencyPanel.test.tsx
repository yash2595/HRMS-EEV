// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  WorkflowEfficiencyPanel,
  formatAvgCompletion,
  monthPeriod,
  workflowEfficiencyExportUrl,
  workflowEfficiencyFromResponse,
  workflowEfficiencyUrl,
} from './WorkflowEfficiencyPanel';

const payload = {
  data: {
    period: { from: '2026-11-01', to: '2026-11-30', timezone: 'Asia/Kolkata', as_of: '2026-11-30' },
    scope: { employee_id: null, team_id: null, employee_count: 2 },
    employees: [{
      employee_id: 5, employee_number: 'EEV-5', full_name: 'Asha Rao',
      tasks: { assigned: 6, completed: 3, on_time: 2, on_time_eligible: 3, overdue: 2, completion_rate_percent: 50, on_time_rate_percent: 67, avg_completion_seconds: 403200 },
      work_tasks: { assigned: 4, completed: 2, on_time: 1, on_time_eligible: 2, overdue: 1, completion_rate_percent: 50, on_time_rate_percent: 50, avg_completion_seconds: 302400 },
      project_tasks: { assigned: 2, completed: 1, on_time: 1, on_time_eligible: 1, overdue: 1, completion_rate_percent: 50, on_time_rate_percent: 100, avg_completion_seconds: 604800 },
      tracked: { active_seconds: 1800, idle_seconds: 361, productive_seconds: 1806, verified_productive_seconds: 1800, worked_days: 1, productivity_percent: 83 },
      efficiency: { completed_per_productive_hour: 5.98, productive_seconds_per_completed_task: 602 },
    }],
    teams: [{
      team_id: 9, team_name: 'Alpha', member_count: 2,
      tasks: { assigned: 7, completed: 4, on_time: 2, on_time_eligible: 3, overdue: 2, completion_rate_percent: 57, on_time_rate_percent: 67, avg_completion_seconds: 300000 },
      work_tasks: { assigned: 4, completed: 2, on_time: 1, on_time_eligible: 2, overdue: 1, completion_rate_percent: 50, on_time_rate_percent: 50, avg_completion_seconds: 302400 },
      project_tasks: { assigned: 3, completed: 2, on_time: 1, on_time_eligible: 1, overdue: 1, completion_rate_percent: 67, on_time_rate_percent: 100, avg_completion_seconds: 300000 },
      tracked: { active_seconds: 1800, idle_seconds: 361, productive_seconds: 1806, verified_productive_seconds: 1800, worked_days: 1, productivity_percent: 83 },
      efficiency: { completed_per_productive_hour: 7.97, productive_seconds_per_completed_task: 452 },
    }],
    totals: {
      tasks: { assigned: 7, completed: 4, on_time: 2, on_time_eligible: 3, overdue: 2, completion_rate_percent: 57, on_time_rate_percent: 67, avg_completion_seconds: 300000 },
      work_tasks: { assigned: 4, completed: 2, on_time: 1, on_time_eligible: 2, overdue: 1, completion_rate_percent: 50, on_time_rate_percent: 50, avg_completion_seconds: 302400 },
      project_tasks: { assigned: 3, completed: 2, on_time: 1, on_time_eligible: 1, overdue: 1, completion_rate_percent: 67, on_time_rate_percent: 100, avg_completion_seconds: 300000 },
      tracked: { active_seconds: 1800, idle_seconds: 361, productive_seconds: 1806, verified_productive_seconds: 1800, worked_days: 1, productivity_percent: 83 },
      efficiency: { completed_per_productive_hour: 7.97, productive_seconds_per_completed_task: 452 },
    },
    notes: ['Efficiency figures only — this is not a KPI score; KPI rules are still pending Director approval.'],
  },
};

describe('workflow efficiency panel', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('parses the report payload exactly', () => {
    const report = workflowEfficiencyFromResponse(payload);
    expect(report?.from).toBe('2026-11-01');
    expect(report?.employees[0].tasks).toMatchObject({ assigned: 6, completed: 3, overdue: 2, avg_completion_seconds: 403200 });
    expect(report?.employees[0].tracked.productive_seconds).toBe(1806);
    expect(report?.employees[0].efficiency.completed_per_productive_hour).toBe(5.98);
    expect(report?.teams[0].team_name).toBe('Alpha');
    expect(report?.totals?.tasks.assigned).toBe(7);
    expect(workflowEfficiencyFromResponse(null)).toBeNull();
    expect(workflowEfficiencyFromResponse({ data: {} })).toBeNull();
  });

  it('builds period, report and export URLs', () => {
    expect(monthPeriod('2026-02')).toEqual({ from: '2026-02-01', to: '2026-02-28' });
    expect(monthPeriod('2026-12')).toEqual({ from: '2026-12-01', to: '2026-12-31' });
    expect(workflowEfficiencyUrl('2026-11')).toBe('/api/v1/analytics/workflow-efficiency?from=2026-11-01&to=2026-11-30');
    expect(workflowEfficiencyUrl('2026-11', 5)).toContain('employee_id=5');
    expect(workflowEfficiencyExportUrl('2026-11', 'xlsx')).toBe(
      '/api/v1/analytics/workflow-efficiency/export?from=2026-11-01&to=2026-11-30&format=xlsx',
    );
    expect(formatAvgCompletion(403200)).toBe('4.7d');
    expect(formatAvgCompletion(7200)).toBe('2.0h');
    expect(formatAvgCompletion(null)).toBe('—');
  });

  it('renders employee + team rows, totals and export links', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
      new Response(JSON.stringify(payload), { status: 200, headers: { 'Content-Type': 'application/json' } }));
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <QueryClientProvider client={queryClient}>
        <WorkflowEfficiencyPanel month="2026-11" />
      </QueryClientProvider>,
    );
    expect(await screen.findByText(/Asha Rao/)).toBeTruthy();
    expect(screen.getByText('Alpha')).toBeTruthy();
    expect(screen.getByText('Team efficiency')).toBeTruthy();
    expect(document.body.textContent).toContain('not a KPI score');
    const exportLinks = screen.getAllByText(/Export (XLSX|PDF|CSV)/).map((el) => el.getAttribute('href'));
    expect(exportLinks).toEqual([
      '/api/v1/analytics/workflow-efficiency/export?from=2026-11-01&to=2026-11-30&format=xlsx',
      '/api/v1/analytics/workflow-efficiency/export?from=2026-11-01&to=2026-11-30&format=pdf',
      '/api/v1/analytics/workflow-efficiency/export?from=2026-11-01&to=2026-11-30&format=csv',
    ]);
  });
});
