
import { useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ApiError, api, apiBlob } from './api';
import { formatDateOnly, formatDurationMinutes, formatEnumText, formatTimestamp } from './format';
import {
  correctionChangesSummaryLabel,
  correctionsFromResponse,
  currentMonthIst,
  dayStatusLabel,
  mismatchLabel,
  monthLabel,
  monthlyFromResponse,
  monthlyReviewRowsFromResponse,
  monthlySubmitState,
  shiftMonth,
  type CorrectionRequest,
  type MonthlyDay,
  type MonthlyTcr,
} from './tcrMonthly';
import { workTasksFromResponse } from './workTasks';
import type { Role } from './workspace';

/**
 * TCR monthly pages (2026-12-14): the employee's own compiled month
 * (submit + lock + Excel/PDF + correction requests) and the reviewer
 * view for TL / Manager / Admin (submitted reports in their scope).
 * Daily logout reports stay in the employee's account until the month
 * is submitted — nothing here sends a daily report to the TL.
 */

function errorText(error: unknown, fallback: string): string {
  return error instanceof ApiError ? error.message : fallback;
}

function StatusBadge({ status, label }: { status: string; label: string }) {
  const slug = status.toLowerCase().replace(/[^a-z]+/g, '-');
  return <span className={`role-field role-status-badge status-${slug}`}>{label}</span>;
}

export function MonthPicker({ month, onChange }: { month: string; onChange: (month: string) => void }) {
  return <div className="role-inline" aria-label="Month selection">
    <button type="button" className="secondary-button" onClick={() => onChange(shiftMonth(month, -1))}>Previous month</button>
    <label>Month<input type="month" value={month} max={currentMonthIst()}
      onChange={(event) => { if (/^\d{4}-\d{2}$/.test(event.target.value)) onChange(event.target.value); }} /></label>
    <button type="button" className="secondary-button" disabled={month >= currentMonthIst()}
      onClick={() => onChange(shiftMonth(month, 1))}>Next month</button>
    <strong>{monthLabel(month)}</strong>
  </div>;
}

async function downloadMonthly(month: string, format: 'xlsx' | 'pdf', employeeId?: number): Promise<void> {
  const params = new URLSearchParams({ format });
  if (employeeId) params.set('employee_id', String(employeeId));
  const blob = await apiBlob(`/api/v1/tcr/monthly/${encodeURIComponent(month)}/export?${params.toString()}`);
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `tcr-${month}${employeeId ? `-employee-${employeeId}` : ''}.${format}`;
  link.rel = 'noopener';
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

function DownloadButtons({ month, employeeId }: { month: string; employeeId?: number }) {
  const [notice, setNotice] = useState('');
  const download = useMutation({
    mutationFn: (format: 'xlsx' | 'pdf') => downloadMonthly(month, format, employeeId),
    onSuccess: (_data, format) => setNotice(`Monthly TCR ${format === 'xlsx' ? 'Excel' : 'PDF'} downloaded.`),
    onError: (error) => setNotice(errorText(error, 'The monthly TCR export could not be downloaded.')),
  });
  return <span className="employee-actions">
    <button type="button" className="secondary-button" disabled={download.isPending}
      onClick={() => { setNotice(''); download.mutate('xlsx'); }}>
      {download.isPending ? 'Preparing…' : 'Download Excel'}
    </button>
    <button type="button" className="secondary-button" disabled={download.isPending}
      onClick={() => { setNotice(''); download.mutate('pdf'); }}>
      {download.isPending ? 'Preparing…' : 'Download PDF'}
    </button>
    {notice && <span role={download.isError ? 'alert' : 'status'} className={download.isError ? 'status error' : 'status'}>{notice}</span>}
  </span>;
}

export function MonthlyDayList({ days }: { days: MonthlyDay[] }) {
  if (days.length === 0) {
    return <p className="dashboard-empty">No days were returned for this month.</p>;
  }
  return <div className="employee-table-wrap"><table>
    <thead><tr>
      <th>Date</th><th>Report</th><th>Work entries</th><th>Claimed</th><th>Tracked</th><th>Cross-check</th>
    </tr></thead>
    <tbody>{days.map((day) => {
      const mismatch = day.mismatch ? mismatchLabel(day.total_minutes, day.tracked_minutes) : null;
      return <tr key={day.date} className={day.status === 'missing' ? 'tcr-monthly-missing-row' : undefined}>
        <td>{formatDateOnly(day.date)}</td>
        <td><StatusBadge status={day.status === 'filled' ? 'submitted' : day.status === 'missing' ? 'overdue' : 'weekly-off'}
          label={dayStatusLabel(day.status)} /></td>
        <td>{day.entries.length === 0
          ? (day.status === 'missing' ? 'Worked this day but no logout report was filled.' : '—')
          : <ul className="record-list">{day.entries.map((entry, index) => <li key={entry.id ?? index}>
            <span>{entry.work_description || 'Work entry'} · {formatDurationMinutes(entry.duration_minutes)}
              {entry.work_task_id ? ` · Work task #${entry.work_task_id}` : ''}</span>
          </li>)}</ul>}</td>
        <td>{formatDurationMinutes(day.total_minutes)}</td>
        <td>{formatDurationMinutes(day.tracked_minutes)}</td>
        <td>{mismatch
          ? <StatusBadge status="overdue" label={mismatch} />
          : <span className="status">Matches tracked time</span>}</td>
      </tr>;
    })}</tbody>
  </table></div>;
}

function MonthlyTotalsCard({ monthly }: { monthly: MonthlyTcr }) {
  const mismatch = monthly.totals.mismatch
    ? mismatchLabel(monthly.totals.total_minutes, monthly.totals.tracked_minutes)
    : null;
  return <section className="glass-card" aria-label="Monthly totals">
    <h2>{monthLabel(monthly.month)} totals</h2>
    <p className="status">
      Claimed <strong>{formatDurationMinutes(monthly.totals.total_minutes)}</strong>
      {' '}· Tracked <strong>{formatDurationMinutes(monthly.totals.tracked_minutes)}</strong>
      {' '}· {monthly.totals.filled_days} filled · {monthly.totals.missing_days} missing · {monthly.totals.no_work_days} no-work days
    </p>
    {mismatch
      ? <p role="alert" className="status error">{mismatch}. The difference is flagged for your Team Lead, Manager and Admin on submission.</p>
      : <p className="status">Claimed time matches tracked attendance time for this month.</p>}
    {monthly.totals.missing_days > 0 && !monthly.submission.locked && (
      <p role="alert" className="status error">
        {monthly.totals.missing_days} day{monthly.totals.missing_days === 1 ? '' : 's'} worked but no logout report filled
        (highlighted below). Fill them from the <Link to="/tcr">daily TCR page</Link> before submitting the month.
      </p>
    )}
  </section>;
}

type CorrectionEntryDraft = { work_description: string; duration_minutes: string; work_task_id: string };

function CorrectionRequestForm({ month, days, onCreated }: {
  month: string;
  days: MonthlyDay[];
  onCreated: () => void;
}) {
  const [date, setDate] = useState(days[0]?.date ?? `${month}-01`);
  const [reason, setReason] = useState('');
  const [entries, setEntries] = useState<CorrectionEntryDraft[]>([{ work_description: '', duration_minutes: '', work_task_id: '' }]);
  const [notice, setNotice] = useState('');
  const forDate = useQuery({
    queryKey: ['work-tasks-for-date', date],
    enabled: /^\d{4}-\d{2}-\d{2}$/.test(date),
    queryFn: async () => workTasksFromResponse(await api(`/api/v1/work-tasks/for-date/${encodeURIComponent(date)}`)),
    retry: false,
  });
  const create = useMutation({
    mutationFn: () => api(`/api/v1/tcr/monthly/${encodeURIComponent(month)}/correction-requests`, {
      method: 'POST',
      body: JSON.stringify({
        reason: reason.trim(),
        changes: [{
          date,
          entries: entries.map((entry) => ({
            work_description: entry.work_description.trim(),
            duration_minutes: Number(entry.duration_minutes),
            ...(entry.work_task_id ? { work_task_id: Number(entry.work_task_id) } : {}),
          })),
        }],
      }),
    }),
    onSuccess: () => {
      setNotice('Correction request sent to your Team Lead. The locked month changes only if it is approved.');
      setReason('');
      setEntries([{ work_description: '', duration_minutes: '', work_task_id: '' }]);
      onCreated();
    },
    onError: (error) => setNotice(errorText(error, 'The correction request could not be sent.')),
  });
  const valid = reason.trim().length >= 3
    && entries.length > 0
    && entries.every((entry) => entry.work_description.trim() !== ''
      && Number.isInteger(Number(entry.duration_minutes))
      && Number(entry.duration_minutes) >= 1
      && Number(entry.duration_minutes) <= 1440);
  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (valid && !create.isPending) create.mutate();
  };
  return <form className="role-form" onSubmit={submit} aria-label="Correction request">
    <h3>Request a correction</h3>
    <p className="status">
      The submitted month is locked. Describe the corrected entries for one day;
      your Team Lead approves or rejects the request, and only an approved correction changes the report.
    </p>
    <label>Day to correct<input type="date" required min={`${month}-01`} value={date}
      onChange={(event) => setDate(event.target.value)} /></label>
    <label>Reason<textarea required minLength={3} maxLength={2000} value={reason}
      onChange={(event) => setReason(event.target.value)}
      placeholder="Why does this day need correction?" /></label>
    {entries.map((entry, index) => <fieldset className="tcr-entry" key={index}>
      <legend>Corrected entry {index + 1}</legend>
      <label>Work description<input required maxLength={1000} value={entry.work_description}
        onChange={(event) => setEntries((current) => current.map((item, i) => i === index ? { ...item, work_description: event.target.value } : item))} /></label>
      <label>Duration (minutes)<input required type="number" min={1} max={1440} step={1} value={entry.duration_minutes}
        onChange={(event) => setEntries((current) => current.map((item, i) => i === index ? { ...item, duration_minutes: event.target.value } : item))} /></label>
      <label>Assigned work task (optional)<select value={entry.work_task_id}
        disabled={forDate.isPending || forDate.isError}
        onChange={(event) => setEntries((current) => current.map((item, i) => i === index ? { ...item, work_task_id: event.target.value } : item))}>
        <option value="">{forDate.isPending ? 'Loading your tasks for this day…' : 'No work task'}</option>
        {(forDate.data ?? []).map((task) => <option key={task.id} value={task.id}>{task.title}</option>)}
      </select></label>
      {entries.length > 1 && <button type="button" className="text-button"
        onClick={() => setEntries((current) => current.filter((_, i) => i !== index))}>Remove entry</button>}
    </fieldset>)}
    {forDate.isError && <p role="alert" className="status error">Your assigned tasks for this day could not be loaded; the correction can still be sent without one.</p>}
    <div className="employee-actions">
      <button type="button" className="secondary-button" disabled={entries.length >= 50}
        onClick={() => setEntries((current) => [...current, { work_description: '', duration_minutes: '', work_task_id: '' }])}>
        Add corrected entry
      </button>
      <button type="submit" className="primary-button" disabled={!valid || create.isPending}>
        {create.isPending ? 'Sending…' : 'Send correction request to Team Lead'}
      </button>
    </div>
    {notice && <p role={create.isError ? 'alert' : 'status'} className={create.isError ? 'status error' : 'status'}>{notice}</p>}
  </form>;
}

function CorrectionList({ corrections }: { corrections: CorrectionRequest[] }) {
  if (corrections.length === 0) {
    return <p className="dashboard-empty">No correction requests for this month yet.</p>;
  }
  return <ul className="record-list">{corrections.map((correction) => <li key={correction.id}>
    <span>
      <strong>Correction #{correction.id}</strong> · <StatusBadge status={correction.status} label={formatEnumText(correction.status)} />
      {' '}· {correction.reason}
      {correction.changes.map((change) => <span key={change.date}> · {formatDateOnly(change.date)}: {change.entries.map((entry) => entry.work_description).join('; ')}</span>)}
      {correction.decision_reason ? ` · Decision: ${correction.decision_reason}` : ''}
      {correction.created_at ? ` · Requested ${formatTimestamp(correction.created_at)}` : ''}
    </span>
  </li>)}</ul>;
}

export function TcrMonthlyPage({ role }: { role: Role }) {
  const client = useQueryClient();
  const [month, setMonth] = useState(currentMonthIst());
  const [confirming, setConfirming] = useState(false);
  const [notice, setNotice] = useState('');
  const monthlyQuery = useQuery({
    queryKey: ['tcr-monthly', month],
    queryFn: async () => monthlyFromResponse(await api(`/api/v1/tcr/monthly/${encodeURIComponent(month)}`), month),
    retry: false,
  });
  const correctionsQuery = useQuery({
    queryKey: ['tcr-monthly-corrections', month],
    queryFn: async () => correctionsFromResponse(
      await api(`/api/v1/tcr/monthly/${encodeURIComponent(month)}/correction-requests`)),
    retry: false,
  });
  const submit = useMutation({
    mutationFn: () => api(`/api/v1/tcr/monthly/${encodeURIComponent(month)}/submit`, { method: 'POST', body: '{}' }),
    onSuccess: () => {
      setConfirming(false);
      setNotice(`Monthly TCR for ${monthLabel(month)} submitted and locked. Your Team Lead, Manager and Admin have been notified.`);
      void client.invalidateQueries({ queryKey: ['tcr-monthly', month] });
      void client.invalidateQueries({ queryKey: ['tcr-monthly-corrections', month] });
    },
    onError: (error) => setNotice(errorText(error, 'The monthly TCR could not be submitted.')),
  });
  const monthly = monthlyQuery.data;
  const submitState = monthly ? monthlySubmitState(monthly) : null;
  return <div className="resource-page">
    <div className="hero compact"><div>
      <div className="hero-kicker">{role} workspace</div>
      <h1>Monthly Report (TCR)</h1>
      <p>Your daily logout reports compile here. At month end, submit once — the report goes to your Team Lead, Manager and Admin as Excel/PDF and the month locks.</p>
    </div></div>
    <section className="glass-card">
      <MonthPicker month={month} onChange={(next) => { setMonth(next); setConfirming(false); setNotice(''); }} />
      <p className="status">Daily entries are filled at clock-out and reviewed on the <Link to="/tcr">daily TCR page</Link>.</p>
    </section>
    {monthlyQuery.isPending && <p role="status" className="dashboard-empty">Loading your {monthLabel(month)} TCR…</p>}
    {monthlyQuery.isError && <section className="glass-card">
      <p role="alert" className="status error">{errorText(monthlyQuery.error, 'Your monthly TCR could not be loaded.')}</p>
      <button type="button" className="secondary-button" onClick={() => void monthlyQuery.refetch()}>Retry</button>
    </section>}
    {monthly && <>
      <section className="glass-card" aria-label="Submission status">
        <h2>Submission</h2>
        <p className="status">
          Status <StatusBadge status={monthly.submission.locked ? 'submitted' : 'draft'}
            label={monthly.submission.locked ? 'Submitted · locked' : 'Not submitted yet'} />
          {monthly.submission.deadline && <> · Deadline {formatDateOnly(monthly.submission.deadline)}</>}
          {monthly.submission.overdue && <> · <StatusBadge status="overdue" label="Overdue" /></>}
          {monthly.submission.submitted_at && <> · Submitted {formatTimestamp(monthly.submission.submitted_at)}</>}
        </p>
        {submitState && <p className="status">{submitState.hint}</p>}
        <div className="employee-actions">
          <button type="button" className="primary-button"
            disabled={!submitState?.enabled || submit.isPending}
            onClick={() => setConfirming(true)}>
            Submit {monthLabel(month)} TCR
          </button>
          <DownloadButtons month={month} />
        </div>
        {confirming && submitState?.enabled && <div role="alertdialog" aria-label="Confirm monthly submission" className="form-note">
          <p>
            Submit the compiled {monthLabel(month)} report now? It goes to your Team Lead, Manager and Admin,
            the whole month locks, and daily entries can no longer be edited — later changes need a
            Team-Lead-approved correction request.
            {monthly.totals.missing_days > 0 && <> {monthly.totals.missing_days} missing day{monthly.totals.missing_days === 1 ? '' : 's'} will be submitted as missing.</>}
            {monthly.totals.mismatch && <> The claimed-vs-tracked mismatch will be flagged to the reviewers.</>}
          </p>
          <div className="employee-actions">
            <button type="button" className="primary-button" disabled={submit.isPending} onClick={() => submit.mutate()}>
              {submit.isPending ? 'Submitting…' : 'Yes, submit and lock the month'}
            </button>
            <button type="button" className="secondary-button" disabled={submit.isPending} onClick={() => setConfirming(false)}>
              Not yet
            </button>
          </div>
        </div>}
        {notice && <p role={submit.isError ? 'alert' : 'status'} className={submit.isError ? 'status error' : 'status'}>{notice}</p>}
      </section>
      <MonthlyTotalsCard monthly={monthly} />
      <section className="glass-card" aria-label="Day-wise report">
        <h2>Day-wise report</h2>
        <MonthlyDayList days={monthly.days} />
      </section>
      {monthly.submission.locked && <section className="glass-card" aria-label="Corrections">
        <h2>Corrections</h2>
        <CorrectionRequestForm month={month} days={monthly.days}
          onCreated={() => void correctionsQuery.refetch()} />
        <h3>Your correction requests</h3>
        {correctionsQuery.isPending && <p role="status" className="status">Loading correction requests…</p>}
        {correctionsQuery.isError && <p role="alert" className="status error">
          Your correction requests could not be loaded. <button type="button" className="text-button" onClick={() => void correctionsQuery.refetch()}>Retry</button>
        </p>}
        {correctionsQuery.data && <CorrectionList corrections={correctionsQuery.data} />}
      </section>}
    </>}
  </div>;
}

/**
 * Reviewer queue (gap-fix 2026-12-14): pending correction requests the
 * signed-in reviewer can decide — the employee's Team Lead, or
 * Manager/Admin only when the employee has no TL. Replaces the old
 * "type the request number from the notification" entry.
 */
function CorrectionQueuePanel() {
  const client = useQueryClient();
  const [reasons, setReasons] = useState<Record<number, string>>({});
  const [notice, setNotice] = useState('');
  const queueQuery = useQuery({
    queryKey: ['tcr-monthly-corrections-pending'],
    queryFn: async () => correctionsFromResponse(
      await api('/api/v1/tcr/monthly/correction-requests?scope=pending_for_me')),
    retry: false,
  });
  const decide = useMutation({
    mutationFn: ({ correction, approve }: { correction: CorrectionRequest; approve: boolean }) => api(
      `/api/v1/tcr/monthly/correction-requests/${correction.id}/${approve ? 'approve' : 'reject'}`,
      { method: 'POST', body: JSON.stringify({ reason: (reasons[correction.id] ?? '').trim() || null }) }),
    onSuccess: (_data, { correction, approve }) => {
      setNotice(approve
        ? `Correction for ${correction.employee_name ?? 'the employee'} (${monthLabel(correction.month)}) approved and applied to the locked month.`
        : `Correction for ${correction.employee_name ?? 'the employee'} (${monthLabel(correction.month)}) rejected. The employee has been notified with your reason.`);
      setReasons((current) => {
        const next = { ...current };
        delete next[correction.id];
        return next;
      });
      void client.invalidateQueries({ queryKey: ['tcr-monthly-corrections-pending'] });
      void client.invalidateQueries({ queryKey: ['tcr-monthly-review'] });
    },
    onError: (error) => setNotice(errorText(error, 'The correction decision could not be saved.')),
  });
  const queue = queueQuery.data ?? [];
  return <section className="glass-card" aria-label="Correction requests">
    <h2>Correction requests</h2>
    <p className="status">
      Pending corrections to locked months that are waiting for your decision.
      Approving replaces the corrected day in the locked report; rejecting needs a reason
      and the employee is notified either way.
    </p>
    {queueQuery.isPending && <p role="status" className="status">Loading pending correction requests…</p>}
    {queueQuery.isError && <p role="alert" className="status error">
      {errorText(queueQuery.error, 'Pending correction requests could not be loaded.')}
      {' '}<button type="button" className="text-button" onClick={() => void queueQuery.refetch()}>Retry</button>
    </p>}
    {queueQuery.data && queue.length === 0 && (
      <p className="dashboard-empty">No pending correction requests are waiting for your decision.</p>
    )}
    {queue.length > 0 && <ul className="record-list">{queue.map((correction) => {
      const reason = reasons[correction.id] ?? '';
      const deciding = decide.isPending && decide.variables?.correction.id === correction.id;
      return <li key={correction.id}>
        <div>
          <strong>{correction.employee_name ?? `Employee ${correction.employee_id ?? ''}`}</strong>
          {correction.employee_number ? ` · ${correction.employee_number}` : ''}
          {' '}· {monthLabel(correction.month)}
          {' '}· <StatusBadge status={correction.status} label={formatEnumText(correction.status)} />
          {correction.created_at ? ` · Requested ${formatTimestamp(correction.created_at)}` : ''}
        </div>
        <p className="status">Reason: {correction.reason}</p>
        <p className="status">{correctionChangesSummaryLabel(correction)}</p>
        <ul className="record-list">{correction.changes.map((change) => <li key={change.date}>
          <span>{formatDateOnly(change.date)}: {change.entries.map((entry) =>
            `${entry.work_description}${entry.duration_minutes != null ? ` (${formatDurationMinutes(entry.duration_minutes)})` : ''}`).join('; ')}</span>
        </li>)}</ul>
        <div className="role-form role-form-grid">
          <label>Decision reason (required to reject)<input maxLength={2000} value={reason}
            onChange={(event) => setReasons((current) => ({ ...current, [correction.id]: event.target.value }))} /></label>
        </div>
        <div className="employee-actions">
          <button type="button" className="primary-button" disabled={decide.isPending}
            onClick={() => { setNotice(''); decide.mutate({ correction, approve: true }); }}>
            {deciding ? 'Saving…' : 'Approve correction'}
          </button>
          <button type="button" className="secondary-button"
            disabled={reason.trim().length < 3 || decide.isPending}
            onClick={() => { setNotice(''); decide.mutate({ correction, approve: false }); }}>
            Reject with reason
          </button>
        </div>
      </li>;
    })}</ul>}
    {notice && <p role={decide.isError ? 'alert' : 'status'} className={decide.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

export function TcrMonthlyReviewPage({ role }: { role: Role }) {
  const [month, setMonth] = useState(() => shiftMonth(currentMonthIst(), -1));
  const [selectedEmployeeId, setSelectedEmployeeId] = useState<number | null>(null);
  const listQuery = useQuery({
    queryKey: ['tcr-monthly-review', month],
    queryFn: async () => monthlyReviewRowsFromResponse(
      await api(`/api/v1/tcr/monthly/review?month=${encodeURIComponent(month)}`)),
    retry: false,
  });
  const detailQuery = useQuery({
    queryKey: ['tcr-monthly-review-detail', selectedEmployeeId, month],
    enabled: selectedEmployeeId !== null,
    queryFn: async () => monthlyFromResponse(
      await api(`/api/v1/tcr/monthly/review/${selectedEmployeeId}/${encodeURIComponent(month)}`), month),
    retry: false,
  });
  const rows = listQuery.data ?? [];
  return <div className="resource-page">
    <div className="hero compact"><div>
      <div className="hero-kicker">{role} workspace</div>
      <h1>Monthly Report Review</h1>
      <p>Submitted monthly reports from your scope — Team Leaders see their team, Managers their reporting subtree, Admin the whole organization. Claimed time is cross-checked against tracked attendance time.</p>
    </div></div>
    <section className="glass-card">
      <MonthPicker month={month} onChange={(next) => { setMonth(next); setSelectedEmployeeId(null); }} />
    </section>
    <section className="glass-card" aria-label="Submitted monthly reports">
      <h2>Submitted reports · {monthLabel(month)}</h2>
      {listQuery.isPending && <p role="status" className="status">Loading submitted reports…</p>}
      {listQuery.isError && <p role="alert" className="status error">
        {errorText(listQuery.error, 'Submitted monthly reports could not be loaded.')}
        {' '}<button type="button" className="text-button" onClick={() => void listQuery.refetch()}>Retry</button>
      </p>}
      {listQuery.data && rows.length === 0 && (
        <p className="dashboard-empty">No monthly TCR has been submitted for {monthLabel(month)} in your scope yet.</p>
      )}
      {rows.length > 0 && <div className="employee-table-wrap"><table>
        <thead><tr><th>Employee</th><th>Submitted</th><th>Claimed</th><th>Tracked</th><th>Cross-check</th><th>Actions</th></tr></thead>
        <tbody>{rows.map((row) => {
          const mismatch = row.mismatch ? mismatchLabel(row.total_minutes, row.tracked_minutes) : null;
          return <tr key={`${row.employee_id}-${row.submission_id ?? row.month}`}>
            <td>{row.employee_name ?? `Employee ${row.employee_id}`}{row.employee_number ? ` · ${row.employee_number}` : ''}</td>
            <td>{row.submitted_at ? formatTimestamp(row.submitted_at) : formatEnumText(row.status)}</td>
            <td>{formatDurationMinutes(row.total_minutes)}</td>
            <td>{formatDurationMinutes(row.tracked_minutes)}</td>
            <td>{mismatch
              ? <StatusBadge status="overdue" label={mismatch} />
              : <span className="status">Matches tracked time</span>}</td>
            <td><span className="employee-actions">
              <button type="button" className="secondary-button" onClick={() => setSelectedEmployeeId(row.employee_id)}>
                View day-wise
              </button>
              <DownloadButtons month={month} employeeId={row.employee_id} />
            </span></td>
          </tr>;
        })}</tbody>
      </table></div>}
    </section>
    {selectedEmployeeId !== null && <section className="glass-card" aria-label="Monthly report detail">
      <h2>{detailQuery.data?.employee_name ?? `Employee ${selectedEmployeeId}`} · {monthLabel(month)}</h2>
      {detailQuery.isPending && <p role="status" className="status">Loading day-wise report…</p>}
      {detailQuery.isError && <p role="alert" className="status error">
        {errorText(detailQuery.error, 'This monthly report could not be loaded.')}
        {' '}<button type="button" className="text-button" onClick={() => void detailQuery.refetch()}>Retry</button>
      </p>}
      {detailQuery.data && <>
        <p className="status">
          Claimed <strong>{formatDurationMinutes(detailQuery.data.totals.total_minutes)}</strong>
          {' '}· Tracked <strong>{formatDurationMinutes(detailQuery.data.totals.tracked_minutes)}</strong>
          {' '}· {detailQuery.data.totals.filled_days} filled · {detailQuery.data.totals.missing_days} missing days
        </p>
        <MonthlyDayList days={detailQuery.data.days} />
      </>}
      <button type="button" className="text-button" onClick={() => setSelectedEmployeeId(null)}>Close detail</button>
    </section>}
    <CorrectionQueuePanel />
  </div>;
}
