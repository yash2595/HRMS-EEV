import { describe, expect, it } from 'vitest';
import { currentMonthIst, formatDeltaPct, isMonthParam, monthlyAnalyticsFromResponse, monthlyAnalyticsUrl, monthLabel } from './MonthlyAnalyticsPage';

describe('monthly analytics helpers', () => {
  it('builds the monthly endpoint URL with the YYYY-MM month and optional employee filter', () => {
    expect(monthlyAnalyticsUrl('2026-12')).toBe('/api/v1/analytics/monthly?month=2026-12');
    expect(monthlyAnalyticsUrl('2026-12', 7)).toBe('/api/v1/analytics/monthly?month=2026-12&employee_id=7');
    expect(monthlyAnalyticsUrl('2026-12', null)).toBe('/api/v1/analytics/monthly?month=2026-12');
  });

  it('validates YYYY-MM month params', () => {
    expect(isMonthParam('2026-12')).toBe(true);
    expect(isMonthParam('2026-13')).toBe(false);
    expect(isMonthParam('2026-1')).toBe(false);
    expect(isMonthParam('12-2026')).toBe(false);
  });

  it('labels months and formats previous-month deltas', () => {
    expect(monthLabel('2026-12')).toBe('December 2026');
    expect(monthLabel('2026-11')).toBe('November 2026');
    expect(formatDeltaPct(13)).toBe('+13.0%');
    expect(formatDeltaPct(-1.05)).toBe('−1.1%');
    expect(formatDeltaPct(0)).toBe('0.0%');
    expect(formatDeltaPct(null)).toBe('—');
    expect(formatDeltaPct(undefined)).toBe('—');
  });

  it('returns the current month in Asia/Kolkata', () => {
    expect(currentMonthIst(new Date('2026-12-12T10:00:00Z'))).toBe('2026-12');
  });

  it('normalises a full monthly response in the real backend shape', () => {
    const parsed = monthlyAnalyticsFromResponse({
      data: {
        month: '2026-12',
        timezone: 'Asia/Kolkata',
        scope: { type: 'team', employee_id: null, team_id: 1, department_id: null, employee_count: 2 },
        days: [
          { date: '2026-12-11', gross_seconds: 2167, active_seconds: 1800, idle_seconds: 361, productive_seconds: 1806, verified_productive_seconds: 1800, break_seconds: 0, unknown_seconds: 6, lock_seconds: 0, worked: true, productivity_percent: 83 },
          { date: '2026-12-12', gross_seconds: 3900, active_seconds: 3600, idle_seconds: 0, productive_seconds: 3600, verified_productive_seconds: 3600, break_seconds: 300, unknown_seconds: 0, lock_seconds: 0, worked: true, productivity_percent: 100 },
        ],
        totals: { gross_seconds: 6067, active_seconds: 5400, idle_seconds: 361, productive_seconds: 5406, verified_productive_seconds: 5400, break_seconds: 300, unknown_seconds: 6, lock_seconds: 0, worked_days: 2, productivity_percent: 94 },
        averages: {
          per_worked_day: { active_seconds: 2700, idle_seconds: 181, productive_seconds: 2703, break_seconds: 150 },
          per_calendar_day: { active_seconds: 174, productive_seconds: 174 },
        },
        previous_month: { month: '2026-11', totals: { productive_seconds: 4800 }, delta_percent: { productive_seconds: 13, productivity_percent_points: 2 } },
        weekly: { week_start: '2026-12-07', week_end: '2026-12-13', score: 83, productive_seconds: 1806, active_seconds: 1800, idle_seconds: 361, worked_days: 1 },
        basis: 'completed_sessions',
        notes: ['Only completed (clocked-out) sessions are counted; an open session today appears after clock-out.'],
        employees: {
          rows: [
            { employee_id: 3, employee_number: 'EEV-003', full_name: 'Demo Employee', department_id: 2, active_seconds: 1800, idle_seconds: 361, productive_seconds: 1806, verified_productive_seconds: 1800, break_seconds: 0, unknown_seconds: 6, worked_days: 1, productivity_percent: 83, rank: 2 },
            { employee_id: 4, employee_number: 'EEV-004', full_name: 'Second Employee', department_id: 2, active_seconds: 3600, idle_seconds: 0, productive_seconds: 3600, verified_productive_seconds: 3600, break_seconds: 0, unknown_seconds: 0, worked_days: 1, productivity_percent: 100, rank: 1 },
          ],
          team_average_productivity_percent: 92,
          department_average_productivity_percent: 90,
          note: null,
        },
      },
    });
    expect(parsed?.month).toBe('2026-12');
    expect(parsed?.scopeType).toBe('team');
    expect(parsed?.scopeEmployeeCount).toBe(2);
    expect(parsed?.days).toHaveLength(2);
    expect(parsed?.days[0]).toEqual({ date: '2026-12-11', gross_seconds: 2167, active_seconds: 1800, idle_seconds: 361, productive_seconds: 1806, verified_productive_seconds: 1800, break_seconds: 0, unknown_seconds: 6, lock_seconds: 0, worked_days: null, productivity_percent: 83, worked: true });
    expect(parsed?.totals?.productive_seconds).toBe(5406);
    expect(parsed?.totals?.worked_days).toBe(2);
    expect(parsed?.averagesPerWorkedDay?.productive_seconds).toBe(2703);
    expect(parsed?.averagesPerCalendarDay?.productive_seconds).toBe(174);
    expect(parsed?.previousMonth).toBe('2026-11');
    expect(parsed?.previousMonthDeltaProductivePct).toBe(13);
    expect(parsed?.previousMonthDeltaPoints).toBe(2);
    expect(parsed?.weeklyScore).toBe(83);
    expect(parsed?.weeklyWeekStart).toBe('2026-12-07');
    expect(parsed?.teamRows).toHaveLength(2);
    expect(parsed?.teamRows[0]?.name).toBe('Demo Employee');
    expect(parsed?.teamRows[0]?.rank).toBe(2);
    expect(parsed?.teamAverageProductivity).toBe(92);
    expect(parsed?.departmentAverageProductivity).toBe(90);
    expect(parsed?.basis).toBe('completed_sessions');
    expect(parsed?.notes).toHaveLength(1);
  });

  it('degrades to an empty-but-valid shape when the backend returns a subset', () => {
    const parsed = monthlyAnalyticsFromResponse({ data: { month: '2026-12', days: [] } });
    expect(parsed?.days).toEqual([]);
    expect(parsed?.totals).toBeNull();
    expect(parsed?.weeklyScore).toBeNull();
    expect(parsed?.teamRows).toEqual([]);
    expect(monthlyAnalyticsFromResponse({})).toBeNull();
    expect(monthlyAnalyticsFromResponse(null)).toBeNull();
  });
});
