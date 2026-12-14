// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ClockOutWorkSummaryForm } from './ClockOutWorkSummary';

const okJson = (payload: unknown, status = 200) => new Response(JSON.stringify(payload), {
  status,
  headers: { 'Content-Type': 'application/json' },
});

function renderForm(props: Partial<Parameters<typeof ClockOutWorkSummaryForm>[0]> = {}) {
  const onSubmit = vi.fn();
  const onCancel = vi.fn();
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const checkIn = new Date(Date.now() - 53 * 60_000).toISOString();
  const utils = render(
    <QueryClientProvider client={queryClient}>
      <ClockOutWorkSummaryForm
        workDate="2026-12-14"
        sessionId={42}
        sessionStartedAtUtc={checkIn}
        employeeId={9}
        onSubmit={onSubmit}
        onCancel={onCancel}
        {...props}
      />
    </QueryClientProvider>,
  );
  return { ...utils, onSubmit, onCancel, checkIn, queryClient };
}

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('ClockOutWorkSummaryForm', () => {
  it('second same-day clock-out: session-scoped pre-fill is valid and submits', async () => {
    // Even if the server returned whole-day intervals, client clipping to
    // [check-in, now] must drop the morning session's 120 minutes.
    const urls: string[] = [];
    const now = Date.now();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      urls.push(url);
      if (url.includes('/task-time/days/')) {
        return okJson({ data: { intervals: [
          { // first session, already submitted at the earlier clock-out
            project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Morning work',
            started_at_utc: new Date(now - 240 * 60_000).toISOString(),
            ended_at_utc: new Date(now - 120 * 60_000).toISOString(),
          },
          { // current session: 30 tracked minutes
            project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Morning work',
            started_at_utc: new Date(now - 45 * 60_000).toISOString(),
            ended_at_utc: new Date(now - 15 * 60_000).toISOString(),
          },
        ] } });
      }
      if (url.includes('/api/v1/projects')) return okJson({ data: [], meta: { per_page: 100, total: 0 } });
      return okJson({ data: [] });
    });

    const { onSubmit } = renderForm();
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    const minutes = await within(form).findByLabelText(/Minutes for ALP-T1/i) as HTMLInputElement;
    expect(minutes.value).toBe('30'); // not 150
    expect(urls.some((url) => url.includes('/task-time/days/2026-12-14?attendance_session_id=42'))).toBe(true);
    expect(within(form).getByText(/Total/).textContent).toContain('30 min');
    expect(within(form).queryByText(/over this session/i)).toBeNull();

    fireEvent.change(within(form).getByLabelText(/Work done for ALP-T1/i), {
      target: { value: 'Finished the afternoon fix.' },
    });
    const submit = within(form).getByRole('button', { name: /^Clock out/ }) as HTMLButtonElement;
    expect(submit.disabled).toBe(false);
    fireEvent.click(submit);
    expect(onSubmit).toHaveBeenCalledWith(
      [{ project_id: 3, project_task_id: 11, minutes: 30, work_done: 'Finished the afternoon fix.' }],
      '',
    );
  });

  it('shows per-row errors and exact checklist numbers; invalid click focuses first bad field', async () => {
    const now = Date.now();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/task-time/days/')) {
        return okJson({ data: { intervals: [{
          project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Work',
          started_at_utc: new Date(now - 50 * 60_000).toISOString(),
          ended_at_utc: new Date(now - 20 * 60_000).toISOString(),
        }] } });
      }
      return okJson({ data: [], meta: { per_page: 100, total: 0 } });
    });

    const { onSubmit } = renderForm();
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    const minutes = await within(form).findByLabelText(/Minutes for ALP-T1/i) as HTMLInputElement;
    const note = within(form).getByLabelText(/Work done for ALP-T1/i) as HTMLTextAreaElement;

    // Float minutes: counted in the displayed total, explained per row.
    fireEvent.change(minutes, { target: { value: '150.5' } });
    expect(form.querySelector('.clock-out-over-text')?.textContent).toMatch(/min over this session/);
    expect(form.querySelector('.clock-out-total')?.textContent).toContain('150.5 min');
    expect(within(form).getByText(/Total 150\.5 min is .* over this session \(\d+ min\)/)).toBeTruthy();
    expect(within(form).getByText(/1 entry needs valid whole-number minutes/)).toBeTruthy();
    expect(within(form).getByText(/1 entry needs a work-done note/)).toBeTruthy();

    const submit = within(form).getByRole('button', { name: /^Clock out/ }) as HTMLButtonElement;
    expect(submit.disabled).toBe(false); // never silently disabled
    fireEvent.click(submit);
    expect(onSubmit).not.toHaveBeenCalled();
    expect(await within(form).findByText(/Minutes must be a whole number/)).toBeTruthy();
    expect(within(form).getByText(/currently 0/)).toBeTruthy();
    await waitFor(() => expect(document.activeElement).toBe(minutes));

    // Fix minutes; note error remains and takes focus next.
    fireEvent.change(minutes, { target: { value: '30' } });
    fireEvent.click(submit);
    await waitFor(() => expect(document.activeElement).toBe(note));
    fireEvent.change(note, { target: { value: 'Done properly.' } });
    fireEvent.click(submit);
    expect(onSubmit).toHaveBeenCalledTimes(1);
  });

  it('allows removing the last row into an empty state, then adding general work', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/task-time/days/')) return okJson({ data: { intervals: [] } });
      return okJson({ data: [], meta: { per_page: 100, total: 0 } });
    });

    renderForm();
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    const remove = await within(form).findByRole('button', { name: /Remove entry General work/i }) as HTMLButtonElement;
    expect(remove.disabled).toBe(false);
    fireEvent.click(remove);
    expect(await within(form).findByText(/No entries yet/)).toBeTruthy();
    expect(within(form).getByText(/Add at least one entry/)).toBeTruthy();

    fireEvent.click(within(form).getAllByRole('button', { name: 'Add general work' })[0]);
    expect(await within(form).findByLabelText(/Minutes for General work/i)).toBeTruthy();
  });

  it('converts a task entry to general work, keeping minutes and note', async () => {
    const now = Date.now();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/task-time/days/')) {
        return okJson({ data: { intervals: [{
          project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Work',
          started_at_utc: new Date(now - 40 * 60_000).toISOString(),
          ended_at_utc: new Date(now - 10 * 60_000).toISOString(),
        }] } });
      }
      return okJson({ data: [], meta: { per_page: 100, total: 0 } });
    });

    const { onSubmit } = renderForm();
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    await within(form).findByLabelText(/Minutes for ALP-T1/i);
    fireEvent.change(within(form).getByLabelText(/Work done for ALP-T1/i), { target: { value: 'General help.' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Convert to general work' }));
    expect(await within(form).findByLabelText(/Minutes for General work/i)).toBeTruthy();
    fireEvent.click(within(form).getByRole('button', { name: /^Clock out/ }));
    expect(onSubmit).toHaveBeenCalledWith([{ minutes: 30, work_done: 'General help.' }], '');
  });

  it('maps server row errors onto entries and clears them on edit', async () => {
    const now = Date.now();
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/task-time/days/')) {
        return okJson({ data: { intervals: [{
          project_id: 3, project_name: 'Alpha', task_id: 11, task_code: 'ALP-T1', task_title: 'Work',
          started_at_utc: new Date(now - 40 * 60_000).toISOString(),
          ended_at_utc: new Date(now - 10 * 60_000).toISOString(),
        }] } });
      }
      return okJson({ data: [], meta: { per_page: 100, total: 0 } });
    });

    const onClearServerError = vi.fn();
    const { rerender, queryClient, checkIn, onSubmit, onCancel } = renderForm({ onClearServerError });
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    await within(form).findByLabelText(/Minutes for ALP-T1/i);

    rerender(
      <QueryClientProvider client={queryClient}>
        <ClockOutWorkSummaryForm
          workDate="2026-12-14"
          sessionId={42}
          sessionStartedAtUtc={checkIn}
          employeeId={9}
          serverError="The given data was invalid."
          serverFieldErrors={{ 'work_summary.0.minutes': ['Minutes exceed the session.'] }}
          onClearServerError={onClearServerError}
          onSubmit={onSubmit}
          onCancel={onCancel}
        />
      </QueryClientProvider>,
    );
    expect(await within(form).findByText('Minutes exceed the session.')).toBeTruthy();
    expect(within(form).getByText('The given data was invalid.')).toBeTruthy();

    fireEvent.change(within(form).getByLabelText(/Minutes for ALP-T1/i), { target: { value: '20' } });
    await waitFor(() => expect(within(form).queryByText('Minutes exceed the session.')).toBeNull());
    expect(onClearServerError).toHaveBeenCalled();
  });

  it('prefill failure shows a banner with retry instead of a silent fallback; cancel works while loading', async () => {
    let attempts = 0;
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/task-time/days/')) {
        attempts += 1;
        if (attempts === 1) return okJson({ message: 'Server unavailable.' }, 500);
        return okJson({ data: { intervals: [] } });
      }
      return okJson({ data: [], meta: { per_page: 100, total: 0 } });
    });

    const { onCancel } = renderForm();
    const form = await screen.findByRole('form', { name: /clock-out work summary/i });
    // Cancel is visible and usable before rows load.
    expect((within(form).getByRole('button', { name: 'Cancel' }) as HTMLButtonElement).disabled).toBe(false);
    expect(await within(form).findByText(/tracked task time could not be loaded/i)).toBeTruthy();
    expect(within(form).queryByLabelText(/Minutes for/)).toBeNull(); // no silent general row

    fireEvent.click(within(form).getByRole('button', { name: 'Retry' }));
    expect(await within(form).findByLabelText(/Minutes for General work/i)).toBeTruthy();
    expect(attempts).toBe(2);

    fireEvent.click(within(form).getByRole('button', { name: 'Cancel' }));
    expect(onCancel).toHaveBeenCalledTimes(1);
  });
});
