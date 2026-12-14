/**
 * Asana-style work tasks + deadline extension (Yash spec 2026-12-14):
 * anyone can assign work to anyone. Cross-team/colleague assignment can
 * be declined with a reason (assignee's TL is notified); reporting-chain
 * or Admin assignment cannot. Deadline extension is in-system only:
 * assignee requests, assigner decides; when the decider sits above the
 * assignee's Team Lead (Director case) the request first goes to the TL
 * for a forward-with-recommendation step. Types + pure helpers; the API
 * contract is WorkTaskController.
 */

export type WorkTaskPriority = 'low' | 'medium' | 'high' | 'urgent';
export type WorkTaskStatus = 'not_started' | 'in_progress' | 'done' | 'declined';
export type ExtensionStatus = 'pending_tl_forward' | 'pending_decision' | 'approved' | 'rejected';

export type WorkTask = {
  id: number;
  title: string;
  description: string | null;
  assigner_employee_id: number | null;
  assigner_name: string | null;
  assignee_employee_id: number | null;
  assignee_name: string | null;
  project_id: number | null;
  due_date: string;
  original_due_date: string;
  priority: WorkTaskPriority;
  status: WorkTaskStatus;
  progress_percent: number;
  can_decline: boolean;
  decline_reason: string | null;
  overdue: boolean;
  extension_status: ExtensionStatus | null;
  created_at: string | null;
};

export type WorkTaskComment = {
  id: number;
  author_employee_id: number | null;
  author_name: string | null;
  body: string;
  created_at: string | null;
};

export type ExtensionRequest = {
  id: number;
  subject_type: string;
  subject_id: number | null;
  subject_title: string | null;
  requested_by_employee_id: number | null;
  requested_by_name: string | null;
  decider_employee_id: number | null;
  decider_name: string | null;
  forwarding_tl_employee_id: number | null;
  forwarding_tl_name: string | null;
  status: ExtensionStatus;
  original_due_date: string;
  proposed_due_date: string;
  progress_percent: number;
  reason: string;
  tl_support: boolean | null;
  tl_note: string | null;
  tl_forwarded_at: string | null;
  decision_reason: string | null;
  decided_at: string | null;
  overdue: boolean;
  created_at: string | null;
};

export type WorkTaskDetail = WorkTask & {
  comments: WorkTaskComment[];
  extension_requests: ExtensionRequest[];
};

function record(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? value as Record<string, unknown>
    : null;
}

function rows(value: unknown): Record<string, unknown>[] {
  if (Array.isArray(value)) return value.flatMap((item) => record(item) ? [record(item)!] : []);
  const obj = record(value);
  if (obj && Array.isArray(obj.data)) return rows(obj.data);
  return [];
}

function intOrNull(value: unknown): number | null {
  const parsed = Number(value);
  return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}

function strOrNull(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value : null;
}

const PRIORITIES: WorkTaskPriority[] = ['low', 'medium', 'high', 'urgent'];
const STATUSES: WorkTaskStatus[] = ['not_started', 'in_progress', 'done', 'declined'];
const EXTENSION_STATUSES: ExtensionStatus[] = ['pending_tl_forward', 'pending_decision', 'approved', 'rejected'];

function extensionStatus(value: unknown): ExtensionStatus | null {
  return EXTENSION_STATUSES.includes(value as ExtensionStatus) ? value as ExtensionStatus : null;
}

export function workTaskFromRow(row: Record<string, unknown>): WorkTask | null {
  const id = intOrNull(row.id);
  if (id === null || typeof row.title !== 'string') return null;
  return {
    id,
    title: row.title,
    description: strOrNull(row.description),
    assigner_employee_id: intOrNull(row.assigner_employee_id),
    assigner_name: strOrNull(row.assigner_name),
    assignee_employee_id: intOrNull(row.assignee_employee_id),
    assignee_name: strOrNull(row.assignee_name),
    project_id: intOrNull(row.project_id),
    due_date: typeof row.due_date === 'string' ? row.due_date : '',
    original_due_date: typeof row.original_due_date === 'string' ? row.original_due_date : (typeof row.due_date === 'string' ? row.due_date : ''),
    priority: PRIORITIES.includes(row.priority as WorkTaskPriority) ? row.priority as WorkTaskPriority : 'medium',
    status: STATUSES.includes(row.status as WorkTaskStatus) ? row.status as WorkTaskStatus : 'not_started',
    progress_percent: Math.min(100, Math.max(0, Number(row.progress_percent) || 0)),
    can_decline: row.can_decline === true,
    decline_reason: strOrNull(row.decline_reason),
    overdue: row.overdue === true,
    extension_status: extensionStatus(row.extension_status),
    created_at: strOrNull(row.created_at),
  };
}

export function workTasksFromResponse(value: unknown): WorkTask[] {
  return rows(value).flatMap((row) => {
    const task = workTaskFromRow(row);
    return task ? [task] : [];
  });
}

export function extensionFromRow(row: Record<string, unknown>): ExtensionRequest | null {
  const id = intOrNull(row.id);
  const status = extensionStatus(row.status);
  if (id === null || status === null) return null;
  return {
    id,
    subject_type: typeof row.subject_type === 'string' ? row.subject_type : 'work_task',
    subject_id: intOrNull(row.subject_id),
    subject_title: strOrNull(row.subject_title),
    requested_by_employee_id: intOrNull(row.requested_by_employee_id),
    requested_by_name: strOrNull(row.requested_by_name),
    decider_employee_id: intOrNull(row.decider_employee_id),
    decider_name: strOrNull(row.decider_name),
    forwarding_tl_employee_id: intOrNull(row.forwarding_tl_employee_id),
    forwarding_tl_name: strOrNull(row.forwarding_tl_name),
    status,
    original_due_date: typeof row.original_due_date === 'string' ? row.original_due_date : '',
    proposed_due_date: typeof row.proposed_due_date === 'string' ? row.proposed_due_date : '',
    progress_percent: Math.min(100, Math.max(0, Number(row.progress_percent) || 0)),
    reason: typeof row.reason === 'string' ? row.reason : '',
    tl_support: typeof row.tl_support === 'boolean' ? row.tl_support : null,
    tl_note: strOrNull(row.tl_note),
    tl_forwarded_at: strOrNull(row.tl_forwarded_at),
    decision_reason: strOrNull(row.decision_reason),
    decided_at: strOrNull(row.decided_at),
    overdue: row.overdue === true,
    created_at: strOrNull(row.created_at),
  };
}

export function extensionsFromResponse(value: unknown): ExtensionRequest[] {
  return rows(value).flatMap((row) => {
    const extension = extensionFromRow(row);
    return extension ? [extension] : [];
  });
}

export function workTaskDetailFromResponse(value: unknown): WorkTaskDetail | null {
  const data = record(record(value)?.data) ?? record(value);
  if (!data) return null;
  const task = workTaskFromRow(data);
  if (!task) return null;
  return {
    ...task,
    comments: rows(data.comments).flatMap((row): WorkTaskComment[] => {
      const id = intOrNull(row.id);
      if (id === null) return [];
      return [{
        id,
        author_employee_id: intOrNull(row.author_employee_id),
        author_name: strOrNull(row.author_name),
        body: typeof row.body === 'string' ? row.body : '',
        created_at: strOrNull(row.created_at),
      }];
    }),
    extension_requests: extensionsFromResponse(data.extension_requests),
  };
}

/**
 * Decline is offered ONLY when the server says can_decline and the task
 * is still open and mine. Reporting-chain/Admin tasks never show the
 * button (server also 403s TASK_DECLINE_NOT_ALLOWED as the backstop).
 */
export function declineVisible(
  task: Pick<WorkTask, 'can_decline' | 'status' | 'assignee_employee_id'>,
  myEmployeeId: number | null,
): boolean {
  return task.can_decline
    && task.status !== 'done'
    && task.status !== 'declined'
    && myEmployeeId !== null
    && task.assignee_employee_id === myEmployeeId;
}

export function priorityLabel(priority: WorkTaskPriority): string {
  return { low: 'Low', medium: 'Medium', high: 'High', urgent: 'Urgent' }[priority];
}

export function taskStatusLabel(status: WorkTaskStatus): string {
  return {
    not_started: 'Not started',
    in_progress: 'In progress',
    done: 'Done',
    declined: 'Declined',
  }[status];
}

/** Employee-facing status of their own extension request, step by step. */
export function extensionStatusLabel(extension: Pick<ExtensionRequest, 'status' | 'forwarding_tl_name' | 'decider_name'>): string {
  switch (extension.status) {
    case 'pending_tl_forward':
      return `Pending Team Lead forward${extension.forwarding_tl_name ? ` (${extension.forwarding_tl_name})` : ''} — then it goes to ${extension.decider_name ?? 'the decider'} for approval`;
    case 'pending_decision':
      return `Pending decision by ${extension.decider_name ?? 'the assigner'}`;
    case 'approved':
      return 'Extension approved — due date updated';
    case 'rejected':
      return 'Extension rejected — original due date stands';
  }
}

/**
 * Which step of the extension flow is waiting on ME, for the inbox:
 * the TL-forward step or the final decision step. The labels keep the
 * two steps unmistakable (Director case: employee → TL → Director).
 */
export function extensionInboxStep(
  extension: Pick<ExtensionRequest, 'status' | 'requested_by_name' | 'decider_name' | 'forwarding_tl_name'>,
): { step: 'tl_forward' | 'decision' | 'done'; label: string } {
  if (extension.status === 'pending_tl_forward') {
    return {
      step: 'tl_forward',
      label: `Your step: Team Lead recommendation — forward ${extension.requested_by_name ?? 'the employee'}’s request to ${extension.decider_name ?? 'the decider'} with your support note`,
    };
  }
  if (extension.status === 'pending_decision') {
    return {
      step: 'decision',
      label: extension.forwarding_tl_name
        ? `Your step: final decision — forwarded by Team Lead ${extension.forwarding_tl_name}`
        : 'Your step: final decision on this extension request',
    };
  }
  return { step: 'done', label: extensionStatusLabel(extension) };
}

export function extensionSubjectLabel(subjectType: string): string {
  if (subjectType === 'project') return 'Project deadline';
  if (subjectType === 'project_task') return 'Project task deadline';
  return 'Work task deadline';
}

/** People already visible to me through work tasks (picker fallback). */
export function peopleFromTasks(tasks: WorkTask[]): Array<{ id: number; name: string }> {
  const byId = new Map<number, string>();
  for (const task of tasks) {
    if (task.assigner_employee_id !== null) {
      byId.set(task.assigner_employee_id, task.assigner_name ?? `Employee ${task.assigner_employee_id}`);
    }
    if (task.assignee_employee_id !== null) {
      byId.set(task.assignee_employee_id, task.assignee_name ?? `Employee ${task.assignee_employee_id}`);
    }
  }
  return [...byId.entries()]
    .map(([id, name]) => ({ id, name }))
    .sort((a, b) => a.name.localeCompare(b.name));
}

/**
 * Employee options from colleagues-search / directory / organization-
 * chart payloads. The colleagues endpoint (gap-fix 2026-12-14) returns
 * employee_id + designation/department/team + is_self and is the
 * picker's primary source for every workspace.
 */
export function employeeOptionsFromResponse(value: unknown): Array<{ id: number; name: string; detail: string | null }> {
  return rows(value).flatMap((row) => {
    const id = intOrNull(row.id) ?? intOrNull(row.employee_id);
    const name = strOrNull(row.name) ?? strOrNull(row.employee_name);
    if (id === null || name === null) return [];
    const detail = [
      row.is_self === true ? 'you' : null,
      strOrNull(row.employee_number),
      strOrNull(row.designation_name) ?? strOrNull(row.designation),
      strOrNull(row.department_name) ?? strOrNull(row.department),
      strOrNull(row.team_name) ?? strOrNull(row.team),
    ]
      .filter(Boolean)
      .join(' · ') || null;
    return [{ id, name, detail }];
  });
}
