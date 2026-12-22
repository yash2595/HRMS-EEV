// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ManagerProjectFinance, ProjectAllocationManager } from './RoleWorkspacePages';

function json(data: unknown, status = 200) {
  return new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });
}

function renderWithQuery(ui: React.ReactNode, entry = '/finance?project_id=5') {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <MemoryRouter initialEntries={[entry]}>
      <QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>
    </MemoryRouter>,
  );
}

const financeReport = {
  data: {
    currency: 'INR',
    project: { name: 'Alpha', code: 'PRJ-5' },
    period: { from: null, to: null },
    work_completed_percent: 40,
    over_budget: false,
    contract_value: '100000.00',
    approved_budget: '80000.00',
    earned_revenue: '50000.00',
    invoiced_revenue: '30000.00',
    cash_received: '20000.00',
    outstanding_receivables: '10000.00',
    employee_cost: '15000.00',
    fixed_expenses: '5000.00',
    vendor_expenses: '4000.00',
    other_expenses: '0.00',
    total_project_cost: '24000.00',
    profit: '26000.00',
    profit_margin_percent: '52.00',
    budget_utilization_percent: '30.00',
    receivables_aging: { bucket_0_30: '10000.00', bucket_31_60: '0.00', bucket_61_plus: '0.00' },
  },
};

function mockFinanceFetch(detailsStatus = 200) {
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    if (url.includes('/finance/details')) {
      if (detailsStatus !== 200) return json({ message: 'Details unavailable' }, detailsStatus);
      return json({
        data: {
          revenue_records: [{ id: 1, recognized_on: '2026-12-01', revenue_type: 'earned', amount: '50000.00', description: 'Milestone 1', status: 'approved' }],
          invoices: [{ id: 2, invoice_number: 'INV-1', issued_on: '2026-12-02', due_on: '2026-12-17', amount_before_tax: '30000.00', tax_amount: '5400.00', status: 'issued' }],
          payments: [],
          expenses: [{ id: 3, expense_date: '2026-12-03', category_name: 'Hosting', vendor_name: 'CloudCo', description: 'Server bill', amount: '4000.00', approval_status: 'approved', payment_status: 'unpaid', cost_class: 'vendor' }],
          employee_costs: [],
          unallocated_tcr_entries: [],
          unallocated_shared_expenses: [],
        },
      });
    }
    if (url.includes('/projects/5/finance')) return json(financeReport);
    if (url.includes('/finance/expense-categories')) return json({ data: [{ id: 1, name: 'Rent', cost_class: 'fixed', allocation_method: 'equal' }] });
    if (url.includes('/finance/vendors')) return json({ data: [] });
    if (url.includes('/api/v1/projects')) return json({ data: [{ id: 5, name: 'Alpha', code: 'PRJ-5' }] });
    return json({ message: `Unhandled ${url}` }, 500);
  });
}

describe('ManagerProjectFinance redesign', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('shows revenue drill-down, invoice due/total, all export formats and safe budget form', async () => {
    mockFinanceFetch();
    renderWithQuery(<ManagerProjectFinance role="Admin" />);

    expect(await screen.findByText('Revenue records (1)')).toBeTruthy();
    expect(screen.getByText('Milestone 1')).toBeTruthy();
    // Export is an in-app apiBlob download (button), not a plain anchor
    // that would open a raw JSON error page on 401/403/500.
    expect(screen.queryByRole('link', { name: 'XLSX' })).toBeNull();
    URL.createObjectURL = vi.fn(() => 'blob:finance-export');
    URL.revokeObjectURL = vi.fn();
    fireEvent.click(screen.getByRole('button', { name: 'XLSX' }));
    expect(await screen.findByText(/Finance report downloaded as XLSX/)).toBeTruthy();
    const fetchMock = globalThis.fetch as unknown as ReturnType<typeof vi.fn>;
    expect(fetchMock.mock.calls.some(([input]) => String(input) === '/api/v1/projects/5/finance/export?format=xlsx')).toBe(true);
    expect(screen.getByRole('button', { name: 'PDF' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'CSV' })).toBeTruthy();
    expect(screen.getByText(/blank never clears the budget/i)).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Save budget' }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByRole('button', { name: 'Mark paid today' })).toBeTruthy();
    // Vendor invoice number is blocked until a vendor is chosen (backend 422s otherwise).
    const vendorInvoice = screen.getByLabelText(/Vendor invoice #/) as HTMLInputElement;
    expect(vendorInvoice.disabled).toBe(true);
    // Invoice due-date field exists in the create form.
    expect(screen.getByLabelText(/Due on/)).toBeTruthy();
  });

  it('surfaces a details failure with retry instead of silently hiding records', async () => {
    mockFinanceFetch(500);
    renderWithQuery(<ManagerProjectFinance role="Manager" />);
    expect(await screen.findByText(/Record details could not be loaded/)).toBeTruthy();
    expect(screen.getByText('Contract value')).toBeTruthy();
  });
});

describe('ProjectAllocationManager redesign', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('labels id-only members, shows empty states and blocks invalid allocation', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/organization/teams')) return json({ data: [{ id: 3, name: 'Engineering' }] });
      if (url.includes('/eligible-employees')) return json({ data: [] });
      if (url.includes('/members')) return json({ data: [{ id: 9, employee_id: 7, team_id: 3, project_role: 'Developer', responsibilities: 'Build', allocation_percent: 50, status: 'active', effective_from_utc: '2026-12-01T00:00:00Z', effective_to_utc: null }] });
      if (url.includes('/milestones') || url.includes('/deliverables') || url.includes('/kpis')) return json({ data: [] });
      return json({ message: `Unhandled ${url}` }, 500);
    });
    renderWithQuery(
      <ProjectAllocationManager projects={[{ id: 5, project_code: 'PRJ-5', name: 'Alpha', status: 'active' }]} onChanged={() => undefined} />,
      '/projects',
    );

    fireEvent.change(screen.getByLabelText(/^Project/), { target: { value: '5' } });
    expect(await screen.findByText('Employee #7')).toBeTruthy();
    expect(screen.getByText(/50% total allocated/)).toBeTruthy();
    expect(await screen.findByText('No milestones yet for this project.')).toBeTruthy();
    expect(screen.getByText('No deliverables yet for this project.')).toBeTruthy();

    fireEvent.change(screen.getByLabelText(/^Team/), { target: { value: '3' } });
    expect(await screen.findByText(/No eligible employees in this team/)).toBeTruthy();

    const allocation = screen.getByLabelText(/Allocation %/);
    fireEvent.change(allocation, { target: { value: '0' } });
    await waitFor(() => expect(screen.getByText('Allocation must be between 1% and 100%.')).toBeTruthy());
    expect((screen.getByRole('button', { name: 'Add project member' }) as HTMLButtonElement).disabled).toBe(true);
  });
});
