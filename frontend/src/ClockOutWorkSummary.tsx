import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from './api';

/**
 * Mandatory logout work summary (Yash's rule, 2026-12-13): nobody clocks
 * out until they have filled the whole day's work task-wise — which work,
 * how much, in how many minutes — with the time correctable here. The
 * server rejects clock-out without a valid summary (422
 * WORK_SUMMARY_REQUIRED) and flows the entries into the day's TCR draft;
 * the employee still reviews and submits the TCR from the TCR page.
 *
 * Rows pre-fill from the day's tracked task-time intervals so the employee
 * mostly confirms/adjusts. Tasks worked on but not tracked can be added
 * (when the employee id is known), and general (task-less) work is allowed
 * so non-task work can still clock out.
 */

export type LogoutWorkSummaryEntry = {
  project_id?: number;
  project_task_id?: number;
  minutes: number;
  work_done: string;
};

type SummaryRow = {
  key: string;
  projectId: number | null;
  taskId: number | null;
  label: string;
  trackedMinutes: number | null;
  minutes: string;
  workDone: string;
};

type TaskTimeInterval = {
  project_id?: number;
  project_code?: string | null;
  project_name?: string | null;
  task_id?: number;
  task_code?: string | null;
  task_title?: string | null;
  started_at_utc?: string | null;
  ended_at_utc?: string | null;
};

let rowSequence = 0;
const nextKey = () => `logout-summary-row-${++rowSequence}`;

function utcMs(value: string | null | undefined): number {
  if (!value) return Number.NaN;
  return Date.parse(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
}

/** Aggregate the day's tracked intervals into one pre-filled row per task. */
export function trackedSummaryRows(intervals: TaskTimeInterval[], nowMs: number): SummaryRow[] {
  const byTask = new Map<string, { row: SummaryRow; seconds: number }>();
  for (const interval of intervals) {
    const taskId = Number(interval.task_id);
    const projectId = Number(interval.project_id);
    if (!Number.isSafeInteger(taskId) || taskId < 1) continue;
    const started = utcMs(interval.started_at_utc);
    if (!Number.isFinite(started)) continue;
    const endedRaw = utcMs(interval.ended_at_utc);
    const ended = Number.isFinite(endedRaw) ? endedRaw : nowMs;
    const seconds = Math.max(0, Math.floor((ended - started) / 1000));
    const key = `${projectId}:${taskId}`;
    const existing = byTask.get(key);
    if (existing) {
      existing.seconds += seconds;
      continue;
    }
    const projectLabel = interval.project_name ?? interval.project_code ?? null;
    const taskLabel = `${interval.task_code ? `${interval.task_code} · ` : ''}${interval.task_title ?? `Task ${taskId}`}`;
    byTask.set(key, {
      seconds,
      row: {
        key: nextKey(),
        projectId: Number.isSafeInteger(projectId) && projectId > 0 ? projectId : null,
        taskId,
        label: projectLabel ? `${taskLabel} (${projectLabel})` : taskLabel,
        trackedMinutes: null,
        minutes: '',
        workDone: '',
      },
    });
  }
  return [...byTask.values()].map(({ row, seconds }) => {
    const tracked = Math.floor(seconds / 60);
    return { ...row, trackedMinutes: tracked, minutes: String(Math.max(1, tracked)) };
  });
}

export function summaryRowIsValid(row: SummaryRow): boolean {
  const minutes = Number(row.minutes);
  const note = row.workDone.trim();
  return Number.isInteger(minutes) && minutes >= 1 && minutes <= 1440
    && note.length >= 3 && note.length <= 2000;
}

export function summaryTotalMinutes(rows: SummaryRow[]): number {
  return rows.reduce((total, row) => {
    const minutes = Number(row.minutes);
    return total + (Number.isInteger(minutes) && minutes > 0 ? minutes : 0);
  }, 0);
}

export function logoutSummaryIsValid(rows: SummaryRow[], maxTotalMinutes: number): boolean {
  return rows.length >= 1
    && rows.every(summaryRowIsValid)
    && summaryTotalMinutes(rows) <= Math.min(1440, maxTotalMinutes);
}

/** Session-length cap, mirroring the server: whole minutes rounded up, at least 1. */
export function sessionMinuteCap(sessionStartedAtUtc: string | null | undefined, nowMs: number): number {
  const started = utcMs(sessionStartedAtUtc);
  if (!Number.isFinite(started)) return 1440;
  return Math.max(1, Math.ceil(Math.max(0, nowMs - started) / 60_000));
}

type ProjectOption = { id: number; name: string; project_code: string };
type TaskOption = { id: number; project_id: number; title: string; task_code: string | null };

function recordsOf(value: unknown): Record<string, unknown>[] {
  if (Array.isArray(value)) return value.filter((item): item is Record<string, unknown> => Boolean(item) && typeof item === 'object');
  if (value && typeof value === 'object') {
    const data = (value as Record<string, unknown>).data;
    if (Array.isArray(data)) return recordsOf(data);
  }
  return [];
}

async function pagedRows(path: string): Promise<Record<string, unknown>[]> {
  const first = await api<{ data?: unknown; meta?: Record<string, unknown> }>(`${path}${path.includes('?') ? '&' : '?'}per_page=100&page=1`);
  const rows = recordsOf(first.data);
  const perPage = Number(first.meta?.per_page ?? 100);
  const total = Number(first.meta?.total ?? rows.length);
  const pages = Math.min(10, Math.ceil(total / (Number.isSafeInteger(perPage) && perPage > 0 ? perPage : 100)));
  for (let page = 2; page <= pages; page += 1) {
    const next = await api<{ data?: unknown }>(`${path}${path.includes('?') ? '&' : '?'}per_page=100&page=${page}`);
    rows.push(...recordsOf(next.data));
  }
  return rows;
}

// Same option filters as the TCR editor (EmployeeWorkspacePages): only
// active projects, and only tasks assigned to this employee in an open
// status — the server rejects anything else at clock-out.
function projectOptions(rows: Record<string, unknown>[]): ProjectOption[] {
  return rows.flatMap((row) => {
    const id = Number(row.id);
    return Number.isSafeInteger(id) && id > 0 && row.status === 'active' && typeof row.name === 'string'
      ? [{ id, name: row.name, project_code: String(row.project_code ?? '') }]
      : [];
  });
}

function taskOptions(rows: Record<string, unknown>[], employeeId: number): TaskOption[] {
  return rows.flatMap((row) => {
    const id = Number(row.id);
    const projectId = Number(row.project_id);
    return Number.isSafeInteger(id) && id > 0 && Number.isSafeInteger(projectId) && projectId > 0
      && Number(row.assigned_employee_id) === employeeId
      && ['not_started', 'in_progress', 'pending_review'].includes(String(row.status))
      && typeof row.title === 'string'
      ? [{ id, project_id: projectId, title: row.title, task_code: row.task_code == null ? null : String(row.task_code) }]
      : [];
  });
}

export function ClockOutWorkSummaryForm({
  workDate,
  sessionStartedAtUtc,
  employeeId = null,
  overtime = false,
  submitLabel = 'Clock out',
  submitting = false,
  serverError = null,
  onSubmit,
  onCancel,
}: {
  workDate: string;
  sessionStartedAtUtc: string | null | undefined;
  employeeId?: number | null;
  overtime?: boolean;
  submitLabel?: string;
  submitting?: boolean;
  serverError?: string | null;
  onSubmit: (entries: LogoutWorkSummaryEntry[], overtimeNote: string) => void;
  onCancel: () => void;
}) {
  const [rows, setRows] = useState<SummaryRow[] | null>(null);
  const [overtimeNote, setOvertimeNote] = useState('');
  const [addProjectId, setAddProjectId] = useState('');
  const [addTaskId, setAddTaskId] = useState('');
  const [nowMs, setNowMs] = useState(() => Date.now());

  useEffect(() => {
    const timer = window.setInterval(() => setNowMs(Date.now()), 30_000);
    return () => window.clearInterval(timer);
  }, []);

  const trackedQuery = useQuery({
    queryKey: ['clock-out-tracked-task-time', workDate],
    queryFn: () => api<{ data?: { intervals?: TaskTimeInterval[] } }>(`/api/v1/attendance/me/task-time/days/${workDate}`),
    staleTime: 0,
    retry: false,
  });

  // Seed rows once the tracked intervals arrive (or fail): tracked tasks
  // pre-filled, otherwise one empty general-work row to fill in.
  useEffect(() => {
    if (rows !== null) return;
    if (trackedQuery.isPending) return;
    const tracked = trackedSummaryRows(trackedQuery.data?.data?.intervals ?? [], Date.now());
    setRows(tracked.length > 0 ? tracked : [{
      key: nextKey(), projectId: null, taskId: null, label: 'General work (no task)',
      trackedMinutes: null, minutes: '', workDone: '',
    }]);
  }, [rows, trackedQuery.isPending, trackedQuery.data]);

  const projectsQuery = useQuery({
    queryKey: ['clock-out-summary-projects'],
    enabled: Boolean(employeeId),
    queryFn: async () => projectOptions(await pagedRows('/api/v1/projects')),
    staleTime: 60_000,
    retry: false,
  });
  const tasksQuery = useQuery({
    queryKey: ['clock-out-summary-tasks', addProjectId, employeeId],
    enabled: Boolean(employeeId && addProjectId),
    queryFn: async () => taskOptions(
      await pagedRows(`/api/v1/projects/${Number(addProjectId)}/tasks?assignee_employee_id=${employeeId}`),
      Number(employeeId),
    ),
    staleTime: 60_000,
    retry: false,
  });

  const currentRows = rows ?? [];
  const maxTotalMinutes = sessionMinuteCap(sessionStartedAtUtc, nowMs);
  const totalMinutes = summaryTotalMinutes(currentRows);
  const valid = rows !== null && logoutSummaryIsValid(currentRows, maxTotalMinutes);
  const overCap = totalMinutes > Math.min(1440, maxTotalMinutes);
  const addTaskAlreadyListed = useMemo(
    () => Boolean(addTaskId) && currentRows.some((row) => row.taskId === Number(addTaskId)),
    [addTaskId, currentRows],
  );

  const updateRow = (key: string, patch: Partial<SummaryRow>) =>
    setRows((previous) => (previous ?? []).map((row) => (row.key === key ? { ...row, ...patch } : row)));
  const removeRow = (key: string) =>
    setRows((previous) => (previous ?? []).filter((row) => row.key !== key));
  const addGeneralRow = () => setRows((previous) => [...(previous ?? []), {
    key: nextKey(), projectId: null, taskId: null, label: 'General work (no task)',
    trackedMinutes: null, minutes: '', workDone: '',
  }]);
  const addTaskRow = () => {
    const task = (tasksQuery.data ?? []).find((option) => option.id === Number(addTaskId));
    const project = (projectsQuery.data ?? []).find((option) => option.id === Number(addProjectId));
    if (!task || addTaskAlreadyListed) return;
    setRows((previous) => [...(previous ?? []), {
      key: nextKey(),
      projectId: task.project_id,
      taskId: task.id,
      label: `${task.task_code ? `${task.task_code} · ` : ''}${task.title}${project ? ` (${project.name})` : ''}`,
      trackedMinutes: null,
      minutes: '',
      workDone: '',
    }]);
    setAddTaskId('');
  };

  return (
    <form
      className="role-form"
      aria-label="Clock-out work summary"
      onSubmit={(event) => {
        event.preventDefault();
        if (!valid || submitting) return;
        onSubmit(currentRows.map((row) => ({
          ...(row.projectId ? { project_id: row.projectId } : {}),
          ...(row.taskId ? { project_task_id: row.taskId } : {}),
          minutes: Number(row.minutes),
          work_done: row.workDone.trim(),
        })), overtimeNote.trim());
      }}
    >
      <p>
        Fill the whole day&apos;s work task-wise before clocking out — which work, how much, in how many
        minutes. Correct the minutes where the tracked time is wrong. This goes into today&apos;s TCR
        draft; you review and submit the TCR from the TCR page. Clock-out stays blocked until every
        entry is complete.
      </p>
      {rows === null ? (
        <p role="status">Loading today&apos;s tracked task time…</p>
      ) : (
        <>
          {currentRows.map((row) => (
            <fieldset key={row.key} style={{ border: '1px solid var(--ln)', borderRadius: 12, padding: 12, margin: '0 0 12px' }}>
              <legend style={{ fontWeight: 700, padding: '0 6px' }}>{row.label}</legend>
              {row.trackedMinutes !== null && (
                <small>Tracked today: {row.trackedMinutes} min — adjust the minutes if the real time was different.</small>
              )}
              <label>Minutes spent
                <input
                  type="number"
                  min={1}
                  max={1440}
                  step={1}
                  required
                  value={row.minutes}
                  onChange={(event) => updateRow(row.key, { minutes: event.target.value })}
                  aria-label={`Minutes for ${row.label}`}
                />
              </label>
              <label>Work done
                <textarea
                  required
                  minLength={3}
                  maxLength={2000}
                  value={row.workDone}
                  onChange={(event) => updateRow(row.key, { workDone: event.target.value })}
                  placeholder="What did you do on this?"
                  aria-label={`Work done for ${row.label}`}
                />
              </label>
              <button
                type="button"
                className="secondary-button"
                disabled={currentRows.length <= 1 || submitting}
                onClick={() => removeRow(row.key)}
              >
                Remove entry
              </button>
            </fieldset>
          ))}

          {employeeId ? (
            <div className="role-action-row" style={{ alignItems: 'end', flexWrap: 'wrap' }}>
              <label>Add a task you worked on (not tracked)
                <select value={addProjectId} onChange={(event) => { setAddProjectId(event.target.value); setAddTaskId(''); }}>
                  <option value="">Choose project</option>
                  {(projectsQuery.data ?? []).map((project) => (
                    <option key={project.id} value={project.id}>{project.project_code ? `${project.project_code} · ` : ''}{project.name}</option>
                  ))}
                </select>
              </label>
              <label>Task
                <select value={addTaskId} disabled={!addProjectId} onChange={(event) => setAddTaskId(event.target.value)}>
                  <option value="">Choose task</option>
                  {(tasksQuery.data ?? []).map((task) => (
                    <option key={task.id} value={task.id}>{task.task_code ? `${task.task_code} · ` : ''}{task.title}</option>
                  ))}
                </select>
              </label>
              <button type="button" className="secondary-button" disabled={!addTaskId || addTaskAlreadyListed || submitting} onClick={addTaskRow}>
                Add task
              </button>
              {addTaskAlreadyListed && <small>That task is already in the summary — adjust its minutes instead.</small>}
            </div>
          ) : null}
          <div className="role-action-row">
            <button type="button" className="secondary-button" disabled={submitting} onClick={addGeneralRow}>
              Add general work
            </button>
          </div>

          <p role="status">
            Total: <strong>{totalMinutes} min</strong> of about {maxTotalMinutes} min in this session.
            {overCap && (
              <span role="alert"> The summary claims more minutes than this session lasted — adjust the minutes to match the work done.</span>
            )}
          </p>
          <small>
            Clocked out earlier today as well? Remove anything already added to the TCR draft at that
            clock-out so it is not counted twice.
          </small>

          {overtime && (
            <label>Work done during overtime (sent to your Team Lead)
              <textarea
                maxLength={4000}
                value={overtimeNote}
                onChange={(event) => setOvertimeNote(event.target.value)}
                placeholder="Optional — leave blank and the task-wise summary above is sent as the overtime report"
              />
            </label>
          )}

          {serverError && <p role="alert" className="inline-error">{serverError}</p>}

          <div className="role-action-row">
            <button className="primary-button" type="submit" disabled={!valid || submitting}>
              {submitting ? 'Clocking out…' : submitLabel}
            </button>
            <button className="secondary-button" type="button" disabled={submitting} onClick={onCancel}>
              Cancel
            </button>
          </div>
          {!valid && !overCap && (
            <small>Every entry needs minutes above 0 and a short work-done note before clock-out is allowed.</small>
          )}
        </>
      )}
    </form>
  );
}
