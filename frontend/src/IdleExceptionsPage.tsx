import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { navItemForPath } from './navigation';
import type { Role } from './workspace';

// Idle Exceptions (Dec 2026, PDF §8): an employee raises an exception for a
// window of recorded idle time ("was in a meeting / on a call — this idle
// should not count"). A Team Leader (own team) or Admin approves or rejects
// with a mandatory audit reason; approval excludes the window from counted
// idle and from the productivity deduction — into its own bucket, never
// silently as active. The day idle report shows gross idle = counted idle
// + excluded idle, so the totals reconcile. Approvers can also exclude a
// window directly, and Admin can revoke an exclusion.

export interface IdleExceptionItem {
  id: number;
  employee_id: number;
  employee_name: string | null;
  employee_number: string | null;
  attendance_day_id: number | null;
  attendance_session_id: number | null;
  desktop_activity_interval_id: number | null;
  started_at_utc: string;
  ended_at_utc: string;
  reason: string;
  status: 'pending' | 'approved' | 'rejected';
  requested_by_user_id: number;
  decided_by_user_id: number | null;
  decision_reason: string | null;
  decided_at_utc: string | null;
}

export interface IdleExclusionItem {
  id: number;
  idle_exception_id: number | null;
  started_at_utc: string;
  ended_at_utc: string;
  approved_by_user_id: number;
  reason: string;
  applied_seconds: number;
}

export interface DayIdleReport {
  employee_id: number;
  work_date: string;
  system_active_seconds: number;
  system_idle_seconds: number;
  approved_excluded_idle_seconds: number;
  gross_idle_seconds: number;
  productive_hours_seconds: number;
  productivity_percent: number | null;
  idle_exclusions: IdleExclusionItem[];
}

export const IDLE_EXCEPTIONS_URL = '/api/v1/attendance/idle-exceptions';
export const MY_IDLE_EXCEPTIONS_URL = '/api/v1/attendance/me/idle-exceptions';
export const IDLE_EXCEPTIONS_REVIEW_URL = '/api/v1/attendance/idle-exceptions/review-queue';
export const ADMIN_IDLE_EXCLUSIONS_URL = '/api/v1/admin/attendance/idle-exclusions';

export function dayIdleExclusionsUrl(employeeId: number, date: string): string {
  return `/api/v1/attendance/employees/${employeeId}/days/${date}/idle-exclusions`;
}

export function formatIdleSeconds(seconds: number): string {
  const total = Math.max(0, Math.floor(seconds));
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);
  const secs = total % 60;
  if (hours > 0) return `${hours}h ${String(minutes).padStart(2, '0')}m ${String(secs).padStart(2, '0')}s`;
  if (minutes > 0) return `${minutes}m ${String(secs).padStart(2, '0')}s`;
  return `${secs}s`;
}

export function formatIdleTimestamp(value: string): string {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString(undefined, {
    day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false,
  });
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value !== null && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : null;
}

function asNumber(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

function asIdleException(value: unknown): IdleExceptionItem | null {
  const row = asRecord(value);
  if (!row || asNumber(row.id) === null || asNumber(row.employee_id) === null) return null;
  if (typeof row.started_at_utc !== 'string' || typeof row.ended_at_utc !== 'string') return null;
  if (typeof row.reason !== 'string' || typeof row.status !== 'string') return null;
  if (!['pending', 'approved', 'rejected'].includes(row.status)) return null;
  return {
    id: row.id as number,
    employee_id: row.employee_id as number,
    employee_name: typeof row.employee_name === 'string' && row.employee_name.trim() !== '' ? row.employee_name
      : typeof row.full_name === 'string' && row.full_name.trim() !== '' ? row.full_name : null,
    employee_number: typeof row.employee_number === 'string' && row.employee_number.trim() !== '' ? row.employee_number : null,
    attendance_day_id: asNumber(row.attendance_day_id),
    attendance_session_id: asNumber(row.attendance_session_id),
    desktop_activity_interval_id: asNumber(row.desktop_activity_interval_id),
    started_at_utc: row.started_at_utc,
    ended_at_utc: row.ended_at_utc,
    reason: row.reason,
    status: row.status as IdleExceptionItem['status'],
    requested_by_user_id: asNumber(row.requested_by_user_id) ?? 0,
    decided_by_user_id: asNumber(row.decided_by_user_id),
    decision_reason: typeof row.decision_reason === 'string' ? row.decision_reason : null,
    decided_at_utc: typeof row.decided_at_utc === 'string' ? row.decided_at_utc : null,
  };
}

export function idleExceptionsFromResponse(payload: unknown): IdleExceptionItem[] {
  const data = asRecord(payload)?.data;
  if (!Array.isArray(data)) return [];
  return data.flatMap((row) => {
    const item = asIdleException(row);
    return item === null ? [] : [item];
  });
}

export function dayIdleReportFromResponse(payload: unknown): DayIdleReport | null {
  const data = asRecord(asRecord(payload)?.data);
  if (!data || asNumber(data.employee_id) === null || typeof data.work_date !== 'string') return null;
  const exclusions = Array.isArray(data.idle_exclusions)
    ? data.idle_exclusions.flatMap((row) => {
      const item = asRecord(row);
      if (!item || asNumber(item.id) === null) return [];
      return [{
        id: item.id as number,
        idle_exception_id: asNumber(item.idle_exception_id),
        started_at_utc: typeof item.started_at_utc === 'string' ? item.started_at_utc : '',
        ended_at_utc: typeof item.ended_at_utc === 'string' ? item.ended_at_utc : '',
        approved_by_user_id: asNumber(item.approved_by_user_id) ?? 0,
        reason: typeof item.reason === 'string' ? item.reason : '',
        applied_seconds: asNumber(item.applied_seconds) ?? 0,
      }];
    })
    : [];
  return {
    employee_id: data.employee_id as number,
    work_date: data.work_date,
    system_active_seconds: asNumber(data.system_active_seconds) ?? 0,
    system_idle_seconds: asNumber(data.system_idle_seconds) ?? 0,
    approved_excluded_idle_seconds: asNumber(data.approved_excluded_idle_seconds) ?? 0,
    gross_idle_seconds: asNumber(data.gross_idle_seconds) ?? 0,
    productive_hours_seconds: asNumber(data.productive_hours_seconds) ?? 0,
    productivity_percent: asNumber(data.productivity_percent),
    idle_exclusions: exclusions,
  };
}

export function validateReason(reason: string): string | null {
  const trimmed = reason.trim();
  if (trimmed.length < 3) return 'Give a reason of at least 3 characters — every exclusion is audited.';
  if (trimmed.length > 1000) return 'Keep the reason under 1000 characters.';
  return null;
}

export function validateIdleWindow(startedAt: string, endedAt: string): string | null {
  if (!startedAt || !endedAt) return 'Choose a start and an end for the idle window.';
  const start = new Date(startedAt).getTime();
  const end = new Date(endedAt).getTime();
  if (Number.isNaN(start) || Number.isNaN(end)) return 'The idle window datetimes are invalid.';
  if (end <= start) return 'The window end must be after the window start.';
  if (end - start > 12 * 60 * 60 * 1000) return 'An exclusion window is at most 12 hours.';
  return null;
}

function toUtcIso(localValue: string): string | null {
  if (!localValue) return null;
  const ms = new Date(localValue).getTime();
  return Number.isNaN(ms) ? null : new Date(ms).toISOString();
}

function describeError(error: unknown): string {
  if (error instanceof ApiError) return error.message;
  return 'Connection failed. Check the server and try again.';
}

function Notice({ message }: { message: string | null }) {
  if (!message) return null;
  return <p role="status" className="form-note role-form-full">{message}</p>;
}

export function IdleExceptionsPage({ role }: { role: string }) {
  const queryClient = useQueryClient();
  const isApprover = role === 'Team Leader' || role === 'Admin';
  // Heading + description match the sidebar entry for this role:
  // Employee sees "Idle Time", Team Leader/Admin "Idle Time Review".
  const navItem = navItemForPath(role as Role, '/idle-exceptions');
  const pageTitle = navItem?.label ?? (isApprover ? 'Idle Time Review' : 'Idle Time');
  const [raiseStart, setRaiseStart] = useState('');
  const [raiseEnd, setRaiseEnd] = useState('');
  const [raiseReason, setRaiseReason] = useState('');
  const [raiseMessage, setRaiseMessage] = useState<string | null>(null);
  const [decisionReasons, setDecisionReasons] = useState<Record<number, string>>({});
  const [decisionMessage, setDecisionMessage] = useState<string | null>(null);
  const [reportEmployeeId, setReportEmployeeId] = useState('');
  const [reportDate, setReportDate] = useState('');
  const [reportRequested, setReportRequested] = useState(false);
  const [directEmployeeId, setDirectEmployeeId] = useState('');
  const [directStart, setDirectStart] = useState('');
  const [directEnd, setDirectEnd] = useState('');
  const [directReason, setDirectReason] = useState('');
  const [directMessage, setDirectMessage] = useState<string | null>(null);
  const [revokeReason, setRevokeReason] = useState('');
  const [revokeMessage, setRevokeMessage] = useState<string | null>(null);

  const ownQuery = useQuery({
    queryKey: ['idle-exceptions', 'own'],
    queryFn: async () => idleExceptionsFromResponse(await api<unknown>(MY_IDLE_EXCEPTIONS_URL)),
  });
  const queueQuery = useQuery({
    queryKey: ['idle-exceptions', 'review-queue'],
    queryFn: async () => idleExceptionsFromResponse(await api<unknown>(`${IDLE_EXCEPTIONS_REVIEW_URL}?status=pending`)),
    enabled: isApprover,
  });
  const reportEmployee = Number(reportEmployeeId);
  const reportQuery = useQuery({
    queryKey: ['idle-exclusions', 'day-report', reportEmployee, reportDate],
    queryFn: async () => dayIdleReportFromResponse(await api<unknown>(dayIdleExclusionsUrl(reportEmployee, reportDate))),
    enabled: isApprover && reportRequested && Number.isInteger(reportEmployee) && reportEmployee > 0 && /^\d{4}-\d{2}-\d{2}$/.test(reportDate),
  });

  const raiseMutation = useMutation({
    mutationFn: async () => api<unknown>(IDLE_EXCEPTIONS_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        started_at_utc: toUtcIso(raiseStart),
        ended_at_utc: toUtcIso(raiseEnd),
        reason: raiseReason.trim(),
      }),
    }),
    onSuccess: () => {
      setRaiseMessage('Exception raised. Your Team Leader or an Admin will review it.');
      setRaiseStart(''); setRaiseEnd(''); setRaiseReason('');
      void queryClient.invalidateQueries({ queryKey: ['idle-exceptions', 'own'] });
    },
    onError: (error) => setRaiseMessage(describeError(error)),
  });

  const decideMutation = useMutation({
    mutationFn: async (input: { id: number; decision: 'approved' | 'rejected'; reason: string }) => api<unknown>(
      `${IDLE_EXCEPTIONS_URL}/${input.id}/decision`,
      {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ decision: input.decision, decision_reason: input.reason }),
      },
    ),
    onSuccess: (_data, input) => {
      setDecisionMessage(`Exception ${input.decision === 'approved' ? 'approved — the idle window is now excluded from counted idle.' : 'rejected — the idle stays counted.'}`);
      setDecisionReasons((current) => ({ ...current, [input.id]: '' }));
      void queryClient.invalidateQueries({ queryKey: ['idle-exceptions', 'review-queue'] });
    },
    onError: (error) => setDecisionMessage(describeError(error)),
  });

  const directMutation = useMutation({
    mutationFn: async () => api<unknown>(ADMIN_IDLE_EXCLUSIONS_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        employee_id: Number(directEmployeeId),
        started_at_utc: toUtcIso(directStart),
        ended_at_utc: toUtcIso(directEnd),
        reason: directReason.trim(),
      }),
    }),
    onSuccess: () => {
      setDirectMessage('Idle window excluded directly — it is removed from counted idle and productivity deduction.');
      setDirectStart(''); setDirectEnd(''); setDirectReason('');
      void queryClient.invalidateQueries({ queryKey: ['idle-exceptions', 'review-queue'] });
    },
    onError: (error) => setDirectMessage(describeError(error)),
  });

  const revokeMutation = useMutation({
    mutationFn: async (id: number) => api<unknown>(`${ADMIN_IDLE_EXCLUSIONS_URL}/${id}/revoke`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ reason: revokeReason.trim() }),
    }),
    onSuccess: () => {
      setRevokeMessage('Exclusion revoked — the idle counts again from now.');
      setRevokeReason('');
      void queryClient.invalidateQueries({ queryKey: ['idle-exclusions', 'day-report'] });
    },
    onError: (error) => setRevokeMessage(describeError(error)),
  });

  const raiseWindowError = validateIdleWindow(raiseStart, raiseEnd);
  const raiseReasonError = validateReason(raiseReason);
  const directWindowError = validateIdleWindow(directStart, directEnd);
  const directReasonError = validateReason(directReason);
  const revokeReasonError = validateReason(revokeReason);

  return (
    <div className="employee-module">
      <header className="hero compact"><div><div className="hero-kicker">Work &amp; Time</div><h1>{pageTitle}</h1>{navItem?.description && <p>{navItem.description}</p>}</div></header>
      <p className="page-lead">
        Idle time that should not count — a meeting, a call, approved work away from the keyboard —
        can be raised here and approved by a Team Leader or Admin. Approved idle is excluded from
        counted idle and from the productivity deduction; it is never silently counted as active.
      </p>

      <section className="glass-card employee-data-card">
        <h2>Raise an idle exception</h2>
        <p>Pick the idle window from your work-mode summary and tell us why it should not count.</p>
        <div className="employee-action-form role-form role-form-grid">
          <label>
            Idle from
            <input type="datetime-local" value={raiseStart} onChange={(event) => setRaiseStart(event.target.value)} />
          </label>
          <label>
            Idle until
            <input type="datetime-local" value={raiseEnd} onChange={(event) => setRaiseEnd(event.target.value)} />
          </label>
          <label className="role-form-full">
            Reason (audited)
            <textarea value={raiseReason} onChange={(event) => setRaiseReason(event.target.value)} placeholder="e.g. Was in a client meeting, laptop idle by design." />
          </label>
          <Notice message={raiseMessage ?? raiseWindowError ?? raiseReasonError} />
          <button
            type="button"
            className="primary-button"
            disabled={raiseMutation.isPending || raiseWindowError !== null || raiseReasonError !== null}
            onClick={() => { setRaiseMessage(null); raiseMutation.mutate(); }}
          >
            {raiseMutation.isPending ? 'Raising…' : 'Raise exception'}
          </button>
        </div>
      </section>

      <section className="glass-card employee-data-card">
        <h2>My exceptions</h2>
        {ownQuery.isPending && <p className="dashboard-empty">Loading…</p>}
        {ownQuery.isError && <p role="status" className="status error">Could not load your exceptions.</p>}
        {ownQuery.data !== undefined && ownQuery.data.length === 0 && <p className="dashboard-empty">No idle exceptions raised yet.</p>}
        {ownQuery.data !== undefined && ownQuery.data.length > 0 && (
          <div className="data-card-list">
            {ownQuery.data.map((item) => (
              <article className="data-card-item" key={item.id}>
                <div className="data-card-head">
                  <strong className="data-card-title">{formatIdleTimestamp(item.started_at_utc)} – {formatIdleTimestamp(item.ended_at_utc)}</strong>
                  <span className={`role-field role-status-badge status-${item.status}`}>{item.status}</span>
                </div>
                <p>{item.reason}{item.decision_reason !== null && <> — decision: {item.decision_reason}</>}</p>
              </article>
            ))}
          </div>
        )}
      </section>

      {isApprover && (
        <>
          <section className="glass-card employee-data-card">
            <h2>Review queue</h2>
            <Notice message={decisionMessage} />
            {queueQuery.isPending && <p className="dashboard-empty">Loading…</p>}
            {queueQuery.isError && <p role="status" className="status error">Could not load the review queue.</p>}
            {queueQuery.data !== undefined && queueQuery.data.length === 0 && <p className="dashboard-empty">No pending idle exceptions.</p>}
            {queueQuery.data !== undefined && queueQuery.data.length > 0 && (
              <div className="data-card-list">
                {queueQuery.data.map((item) => (
                  <article className="data-card-item" key={item.id}>
                    <div className="data-card-head">
                      <strong className="data-card-title">{item.employee_name ?? `Employee ${item.employee_id}`}{item.employee_number ? ` (${item.employee_number})` : ''} · {formatIdleTimestamp(item.started_at_utc)} – {formatIdleTimestamp(item.ended_at_utc)}</strong>
                    </div>
                    <p>{item.reason}</p>
                    <div className="employee-action-form">
                      <label>
                        Decision reason (audited)
                        <input
                          value={decisionReasons[item.id] ?? ''}
                          onChange={(event) => setDecisionReasons((current) => ({ ...current, [item.id]: event.target.value }))}
                          placeholder="e.g. Verified against the call log."
                        />
                      </label>
                      <div className="employee-actions">
                        <button
                          type="button"
                          className="primary-button"
                          disabled={decideMutation.isPending || validateReason(decisionReasons[item.id] ?? '') !== null}
                          onClick={() => decideMutation.mutate({ id: item.id, decision: 'approved', reason: (decisionReasons[item.id] ?? '').trim() })}
                        >
                          Approve
                        </button>
                        <button
                          type="button"
                          className="secondary-button"
                          disabled={decideMutation.isPending || validateReason(decisionReasons[item.id] ?? '') !== null}
                          onClick={() => decideMutation.mutate({ id: item.id, decision: 'rejected', reason: (decisionReasons[item.id] ?? '').trim() })}
                        >
                          Reject
                        </button>
                      </div>
                    </div>
                  </article>
                ))}
              </div>
            )}
          </section>

          <section className="glass-card employee-data-card">
            <h2>Day idle report</h2>
            <p>Gross idle = counted idle + approved-excluded idle. Excluded idle is shown separately, never hidden inside active time.</p>
            <div className="employee-action-form role-form role-form-grid">
              <label>
                Employee ID
                <input inputMode="numeric" value={reportEmployeeId} onChange={(event) => setReportEmployeeId(event.target.value)} placeholder="e.g. 4" />
              </label>
              <label>
                Work date
                <input type="date" value={reportDate} onChange={(event) => setReportDate(event.target.value)} />
              </label>
              <button type="button" className="primary-button" onClick={() => setReportRequested(true)}>Show day idle report</button>
            </div>
            {reportQuery.data !== undefined && reportQuery.data !== null && (
              <div>
                <p className="form-note">
                  Active {formatIdleSeconds(reportQuery.data.system_active_seconds)}
                  {' · '}counted idle {formatIdleSeconds(reportQuery.data.system_idle_seconds)}
                  {' · '}approved-excluded idle {formatIdleSeconds(reportQuery.data.approved_excluded_idle_seconds)}
                  {' · '}gross idle {formatIdleSeconds(reportQuery.data.gross_idle_seconds)}
                  {' · '}productive {formatIdleSeconds(reportQuery.data.productive_hours_seconds)}
                  {reportQuery.data.productivity_percent !== null && <> · productivity {reportQuery.data.productivity_percent}%</>}
                </p>
                {reportQuery.data.idle_exclusions.length === 0 && <p className="dashboard-empty">No approved exclusions for this day.</p>}
                {reportQuery.data.idle_exclusions.length > 0 && (
                  <div className="data-card-list">
                    {reportQuery.data.idle_exclusions.map((exclusion) => (
                      <article className="data-card-item" key={exclusion.id}>
                        <div className="data-card-head">
                          <strong className="data-card-title">{formatIdleTimestamp(exclusion.started_at_utc)} – {formatIdleTimestamp(exclusion.ended_at_utc)}</strong>
                          <span className="att-flag-chip">excluded <b>{formatIdleSeconds(exclusion.applied_seconds)}</b></span>
                        </div>
                        <p>{exclusion.reason}</p>
                        {role === 'Admin' && (
                          <div className="employee-action-form">
                            <label>
                              Revoke reason (audited)
                              <input value={revokeReason} onChange={(event) => setRevokeReason(event.target.value)} placeholder="e.g. Wrong window, re-checking." />
                            </label>
                            <div className="employee-actions">
                              <button
                                type="button"
                                className="secondary-button"
                                disabled={revokeMutation.isPending || revokeReasonError !== null}
                                onClick={() => revokeMutation.mutate(exclusion.id)}
                              >
                                Revoke exclusion
                              </button>
                            </div>
                          </div>
                        )}
                      </article>
                    ))}
                  </div>
                )}
                <Notice message={revokeMessage} />
              </div>
            )}
            {reportQuery.isError && <p role="status" className="status error">Could not load the day idle report.</p>}
          </section>

          <section className="glass-card employee-data-card">
            <h2>Exclude an idle window directly</h2>
            <p>No exception needed — approve an idle window straight away. A reason is required and audited.</p>
            <div className="employee-action-form role-form role-form-grid">
              <label>
                Employee ID
                <input inputMode="numeric" value={directEmployeeId} onChange={(event) => setDirectEmployeeId(event.target.value)} placeholder="e.g. 4" />
              </label>
              <label>
                Idle from
                <input type="datetime-local" value={directStart} onChange={(event) => setDirectStart(event.target.value)} />
              </label>
              <label>
                Idle until
                <input type="datetime-local" value={directEnd} onChange={(event) => setDirectEnd(event.target.value)} />
              </label>
              <label className="role-form-full">
                Reason (audited)
                <textarea value={directReason} onChange={(event) => setDirectReason(event.target.value)} placeholder="e.g. Approved: team stand-up, laptop idle." />
              </label>
              <Notice message={directMessage ?? directWindowError ?? directReasonError} />
              <button
                type="button"
                className="primary-button"
                disabled={directMutation.isPending || directEmployeeId.trim() === '' || directWindowError !== null || directReasonError !== null}
                onClick={() => { setDirectMessage(null); directMutation.mutate(); }}
              >
                {directMutation.isPending ? 'Excluding…' : 'Exclude idle window'}
              </button>
            </div>
          </section>
        </>
      )}
    </div>
  );
}
