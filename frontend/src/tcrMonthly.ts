/**
 * TCR monthly flow (Yash spec 2026-12-14): every logout report is stored
 * in the employee's own account; at month end the compiled report is
 * submitted once to TL + Manager + Admin and locks. Post-submit fixes go
 * through a TL-approved correction request. Types + pure helpers for the
 * monthly pages; the API contract is TcrMonthlyController.
 */

export type MonthlyDayStatus = 'filled' | 'missing' | 'no_work';

export type MonthlyEntry = {
  id: number | null;
  work_description: string;
  work_completed: string | null;
  duration_minutes: number;
  project_id: number | null;
  project_task_id: number | null;
  work_task_id: number | null;
  remarks: string | null;
};

export type MonthlyDay = {
  date: string;
  status: MonthlyDayStatus;
  entries: MonthlyEntry[];
  total_minutes: number;
  tracked_minutes: number;
  mismatch: boolean;
};

export type MonthlyTotals = {
  total_minutes: number;
  tracked_minutes: number;
  mismatch: boolean;
  filled_days: number;
  missing_days: number;
  no_work_days: number;
};

export type MonthlySubmission = {
  id: number | null;
  status: string;
  submitted_at: string | null;
  deadline: string | null;
  overdue: boolean;
  locked: boolean;
};

export type MonthlyTcr = {
  month: string;
  employee_id: number | null;
  employee_name: string | null;
  employee_number: string | null;
  days: MonthlyDay[];
  totals: MonthlyTotals;
  submission: MonthlySubmission;
  can_submit: boolean;
  can_edit: boolean;
};

export type MonthlyReviewRow = {
  employee_id: number;
  employee_name: string | null;
  employee_number: string | null;
  submission_id: number | null;
  month: string;
  status: string;
  submitted_at: string | null;
  total_minutes: number;
  tracked_minutes: number;
  mismatch: boolean;
};

export type CorrectionChangesSummary = {
  days: number;
  dates: string[];
  entries_count: number;
  total_minutes: number;
};

export type CorrectionRequest = {
  id: number;
  employee_id: number | null;
  employee_name: string | null;
  employee_number: string | null;
  month: string;
  reason: string;
  changes: Array<{ date: string; entries: Array<{ work_description: string; duration_minutes: number | null }> }>;
  changes_summary: CorrectionChangesSummary | null;
  status: string;
  decision_reason: string | null;
  decided_at: string | null;
  created_at: string | null;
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

function num(value: unknown): number {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
}

function intOrNull(value: unknown): number | null {
  const parsed = Number(value);
  return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}

function strOrNull(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value : null;
}

/** Current yyyy-mm in the business timezone (IST), matching the server. */
export function currentMonthIst(now: Date = new Date()): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit',
  }).formatToParts(now);
  const year = parts.find((part) => part.type === 'year')?.value ?? '2026';
  const month = parts.find((part) => part.type === 'month')?.value ?? '01';
  return `${year}-${month}`;
}

export function shiftMonth(month: string, delta: number): string {
  const match = /^(\d{4})-(\d{2})$/.exec(month);
  if (!match) return currentMonthIst();
  const total = Number(match[1]) * 12 + (Number(match[2]) - 1) + delta;
  const year = Math.floor(total / 12);
  const mon = (total % 12) + 1;
  return `${year}-${String(mon).padStart(2, '0')}`;
}

export function monthLabel(month: string): string {
  const match = /^(\d{4})-(\d{2})$/.exec(month);
  if (!match) return month;
  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, 1));
  return new Intl.DateTimeFormat('en-IN', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(date);
}

export function dayStatusLabel(status: MonthlyDayStatus): string {
  if (status === 'filled') return 'Report filled';
  if (status === 'missing') return 'Missing report';
  return 'No work';
}

/**
 * Claimed-vs-tracked mismatch wording. The server flags any difference;
 * the UI shows the exact signed difference so the employee/reviewer sees
 * by how much, never just a red dot.
 */
export function mismatchLabel(claimedMinutes: number, trackedMinutes: number): string | null {
  const diff = claimedMinutes - trackedMinutes;
  if (diff === 0) return null;
  return diff > 0
    ? `Mismatch: claimed ${diff} min more than tracked`
    : `Mismatch: claimed ${Math.abs(diff)} min less than tracked`;
}

export type MonthlySubmitState = {
  /** Submit button enabled (server can_submit and not already locked). */
  enabled: boolean;
  /** Why submit is unavailable / what happens next, always shown. */
  hint: string;
};

export function monthlySubmitState(monthly: Pick<MonthlyTcr, 'can_submit' | 'submission' | 'month'>): MonthlySubmitState {
  if (monthly.submission.locked) {
    return {
      enabled: false,
      hint: 'This month is submitted and locked. Any change now needs a correction request approved by your Team Lead.',
    };
  }
  if (monthly.can_submit) {
    return {
      enabled: true,
      hint: monthly.submission.overdue
        ? 'The submission deadline has passed — you can still submit now; it will be marked overdue.'
        : 'Submitting locks the whole month and sends the compiled report to your Team Lead, Manager and Admin.',
    };
  }
  return {
    enabled: false,
    hint: `Monthly submission opens on the last day of ${monthLabel(monthly.month)}. Keep filling the daily logout reports until then.`,
  };
}

function entryFromRow(row: Record<string, unknown>): MonthlyEntry {
  return {
    id: intOrNull(row.id),
    work_description: typeof row.work_description === 'string' ? row.work_description : '',
    work_completed: strOrNull(row.work_completed),
    duration_minutes: num(row.duration_minutes),
    project_id: intOrNull(row.project_id),
    project_task_id: intOrNull(row.project_task_id),
    work_task_id: intOrNull(row.work_task_id),
    remarks: strOrNull(row.remarks),
  };
}

export function monthlyFromResponse(value: unknown, fallbackMonth: string): MonthlyTcr {
  const data = record(record(value)?.data) ?? record(value) ?? {};
  const totals = record(data.totals) ?? {};
  const submission = record(data.submission) ?? {};
  const employee = record(data.employee) ?? {};
  const days = rows(data.days).flatMap((row): MonthlyDay[] => {
    if (typeof row.date !== 'string') return [];
    const status: MonthlyDayStatus = row.status === 'filled' || row.status === 'missing' ? row.status : 'no_work';
    return [{
      date: row.date,
      status,
      entries: rows(row.entries).map(entryFromRow),
      total_minutes: num(row.total_minutes),
      tracked_minutes: num(row.tracked_minutes),
      mismatch: row.mismatch === true,
    }];
  });
  return {
    month: typeof data.month === 'string' ? data.month : fallbackMonth,
    employee_id: intOrNull(data.employee_id) ?? intOrNull(employee.employee_id),
    employee_name: strOrNull(employee.employee_name),
    employee_number: strOrNull(employee.employee_number),
    days,
    totals: {
      total_minutes: num(totals.total_minutes),
      tracked_minutes: num(totals.tracked_minutes),
      mismatch: totals.mismatch === true,
      filled_days: num(totals.filled_days),
      missing_days: num(totals.missing_days),
      no_work_days: num(totals.no_work_days),
    },
    submission: {
      id: intOrNull(submission.id),
      status: typeof submission.status === 'string' ? submission.status : 'draft',
      submitted_at: strOrNull(submission.submitted_at),
      deadline: strOrNull(submission.deadline),
      overdue: submission.overdue === true,
      locked: submission.locked === true,
    },
    can_submit: data.can_submit === true,
    can_edit: data.can_edit === true,
  };
}

export function monthlyReviewRowsFromResponse(value: unknown): MonthlyReviewRow[] {
  return rows(value).flatMap((row): MonthlyReviewRow[] => {
    const employeeId = intOrNull(row.employee_id);
    if (employeeId === null) return [];
    return [{
      employee_id: employeeId,
      employee_name: strOrNull(row.employee_name),
      employee_number: strOrNull(row.employee_number),
      submission_id: intOrNull(row.submission_id),
      month: typeof row.month === 'string' ? row.month : '',
      status: typeof row.status === 'string' ? row.status : 'submitted',
      submitted_at: strOrNull(row.submitted_at),
      total_minutes: num(row.total_minutes),
      tracked_minutes: num(row.tracked_minutes),
      mismatch: row.mismatch === true,
    }];
  });
}

function changesSummaryFromRow(row: Record<string, unknown>): CorrectionChangesSummary | null {
  const summary = record(row.changes_summary);
  if (!summary) return null;
  return {
    days: num(summary.days),
    dates: Array.isArray(summary.dates)
      ? summary.dates.filter((date): date is string => typeof date === 'string')
      : [],
    entries_count: num(summary.entries_count),
    total_minutes: num(summary.total_minutes),
  };
}

/** One-line queue summary, e.g. "1 day · 2 corrected entries · 480 min claimed". */
export function correctionChangesSummaryLabel(correction: Pick<CorrectionRequest, 'changes' | 'changes_summary'>): string {
  const summary = correction.changes_summary ?? {
    days: correction.changes.length,
    dates: correction.changes.map((change) => change.date),
    entries_count: correction.changes.reduce((total, change) => total + change.entries.length, 0),
    total_minutes: correction.changes.reduce(
      (total, change) => total + change.entries.reduce((sum, entry) => sum + (entry.duration_minutes ?? 0), 0), 0),
  };
  return `${summary.days} day${summary.days === 1 ? '' : 's'}`
    + ` · ${summary.entries_count} corrected entr${summary.entries_count === 1 ? 'y' : 'ies'}`
    + ` · ${summary.total_minutes} min claimed`;
}

export function correctionsFromResponse(value: unknown): CorrectionRequest[] {
  return rows(value).flatMap((row): CorrectionRequest[] => {
    const id = intOrNull(row.id);
    if (id === null) return [];
    return [{
      id,
      employee_id: intOrNull(row.employee_id),
      employee_name: strOrNull(row.employee_name),
      employee_number: strOrNull(row.employee_number),
      month: typeof row.month === 'string' ? row.month : '',
      reason: typeof row.reason === 'string' ? row.reason : '',
      changes_summary: changesSummaryFromRow(row),
      changes: rows(row.changes).flatMap((change) => typeof change.date === 'string'
        ? [{
          date: change.date,
          entries: rows(change.entries).map((entry) => ({
            work_description: typeof entry.work_description === 'string' ? entry.work_description : '',
            duration_minutes: entry.duration_minutes == null ? null : num(entry.duration_minutes),
          })),
        }]
        : []),
      status: typeof row.status === 'string' ? row.status : 'pending',
      decision_reason: strOrNull(row.decision_reason),
      decided_at: strOrNull(row.decided_at),
      created_at: strOrNull(row.created_at),
    }];
  });
}

/**
 * Daily-edit rejection for a submitted month: server answers 422 with
 * errors.month_locked and message prefix TCR_MONTH_LOCKED:. Detect both
 * so the daily editor can point at the correction flow instead of
 * showing a raw validation string.
 */
export function isMonthLockedError(error: unknown): boolean {
  if (!error || typeof error !== 'object') return false;
  const candidate = error as { message?: unknown; errors?: Record<string, string[]> };
  if (candidate.errors && Array.isArray(candidate.errors.month_locked) && candidate.errors.month_locked.length > 0) {
    return true;
  }
  return typeof candidate.message === 'string' && candidate.message.includes('TCR_MONTH_LOCKED');
}

export const MONTH_LOCKED_MESSAGE =
  'This month’s TCR is already submitted and locked, so daily entries cannot be edited. '
  + 'Raise a correction request from the TCR Monthly page — your Team Lead approves it.';
