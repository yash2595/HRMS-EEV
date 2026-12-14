// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  LocationNoticeBanner,
  OwnApprovedIncentives,
  PLAN_TYPE_OPTIONS,
  exitStatusLabel,
  planTypeLabel,
} from './SpecCompliancePanels';

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } });
}

function renderWithClient(node: React.ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}>{node}</QueryClientProvider>);
}

describe('SpecCompliancePanels helpers', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('offers DAP/CAP/TAP/PIP plus warning/appraisal/promotion letters', () => {
    expect(PLAN_TYPE_OPTIONS.map((option) => option.value)).toEqual([
      'pip', 'dap', 'cap', 'tap', 'warning_letter', 'appraisal_letter', 'promotion_letter',
    ]);
    expect(planTypeLabel('warning_letter')).toBe('Warning letter');
    expect(planTypeLabel('promotion_letter')).toBe('Promotion letter');
  });

  it('derives PRD exit labels', () => {
    expect(exitStatusLabel({ exit_type: 'resignation', exit_status: 'notice_period', status: 'active' })).toBe('Notice');
    expect(exitStatusLabel({ exit_type: 'resignation', exit_status: 'completed', status: 'archived' })).toBe('Resigned');
    expect(exitStatusLabel({ exit_type: 'termination', exit_status: 'completed', status: 'archived' })).toBe('Terminated');
    expect(exitStatusLabel({ exit_type: 'retirement', exit_status: 'completed', status: 'archived' })).toBe('Relieved');
    expect(exitStatusLabel({ status: 'archived', archived_at: '2026-12-01' })).toBe('Inactive');
    expect(exitStatusLabel({ status: 'active' })).toBe('Active');
    expect(exitStatusLabel({ exit_status_label: 'Notice', status: 'active' })).toBe('Notice');
  });
});

describe('LocationNoticeBanner', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('shows the notice until accepted and records acknowledgement without blocking', async () => {
    let accepted = false;
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/me/location-notice/accept')) {
        accepted = true;
        return jsonResponse({ data: { accepted: true, notice_version: 'loc-abc' } });
      }
      if (url.includes('/me/location-notice')) {
        return jsonResponse({ data: {
          notice_text: 'Location notice draft text for HR review.',
          notice_version: 'loc-abc', accepted, reminder_required: !accepted, blocks_clock_in: false,
        } });
      }
      return jsonResponse({ data: {} });
    });

    renderWithClient(<LocationNoticeBanner />);
    await waitFor(() => expect(screen.getByText(/does not block clock-in/i)).toBeTruthy());
    fireEvent.click(screen.getByRole('button', { name: /acknowledge this location notice/i }));
    await waitFor(() => expect(screen.queryByText(/does not block clock-in/i)).toBeNull());
  });

  it('renders nothing once accepted', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => jsonResponse({
      data: { notice_text: 'x', notice_version: 'loc-abc', accepted: true, reminder_required: false },
    }));
    const { container } = renderWithClient(<LocationNoticeBanner />);
    await waitFor(() => expect(container.textContent).toBe(''));
  });
});

describe('OwnApprovedIncentives', () => {
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  it('lists own approved incentives from the self-scoped endpoint', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      expect(url).toContain('/api/v1/incentives/mine');
      return jsonResponse({ data: [{
        id: 7, amount: '5000.00', currency: 'INR', achievement: 'Automation shipped',
        status: 'approved', decided_at_utc: '2026-12-14T10:00:00Z',
      }], meta: { total: 1 } });
    });
    renderWithClient(<OwnApprovedIncentives />);
    await waitFor(() => expect(screen.getByText(/Automation shipped/)).toBeTruthy());
    expect(screen.getByText(/INR 5000\.00/)).toBeTruthy();
  });
});
