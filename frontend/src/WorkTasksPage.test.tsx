// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ProjectExtensionPanel, WorkTasksPage } from './WorkTasksPage';
import {
  declineVisible,
  employeeOptionsFromResponse,
  extensionInboxStep,
  extensionStatusLabel,
  workTasksFromResponse,
  type ExtensionRequest,
  type WorkTask,
} from './workTasks';
import type { CurrentUser } from './api';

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

const user: CurrentUser = {
  id: 7,
  name: 'Yash',
  email: 'yash@example.com',
  workspaces: [{ id: 1, name: 'Employee', permissions: [] }],
  active_workspace: { id: 1, name: 'Employee', permissions: [] },
  employee: {
    id: 11, employee_number: 'EEV-11', designation: 'Engineer',
    department: 'Engineering', office_id: 1, office: 'Head Office',
  },
};

function renderPage(node: React.ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>{node}</MemoryRouter>
    </QueryClientProvider>,
  );
}

const taskRow = (overrides: Record<string, unknown> = {}) => ({
  id: 5,
  title: 'Automate attendance export',
  description: 'Cross-team automation work',
  assigner_employee_id: 31,
  assigner_name: 'Ops Lead',
  assignee_employee_id: 11,
  assignee_name: 'Yash',
  project_id: null,
  due_date: '2026-12-20',
  original_due_date: '2026-12-20',
  priority: 'high',
  status: 'in_progress',
  progress_percent: 40,
  can_decline: true,
  decline_reason: null,
  overdue: false,
  extension_status: null,
  created_at: '2026-12-14T10:00:00Z',
  ...overrides,
});

const extensionRow = (overrides: Record<string, unknown> = {}) => ({
  id: 8,
  subject_type: 'work_task',
  subject_id: 5,
  subject_title: 'Automate attendance export',
  requested_by_employee_id: 11,
  requested_by_name: 'Yash',
  decider_employee_id: 99,
  decider_name: 'Director Sir',
  forwarding_tl_employee_id: 21,
  forwarding_tl_name: 'Team Lead',
  status: 'pending_tl_forward',
  original_due_date: '2026-12-20',
  proposed_due_date: '2026-12-27',
  progress_percent: 40,
  reason: 'Waiting on API access',
  tl_support: null,
  tl_note: null,
  tl_forwarded_at: null,
  decision_reason: null,
  decided_at: null,
  overdue: false,
  created_at: '2026-12-14T11:00:00Z',
  ...overrides,
});

describe('work task helpers', () => {
  const baseTask = workTasksFromResponse({ data: [taskRow()] })[0] as WorkTask;

  it('shows decline only for declineable open tasks assigned to me', () => {
    expect(declineVisible(baseTask, 11)).toBe(true);
    // Reporting-chain assignment: can_decline=false hides the button entirely.
    expect(declineVisible({ ...baseTask, can_decline: false }, 11)).toBe(false);
    expect(declineVisible({ ...baseTask, status: 'done' }, 11)).toBe(false);
    expect(declineVisible({ ...baseTask, status: 'declined' }, 11)).toBe(false);
    expect(declineVisible(baseTask, 31)).toBe(false);
    expect(declineVisible(baseTask, null)).toBe(false);
  });

  it('labels every extension step for the employee', () => {
    const pendingTl = extensionRow() as unknown as ExtensionRequest;
    expect(extensionStatusLabel(pendingTl)).toContain('Pending Team Lead forward (Team Lead)');
    expect(extensionStatusLabel(pendingTl)).toContain('Director Sir');
    expect(extensionStatusLabel({ ...pendingTl, status: 'pending_decision' }))
      .toBe('Pending decision by Director Sir');
    expect(extensionStatusLabel({ ...pendingTl, status: 'approved' })).toContain('approved');
    expect(extensionStatusLabel({ ...pendingTl, status: 'rejected' })).toContain('original due date stands');
  });

  it('labels which inbox step is whose (TL forward vs final decision)', () => {
    const pendingTl = extensionRow() as unknown as ExtensionRequest;
    const tlStep = extensionInboxStep(pendingTl);
    expect(tlStep.step).toBe('tl_forward');
    expect(tlStep.label).toContain('Your step: Team Lead recommendation');
    expect(tlStep.label).toContain('Director Sir');

    const decision = extensionInboxStep({ ...pendingTl, status: 'pending_decision' });
    expect(decision.step).toBe('decision');
    expect(decision.label).toContain('Your step: final decision');
    expect(decision.label).toContain('forwarded by Team Lead Team Lead');
  });
});

describe('colleague picker options', () => {
  it('parses colleagues-search rows with designation, department, team and self flag', () => {
    const options = employeeOptionsFromResponse({
      data: [
        {
          employee_id: 11, name: 'Yash', designation: 'Engineer',
          department: 'Engineering', team: 'ALPHA team', is_self: true,
        },
        {
          employee_id: 31, name: 'Ops Lead', designation: null,
          department: null, team: null, is_self: false,
        },
        { employee_id: null, name: 'Broken row' },
      ],
    });
    expect(options).toEqual([
      { id: 11, name: 'Yash', detail: 'you · Engineer · Engineering · ALPHA team' },
      { id: 31, name: 'Ops Lead', detail: null },
    ]);
  });
});

describe('WorkTasksPage', () => {
  function mockApi(detail: Record<string, unknown>, inbox: unknown[] = []) {
    const calls: Array<{ url: string; method: string; body?: string }> = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      calls.push({ url, method: init?.method ?? 'GET', body: typeof init?.body === 'string' ? init.body : undefined });
      if (url.includes('/colleagues/search')) {
        return json({
          data: [{
            employee_id: 31, name: 'Ops Lead', designation: 'Operations Manager',
            department: 'Operations', team: 'OPS team', is_self: false,
          }],
          meta: { count: 1, limit: 50 },
        });
      }
      if (url.includes('/employee-directory')) {
        return json({ message: 'Forbidden' }, 403);
      }
      if (url.includes('/api/v1/projects')) return json({ data: [] });
      if (url.includes('/work-tasks/extension-requests?scope=pending_for_me')) return json({ data: inbox });
      if (url.includes('/work-tasks?scope=')) return json({ data: [taskRow()] });
      if (url.includes('/work-tasks/5')) return json({ data: detail });
      return json({ data: [] });
    });
    return calls;
  }

  it('lists my tasks with badges and opens detail with decline for cross-team work', async () => {
    mockApi({ ...taskRow(), comments: [], extension_requests: [] });
    renderPage(<WorkTasksPage role="Employee" user={user} />);
    expect(await screen.findByText('Automate attendance export')).toBeTruthy();
    expect(screen.getByText('High priority')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Open task' }));
    expect(await screen.findByRole('button', { name: 'Decline this task' })).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Decline this task' }));
    expect(screen.getByLabelText(/Reason for declining/)).toBeTruthy();
  });

  it('never shows decline for reporting-chain work and offers extension instead', async () => {
    mockApi({
      ...taskRow({ can_decline: false, assigner_name: 'My Team Lead' }),
      comments: [],
      extension_requests: [extensionRow()],
    });
    renderPage(<WorkTasksPage role="Employee" user={user} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Open task' }));
    expect(await screen.findByText(/no decline option/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Decline this task' })).toBeNull();
    // Employee sees their own extension step + history with original date.
    expect(screen.getByText(/Pending Team Lead forward \(Team Lead\)/)).toBeTruthy();
    expect(screen.getByText(/Original due date:/)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Send extension request' })).toBeTruthy();
  });

  it('extension inbox separates TL-forward and decision steps', async () => {
    mockApi({ ...taskRow(), comments: [], extension_requests: [] }, [
      extensionRow(),
      extensionRow({
        id: 9, status: 'pending_decision', tl_support: true, tl_note: 'Genuine blocker',
        subject_title: 'Director report',
      }),
    ]);
    renderPage(<WorkTasksPage role="Team Leader" user={user} />);
    fireEvent.click(await screen.findByRole('tab', { name: 'Extension requests' }));
    expect(await screen.findByText(/Your step: Team Lead recommendation/)).toBeTruthy();
    expect(screen.getByText(/Your step: final decision/)).toBeTruthy();
    expect(screen.getByText(/Team Lead Team Lead recommendation: supports the extension — Genuine blocker/)).toBeTruthy();
    expect(screen.getByRole('button', { name: /Forward to Director Sir with recommendation/ })).toBeTruthy();
    expect(screen.getByRole('button', { name: /Approve — new due date/ })).toBeTruthy();
    expect(screen.getByRole('button', { name: /Reject — keep/ })).toBeTruthy();
  });

  it('creates a task for any employee through the picker', async () => {
    const calls = mockApi({ ...taskRow(), comments: [], extension_requests: [] });
    renderPage(<WorkTasksPage role="Employee" user={user} />);
    fireEvent.change(await screen.findByLabelText('Title'), { target: { value: 'New cross-team work' } });
    fireEvent.change(screen.getByLabelText('Due date'), { target: { value: '2026-12-25' } });
    const picker = await screen.findByLabelText('Assign to') as HTMLSelectElement;
    await waitFor(() => expect([...picker.options].some((option) => option.textContent?.includes('Ops Lead'))).toBe(true));
    // Picker primary source is colleagues search (every workspace);
    // the HR/Admin directory is only a fallback and was not needed.
    expect(calls.some((call) => call.url.includes('/colleagues/search'))).toBe(true);
    expect(calls.some((call) => call.url.includes('/employee-directory'))).toBe(false);
    expect([...picker.options].some((option) => option.textContent?.includes('Operations Manager'))).toBe(true);
    fireEvent.change(picker, { target: { value: '31' } });
    fireEvent.click(screen.getByRole('button', { name: 'Assign task' }));
    await waitFor(() => {
      const create = calls.find((call) => call.method === 'POST' && call.url.endsWith('/api/v1/work-tasks'));
      expect(create).toBeTruthy();
      expect(JSON.parse(create!.body ?? '{}')).toMatchObject({
        title: 'New cross-team work', assignee_employee_id: 31, due_date: '2026-12-25', priority: 'medium',
      });
    });
  });
});

describe('ProjectExtensionPanel', () => {
  it('requests a project extension and shows history', async () => {
    const calls: Array<{ url: string; method: string }> = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      calls.push({ url, method: init?.method ?? 'GET' });
      if (url.includes('/projects/3/extension-requests')) {
        return init?.method === 'POST'
          ? json({ data: extensionRow({ subject_type: 'project', subject_id: 3 }) }, 201)
          : json({ data: [extensionRow({ subject_type: 'project', subject_id: 3, status: 'approved', tl_support: true })] });
      }
      if (url.includes('/projects/3/tasks')) return json({ data: [{ id: 7, title: 'Design sign-off', due_on: '2026-12-18' }] });
      if (url.includes('/api/v1/projects')) return json({ data: [{ id: 3, name: 'HRMS Rollout', status: 'active' }] });
      return json({ data: [] });
    });
    renderPage(<ProjectExtensionPanel />);
    const projectSelect = await screen.findByLabelText('Project') as HTMLSelectElement;
    await waitFor(() => expect([...projectSelect.options].some((option) => option.textContent?.includes('HRMS Rollout'))).toBe(true));
    fireEvent.change(projectSelect, { target: { value: '3' } });
    expect(await screen.findByText(/Extension approved/)).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'Vendor delay on sign-off' } });
    fireEvent.change(screen.getByLabelText('Proposed new due date'), { target: { value: '2027-01-10' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send extension request' }));
    await waitFor(() => expect(calls.some(
      (call) => call.method === 'POST' && call.url.includes('/projects/3/extension-requests'),
    )).toBe(true));
    expect(await screen.findByText(/Extension request sent/)).toBeTruthy();
  });
});
