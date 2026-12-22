// @vitest-environment jsdom
import { createElement } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { comparisonFromResponse, departmentsComparisonUrl, ProductivityComparisonPage, teamsComparisonUrl } from './ProductivityComparisonPage';

describe('productivity comparison helpers', () => {
  it('builds the team and department endpoint URLs with the YYYY-MM month', () => {
    expect(teamsComparisonUrl('2026-12')).toBe('/api/v1/analytics/teams?month=2026-12');
    expect(departmentsComparisonUrl('2026-12')).toBe('/api/v1/analytics/departments?month=2026-12');
  });

  it('normalises a team comparison response in the real backend shape', () => {
    const parsed = comparisonFromResponse({
      data: {
        month: '2026-12',
        from: '2026-12-01',
        to: '2026-12-31',
        timezone: 'Asia/Kolkata',
        rows: [
          { team_id: 1, team_name: 'Alpha', team_code: 'ALPHA', department_id: 2, department_name: 'Engineering', member_count: 2, active_seconds: 3000, idle_seconds: 661, productive_seconds: 3006, verified_productive_seconds: 3000, break_seconds: 0, worked_days: 2, productivity_percent: 82, rank: 1, skipped: null },
          { team_id: 2, team_name: 'Beta', team_code: 'BETA', department_id: 3, department_name: 'Support', member_count: 1, active_seconds: 1500, idle_seconds: 2100, productive_seconds: 1500, verified_productive_seconds: 1500, break_seconds: 0, worked_days: 1, productivity_percent: 42, rank: 2, skipped: null },
        ],
        organization_productivity_percent: 62,
        organization_active_seconds: 4500,
        organization_idle_seconds: 2761,
        basis: 'completed_sessions',
        note: null,
      },
    });
    expect(parsed?.month).toBe('2026-12');
    expect(parsed?.rows).toHaveLength(2);
    expect(parsed?.rows[0].name).toBe('Alpha');
    expect(parsed?.rows[0].productivityPercent).toBe(82);
    expect(parsed?.rows[0].rank).toBe(1);
    expect(parsed?.rows[1].productivityPercent).toBe(42);
    expect(parsed?.organizationProductivityPercent).toBe(62);
    expect(parsed?.note).toBeNull();
  });

  it('normalises a department comparison response and an empty employee view', () => {
    const parsed = comparisonFromResponse({
      data: {
        month: '2026-12',
        rows: [
          { department_id: 2, department_name: 'Engineering', department_code: 'ENG', employee_count: 5, active_seconds: 9000, idle_seconds: 1000, productive_seconds: 8900, verified_productive_seconds: 8800, break_seconds: 100, worked_days: 5, productivity_percent: 90, rank: 1, skipped: null },
        ],
        organization_productivity_percent: 90,
        organization_active_seconds: 9000,
        organization_idle_seconds: 1000,
        basis: 'completed_sessions',
        note: null,
      },
    });
    expect(parsed?.rows[0].name).toBe('Engineering');
    expect(parsed?.rows[0].memberCount).toBe(5);

    const empty = comparisonFromResponse({
      data: { month: '2026-12', rows: [], organization_productivity_percent: null, organization_active_seconds: 0, organization_idle_seconds: 0, basis: 'completed_sessions', note: 'No teams are visible to this account.' },
    });
    expect(empty?.rows).toHaveLength(0);
    expect(empty?.organizationProductivityPercent).toBeNull();
    expect(empty?.note).toContain('No teams are visible');
  });

  it('returns null for an empty payload', () => {
    expect(comparisonFromResponse({})).toBeNull();
    expect(comparisonFromResponse(null)).toBeNull();
  });
});

describe('ProductivityComparisonPage partial failure', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  function renderPage() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(createElement(QueryClientProvider, { client: queryClient }, createElement(ProductivityComparisonPage)));
  }

  it('shows departments and a team error when only the teams endpoint fails', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/analytics/departments')) {
        return new Response(JSON.stringify({
          data: {
            month: '2026-12',
            rows: [{ department_id: 2, department_name: 'Engineering', department_code: 'ENG', employee_count: 5, active_seconds: 9000, idle_seconds: 1000, productive_seconds: 8900, worked_days: 5, productivity_percent: 90, rank: 1 }],
            organization_productivity_percent: 90, organization_active_seconds: 9000, organization_idle_seconds: 1000, note: null,
          },
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      return new Response(JSON.stringify({ message: 'Server error' }), { status: 500, headers: { 'Content-Type': 'application/json' } });
    });
    renderPage();
    expect(await screen.findByText(/Engineering \(ENG\)/)).toBeTruthy();
    expect(await screen.findByText(/Team comparison could not be loaded/)).toBeTruthy();
    expect(screen.getByRole('button', { name: /Retry team comparison/i })).toBeTruthy();
    expect(screen.queryByText(/Department comparison could not be loaded/)).toBeNull();
  });

  it('shows teams and a department error when only the departments endpoint fails', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/analytics/teams')) {
        return new Response(JSON.stringify({
          data: {
            month: '2026-12',
            rows: [{ team_id: 1, team_name: 'Alpha', team_code: 'ALPHA', member_count: 2, active_seconds: 3000, idle_seconds: 661, productive_seconds: 3006, worked_days: 2, productivity_percent: 82, rank: 1 }],
            organization_productivity_percent: 82, organization_active_seconds: 3000, organization_idle_seconds: 661, note: null,
          },
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      return new Response(JSON.stringify({ message: 'Server error' }), { status: 500, headers: { 'Content-Type': 'application/json' } });
    });
    renderPage();
    expect(await screen.findByText(/Alpha \(ALPHA\)/)).toBeTruthy();
    expect(await screen.findByText(/Department comparison could not be loaded/)).toBeTruthy();
    expect(screen.getByRole('button', { name: /Retry department comparison/i })).toBeTruthy();
  });
});
