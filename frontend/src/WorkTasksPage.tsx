
import { useMemo, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ApiError, api, type CurrentUser } from './api';
import { formatDateOnly, formatTimestamp } from './format';
import {
  declineVisible,
  employeeOptionsFromResponse,
  extensionInboxStep,
  extensionStatusLabel,
  extensionSubjectLabel,
  extensionsFromResponse,
  peopleFromTasks,
  priorityLabel,
  taskStatusLabel,
  workTaskDetailFromResponse,
  workTasksFromResponse,
  type ExtensionRequest,
  type WorkTask,
  type WorkTaskPriority,
} from './workTasks';
import { navItemForPath } from './navigation';
import type { Role } from './workspace';

/**
 * Work Tasks (2026-12-14): Asana-style anyone-to-anyone assignment with
 * decline rules and in-system deadline extension. Cross-team work can
 * be declined with a reason (assignee's TL notified); reporting-chain
 * work cannot. Extensions route assignee → (TL forward when the decider
 * is above the TL, e.g. Director) → decider, history preserved.
 */

function errorText(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    if (error.code === 'TASK_DECLINE_NOT_ALLOWED') {
      return 'This task was assigned through your reporting chain, so it cannot be declined. '
        + 'Use a comment or a deadline-extension request instead.';
    }
    return error.message;
  }
  return fallback;
}

function Badge({ slug, label }: { slug: string; label: string }) {
  return <span className={`role-field role-status-badge status-${slug}`}>{label}</span>;
}

function prioritySlug(priority: WorkTaskPriority): string {
  return priority === 'urgent' ? 'urgent' : priority === 'high' ? 'high' : priority === 'medium' ? 'pending' : 'weekly-off';
}

function statusSlug(status: WorkTask['status']): string {
  return status === 'done' ? 'submitted' : status === 'in_progress' ? 'in-progress' : status === 'declined' ? 'rejected' : 'not-started';
}

export function TaskBadges({ task }: { task: WorkTask }) {
  return <span className="employee-actions">
    <Badge slug={statusSlug(task.status)} label={taskStatusLabel(task.status)} />
    <Badge slug={prioritySlug(task.priority)} label={`${priorityLabel(task.priority)} priority`} />
    {task.overdue && <Badge slug="overdue" label="Overdue" />}
    {task.extension_status === 'pending_tl_forward' && <Badge slug="pending" label="Extension: pending TL forward" />}
    {task.extension_status === 'pending_decision' && <Badge slug="pending" label="Extension: pending decision" />}
    {task.extension_status === 'approved' && <Badge slug="approved" label="Extension approved" />}
    {task.extension_status === 'rejected' && <Badge slug="rejected" label="Extension rejected" />}
  </span>;
}

/**
 * Assignee picker for anyone-to-anyone assignment. Primary source is
 * the minimal colleagues search (gap-fix 2026-12-14), open to every
 * active employee — the full directory needs employees.directory.view
 * (HR/Admin), which Employee/TL/Manager workspaces do not hold.
 * Directory, organization chart and people already visible through
 * the viewer's tasks remain as fallbacks, and the picker says plainly
 * when it had to fall back.
 */
export function EmployeePicker({ value, onChange, knownPeople, label = 'Assign to' }: {
  value: string;
  onChange: (employeeId: string) => void;
  knownPeople: Array<{ id: number; name: string }>;
  label?: string;
}) {
  const [search, setSearch] = useState('');
  const base = useQuery({
    queryKey: ['work-task-employee-options'],
    queryFn: async () => {
      try {
        const colleagues = await api('/api/v1/colleagues/search?limit=50');
        return { options: employeeOptionsFromResponse(colleagues), source: 'colleagues' as const };
      } catch {
        try {
          const directory = await api('/api/v1/employee-directory?status=active&per_page=100');
          return { options: employeeOptionsFromResponse(directory), source: 'directory' as const };
        } catch {
          try {
            const chart = await api('/api/v1/organization/chart?per_page=100');
            return { options: employeeOptionsFromResponse(chart), source: 'chart' as const };
          } catch {
            return { options: [], source: 'none' as const };
          }
        }
      }
    },
    staleTime: 60_000,
    retry: false,
  });
  const term = search.trim();
  const searchQuery = useQuery({
    queryKey: ['work-task-employee-search', base.data?.source ?? 'pending', term],
    enabled: term.length >= 2 && (base.data?.source === 'colleagues' || base.data?.source === 'directory'),
    queryFn: async () => employeeOptionsFromResponse(
      base.data?.source === 'directory'
        ? await api(`/api/v1/employee-directory?status=active&per_page=50&search=${encodeURIComponent(term)}`)
        : await api(`/api/v1/colleagues/search?limit=50&q=${encodeURIComponent(term)}`)),
    retry: false,
  });
  const options = useMemo(() => {
    const byId = new Map<number, { id: number; name: string; detail: string | null }>();
    for (const person of knownPeople) byId.set(person.id, { ...person, detail: null });
    for (const option of base.data?.options ?? []) byId.set(option.id, option);
    let list = [...byId.values()].sort((a, b) => a.name.localeCompare(b.name));
    if (searchQuery.data) {
      const searched = new Map(searchQuery.data.map((option) => [option.id, option]));
      list = [...searched.values()].sort((a, b) => a.name.localeCompare(b.name));
    } else if (term.length >= 2) {
      list = list.filter((option) => option.name.toLowerCase().includes(term.toLowerCase()));
    }
    return list;
  }, [knownPeople, base.data, searchQuery.data, term]);
  return <div>
    <label>Search employees<input value={search} onChange={(event) => setSearch(event.target.value)}
      placeholder="Type at least 2 characters" /></label>
    <label>{label}<select required value={value} disabled={base.isPending}
      onChange={(event) => onChange(event.target.value)}>
      <option value="">{base.isPending ? 'Loading employees…' : 'Select an employee'}</option>
      {options.map((option) => <option key={option.id} value={option.id}>
        {option.name}{option.detail ? ` · ${option.detail}` : ''}
      </option>)}
      {value !== '' && !options.some((option) => String(option.id) === value) && (
        <option value={value}>Employee #{value} (selected)</option>
      )}
    </select></label>
    {base.data?.source === 'chart' && <p className="status">
      Showing employees from the organization chart. Anyone in the company can be assigned work.
    </p>}
    {base.data?.source === 'none' && <p role="alert" className="status error">
      Colleague search is not available right now, so only people already visible
      through your tasks are listed. If the person is not listed, try again in a moment.
    </p>}
    {searchQuery.isError && <p role="alert" className="status error">Employee search failed; showing the loaded list instead.</p>}
    {!base.isPending && options.length === 0 && <p className="dashboard-empty">
      No employees match{term ? ` “${term}”` : ''}. Try a different search.
    </p>}
  </div>;
}

function useProjects() {
  return useQuery({
    queryKey: ['work-task-project-options'],
    queryFn: async () => {
      const payload = await api<{ data?: unknown }>('/api/v1/projects?per_page=100');
      const rows = Array.isArray(payload.data) ? payload.data : [];
      return rows.flatMap((row) => {
        if (!row || typeof row !== 'object') return [];
        const record = row as Record<string, unknown>;
        const id = Number(record.id);
        return Number.isSafeInteger(id) && id > 0 && typeof record.name === 'string'
          ? [{ id, name: record.name, status: typeof record.status === 'string' ? record.status : '' }]
          : [];
      });
    },
    staleTime: 60_000,
    retry: false,
  });
}

function CreateTaskForm({ knownPeople, onCreated }: {
  knownPeople: Array<{ id: number; name: string }>;
  onCreated: (taskId: number | null) => void;
}) {
  const client = useQueryClient();
  const projects = useProjects();
  const [form, setForm] = useState({ title: '', description: '', assignee: '', due_date: '', priority: 'medium' as WorkTaskPriority, project_id: '' });
  const [notice, setNotice] = useState('');
  const create = useMutation({
    mutationFn: () => api<{ data?: { id?: number } }>('/api/v1/work-tasks', {
      method: 'POST',
      body: JSON.stringify({
        title: form.title.trim(),
        description: form.description.trim() || null,
        assignee_employee_id: Number(form.assignee),
        due_date: form.due_date,
        priority: form.priority,
        ...(form.project_id ? { project_id: Number(form.project_id) } : {}),
      }),
    }),
    onSuccess: (response) => {
      setNotice('Task assigned. The assignee has been notified'
        + ' (for cross-team work their Team Lead is notified too, and they may decline with a reason).');
      setForm({ title: '', description: '', assignee: '', due_date: '', priority: 'medium', project_id: '' });
      void client.invalidateQueries({ queryKey: ['work-tasks'] });
      onCreated(typeof response.data?.id === 'number' ? response.data.id : null);
    },
    onError: (error) => setNotice(errorText(error, 'The task could not be assigned.')),
  });
  const valid = form.title.trim() !== '' && form.assignee !== '' && form.due_date !== '';
  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (valid && !create.isPending) create.mutate();
  };
  return <section className="glass-card" aria-label="Assign work">
    <h2>Assign work to anyone</h2>
    <p className="status">
      Senior to junior, colleague to colleague, or cross-team — anyone can assign work to anyone.
      Work from the assignee’s own reporting chain cannot be declined; cross-team work can be
      declined with a reason and the assignee’s Team Lead is notified.
    </p>
    <form className="role-form role-form-grid" onSubmit={submit}>
      <label>Title<input required maxLength={190} value={form.title}
        onChange={(event) => setForm({ ...form, title: event.target.value })} /></label>
      <label>Due date<input required type="date" value={form.due_date}
        onChange={(event) => setForm({ ...form, due_date: event.target.value })} /></label>
      <label>Priority<select value={form.priority}
        onChange={(event) => setForm({ ...form, priority: event.target.value as WorkTaskPriority })}>
        {(['low', 'medium', 'high', 'urgent'] as WorkTaskPriority[]).map((priority) => (
          <option key={priority} value={priority}>{priorityLabel(priority)}</option>
        ))}
      </select></label>
      <label>Project (optional)<select value={form.project_id} disabled={projects.isPending || projects.isError}
        onChange={(event) => setForm({ ...form, project_id: event.target.value })}>
        <option value="">{projects.isPending ? 'Loading projects…' : 'No project'}</option>
        {(projects.data ?? []).map((project) => <option key={project.id} value={project.id}>{project.name}</option>)}
      </select></label>
      <div className="role-form-full">
        <EmployeePicker value={form.assignee} knownPeople={knownPeople}
          onChange={(assignee) => setForm({ ...form, assignee })} />
      </div>
      <label className="role-form-full">Description<textarea maxLength={10000} value={form.description}
        onChange={(event) => setForm({ ...form, description: event.target.value })} /></label>
      <button type="submit" className="primary-button" disabled={!valid || create.isPending}>
        {create.isPending ? 'Assigning…' : 'Assign task'}
      </button>
    </form>
    {projects.isError && <p role="alert" className="status error">Projects could not be loaded; the task can still be assigned without one.</p>}
    {notice && <p role={create.isError ? 'alert' : 'status'} className={create.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

export function ExtensionTimeline({ extensions, originalDueDate }: {
  extensions: ExtensionRequest[];
  originalDueDate?: string;
}) {
  if (extensions.length === 0) {
    return <p className="dashboard-empty">No deadline-extension requests yet{originalDueDate ? ` — original due date ${formatDateOnly(originalDueDate)}` : ''}.</p>;
  }
  return <div>
    {originalDueDate && <p className="status">Original due date: <strong>{formatDateOnly(originalDueDate)}</strong> (preserved through every extension)</p>}
    <ol className="record-list">{extensions.map((extension) => <li key={extension.id}>
      <span>
        <strong>{extensionStatusLabel(extension)}</strong>
        {' '}· {extension.requested_by_name ?? 'Employee'} asked to move {formatDateOnly(extension.original_due_date)}
        {' '}→ {formatDateOnly(extension.proposed_due_date)} at {extension.progress_percent}% progress.
        <br />Reason: {extension.reason}
        {extension.tl_support !== null && <><br />Team Lead {extension.forwarding_tl_name ?? ''} recommendation:{' '}
          {extension.tl_support ? 'supports the extension' : 'does not support the extension'}
          {extension.tl_note ? ` — ${extension.tl_note}` : ''}
          {extension.tl_forwarded_at ? ` (forwarded ${formatTimestamp(extension.tl_forwarded_at)})` : ''}</>}
        {extension.status === 'approved' && <><br />Approved{extension.decided_at ? ` ${formatTimestamp(extension.decided_at)}` : ''} — due date is now {formatDateOnly(extension.proposed_due_date)}.</>}
        {extension.status === 'rejected' && <><br />Rejected{extension.decision_reason ? `: ${extension.decision_reason}` : ''} — due date stays {formatDateOnly(extension.original_due_date)}.</>}
        {extension.overdue && <> <Badge slug="overdue" label="Overdue while pending" /></>}
      </span>
    </li>)}</ol>
  </div>;
}

function ExtensionRequestForm({ onSubmit, pending, currentProgress }: {
  onSubmit: (values: { reason: string; progress_percent: number; proposed_due_date: string }) => void;
  pending: boolean;
  currentProgress: number;
}) {
  const [reason, setReason] = useState('');
  const [progress, setProgress] = useState(String(currentProgress));
  const [proposed, setProposed] = useState('');
  const valid = reason.trim().length >= 3 && proposed !== ''
    && Number.isInteger(Number(progress)) && Number(progress) >= 0 && Number(progress) <= 100;
  return <form className="role-form" aria-label="Request deadline extension" onSubmit={(event) => {
    event.preventDefault();
    if (valid && !pending) onSubmit({ reason: reason.trim(), progress_percent: Number(progress), proposed_due_date: proposed });
  }}>
    <h4>Request a deadline extension</h4>
    <p className="status">
      Everything stays in the system — no email. Your Team Lead or Manager approves or rejects;
      for Director-assigned work, your TL first forwards it with a recommendation.
    </p>
    <label>Reason<textarea required minLength={3} maxLength={2000} value={reason}
      onChange={(event) => setReason(event.target.value)} placeholder="Why can this not finish by the due date?" /></label>
    <div className="role-form-grid">
      <label>Current progress (%)<input required type="number" min={0} max={100} step={1} value={progress}
        onChange={(event) => setProgress(event.target.value)} /></label>
      <label>Proposed new due date<input required type="date" value={proposed}
        onChange={(event) => setProposed(event.target.value)} /></label>
    </div>
    <button type="submit" className="primary-button" disabled={!valid || pending}>
      {pending ? 'Sending…' : 'Send extension request'}
    </button>
  </form>;
}

function TaskDetail({ taskId, myEmployeeId, role, knownPeople, onClose }: {
  taskId: number;
  myEmployeeId: number | null;
  role: Role;
  knownPeople: Array<{ id: number; name: string }>;
  onClose: () => void;
}) {
  const client = useQueryClient();
  const [notice, setNotice] = useState('');
  const [comment, setComment] = useState('');
  const [declineReason, setDeclineReason] = useState('');
  const [showDecline, setShowDecline] = useState(false);
  const [status, setStatus] = useState('');
  const [progress, setProgress] = useState('');
  const [edit, setEdit] = useState({ title: '', due_date: '', priority: 'medium' as WorkTaskPriority, assignee: '' });
  const [showEdit, setShowEdit] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const detail = useQuery({
    queryKey: ['work-task-detail', taskId],
    queryFn: async () => workTaskDetailFromResponse(await api(`/api/v1/work-tasks/${taskId}`)),
    retry: false,
  });
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['work-task-detail', taskId] });
    void client.invalidateQueries({ queryKey: ['work-tasks'] });
    void client.invalidateQueries({ queryKey: ['work-task-extension-inbox'] });
  };
  const act = useMutation({
    mutationFn: (request: { path: string; method: string; body?: unknown }) => api(request.path, {
      method: request.method,
      body: request.body === undefined ? undefined : JSON.stringify(request.body),
    }),
    onSuccess: (_data, request) => {
      setNotice(request.path.endsWith('/decline')
        ? 'Task declined with your reason. The assigner has been notified.'
        : request.path.endsWith('/extension-requests')
          ? 'Extension request sent. Track its step below — TL forward first when the decider is above your Team Lead.'
          : 'Saved.');
      setComment('');
      setDeclineReason('');
      setShowDecline(false);
      setShowEdit(false);
      refresh();
    },
    onError: (error) => setNotice(errorText(error, 'That action could not be completed.')),
  });
  const remove = useMutation({
    mutationFn: () => api(`/api/v1/work-tasks/${taskId}`, { method: 'DELETE' }),
    onSuccess: () => { refresh(); onClose(); },
    onError: (error) => setNotice(errorText(error, 'The task could not be deleted.')),
  });
  if (detail.isPending) {
    return <section className="glass-card"><p role="status" className="status">Loading task…</p></section>;
  }
  if (detail.isError || !detail.data) {
    return <section className="glass-card">
      <p role="alert" className="status error">{errorText(detail.error, 'This task could not be loaded.')}</p>
      <button type="button" className="secondary-button" onClick={() => void detail.refetch()}>Retry</button>
      <button type="button" className="text-button" onClick={onClose}>Close</button>
    </section>;
  }
  const task = detail.data;
  const isAssignee = myEmployeeId !== null && task.assignee_employee_id === myEmployeeId;
  const isAssigner = myEmployeeId !== null && task.assigner_employee_id === myEmployeeId;
  const canManage = isAssigner || role === 'Team Leader' || role === 'Manager' || role === 'Admin';
  const open = task.status !== 'done' && task.status !== 'declined';
  return <section className="glass-card" aria-label={`Task detail: ${task.title}`}>
    <div className="hd"><h2>{task.title}</h2>
      <button type="button" className="text-button" onClick={onClose}>Close detail</button></div>
    <TaskBadges task={task} />
    <p className="status">
      Assigned by {task.assigner_name ?? '—'} to {task.assignee_name ?? '—'}
      {' '}· Due {task.due_date ? formatDateOnly(task.due_date) : '—'}
      {task.original_due_date && task.original_due_date !== task.due_date
        ? ` (originally ${formatDateOnly(task.original_due_date)})` : ''}
      {' '}· Progress {task.progress_percent}%
      {task.project_id ? ` · Project #${task.project_id}` : ''}
    </p>
    {task.description && <p>{task.description}</p>}
    {task.status === 'declined' && <p role="alert" className="status error">
      Declined{task.decline_reason ? `: ${task.decline_reason}` : ''}. The assigner can edit/reassign or delete it.
    </p>}
    {!task.can_decline && isAssignee && open && <p className="status">
      This work came through your reporting chain, so there is no decline option.
      If the deadline is not workable, request an extension below or comment for your assigner.
    </p>}
    {notice && <p role={act.isError || remove.isError ? 'alert' : 'status'}
      className={act.isError || remove.isError ? 'status error' : 'status'}>{notice}</p>}

    {open && <form className="role-form" aria-label="Update status and progress" onSubmit={(event) => {
      event.preventDefault();
      act.mutate({
        path: `/api/v1/work-tasks/${taskId}`, method: 'PATCH',
        body: {
          ...(status ? { status } : {}),
          ...(progress !== '' ? { progress_percent: Number(progress) } : {}),
        },
      });
    }}>
      <h3>Status &amp; progress</h3>
      <div className="role-form-grid">
        <label>Status<select value={status} onChange={(event) => setStatus(event.target.value)}>
          <option value="">Keep “{taskStatusLabel(task.status)}”</option>
          <option value="not_started">Not started</option>
          <option value="in_progress">In progress</option>
          <option value="done">Done</option>
        </select></label>
        <label>Progress (%)<input type="number" min={0} max={100} step={1} value={progress}
          placeholder={String(task.progress_percent)} onChange={(event) => setProgress(event.target.value)} /></label>
      </div>
      <button type="submit" className="secondary-button"
        disabled={act.isPending || (!status && progress === '')}>
        {act.isPending ? 'Saving…' : 'Update task'}
      </button>
    </form>}

    {declineVisible(task, myEmployeeId) && <div>
      {!showDecline
        ? <button type="button" className="secondary-button" onClick={() => setShowDecline(true)}>
          Decline this task
        </button>
        : <form className="role-form" aria-label="Decline task" onSubmit={(event) => {
          event.preventDefault();
          if (declineReason.trim().length >= 3) {
            act.mutate({ path: `/api/v1/work-tasks/${taskId}/decline`, method: 'POST', body: { reason: declineReason.trim() } });
          }
        }}>
          <label>Reason for declining (required)<textarea required minLength={3} maxLength={2000}
            value={declineReason} onChange={(event) => setDeclineReason(event.target.value)}
            placeholder="Why can you not take this work?" /></label>
          <div className="employee-actions">
            <button type="submit" className="primary-button"
              disabled={declineReason.trim().length < 3 || act.isPending}>
              {act.isPending ? 'Declining…' : 'Decline with reason'}
            </button>
            <button type="button" className="text-button" onClick={() => setShowDecline(false)}>Keep the task</button>
          </div>
        </form>}
    </div>}

    <h3>Deadline extension</h3>
    <ExtensionTimeline extensions={task.extension_requests} originalDueDate={task.original_due_date} />
    {isAssignee && open && <ExtensionRequestForm pending={act.isPending} currentProgress={task.progress_percent}
      onSubmit={(values) => act.mutate({ path: `/api/v1/work-tasks/${taskId}/extension-requests`, method: 'POST', body: values })} />}

    <h3>Comments</h3>
    {task.comments.length === 0
      ? <p className="dashboard-empty">No comments yet.</p>
      : <ul className="record-list">{task.comments.map((item) => <li key={item.id}><span>
        <strong>{item.author_name ?? 'Employee'}</strong>
        {item.created_at ? ` · ${formatTimestamp(item.created_at)}` : ''}<br />{item.body}
      </span></li>)}</ul>}
    <form className="role-form" aria-label="Add comment" onSubmit={(event) => {
      event.preventDefault();
      if (comment.trim()) act.mutate({ path: `/api/v1/work-tasks/${taskId}/comments`, method: 'POST', body: { body: comment.trim() } });
    }}>
      <label>Add a comment<textarea maxLength={10000} value={comment}
        onChange={(event) => setComment(event.target.value)} /></label>
      <button type="submit" className="secondary-button" disabled={!comment.trim() || act.isPending}>
        {act.isPending ? 'Posting…' : 'Post comment'}
      </button>
    </form>

    {canManage && <div>
      <h3>Manage (assigner / Team Lead)</h3>
      {!showEdit
        ? <div className="employee-actions">
          <button type="button" className="secondary-button" onClick={() => {
            setEdit({ title: task.title, due_date: task.due_date, priority: task.priority, assignee: '' });
            setShowEdit(true);
          }}>Edit / reassign</button>
          {!confirmDelete
            ? <button type="button" className="secondary-button" onClick={() => setConfirmDelete(true)}>Delete task</button>
            : <span className="employee-actions">
              <span role="alert">Delete “{task.title}” permanently?</span>
              <button type="button" className="primary-button" disabled={remove.isPending} onClick={() => remove.mutate()}>
                {remove.isPending ? 'Deleting…' : 'Yes, delete'}
              </button>
              <button type="button" className="text-button" onClick={() => setConfirmDelete(false)}>Cancel</button>
            </span>}
        </div>
        : <form className="role-form role-form-grid" aria-label="Edit task" onSubmit={(event) => {
          event.preventDefault();
          act.mutate({
            path: `/api/v1/work-tasks/${taskId}/details`, method: 'PATCH',
            body: {
              title: edit.title.trim(),
              due_date: edit.due_date,
              priority: edit.priority,
              ...(edit.assignee ? { assignee_employee_id: Number(edit.assignee) } : {}),
            },
          });
        }}>
          <label>Title<input required maxLength={190} value={edit.title}
            onChange={(event) => setEdit({ ...edit, title: event.target.value })} /></label>
          <label>Due date<input required type="date" value={edit.due_date}
            onChange={(event) => setEdit({ ...edit, due_date: event.target.value })} /></label>
          <label>Priority<select value={edit.priority}
            onChange={(event) => setEdit({ ...edit, priority: event.target.value as WorkTaskPriority })}>
            {(['low', 'medium', 'high', 'urgent'] as WorkTaskPriority[]).map((priority) => (
              <option key={priority} value={priority}>{priorityLabel(priority)}</option>
            ))}
          </select></label>
          <div className="role-form-full">
            <EmployeePicker label="Reassign to (leave blank to keep assignee)" value={edit.assignee}
              knownPeople={knownPeople} onChange={(assignee) => setEdit({ ...edit, assignee })} />
          </div>
          <div className="employee-actions">
            <button type="submit" className="primary-button" disabled={act.isPending || !edit.title.trim() || !edit.due_date}>
              {act.isPending ? 'Saving…' : 'Save changes'}
            </button>
            <button type="button" className="text-button" onClick={() => setShowEdit(false)}>Cancel</button>
          </div>
        </form>}
    </div>}
  </section>;
}

function ExtensionInbox() {
  const client = useQueryClient();
  const [notice, setNotice] = useState('');
  const [drafts, setDrafts] = useState<Record<number, { support: boolean; note: string; reason: string }>>({});
  const inbox = useQuery({
    queryKey: ['work-task-extension-inbox'],
    queryFn: async () => extensionsFromResponse(
      await api('/api/v1/work-tasks/extension-requests?scope=pending_for_me')),
    retry: false,
  });
  const act = useMutation({
    mutationFn: (request: { path: string; body: unknown }) => api(request.path, {
      method: 'POST', body: JSON.stringify(request.body),
    }),
    onSuccess: () => {
      setNotice('Done. The employee can see the updated step on the task.');
      void client.invalidateQueries({ queryKey: ['work-task-extension-inbox'] });
      void client.invalidateQueries({ queryKey: ['work-tasks'] });
      void client.invalidateQueries({ queryKey: ['work-task-detail'] });
    },
    onError: (error) => setNotice(errorText(error, 'That extension action could not be completed.')),
  });
  const draftFor = (id: number) => drafts[id] ?? { support: true, note: '', reason: '' };
  const setDraft = (id: number, patch: Partial<{ support: boolean; note: string; reason: string }>) =>
    setDrafts((current) => ({ ...current, [id]: { ...draftFor(id), ...patch } }));
  return <section className="glass-card" aria-label="Extension requests waiting for you">
    <h2>Extension requests waiting for you</h2>
    <p className="status">
      Two different steps land here: as Team Lead you forward a request with your recommendation;
      as Team Lead or Manager you approve or reject. Each card says which step is yours.
    </p>
    {inbox.isPending && <p role="status" className="status">Loading extension requests…</p>}
    {inbox.isError && <p role="alert" className="status error">
      {errorText(inbox.error, 'Extension requests could not be loaded.')}
      {' '}<button type="button" className="text-button" onClick={() => void inbox.refetch()}>Retry</button>
    </p>}
    {inbox.data && inbox.data.length === 0 && (
      <p className="dashboard-empty">Nothing is waiting on you — no TL forwards and no extension decisions.</p>
    )}
    {(inbox.data ?? []).map((extension) => {
      const step = extensionInboxStep(extension);
      const draft = draftFor(extension.id);
      return <article className="tcr-entry" key={extension.id} aria-label={`Extension for ${extension.subject_title ?? 'task'}`}>
        <h3>{extension.subject_title ?? `${extensionSubjectLabel(extension.subject_type)} #${extension.subject_id ?? ''}`}</h3>
        <p className="status"><strong>{step.label}</strong></p>
        <p className="status">
          {extensionSubjectLabel(extension.subject_type)} · {extension.requested_by_name ?? 'Employee'} asks to move{' '}
          {formatDateOnly(extension.original_due_date)} → {formatDateOnly(extension.proposed_due_date)}
          {' '}at {extension.progress_percent}% progress.
          {extension.overdue && <> <Badge slug="overdue" label="Already overdue" /></>}
        </p>
        <p>Reason: {extension.reason}</p>
        {extension.tl_support !== null && <p className="status">
          Team Lead {extension.forwarding_tl_name ?? ''} recommendation:{' '}
          {extension.tl_support ? 'supports the extension' : 'does not support the extension'}
          {extension.tl_note ? ` — ${extension.tl_note}` : ''}
        </p>}
        {step.step === 'tl_forward' && <form className="role-form" aria-label="Forward with recommendation"
          onSubmit={(event) => {
            event.preventDefault();
            act.mutate({
              path: `/api/v1/work-tasks/extension-requests/${extension.id}/forward`,
              body: { support: draft.support, note: draft.note.trim() || null },
            });
          }}>
          <label>Your recommendation<select value={draft.support ? 'support' : 'against'}
            onChange={(event) => setDraft(extension.id, { support: event.target.value === 'support' })}>
            <option value="support">I support this extension</option>
            <option value="against">I do not support this extension</option>
          </select></label>
          <label>Note for {extension.decider_name ?? 'the decider'} (optional)<textarea maxLength={2000}
            value={draft.note} onChange={(event) => setDraft(extension.id, { note: event.target.value })} /></label>
          <button type="submit" className="primary-button" disabled={act.isPending}>
            {act.isPending ? 'Forwarding…' : `Forward to ${extension.decider_name ?? 'decider'} with recommendation`}
          </button>
        </form>}
        {step.step === 'decision' && <form className="role-form" aria-label="Decide extension"
          onSubmit={(event) => event.preventDefault()}>
          <label>Decision reason (optional)<input maxLength={2000} value={draft.reason}
            onChange={(event) => setDraft(extension.id, { reason: event.target.value })} /></label>
          <div className="employee-actions">
            <button type="button" className="primary-button" disabled={act.isPending}
              onClick={() => act.mutate({
                path: `/api/v1/work-tasks/extension-requests/${extension.id}/approve`,
                body: { reason: draft.reason.trim() || null },
              })}>
              {act.isPending ? 'Saving…' : `Approve — new due date ${formatDateOnly(extension.proposed_due_date)}`}
            </button>
            <button type="button" className="secondary-button" disabled={act.isPending}
              onClick={() => act.mutate({
                path: `/api/v1/work-tasks/extension-requests/${extension.id}/reject`,
                body: { reason: draft.reason.trim() || null },
              })}>
              Reject — keep {formatDateOnly(extension.original_due_date)}
            </button>
          </div>
        </form>}
      </article>;
    })}
    {notice && <p role={act.isError ? 'alert' : 'status'} className={act.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

type TaskTab = 'mine' | 'assigned_by_me' | 'team' | 'extensions';

export function WorkTasksPage({ role, user }: { role: Role; user: CurrentUser }) {
  const [tab, setTab] = useState<TaskTab>('mine');
  const [selectedTaskId, setSelectedTaskId] = useState<number | null>(null);
  const myEmployeeId = user.employee?.id ?? null;
  const listScope = tab === 'extensions' ? 'mine' : tab;
  const tasksQuery = useQuery({
    queryKey: ['work-tasks', listScope],
    queryFn: async () => workTasksFromResponse(await api(`/api/v1/work-tasks?scope=${listScope}`)),
    retry: false,
  });
  const knownPeople = useMemo(() => peopleFromTasks(tasksQuery.data ?? []), [tasksQuery.data]);
  const tabs: Array<{ key: TaskTab; label: string }> = [
    { key: 'mine', label: 'My Tasks' },
    { key: 'assigned_by_me', label: 'Assigned by me' },
    { key: 'team', label: 'Team' },
    { key: 'extensions', label: 'Extension requests' },
  ];
  const emptyText = tab === 'mine'
    ? 'No work tasks are assigned to you yet. Anyone can assign you work here — it will appear in My Tasks.'
    : tab === 'assigned_by_me'
      ? 'You have not assigned any work yet. Use “Assign work to anyone” above.'
      : 'No tasks for your team. Team shows work assigned to people in your reporting subtree.';
  return <div className="resource-page">
    <div className="hero compact"><div>
      <div className="hero-kicker">{role} workspace</div>
      <h1>Work Tasks</h1>
      {navItemForPath(role, '/work-tasks')?.description && <p>{navItemForPath(role, '/work-tasks')?.description}</p>}
      <p>Assign work to anyone, track status and progress, and handle deadline extensions inside the system.</p>
    </div></div>
    <CreateTaskForm knownPeople={knownPeople} onCreated={(taskId) => { if (taskId) setSelectedTaskId(taskId); }} />
    <section className="glass-card" aria-label="Work task lists">
      <div className="admin-attendance-tabs" role="tablist" aria-label="Work task views">
        {tabs.map((item) => <button key={item.key} type="button" role="tab"
          aria-selected={tab === item.key}
          className={tab === item.key ? 'primary-button' : 'secondary-button'}
          onClick={() => setTab(item.key)}>
          {item.label}
        </button>)}
      </div>
      {tab === 'extensions' ? <ExtensionInbox /> : <>
        {tasksQuery.isPending && <p role="status" className="status">Loading tasks…</p>}
        {tasksQuery.isError && <p role="alert" className="status error">
          {errorText(tasksQuery.error, 'Work tasks could not be loaded.')}
          {' '}<button type="button" className="text-button" onClick={() => void tasksQuery.refetch()}>Retry</button>
        </p>}
        {tasksQuery.data && tasksQuery.data.length === 0 && <p className="dashboard-empty">{emptyText}</p>}
        {(tasksQuery.data ?? []).length > 0 && <ul className="record-list">
          {(tasksQuery.data ?? []).map((task) => <li key={task.id}>
            <span>
              <strong>{task.title}</strong> <TaskBadges task={task} /><br />
              {task.assigner_name ?? '—'} → {task.assignee_name ?? '—'}
              {' '}· Due {task.due_date ? formatDateOnly(task.due_date) : '—'}
              {' '}· {task.progress_percent}% done
            </span>
            <button type="button" className="secondary-button" onClick={() => setSelectedTaskId(task.id)}>
              Open task
            </button>
          </li>)}
        </ul>}
      </>}
    </section>
    {selectedTaskId !== null && <TaskDetail taskId={selectedTaskId} myEmployeeId={myEmployeeId} role={role}
      knownPeople={knownPeople} onClose={() => setSelectedTaskId(null)} />}
  </div>;
}

/**
 * Project / project-task deadline extension, wired into the project
 * page: request + full history here; the TL-forward / decision steps
 * are handled in Work Tasks → Extension requests (pending_for_me covers
 * project subjects too).
 */
export function ProjectExtensionPanel() {
  const client = useQueryClient();
  const projects = useProjects();
  const [projectId, setProjectId] = useState('');
  const [projectTaskId, setProjectTaskId] = useState('');
  const [notice, setNotice] = useState('');
  const history = useQuery({
    queryKey: ['project-extension-history', projectId],
    enabled: projectId !== '',
    queryFn: async () => extensionsFromResponse(
      await api(`/api/v1/projects/${encodeURIComponent(projectId)}/extension-requests`)),
    retry: false,
  });
  const projectTasks = useQuery({
    queryKey: ['project-extension-tasks', projectId],
    enabled: projectId !== '',
    queryFn: async () => {
      const payload = await api<{ data?: unknown }>(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks?per_page=100`);
      const rows = Array.isArray(payload.data) ? payload.data : [];
      return rows.flatMap((row) => {
        if (!row || typeof row !== 'object') return [];
        const record = row as Record<string, unknown>;
        const id = Number(record.id);
        return Number.isSafeInteger(id) && id > 0 && typeof record.title === 'string'
          ? [{ id, title: record.title, due_on: typeof record.due_on === 'string' ? record.due_on : null }]
          : [];
      });
    },
    retry: false,
  });
  const request = useMutation({
    mutationFn: (values: { reason: string; progress_percent: number; proposed_due_date: string }) => api(
      projectTaskId
        ? `/api/v1/projects/${encodeURIComponent(projectId)}/tasks/${encodeURIComponent(projectTaskId)}/extension-requests`
        : `/api/v1/projects/${encodeURIComponent(projectId)}/extension-requests`,
      { method: 'POST', body: JSON.stringify(values) }),
    onSuccess: () => {
      setNotice('Extension request sent. The decider (and your Team Lead first, when the decider is above them) '
        + 'acts on it in Work Tasks → Extension requests; track the step in the history below.');
      void client.invalidateQueries({ queryKey: ['project-extension-history', projectId] });
      void client.invalidateQueries({ queryKey: ['work-task-extension-inbox'] });
    },
    onError: (error) => setNotice(errorText(error, 'The extension request could not be sent.')),
  });
  return <section className="glass-card" aria-label="Project deadline extension">
    <h2>Project deadline extension</h2>
    <p className="status">
      Cannot finish a project or project task by its deadline? Request an extension here —
      reason, progress and proposed date, decided inside the system by your Team Lead or Manager
      (for Director-assigned work, your Team Lead forwards it first). Decisions are taken in{' '}
      <Link to="/work-tasks">Work Tasks → Extension requests</Link>.
    </p>
    <div className="role-form role-form-grid">
      <label>Project<select value={projectId} disabled={projects.isPending || projects.isError}
        onChange={(event) => { setProjectId(event.target.value); setProjectTaskId(''); setNotice(''); }}>
        <option value="">{projects.isPending ? 'Loading projects…' : 'Select a project'}</option>
        {(projects.data ?? []).map((project) => <option key={project.id} value={project.id}>{project.name}</option>)}
      </select></label>
      <label>Project task (optional — blank extends the project itself)
        <select value={projectTaskId} disabled={!projectId || projectTasks.isPending || projectTasks.isError}
          onChange={(event) => setProjectTaskId(event.target.value)}>
          <option value="">{!projectId ? 'Select a project first' : projectTasks.isPending ? 'Loading tasks…' : 'Whole project deadline'}</option>
          {(projectTasks.data ?? []).map((task) => <option key={task.id} value={task.id}>
            {task.title}{task.due_on ? ` · due ${formatDateOnly(task.due_on)}` : ''}
          </option>)}
        </select></label>
    </div>
    {projects.isError && <p role="alert" className="status error">Projects could not be loaded, so extension requests are unavailable here.</p>}
    {projectId && projectTasks.isError && <p role="alert" className="status error">Project tasks could not be loaded; you can still request a whole-project extension.</p>}
    {projectId && <ExtensionRequestForm pending={request.isPending} currentProgress={0}
      onSubmit={(values) => request.mutate(values)} />}
    {notice && <p role={request.isError ? 'alert' : 'status'} className={request.isError ? 'status error' : 'status'}>{notice}</p>}
    {projectId && <>
      <h3>Extension history for this project</h3>
      {history.isPending && <p role="status" className="status">Loading extension history…</p>}
      {history.isError && <p role="alert" className="status error">
        {errorText(history.error, 'Extension history could not be loaded.')}
        {' '}<button type="button" className="text-button" onClick={() => void history.refetch()}>Retry</button>
      </p>}
      {history.data && <ExtensionTimeline extensions={history.data} />}
    </>}
  </section>;
}
