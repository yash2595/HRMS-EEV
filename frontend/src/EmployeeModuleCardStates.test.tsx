// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmployeeWorkspacePage } from './EmployeeWorkspacePages';
import type { CurrentUser } from './api';

vi.mock('./auth', () => ({
  captureLoginLocation: vi.fn(async () => ({ latitude: 0, longitude: 0, accuracy_meters: 20, captured_at: new Date().toISOString() })),
  formatLocationCaptureError: vi.fn(() => 'Location unavailable.'),
}));

const find = (text: RegExp) => screen.findByText(text, {}, { timeout: 15_000 });

// Separate file from EmployeeWorkspaceQueryStates.test.tsx on purpose:
// that suite's pending test leaves hanging GETs in api.ts's in-flight
// dedupe map (e.g. /api/v1/leave/balances), which would wedge these
// page queries forever. Module isolation per file keeps maps apart.

describe('employee module cards pending/error states (no false empty)', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  const user = {
    id: 7,
    name: 'Test Employee',
    email: 'test@example.com',
    workspaces: [],
    active_workspace: null,
    employee: { id: 11, employee_number: 'EEV-11', designation: null, department: null, office_id: null, office: null },
  } as unknown as CurrentUser;

  function renderPage(label: string, path: string) {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <MemoryRouter>
        <QueryClientProvider client={queryClient}>
          <EmployeeWorkspacePage item={{ label, path }} user={user} role="Employee" />
        </QueryClientProvider>
      </MemoryRouter>,
    );
  }

  const failAll = () => vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
    new Response(JSON.stringify({ message: 'boom' }), { status: 500, headers: { 'Content-Type': 'application/json' } }));
  const hangAll = () => vi.spyOn(globalThis, 'fetch').mockImplementation(() => new Promise<Response>(() => undefined));

  it('leave page: nav description under heading; failed leave-types is error + Retry, never "No leave types"', { timeout: 20_000 }, async () => {
    failAll();
    renderPage('Leave', '/leave');
    expect(screen.getByRole('heading', { name: 'Leave' })).toBeTruthy();
    expect(screen.getByText('Apply for leave and see how much leave you have left.')).toBeTruthy();
    expect(await find(/Leave types could not be loaded/)).toBeTruthy();
    expect(screen.getAllByRole('button', { name: 'Retry' }).length).toBeGreaterThan(0);
    expect(screen.queryByText(/No leave types available/)).toBeNull();
  });

  it('salary page: failed salary-documents is error + Retry, never "no documents"', { timeout: 20_000 }, async () => {
    failAll();
    renderPage('Salary', '/salary');
    expect(await find(/Salary documents could not be loaded/)).toBeTruthy();
    expect(screen.getAllByRole('button', { name: 'Retry' }).length).toBeGreaterThan(0);
    expect(screen.queryByText(/No available salary slips/)).toBeNull();
  });

  it('leave calendar: failed calendar is error + Retry, never an empty month', { timeout: 20_000 }, async () => {
    failAll();
    renderPage('Leave Calendar', '/leave-calendar');
    expect(await find(/The leave calendar could not be loaded/)).toBeTruthy();
    expect(screen.getAllByRole('button', { name: 'Retry' }).length).toBeGreaterThan(0);
    expect(screen.queryByText(/No scheduled events or leaves/)).toBeNull();
  });

  it('while pending, leave/salary/calendar cards show Loading…, never false empty', { timeout: 20_000 }, () => {
    hangAll();
    renderPage('Leave', '/leave');
    expect(screen.getByText(/Loading leave types…/)).toBeTruthy();
    expect(screen.queryByText(/No leave types available/)).toBeNull();
    cleanup();
    renderPage('Salary', '/salary');
    expect(screen.getByText(/Loading salary documents…/)).toBeTruthy();
    expect(screen.queryByText(/No available salary slips/)).toBeNull();
    cleanup();
    renderPage('Leave Calendar', '/leave-calendar');
    expect(screen.getByText(/Loading calendar…/)).toBeTruthy();
    expect(screen.queryByText(/No scheduled events or leaves/)).toBeNull();
  });
});
