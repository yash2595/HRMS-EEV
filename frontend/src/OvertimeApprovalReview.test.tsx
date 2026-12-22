// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApprovalQueue } from './RoleWorkspacePages';

// Yash 2026-12-14: "pura TL ko dikhna chahiye" — the Team Lead must see the
// full eligible overtime before deciding, even when the daily/weekly cap
// limits the claimable minutes.
describe('overtime approval review visibility', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('shows full eligible + claimable + cap note and caps approved minutes at claimable', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      const okJson = (payload: unknown) => new Response(JSON.stringify(payload), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
      if (url.includes('/api/v1/approvals/overtime/7')) {
        return okJson({
          data: {
            category: 'overtime',
            request_id: 7,
            request: {
              work_date: '2026-12-13',
              requested_minutes: 180,
              eligible_minutes: 240,
              approved_minutes: null,
              reason: 'After-hours release work till midnight',
            },
          },
        });
      }
      if (url.includes('/api/v1/approvals')) {
        return okJson({
          data: [{
            category: 'overtime',
            request_id: 7,
            status: 'pending',
            employee_name: 'Test Employee',
            summary: 'Overtime request',
          }],
          meta: { current_page: 1, per_page: 100, total: 1 },
        });
      }
      return okJson({ data: [] });
    });

    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
      <QueryClientProvider client={client}>
        <ApprovalQueue fixedCategory="overtime" />
      </QueryClientProvider>,
    );

    const reviewButton = await screen.findByRole('button', { name: 'Review overtime details' });
    fireEvent.click(reviewButton);

    // Full eligible (240) AND claimable (180) both visible, with cap note.
    expect(await screen.findByText(/Full eligible overtime: 4 h \(240 minutes\)/)).toBeTruthy();
    expect(screen.getByText(/Claimable under cap: 3 h \(180 minutes\)/)).toBeTruthy();
    expect(screen.getByText(/Cap applied: 180 of 240 minutes claimable under daily\/weekly cap/)).toBeTruthy();
    expect(screen.getByText(/Work date: 13 Dec 2026/)).toBeTruthy();
    expect(screen.getByText(/Reason: After-hours release work till midnight/)).toBeTruthy();

    // Approved minutes defaults to claimable and cannot exceed it.
    const minutesInput = screen.getByLabelText(/Approved minutes/) as HTMLInputElement;
    expect(minutesInput.value).toBe('180');
    expect(minutesInput.max).toBe('180');

    fireEvent.change(minutesInput, { target: { value: '200' } });
    expect(await screen.findByText(/Approved minutes must be between 1 and 180 claimable minutes\./)).toBeTruthy();

    const reasonBox = screen.getByLabelText(/Decision reason/);
    fireEvent.change(reasonBox, { target: { value: 'Verified full overtime' } });
    const submit = screen.getByRole('button', { name: 'Submit decision' }) as HTMLButtonElement;
    await waitFor(() => expect(submit.disabled).toBe(true));

    fireEvent.change(minutesInput, { target: { value: '180' } });
    await waitFor(() => expect(submit.disabled).toBe(false));
  });
});
