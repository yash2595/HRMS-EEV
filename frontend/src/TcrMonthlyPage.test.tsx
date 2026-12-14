// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TcrMonthlyPage, TcrMonthlyReviewPage } from './TcrMonthlyPage';
import {
  correctionChangesSummaryLabel,
  correctionsFromResponse,
  currentMonthIst,
  isMonthLockedError,
  mismatchLabel,
  monthlyFromResponse,
  monthlySubmitState,
  shiftMonth,
} from './tcrMonthly';
import { ApiError } from './api';

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

function json(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function renderPage(node: React.ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>{node}</MemoryRouter>
    </QueryClientProvider>,
  );
}

const monthlyPayload = (overrides: Record<string, unknown> = {}) => ({
  data: {
    month: currentMonthIst(),
    employee_id: 11,
    days: [
      {
        date: `${currentMonthIst()}-02`, status: 'filled',
        entries: [{ id: 1, work_description: 'Automation script', duration_minutes: 300, work_task_id: 5 }],
        total_minutes: 300, tracked_minutes: 480, mismatch: true,
      },
      {
        date: `${currentMonthIst()}-03`, status: 'missing', entries: [],
        total_minutes: 0, tracked_minutes: 450, mismatch: true,
      },
      {
        date: `${currentMonthIst()}-04`, status: 'no_work', entries: [],
        total_minutes: 0, tracked_minutes: 0, mismatch: false,
      },
    ],
    totals: {
      total_minutes: 300, tracked_minutes: 930, mismatch: true,
      filled_days: 1, missing_days: 1, no_work_days: 1,
    },
    submission: {
      id: null, status: 'draft', submitted_at: null,
      deadline: '2027-01-03', overdue: false, locked: false,
    },
    can_submit: true,
    can_edit: true,
    ...overrides,
  },
});

describe('tcr monthly helpers', () => {
  it('shifts months across year boundaries', () => {
    expect(shiftMonth('2026-12', 1)).toBe('2027-01');
    expect(shiftMonth('2026-01', -1)).toBe('2025-12');
    expect(currentMonthIst(new Date('2026-12-14T10:00:00Z'))).toBe('2026-12');
  });

  it('words the claimed-vs-tracked mismatch with the exact difference', () => {
    expect(mismatchLabel(480, 480)).toBeNull();
    expect(mismatchLabel(540, 480)).toBe('Mismatch: claimed 60 min more than tracked');
    expect(mismatchLabel(300, 480)).toBe('Mismatch: claimed 180 min less than tracked');
  });

  it('enables submit only when the server allows it and the month is not locked', () => {
    const base = monthlyFromResponse(monthlyPayload(), currentMonthIst());
    expect(monthlySubmitState(base).enabled).toBe(true);

    const notYet = monthlyFromResponse(monthlyPayload({ can_submit: false }), currentMonthIst());
    expect(monthlySubmitState(notYet).enabled).toBe(false);
    expect(monthlySubmitState(notYet).hint).toContain('last day');

    const locked = monthlyFromResponse(monthlyPayload({
      can_submit: false,
      submission: { id: 9, status: 'submitted', submitted_at: '2026-12-31T10:00:00Z', deadline: '2027-01-03', overdue: false, locked: true },
    }), currentMonthIst());
    expect(monthlySubmitState(locked).enabled).toBe(false);
    expect(monthlySubmitState(locked).hint).toContain('correction request');
  });

  it('detects the month-locked daily-edit rejection', () => {
    expect(isMonthLockedError(new ApiError(422, 'TCR_MONTH_LOCKED: locked', undefined, {
      month_locked: ['TCR_MONTH_LOCKED: the month is submitted'],
    }))).toBe(true);
    expect(isMonthLockedError(new ApiError(422, 'Other validation problem'))).toBe(false);
    expect(isMonthLockedError(null)).toBe(false);
  });

  it('parses pending-queue rows and labels the changes summary', () => {
    const [row] = correctionsFromResponse({
      data: [{
        id: 17, employee_id: 21, employee_name: 'Asha Verma', employee_number: 'EEV-21',
        month: '2026-11', reason: 'Missed day',
        changes: [
          { date: '2026-11-05', entries: [{ work_description: 'Support', duration_minutes: 480 }] },
          { date: '2026-11-06', entries: [{ work_description: 'Review', duration_minutes: 60 }] },
        ],
        changes_summary: { days: 2, dates: ['2026-11-05', '2026-11-06'], entries_count: 2, total_minutes: 540 },
        status: 'pending', created_at: '2026-12-02T10:00:00Z',
      }],
    });
    expect(row.employee_name).toBe('Asha Verma');
    expect(correctionChangesSummaryLabel(row)).toBe('2 days · 2 corrected entries · 540 min claimed');
    // Without a server summary the label is derived from the changes.
    expect(correctionChangesSummaryLabel({ ...row, changes_summary: null }))
      .toBe('2 days · 2 corrected entries · 540 min claimed');
  });

  it('normalizes a malformed payload without crashing', () => {
    const monthly = monthlyFromResponse({ data: [] }, '2026-12');
    expect(monthly.days).toEqual([]);
    expect(monthly.can_submit).toBe(false);
    expect(monthly.submission.locked).toBe(false);
  });
});

describe('TcrMonthlyPage', () => {
  it('renders day badges, missing highlight, mismatch flag and an enabled submit with confirm', async () => {
    const calls: string[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      calls.push(url);
      if (url.includes('/correction-requests')) return json({ data: [] });
      if (url.includes('/submit')) return json({ data: monthlyPayload().data });
      return json(monthlyPayload());
    });
    renderPage(<TcrMonthlyPage role="Employee" />);

    expect(await screen.findByText('Report filled')).toBeTruthy();
    expect(screen.getByText('Missing report')).toBeTruthy();
    expect(screen.getByText('No work')).toBeTruthy();
    expect(screen.getByText(/Worked this day but no logout report was filled/)).toBeTruthy();
    expect(screen.getAllByText(/Mismatch: claimed \d+ min less than tracked/).length).toBeGreaterThan(0);
    expect(screen.getByText(/1 day worked but no logout report filled/)).toBeTruthy();

    const submitButton = screen.getByRole('button', { name: /Submit .* TCR/ }) as HTMLButtonElement;
    expect(submitButton.disabled).toBe(false);
    fireEvent.click(submitButton);
    const confirmDialog = await screen.findByRole('alertdialog', { name: 'Confirm monthly submission' });
    expect(confirmDialog.textContent).toContain('goes to your Team Lead, Manager and Admin');
    expect(confirmDialog.textContent).toContain('the whole month locks');
    fireEvent.click(screen.getByRole('button', { name: 'Yes, submit and lock the month' }));
    await waitFor(() => expect(calls.some((url) => url.includes('/submit'))).toBe(true));
    expect(await screen.findByText(/submitted and locked/)).toBeTruthy();
  });

  it('disables submit before month end and explains when it opens', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.includes('/correction-requests')) return json({ data: [] });
      return json(monthlyPayload({ can_submit: false }));
    });
    renderPage(<TcrMonthlyPage role="Employee" />);
    const submitButton = await screen.findByRole('button', { name: /Submit .* TCR/ }) as HTMLButtonElement;
    expect(submitButton.disabled).toBe(true);
    expect(screen.getByText(/Monthly submission opens on the last day/)).toBeTruthy();
  });

  it('shows locked state, overdue-free deadline and the correction form after submission', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.includes('/work-tasks/for-date/')) return json({ data: [] });
      if (url.includes('/correction-requests')) {
        return json({
          data: [{
            id: 3, employee_id: 11, month: currentMonthIst(), reason: 'Missed a day',
            changes: [{ date: `${currentMonthIst()}-03`, entries: [{ work_description: 'Support work', duration_minutes: 450 }] }],
            status: 'pending', decision_reason: null, decided_at: null, created_at: '2027-01-02T10:00:00Z',
          }],
        });
      }
      return json(monthlyPayload({
        can_submit: false, can_edit: false,
        submission: { id: 9, status: 'submitted', submitted_at: '2026-12-31T10:00:00Z', deadline: '2027-01-03', overdue: false, locked: true },
      }));
    });
    renderPage(<TcrMonthlyPage role="Employee" />);
    expect(await screen.findByText('Submitted · locked')).toBeTruthy();
    expect(screen.getByText(/Deadline/)).toBeTruthy();
    expect(await screen.findByText('Request a correction')).toBeTruthy();
    expect(await screen.findByText(/Correction #3/)).toBeTruthy();
    const submitButton = screen.getByRole('button', { name: /Submit .* TCR/ }) as HTMLButtonElement;
    expect(submitButton.disabled).toBe(true);
  });

  it('shows a per-section error with retry when the month fails to load', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => json({ message: 'Server down' }, 500));
    renderPage(<TcrMonthlyPage role="Employee" />);
    expect(await screen.findByText('Server down')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Retry' })).toBeTruthy();
  });
});

describe('TcrMonthlyReviewPage', () => {
  it('lists submitted reports with mismatch flags and opens day-wise detail', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const url = String(input);
      if (url.includes('/tcr/monthly/review/')) {
        const payload = monthlyPayload({
          can_submit: false, can_edit: false,
          submission: { id: 9, status: 'submitted', submitted_at: '2026-12-31T10:00:00Z', deadline: '2027-01-03', overdue: false, locked: true },
        });
        (payload.data as Record<string, unknown>).employee = {
          employee_id: 21, employee_name: 'Asha Verma', employee_number: 'EEV-21',
        };
        return json(payload);
      }
      if (url.includes('/tcr/monthly/review')) {
        return json({
          data: [{
            employee_id: 21, employee_name: 'Asha Verma', employee_number: 'EEV-21',
            submission_id: 9, month: '2026-11', status: 'submitted',
            submitted_at: '2026-12-02T10:00:00Z', total_minutes: 9000,
            tracked_minutes: 9600, mismatch: true,
          }],
        });
      }
      return json({ data: [] });
    });
    renderPage(<TcrMonthlyReviewPage role="Team Leader" />);
    expect(await screen.findByText(/Asha Verma · EEV-21/)).toBeTruthy();
    expect(screen.getByText('Mismatch: claimed 600 min less than tracked')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'View day-wise' }));
    expect(await screen.findByText('Report filled')).toBeTruthy();
    expect(screen.getByText('Correction requests')).toBeTruthy();
  });

  it('shows an honest empty state when nobody submitted', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => json({ data: [] }));
    renderPage(<TcrMonthlyReviewPage role="Manager" />);
    expect(await screen.findByText(/No monthly TCR has been submitted/)).toBeTruthy();
    expect(await screen.findByText(/No pending correction requests are waiting for your decision/)).toBeTruthy();
  });

  it('lists the pending correction queue and approves from the queue (no request-number entry)', async () => {
    const calls: Array<{ url: string; method: string; body?: string }> = [];
    let decided = false;
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      calls.push({ url, method: init?.method ?? 'GET', body: typeof init?.body === 'string' ? init.body : undefined });
      if (url.includes('/tcr/monthly/correction-requests?scope=pending_for_me')) {
        return json({
          data: decided ? [] : [{
            id: 17, employee_id: 21, employee_name: 'Asha Verma', employee_number: 'EEV-21',
            month: '2026-11', reason: 'Missed logout report on 5 Nov',
            changes: [{ date: '2026-11-05', entries: [{ work_description: 'Support work', duration_minutes: 480 }] }],
            changes_summary: { days: 1, dates: ['2026-11-05'], entries_count: 1, total_minutes: 480 },
            status: 'pending', decision_reason: null, decided_at: null,
            created_at: '2026-12-02T10:00:00Z',
          }],
          meta: { count: decided ? 0 : 1 },
        });
      }
      if (url.includes('/tcr/monthly/correction-requests/17/approve')) {
        decided = true;
        return json({ data: { id: 17, status: 'approved' } });
      }
      return json({ data: [] });
    });
    renderPage(<TcrMonthlyReviewPage role="Team Leader" />);

    expect(await screen.findByText('Asha Verma')).toBeTruthy();
    expect(screen.getByLabelText('Correction requests').textContent).toContain('EEV-21');
    expect(screen.getByLabelText('Correction requests').textContent).toContain('November 2026');
    expect(screen.getByText(/Reason: Missed logout report on 5 Nov/)).toBeTruthy();
    expect(screen.getByText('1 day · 1 corrected entry · 480 min claimed')).toBeTruthy();
    expect(screen.getByText(/Support work/)).toBeTruthy();
    // The old request-number entry is gone.
    expect(screen.queryByLabelText(/Correction request number/)).toBeNull();

    // Reject stays disabled until a reason is typed.
    const reject = screen.getByRole('button', { name: 'Reject with reason' }) as HTMLButtonElement;
    expect(reject.disabled).toBe(true);

    fireEvent.click(screen.getByRole('button', { name: 'Approve correction' }));
    await waitFor(() => expect(calls.some(
      (call) => call.method === 'POST' && call.url.includes('/tcr/monthly/correction-requests/17/approve'),
    )).toBe(true));
    expect(await screen.findByText(/approved and applied to the locked month/)).toBeTruthy();
    // Queue refetches after the decision and is now empty.
    expect(await screen.findByText(/No pending correction requests are waiting for your decision/)).toBeTruthy();
  });
});
