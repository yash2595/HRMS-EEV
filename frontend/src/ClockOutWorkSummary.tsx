/* eslint-disable react-refresh/only-export-components -- exported pure summary helpers have focused unit coverage. */
import { useEffect, useMemo, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from './api';
import { workTasksFromResponse } from './workTasks';

/**
 * Mandatory logout work summary (Yash's rule, 2026-12-13): nobody clocks
 * out until they have filled the work task-wise — which work, how much, in
 * how many minutes — with the time correctable here. The server rejects
 * clock-out without a valid summary (422 WORK_SUMMARY_REQUIRED) and flows
 * the entries into the day's TCR draft; the employee still reviews and
 * submits the TCR from the TCR page.
 *
 * Rows pre-fill ONLY from the current session's tracked task-time
 * intervals (2026-12-14 fix): the request is session-scoped
 * (?attendance_session_id=) and intervals are additionally clipped
 * client-side to [check-in, now], so a second same-day clock-out is never
 * pre-filled with the first session's already-submitted minutes. Minutes
 * are never silently rescaled — if the total exceeds the session, the form
 * says so with exact numbers and stays submittable-looking (clickable) so
 * the blockers are always visible, never a silent disabled button.
 */

export type LogoutWorkSummaryEntry = {
  project_id?: number;
  project_task_id?: number;
  work_task_id?: number;
  minutes: number;
  work_done: string;
};

export type SummaryRow = {
  key: string;
  projectId: number | null;
  taskId: number | null;
  /** Assigned work task (anyone-to-anyone) this row reports against. */
  workTaskId?: number | null;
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

export const MAX_SUMMARY_ROWS = 50;
export const MAX_OVERTIME_REPORT_CHARS = 4000;

let rowSequence = 0;
const nextKey = () => `logout-summary-row-${++rowSequence}`;

function utcMs(value: string | null | undefined): number {
  if (!value) return Number.NaN;
  return Date.parse(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
}

/**
 * Aggregate tracked intervals into one pre-filled row per task, clipped to
 * the current session window [sessionStartedAtUtc, now]. Intervals ending
 * at or before check-in (e.g. an earlier session the same day, already
 * submitted at that clock-out) are dropped; an interval straddling
 * check-in counts only from check-in. No silent rescaling: the minutes
 * shown are the clipped tracked minutes, exactly.
 */
export function trackedSummaryRows(
  intervals: TaskTimeInterval[],
  nowMs: number,
  sessionStartedAtUtc?: string | null,
): SummaryRow[] {
  const sessionStartMs = utcMs(sessionStartedAtUtc);
  const windowStartMs = Number.isFinite(sessionStartMs) ? sessionStartMs : Number.NEGATIVE_INFINITY;
  const byTask = new Map<string, { row: SummaryRow; seconds: number }>();
  for (const interval of intervals) {
    const taskId = Number(interval.task_id);
    const projectId = Number(interval.project_id);
    if (!Number.isSafeInteger(taskId) || taskId < 1) continue;
    const started = utcMs(interval.started_at_utc);
    if (!Number.isFinite(started)) continue;
    const endedRaw = utcMs(interval.ended_at_utc);
    const ended = Number.isFinite(endedRaw) ? endedRaw : nowMs;
    // Entirely before this session (or starting in the future): not ours.
    if (ended <= windowStartMs || started >= nowMs) continue;
    const clippedStart = Math.max(started, windowStartMs);
    const clippedEnd = Math.min(ended, nowMs);
    if (clippedEnd < clippedStart) continue;
    const seconds = Math.max(0, Math.floor((clippedEnd - clippedStart) / 1000));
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

export type SummaryRowErrors = { minutes?: string; note?: string };

/** Per-row inline errors, worded so the fix is obvious. */
export function summaryRowErrors(row: SummaryRow): SummaryRowErrors {
  const errors: SummaryRowErrors = {};
  const raw = row.minutes.trim();
  const minutes = Number(raw);
  if (raw === '' || !Number.isFinite(minutes)) {
    errors.minutes = 'Enter minutes as a whole number between 1 and 1440.';
  } else if (!Number.isInteger(minutes)) {
    errors.minutes = `Minutes must be a whole number between 1 and 1440 — ${raw} is not. Round it, e.g. ${Math.max(1, Math.round(minutes))}.`;
  } else if (minutes < 1 || minutes > 1440) {
    errors.minutes = `Minutes must be between 1 and 1440 — you entered ${minutes}.`;
  }
  const noteLength = row.workDone.trim().length;
  if (noteLength < 3) {
    errors.note = `Add a short work-done note (at least 3 characters — currently ${noteLength}).`;
  } else if (noteLength > 2000) {
    errors.note = `Note is too long (${noteLength} characters — maximum 2000).`;
  }
  return errors;
}

export function summaryRowIsValid(row: SummaryRow): boolean {
  const errors = summaryRowErrors(row);
  return !errors.minutes && !errors.note;
}

/**
 * Total of the minutes as typed — floats count in the display so the
 * number on screen always matches what the employee typed (validation
 * separately demands whole numbers).
 */
export function summaryTotalMinutes(rows: SummaryRow[]): number {
  return rows.reduce((total, row) => {
    const minutes = Number(row.minutes.trim());
    return total + (row.minutes.trim() !== '' && Number.isFinite(minutes) ? minutes : 0);
  }, 0);
}

/** Display a minute count without float noise: 150, 45.5, 0.1+0.2 → 0.3. */
export function formatMinutesValue(value: number): string {
  return String(Math.round(value * 100) / 100);
}

/** "1h 30m" helper for a minutes value; empty when not a positive number. */
export function minutesHint(value: string | number): string {
  const minutes = typeof value === 'number' ? value : Number(value.trim());
  if (!Number.isFinite(minutes) || minutes <= 0) return '';
  const whole = Math.floor(minutes);
  const hours = Math.floor(whole / 60);
  const rest = whole % 60;
  if (hours === 0) return `${rest}m`;
  return rest === 0 ? `${hours}h` : `${hours}h ${rest}m`;
}

/**
 * Exact, numbered blockers for the footer checklist — the form is never
 * silently unsubmittable; every reason is named with its numbers.
 */
export function logoutSummaryBlockers(rows: SummaryRow[], maxTotalMinutes: number): string[] {
  const blockers: string[] = [];
  if (rows.length === 0) {
    blockers.push('Add at least one entry — general work or a task — before clocking out.');
  }
  if (rows.length > MAX_SUMMARY_ROWS) {
    blockers.push(`Too many entries: ${rows.length} (maximum ${MAX_SUMMARY_ROWS}). Remove ${rows.length - MAX_SUMMARY_ROWS} entr${rows.length - MAX_SUMMARY_ROWS === 1 ? 'y' : 'ies'}.`);
  }
  let minutesProblems = 0;
  let noteProblems = 0;
  for (const row of rows) {
    const errors = summaryRowErrors(row);
    if (errors.minutes) minutesProblems += 1;
    if (errors.note) noteProblems += 1;
  }
  if (minutesProblems > 0) {
    blockers.push(`${minutesProblems} ${minutesProblems === 1 ? 'entry needs' : 'entries need'} valid whole-number minutes (1–1440).`);
  }
  if (noteProblems > 0) {
    blockers.push(`${noteProblems} ${noteProblems === 1 ? 'entry needs' : 'entries need'} a work-done note (at least 3 characters).`);
  }
  const total = summaryTotalMinutes(rows);
  const cap = Math.min(1440, maxTotalMinutes);
  if (total > cap) {
    const over = formatMinutesValue(total - cap);
    blockers.push(cap >= 1440
      ? `Total ${formatMinutesValue(total)} min is ${over} over the 1440 min limit.`
      : `Total ${formatMinutesValue(total)} min is ${over} over this session (${cap} min). Reduce the minutes to match this session only.`);
  }
  return blockers;
}

export function logoutSummaryIsValid(rows: SummaryRow[], maxTotalMinutes: number): boolean {
  return logoutSummaryBlockers(rows, maxTotalMinutes).length === 0;
}

/** Session-length cap, mirroring the server: whole minutes rounded up, at least 1. */
export function sessionMinuteCap(sessionStartedAtUtc: string | null | undefined, nowMs: number): number {
  const started = utcMs(sessionStartedAtUtc);
  if (!Number.isFinite(started)) return 1440;
  return Math.max(1, Math.ceil(Math.max(0, nowMs - started) / 60_000));
}

export type OfficeHoursInfo = {
  configured?: boolean;
  start?: string;
  end?: string;
  timezone?: string;
  is_after_hours?: boolean;
};

/**
 * Outside office hours an open session is overtime work — on BOTH sides of
 * the shift. The session counts as overtime when it STARTED outside office
 * hours (e.g. 01:00 pre-shift, or 21:00 crossing midnight) even if
 * clock-out happens after the shift begins, or when it is still open after
 * hours. Shared by the dashboard and Attendance clock-out so both collect
 * the overtime logout report identically.
 */
export function isOvertimeSessionFor(
  checkInAtUtc: string | null | undefined,
  officeHours: OfficeHoursInfo | null | undefined,
): boolean {
  if (!checkInAtUtc) return false;
  if (officeHours?.is_after_hours === true) return true;
  const checkInMs = utcMs(checkInAtUtc);
  if (!Number.isFinite(checkInMs)) return false;
  const parseMinutes = (value: string | undefined, fallback: number): number => {
    const match = /^(\d{1,2}):(\d{2})/.exec(value ?? '');
    if (!match) return fallback;
    const minutes = Number(match[1]) * 60 + Number(match[2]);
    return minutes >= 0 && minutes < 24 * 60 ? minutes : fallback;
  };
  const startMinutes = parseMinutes(officeHours?.start, 9 * 60);
  const endMinutes = parseMinutes(officeHours?.end, 18 * 60);
  // A 24-hour window (start === end) has no outside.
  if (startMinutes === endMinutes) return false;
  // Local minutes in the office timezone (not a hardcoded IST offset);
  // fall back to Asia/Kolkata when the zone is missing/invalid.
  let minutes: number;
  try {
    const parts = new Intl.DateTimeFormat('en-GB', {
      timeZone: officeHours?.timezone || 'Asia/Kolkata',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(new Date(checkInMs));
    const hour = Number(parts.find((part) => part.type === 'hour')?.value ?? '0') % 24;
    const minute = Number(parts.find((part) => part.type === 'minute')?.value ?? '0');
    minutes = hour * 60 + minute;
  } catch {
    const local = new Date(checkInMs + 5.5 * 60 * 60 * 1000);
    minutes = local.getUTCHours() * 60 + local.getUTCMinutes();
  }
  // No weekend shortcut: the common shift may cover all 7 days, and the
  // server flag already reports weekly-off/holiday as after-hours.
  if (startMinutes < endMinutes) {
    return minutes < startMinutes || minutes >= endMinutes;
  }
  // Overnight window (e.g. 22:00-06:00): inside wraps past midnight, so
  // overtime is the plain daytime gap between end and start.
  return minutes >= endMinutes && minutes < startMinutes;
}

/**
 * Overtime logout report text for the Team Lead. A typed note wins;
 * otherwise the report is composed from the entries. The result is capped
 * at 4000 chars, truncating composed lines at a line boundary where
 * possible so the report never ends mid-sentence unless one line alone
 * exceeds the cap.
 */
export function composeOvertimeReport(
  entries: LogoutWorkSummaryEntry[],
  typedNote: string,
  maxChars: number = MAX_OVERTIME_REPORT_CHARS,
): string {
  const typed = typedNote.trim();
  if (typed) return typed.slice(0, maxChars);
  const lines = entries.map((entry) =>
    `${entry.work_task_id ? `Work task #${entry.work_task_id}` : entry.project_task_id ? `Task #${entry.project_task_id}` : 'General work'} — ${entry.minutes} min: ${entry.work_done}`);
  const kept: string[] = [];
  let length = 0;
  for (const line of lines) {
    const added = (kept.length > 0 ? 1 : 0) + line.length;
    if (length + added > maxChars) break;
    kept.push(line);
    length += added;
  }
  if (kept.length === 0 && lines.length > 0) return lines[0].slice(0, maxChars);
  return kept.join('\n');
}

/**
 * Map server validation errors (work_summary.N.field / entries.N.field)
 * onto row indexes so each rejected entry shows its own message.
 */
export function mapServerRowErrors(
  errors: Record<string, string[]> | null | undefined,
): { rowErrors: Record<number, string[]>; general: string[] } {
  const rowErrors: Record<number, string[]> = {};
  const general: string[] = [];
  for (const [field, messages] of Object.entries(errors ?? {})) {
    const match = /^(?:work_summary|entries)\.(\d+)(?:\..+)?$/.exec(field);
    if (match) {
      const index = Number(match[1]);
      rowErrors[index] = [...(rowErrors[index] ?? []), ...messages];
    } else if (field === 'work_summary' || field === 'entries') {
      general.push(...messages);
    }
  }
  return { rowErrors, general };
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

function generalRow(): SummaryRow {
  return {
    key: nextKey(), projectId: null, taskId: null, label: 'General work (no task)',
    trackedMinutes: null, minutes: '', workDone: '',
  };
}

function formatCheckInIst(value: string | null | undefined): string | null {
  const ms = utcMs(value);
  if (!Number.isFinite(ms)) return null;
  return new Intl.DateTimeFormat('en-IN', {
    timeZone: 'Asia/Kolkata', hour: 'numeric', minute: '2-digit', hour12: true,
  }).format(new Date(ms));
}

function formatWorkDate(workDate: string): string {
  const ms = Date.parse(`${workDate}T00:00:00+05:30`);
  if (!Number.isFinite(ms)) return workDate;
  return new Intl.DateTimeFormat('en-IN', {
    timeZone: 'Asia/Kolkata', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric',
  }).format(new Date(ms));
}

export function ClockOutWorkSummaryForm({
  workDate,
  sessionId = null,
  sessionStartedAtUtc,
  employeeId = null,
  overtime = false,
  title,
  submitLabel = 'Clock out',
  submitting = false,
  serverError = null,
  serverFieldErrors = null,
  onClearServerError,
  onSubmit,
  onCancel,
}: {
  /** The session's own attendance day (not necessarily today). */
  workDate: string;
  /** Current attendance session id — scopes the tracked-time pre-fill. */
  sessionId?: number | null;
  sessionStartedAtUtc: string | null | undefined;
  employeeId?: number | null;
  overtime?: boolean;
  title?: string;
  submitLabel?: string;
  submitting?: boolean;
  serverError?: string | null;
  serverFieldErrors?: Record<string, string[]> | null;
  /** Called on any edit so the parent can drop the stale server banner. */
  onClearServerError?: () => void;
  onSubmit: (entries: LogoutWorkSummaryEntry[], overtimeNote: string) => void;
  onCancel: () => void;
}) {
  const [rows, setRows] = useState<SummaryRow[] | null>(null);
  const [overtimeNote, setOvertimeNote] = useState('');
  const [addProjectId, setAddProjectId] = useState('');
  const [addTaskId, setAddTaskId] = useState('');
  const [nowMs, setNowMs] = useState(() => Date.now());
  const [attempted, setAttempted] = useState(false);
  const [touched, setTouched] = useState<Record<string, boolean>>({});
  const [prefillWarning, setPrefillWarning] = useState<string | null>(null);
  const [rowServerErrors, setRowServerErrors] = useState<Record<number, string[]>>({});
  const [generalServerErrors, setGeneralServerErrors] = useState<string[]>([]);
  const formRef = useRef<HTMLFormElement | null>(null);
  const focusedOnOpenRef = useRef(false);

  useEffect(() => {
    const timer = window.setInterval(() => setNowMs(Date.now()), 15_000);
    return () => window.clearInterval(timer);
  }, []);

  // Bring the form into view on open (both call sites render it inline,
  // possibly below the fold) instead of leaving it off-screen.
  useEffect(() => {
    formRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
  }, []);

  // Sync server row errors whenever a fresh rejection arrives (adjusting
  // state during render, per React docs, instead of an effect).
  const [seenServerFieldErrors, setSeenServerFieldErrors] =
    useState<Record<string, string[]> | null>(null);
  if (serverFieldErrors !== seenServerFieldErrors) {
    setSeenServerFieldErrors(serverFieldErrors);
    if (serverFieldErrors) {
      const mapped = mapServerRowErrors(serverFieldErrors);
      setRowServerErrors(mapped.rowErrors);
      setGeneralServerErrors(mapped.general);
      if (Object.keys(mapped.rowErrors).length > 0) setAttempted(true);
    }
  }

  const trackedQuery = useQuery({
    // Session id in the key: a new session never reuses another session's
    // cached pre-fill. gcTime 0 + isFetchedAfterMount below guarantee the
    // rows seed only from a fresh fetch, never stale cache.
    queryKey: ['clock-out-tracked-task-time', workDate, sessionId ?? 'no-session'],
    queryFn: () => api<{ data?: { intervals?: TaskTimeInterval[] } }>(
      `/api/v1/attendance/me/task-time/days/${workDate}${sessionId ? `?attendance_session_id=${sessionId}` : ''}`,
    ),
    staleTime: 0,
    gcTime: 0,
    retry: false,
  });

  // Seed rows once the fresh tracked intervals arrive: this session's
  // tracked tasks pre-filled, otherwise one empty general-work row. A
  // fetch failure does NOT silently fall back — it shows an error banner
  // with Retry / continue-with-general-work choices.
  useEffect(() => {
    if (rows !== null) return;
    if (!trackedQuery.isSuccess || !trackedQuery.isFetchedAfterMount) return;
    const tracked = trackedSummaryRows(
      trackedQuery.data?.data?.intervals ?? [],
      Date.now(),
      sessionStartedAtUtc,
    );
    // eslint-disable-next-line react-hooks/set-state-in-effect -- one-time seed from the fresh pre-fill fetch
    setRows(tracked.length > 0 ? tracked : [generalRow()]);
  }, [rows, trackedQuery.isSuccess, trackedQuery.isFetchedAfterMount, trackedQuery.data, sessionStartedAtUtc]);

  // Focus the first field once rows are on screen.
  useEffect(() => {
    if (rows === null || focusedOnOpenRef.current) return;
    focusedOnOpenRef.current = true;
    const first = formRef.current?.querySelector<HTMLElement>('[data-clock-out-first-field="true"]');
    first?.focus?.({ preventScroll: true });
  }, [rows]);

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

  // Auto-pull: work tasks assigned to me active on the work date,
  // offered as selectable pre-filled rows carrying work_task_id into
  // the logout summary (and from there into the day's TCR draft).
  const assignedWorkTasksQuery = useQuery({
    queryKey: ['clock-out-work-tasks-for-date', workDate],
    enabled: Boolean(employeeId) && /^\d{4}-\d{2}-\d{2}$/.test(workDate),
    queryFn: async () => workTasksFromResponse(
      await api(`/api/v1/work-tasks/for-date/${encodeURIComponent(workDate)}`)),
    staleTime: 60_000,
    retry: false,
  });

  const currentRows = useMemo(() => rows ?? [], [rows]);
  const maxTotalMinutes = sessionMinuteCap(sessionStartedAtUtc, nowMs);
  const totalMinutes = summaryTotalMinutes(currentRows);
  const capMinutes = Math.min(1440, maxTotalMinutes);
  const overCap = totalMinutes > capMinutes;
  const blockers = useMemo(
    () => (rows === null ? [] : logoutSummaryBlockers(currentRows, maxTotalMinutes)),
    [rows, currentRows, maxTotalMinutes],
  );
  const valid = rows !== null && blockers.length === 0;
  const addTaskAlreadyListed = useMemo(
    () => Boolean(addTaskId) && currentRows.some((row) => row.taskId === Number(addTaskId)),
    [addTaskId, currentRows],
  );

  const checkInLabel = formatCheckInIst(sessionStartedAtUtc);
  const elapsedMinutes = Math.max(0, Math.floor((nowMs - utcMs(sessionStartedAtUtc)) / 60_000));
  const progressPercent = capMinutes > 0 ? Math.min(100, Math.max(0, (totalMinutes / capMinutes) * 100)) : 0;
  const remainingMinutes = capMinutes - totalMinutes;

  const clearRowServerError = (index: number) => {
    setRowServerErrors((previous) => {
      if (!previous[index]) return previous;
      const next = { ...previous };
      delete next[index];
      return next;
    });
    onClearServerError?.();
  };

  const updateRow = (key: string, index: number, patch: Partial<SummaryRow>) => {
    clearRowServerError(index);
    setRows((previous) => (previous ?? []).map((row) => (row.key === key ? { ...row, ...patch } : row)));
  };
  // Removing an entry is always allowed — including the last one, which
  // lands on the empty state with Add general work / Add task.
  const removeRow = (key: string) => {
    onClearServerError?.();
    setRows((previous) => (previous ?? []).filter((row) => row.key !== key));
  };
  const convertToGeneral = (key: string, index: number) => {
    clearRowServerError(index);
    setRows((previous) => (previous ?? []).map((row) => (row.key === key
      ? { ...row, projectId: null, taskId: null, workTaskId: null, label: 'General work (no task)', trackedMinutes: null }
      : row)));
  };
  const addGeneralRow = () => setRows((previous) => [...(previous ?? []), generalRow()]);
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
  const focusAddTask = () => {
    const select = formRef.current?.querySelector<HTMLElement>('[data-clock-out-add-project="true"]');
    select?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
    select?.focus?.({ preventScroll: true });
  };
  const markTouched = (key: string, field: 'minutes' | 'note') =>
    setTouched((previous) => ({ ...previous, [`${key}:${field}`]: true }));

  const handleSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    if (rows === null || submitting) return;
    if (!valid) {
      // Never a silent dead button: show every error and take the
      // employee to the first field that needs fixing.
      setAttempted(true);
      window.setTimeout(() => {
        const firstInvalid = formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]');
        firstInvalid?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
        firstInvalid?.focus?.({ preventScroll: true });
      }, 0);
      return;
    }
    onSubmit(currentRows.map((row) => ({
      ...(row.projectId ? { project_id: row.projectId } : {}),
      ...(row.taskId ? { project_task_id: row.taskId } : {}),
      ...(row.workTaskId ? { work_task_id: row.workTaskId } : {}),
      minutes: Number(row.minutes),
      work_done: row.workDone.trim(),
    })), overtimeNote.trim());
  };

  const prefillFailed = rows === null && trackedQuery.isError && trackedQuery.isFetchedAfterMount;
  const prefillLoading = rows === null && !prefillFailed;

  return (
    <form
      ref={formRef}
      className="role-form clock-out-summary"
      aria-label="Clock-out work summary"
      noValidate
      onSubmit={handleSubmit}
    >
      <div className="clock-out-header">
        <h3 className="clock-out-title">
          {title ?? (overtime ? 'Overtime logout — work summary' : 'Clock out — work summary')}
        </h3>
        <div className="clock-out-pills" aria-label="Session details">
          {checkInLabel && <span className="clock-out-pill">Checked in {checkInLabel} IST</span>}
          {Number.isFinite(elapsedMinutes) && checkInLabel && (
            <span className="clock-out-pill">Session so far: {minutesHint(elapsedMinutes) || '0m'} ({elapsedMinutes} min)</span>
          )}
          <span className="clock-out-pill">{formatWorkDate(workDate)}</span>
          {overtime && <span className="clock-out-pill clock-out-pill-overtime">Overtime — report goes to your Team Lead</span>}
        </div>
        <p className="clock-out-instruction">
          Confirm this session&apos;s work task-wise; it is added to the TCR draft for you to review and submit.
        </p>
      </div>

      {prefillWarning && (
        <div role="alert" className="clock-out-banner clock-out-banner-error">
          <span>{prefillWarning}</span>
        </div>
      )}

      {prefillLoading && (
        <p role="status" className="clock-out-loading">Loading this session&apos;s tracked task time…</p>
      )}

      {prefillFailed && (
        <div role="alert" className="clock-out-banner clock-out-banner-error">
          <span>
            This session&apos;s tracked task time could not be loaded, so nothing is pre-filled.
            Retry, or continue and enter the work manually as general work / tasks.
          </span>
          <span className="clock-out-banner-actions">
            <button
              type="button"
              className="secondary-button"
              disabled={trackedQuery.isFetching}
              onClick={() => void trackedQuery.refetch()}
            >
              {trackedQuery.isFetching ? 'Retrying…' : 'Retry'}
            </button>
            <button
              type="button"
              className="secondary-button"
              onClick={() => {
                setPrefillWarning('Tracked task time could not be loaded — enter this session\'s work manually below.');
                setRows([generalRow()]);
              }}
            >
              Continue with general work
            </button>
          </span>
        </div>
      )}

      {rows !== null && (
        <>
          {currentRows.length === 0 ? (
            <div className="clock-out-empty">
              <p>No entries yet. Clock-out needs at least one entry for this session.</p>
              <div className="clock-out-empty-actions">
                <button type="button" className="secondary-button" disabled={submitting} onClick={addGeneralRow}>
                  Add general work
                </button>
                {employeeId ? (
                  <button type="button" className="secondary-button" disabled={submitting} onClick={focusAddTask}>
                    Add task
                  </button>
                ) : null}
              </div>
            </div>
          ) : currentRows.map((row, index) => {
            const errors = summaryRowErrors(row);
            const showMinutesError = Boolean(errors.minutes) && (attempted || touched[`${row.key}:minutes`]);
            const showNoteError = Boolean(errors.note) && (attempted || touched[`${row.key}:note`]);
            const serverMessages = rowServerErrors[index] ?? [];
            const rowInvalid = showMinutesError || showNoteError || serverMessages.length > 0;
            const hint = minutesHint(row.minutes);
            return (
              <fieldset
                key={row.key}
                className={`tcr-entry clock-out-entry${rowInvalid ? ' is-invalid' : ''}`}
                aria-label={`Entry ${index + 1}: ${row.label}`}
              >
                <div className="clock-out-entry-header">
                  <span className="clock-out-entry-label">{row.label}</span>
                  {row.trackedMinutes !== null && (
                    <span className="clock-out-pill" title="Tracked in this session — adjust the minutes if the real time was different">
                      Tracked {row.trackedMinutes} min
                    </span>
                  )}
                  {(row.taskId !== null || row.workTaskId) && (
                    <button
                      type="button"
                      className="text-button clock-out-entry-action"
                      disabled={submitting}
                      onClick={() => convertToGeneral(row.key, index)}
                    >
                      Convert to general work
                    </button>
                  )}
                  <button
                    type="button"
                    className="text-button clock-out-entry-action"
                    disabled={submitting}
                    onClick={() => removeRow(row.key)}
                    aria-label={`Remove entry ${row.label}`}
                  >
                    Remove
                  </button>
                </div>
                <div className="clock-out-entry-body">
                  <label className="clock-out-minutes-field">
                    Minutes spent
                    <input
                      type="number"
                      inputMode="numeric"
                      min={1}
                      max={1440}
                      step={1}
                      value={row.minutes}
                      disabled={submitting}
                      data-clock-out-first-field={index === 0 ? 'true' : undefined}
                      aria-invalid={showMinutesError || undefined}
                      aria-describedby={showMinutesError ? `${row.key}-minutes-error` : undefined}
                      onChange={(event) => updateRow(row.key, index, { minutes: event.target.value })}
                      onBlur={() => markTouched(row.key, 'minutes')}
                      aria-label={`Minutes for ${row.label}`}
                    />
                    {hint && !showMinutesError && <small className="clock-out-field-hint">= {hint}</small>}
                    {showMinutesError && (
                      <small id={`${row.key}-minutes-error`} role="alert" className="clock-out-field-error">
                        {errors.minutes}
                      </small>
                    )}
                  </label>
                  <label className="clock-out-note-field">
                    Work done
                    <textarea
                      maxLength={2000}
                      value={row.workDone}
                      disabled={submitting}
                      aria-invalid={showNoteError || undefined}
                      aria-describedby={showNoteError ? `${row.key}-note-error` : undefined}
                      onChange={(event) => updateRow(row.key, index, { workDone: event.target.value })}
                      onBlur={() => markTouched(row.key, 'note')}
                      placeholder="What did you do on this?"
                      aria-label={`Work done for ${row.label}`}
                    />
                    <small className="clock-out-field-hint">
                      {row.workDone.trim().length}/2000 characters (minimum 3)
                    </small>
                    {showNoteError && (
                      <small id={`${row.key}-note-error`} role="alert" className="clock-out-field-error">
                        {errors.note}
                      </small>
                    )}
                  </label>
                </div>
                {serverMessages.map((message) => (
                  <p key={message} role="alert" className="clock-out-field-error">{message}</p>
                ))}
              </fieldset>
            );
          })}

          <div className="clock-out-add">
            {employeeId ? (
              <div className="clock-out-add-task">
                <label>
                  Add a task you worked on (not tracked)
                  <select
                    value={addProjectId}
                    disabled={submitting || projectsQuery.isPending}
                    data-clock-out-add-project="true"
                    onChange={(event) => { setAddProjectId(event.target.value); setAddTaskId(''); }}
                  >
                    <option value="">{projectsQuery.isPending ? 'Loading projects…' : 'Choose project'}</option>
                    {(projectsQuery.data ?? []).map((project) => (
                      <option key={project.id} value={project.id}>{project.project_code ? `${project.project_code} · ` : ''}{project.name}</option>
                    ))}
                  </select>
                </label>
                <label>
                  Task
                  <select
                    value={addTaskId}
                    disabled={submitting || !addProjectId || tasksQuery.isPending}
                    onChange={(event) => setAddTaskId(event.target.value)}
                  >
                    <option value="">
                      {!addProjectId ? 'Choose a project first' : tasksQuery.isPending ? 'Loading tasks…' : 'Choose task'}
                    </option>
                    {(tasksQuery.data ?? []).map((task) => (
                      <option key={task.id} value={task.id}>{task.task_code ? `${task.task_code} · ` : ''}{task.title}</option>
                    ))}
                  </select>
                </label>
                <button
                  type="button"
                  className="secondary-button"
                  disabled={!addTaskId || addTaskAlreadyListed || submitting}
                  onClick={addTaskRow}
                >
                  Add task
                </button>
                <div className="clock-out-add-status">
                  {projectsQuery.isPending && <small role="status">Loading projects…</small>}
                  {projectsQuery.isError && (
                    <small role="alert" className="clock-out-field-error">
                      Projects could not be loaded.{' '}
                      <button type="button" className="text-button clock-out-inline-retry" onClick={() => void projectsQuery.refetch()}>Retry</button>
                    </small>
                  )}
                  {!projectsQuery.isPending && !projectsQuery.isError && (projectsQuery.data ?? []).length === 0 && (
                    <small>No active projects available to add.</small>
                  )}
                  {addProjectId && tasksQuery.isPending && <small role="status">Loading tasks…</small>}
                  {addProjectId && tasksQuery.isError && (
                    <small role="alert" className="clock-out-field-error">
                      Tasks could not be loaded.{' '}
                      <button type="button" className="text-button clock-out-inline-retry" onClick={() => void tasksQuery.refetch()}>Retry</button>
                    </small>
                  )}
                  {addProjectId && !tasksQuery.isPending && !tasksQuery.isError && (tasksQuery.data ?? []).length === 0 && (
                    <small>No open tasks assigned to you in this project.</small>
                  )}
                  {addTaskAlreadyListed && <small>That task is already in the summary — adjust its minutes instead.</small>}
                </div>
              </div>
            ) : null}
            {employeeId ? (
              <div className="clock-out-add-task" aria-label="Assigned work tasks for today">
                <span>Your assigned work tasks today — add the ones you worked on:</span>
                {assignedWorkTasksQuery.isPending && <small role="status">Loading assigned tasks…</small>}
                {assignedWorkTasksQuery.isError && (
                  <small role="alert" className="clock-out-field-error">
                    Assigned tasks could not be loaded.{' '}
                    <button type="button" className="text-button clock-out-inline-retry" onClick={() => void assignedWorkTasksQuery.refetch()}>Retry</button>
                  </small>
                )}
                {!assignedWorkTasksQuery.isPending && !assignedWorkTasksQuery.isError
                  && (assignedWorkTasksQuery.data ?? []).length === 0 && (
                  <small>No assigned work tasks are active today.</small>
                )}
                {(assignedWorkTasksQuery.data ?? []).map((task) => {
                  const alreadyAdded = currentRows.some((row) => row.workTaskId === task.id);
                  return <button key={task.id} type="button" className="secondary-button"
                    disabled={submitting || alreadyAdded || currentRows.length >= MAX_SUMMARY_ROWS}
                    onClick={() => setRows((previous) => [...(previous ?? []), {
                      key: nextKey(),
                      projectId: task.project_id,
                      taskId: null,
                      workTaskId: task.id,
                      label: task.title,
                      trackedMinutes: null,
                      minutes: '',
                      workDone: '',
                    }])}>
                    {alreadyAdded ? `Added: ${task.title}` : `Add: ${task.title}`}
                  </button>;
                })}
              </div>
            ) : null}
            <button type="button" className="secondary-button clock-out-add-general" disabled={submitting} onClick={addGeneralRow}>
              Add general work
            </button>
          </div>

          {overtime && (
            <label className="clock-out-overtime-note">
              Work done during overtime (sent to your Team Lead)
              <textarea
                maxLength={MAX_OVERTIME_REPORT_CHARS}
                value={overtimeNote}
                disabled={submitting}
                onChange={(event) => { onClearServerError?.(); setOvertimeNote(event.target.value); }}
                placeholder="Optional — leave blank and the task-wise summary above is sent as the overtime report"
              />
              <small className="clock-out-field-hint">{overtimeNote.trim().length}/{MAX_OVERTIME_REPORT_CHARS} characters</small>
            </label>
          )}
        </>
      )}

      {(serverError || generalServerErrors.length > 0) && (
        <div role="alert" className="clock-out-banner clock-out-banner-error">
          {serverError && <span>{serverError}</span>}
          {generalServerErrors.map((message) => <span key={message}>{message}</span>)}
        </div>
      )}

      <div className="clock-out-footer">
        {rows !== null && (
          <>
            <div className="clock-out-total" role="status">
              <span>
                Total <strong>{formatMinutesValue(totalMinutes)} min</strong>
                {minutesHint(totalMinutes) ? ` (${minutesHint(totalMinutes)})` : ''} of {capMinutes} min in this session
              </span>
              <span className={overCap ? 'clock-out-over-text' : 'clock-out-remaining-text'}>
                {overCap
                  ? `${formatMinutesValue(totalMinutes - capMinutes)} min over this session`
                  : remainingMinutes > 0
                    ? `${formatMinutesValue(remainingMinutes)} min remaining`
                    : 'Matches the session length'}
              </span>
            </div>
            <span className={`bar clock-out-progress${overCap ? ' is-over' : ''}`} aria-hidden="true">
              <i style={{ width: `${progressPercent}%` }} />
            </span>
            {blockers.length > 0 && (
              <ul className="clock-out-checklist" aria-label="What is blocking clock-out">
                {blockers.map((blocker) => <li key={blocker}>{blocker}</li>)}
              </ul>
            )}
          </>
        )}
        <div className="clock-out-footer-actions">
          <button className="secondary-button" type="button" disabled={submitting} onClick={onCancel}>
            Cancel
          </button>
          <button
            className="primary-button"
            type="submit"
            disabled={rows === null || submitting}
            aria-disabled={rows !== null && !valid && !submitting ? true : undefined}
          >
            {submitting ? 'Clocking out…' : submitLabel}
          </button>
        </div>
      </div>
    </form>
  );
}
