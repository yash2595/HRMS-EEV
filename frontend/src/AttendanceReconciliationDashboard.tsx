import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { formatEnumText } from './format';

type Reconciliation = {
  id: number | null; attendance_day_id: number; employee_id: number; employee_name: string; work_date: string;
  biometric_status: string; system_session_status: string; tcr_status: string;
  system_status: string; final_status: string | null; final_reason: string | null;
  context_flags: string | null;
  locked_at_utc: string | null; decision_version: number; open_alert_count: number;
};
type Alert = { id: number; employee_name?: string; employee_id: number; assigned_to_user_id?: number | null; work_date: string; exception_code: string; workflow_status: string };
type Rule = { biometric_status: string; system_login_status: string; tcr_status: string; result_status: string };
type Page = { data?: Reconciliation[]; meta?: { current_page?: number; total?: number; per_page?: number } };
type Rows = { data?: Alert[] };
type RulePayload = { data?: { version: number; rules: Rule[]; tcr_late_grace_minutes: number } | null };
const outcomes = ['verified', 'exception', 'tcr_pending', 'review_required'];

function isoDate(date: Date): string { return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`; }
function pastDate(days: number): string { const date = new Date(); date.setDate(date.getDate() - days); return isoDate(date); }

export function AttendanceReconciliationDashboard({ role }: { role?: string } = {}) {
  const client = useQueryClient();
  const [from, setFrom] = useState(pastDate(7));
  const [to, setTo] = useState(isoDate(new Date()));
  const [status, setStatus] = useState('');
  const [employeeId, setEmployeeId] = useState('');
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<Reconciliation | null>(null);
  const [finalStatus, setFinalStatus] = useState('');
  const [reason, setReason] = useState('');
  const [alertReason, setAlertReason] = useState('');
  const [lateGrace, setLateGrace] = useState<number | null>(null);
  const [notice, setNotice] = useState('');
  const [editedRules, setEditedRules] = useState<Rule[] | null>(null);
  const params = new URLSearchParams({ from, to, per_page: '50', page: String(page) });
  if (status) params.set('status', status);
  if (employeeId.trim()) params.set('employee_id', employeeId.trim());
  const reconciliations = useQuery({ queryKey: ['attendance-reconciliations', from, to, status, employeeId.trim(), page],
    queryFn: () => api<Page>(`/api/v1/attendance/reconciliations?${params.toString()}`) });
  const alerts = useQuery({ queryKey: ['attendance-reconciliation-alerts', from, to],
    queryFn: () => api<Rows>(`/api/v1/attendance/discrepancies?from=${from}&to=${to}&per_page=100`) });
  const activeRules = useQuery({ queryKey: ['attendance-reconciliation-rules'], queryFn: () => api<RulePayload>('/api/v1/attendance/reconciliation-rules') });
  const ruleHistory = useQuery({ queryKey: ['attendance-reconciliation-rule-history'], queryFn: () => api<{data?: {version: number; status: string; published_at_utc: string | null}[]}>('/api/v1/attendance/reconciliation-rules/history') });
  const rules = editedRules ?? activeRules.data?.data?.rules ?? [];
  const lateGraceMinutes = lateGrace ?? activeRules.data?.data?.tcr_late_grace_minutes ?? 30;
  const refresh = () => Promise.all([
    client.invalidateQueries({ queryKey: ['attendance-reconciliations'] }),
    client.invalidateQueries({ queryKey: ['attendance-reconciliation-alerts'] }),
  ]);
  const decide = useMutation({ mutationFn: () => api<{data: Reconciliation}>(`/api/v1/attendance/reconciliations/${selected!.id}/decision`, {
    method: 'POST', body: JSON.stringify({ final_status: finalStatus, reason: reason || null, expected_version: selected!.decision_version }),
  }), onSuccess: (response) => { setSelected(response.data); setNotice('HR decision saved and record locked.'); setReason(''); void refresh(); },
  onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Decision was not saved. Reload and try again.') });
  const reconcile = useMutation({ mutationFn: (dayId: number) => api(`/api/v1/attendance/days/${dayId}/reconcile`, { method: 'POST', body: '{}' }),
    onSuccess: () => { setNotice('Sources reconciled.'); void refresh(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Reconciliation could not run.') });
  const unlock = useMutation({ mutationFn: () => api<{data: Reconciliation}>(`/api/v1/attendance/reconciliations/${selected!.id}/unlock`, {
    method: 'POST', body: JSON.stringify({ reason, expected_version: selected!.decision_version }),
  }), onSuccess: (response) => { setSelected(response.data); setNotice('Record unlocked.'); setReason(''); void refresh(); },
  onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Record could not be unlocked.') });
  const changeAlert = useMutation({ mutationFn: ({ id, action }: { id: number; action: 'acknowledge' | 'resolve' }) => api(`/api/v1/attendance/discrepancies/${id}/${action}`, {
    method: 'POST', body: action === 'resolve' ? JSON.stringify({ reason: alertReason }) : '{}',
  }), onSuccess: () => { setNotice('Alert updated.'); void refresh(); },
  onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Alert was not updated.') });
  const publishRules = useMutation({ mutationFn: () => api('/api/v1/attendance/reconciliation-rules', {
    method: 'PUT', body: JSON.stringify({ rules, tcr_late_grace_minutes: lateGraceMinutes }),
  }), onSuccess: () => { setEditedRules(null); setLateGrace(null); setNotice('New rule version published.'); void client.invalidateQueries({ queryKey: ['attendance-reconciliation-rule'] }); void client.invalidateQueries({ queryKey: ['attendance-reconciliation-rules'] }); void client.invalidateQueries({ queryKey: ['attendance-reconciliation-rule-history'] }); },
  onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Rules were not published.') });
  const alertRows = alerts.data?.data ?? [];
  const rows = reconciliations.data?.data ?? [];
  const total = Number(reconciliations.data?.meta?.total ?? 0);
  const perPage = Number(reconciliations.data?.meta?.per_page ?? 50);
  const pages = Math.max(1, Math.ceil(total / Math.max(perPage, 1)));

  return <div className="resource-page">
    <section className="glass-card employee-data-card"><h2>Daily reconciliation</h2>
      <p className="page-lead">Compare biometric attendance, completed computer sessions and submitted TCR. The server computes the status; an authorized HR reviewer records the final decision.</p>
      <div className="role-form role-filter-bar">
        <label>From<input type="date" value={from} max={to || undefined} onChange={(event) => { setFrom(event.target.value); setPage(1); }} /></label>
        <label>To<input type="date" value={to} min={from || undefined} onChange={(event) => { setTo(event.target.value); setPage(1); }} /></label>
        <label>Employee ID<input inputMode="numeric" value={employeeId} onChange={(event) => { setEmployeeId(event.target.value.replace(/\D/g, '')); setPage(1); }} /></label>
        <label>Computed status<select value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}><option value="">All</option>{outcomes.map((value) => <option key={value} value={value}>{formatEnumText(value)}</option>)}</select></label>
      </div>
      {reconciliations.isError && <p role="alert" className="status error">Reconciliation records could not be loaded.</p>}
      {reconciliations.isPending ? <p role="status" className="dashboard-empty">Loading reconciliation…</p> : <div className="employee-table-wrap"><table><thead><tr><th>Date</th><th>Employee</th><th>Biometric</th><th>System login</th><th>TCR</th><th>Context</th><th>Computed</th><th>HR final</th><th>Alerts</th><th>Review</th></tr></thead><tbody>
        {rows.map((row, rowIndex) => <tr key={row.attendance_day_id ?? row.id ?? rowIndex}><td>{row.work_date}</td><td>{row.employee_name} ({row.employee_id})</td><td>{row.biometric_status ?? '—'}</td><td>{row.system_session_status ?? '—'}</td><td>{row.tcr_status ?? '—'}</td><td>{row.context_flags ?? '—'}</td><td><span className={`role-field role-status-badge status-${(row.system_status ?? 'pending').replaceAll('_', '-')}`}>{row.system_status ?? 'Not run'}</span></td><td><span className={`role-field role-status-badge status-${(row.final_status ?? 'pending').replaceAll('_', '-')}`}>{row.final_status ?? 'Pending'}</span></td><td>{row.open_alert_count}</td><td><div className="role-action-row"><button type="button" className="secondary-button" disabled={reconcile.isPending} onClick={() => reconcile.mutate(row.attendance_day_id)}>Reconcile</button> <button type="button" className="secondary-button" disabled={row.id === null} onClick={() => { if (!row.id) return; setSelected(row); setFinalStatus(row.final_status ?? row.system_status); setReason(''); setNotice(''); }}>Review</button></div></td></tr>)}
        {!rows.length && <tr key="no-reconciliation-rows"><td colSpan={10}>No reconciliation rows in this date range.</td></tr>}
      </tbody></table></div>}
      <div className="role-inline"><button type="button" className="secondary-button" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}>Previous</button><span>Page {page} of {pages} ({total} records)</span><button type="button" className="secondary-button" disabled={page >= pages} onClick={() => setPage((value) => value + 1)}>Next</button></div>
    </section>

    {selected && <section className="glass-card employee-data-card"><h2>HR review — {selected.employee_name} · {selected.work_date}</h2>
      <p className="form-note">Computed: <strong>{selected.system_status}</strong> · Current final decision: <strong>{selected.final_status ?? 'None'}</strong> · Record version: {selected.decision_version}</p>
      {selected.locked_at_utc && role === 'Admin' ? <div className="role-form"><p className="form-note">This record is locked after an HR decision.</p><label>Unlock reason<textarea value={reason} onChange={(event) => setReason(event.target.value)} maxLength={1000} /></label><button type="button" className="primary-button" disabled={reason.trim().length < 10 || unlock.isPending} onClick={() => unlock.mutate()}>Unlock (higher permission)</button></div>
        : <div className="role-form"><label>Final status<select value={finalStatus} onChange={(event) => setFinalStatus(event.target.value)}>{outcomes.map((value) => <option key={value} value={value}>{formatEnumText(value)}</option>)}</select></label><label>Reason (required when changing the computed result)<textarea value={reason} onChange={(event) => setReason(event.target.value)} maxLength={1000} /></label><button type="button" className="primary-button" disabled={decide.isPending || !finalStatus || (finalStatus !== selected.system_status && reason.trim().length < 10)} onClick={() => decide.mutate()}>Save HR decision and lock</button></div>}
    </section>}

    <section className="glass-card employee-data-card"><h2>Open discrepancy alerts</h2>
      <div className="role-form"><label>Resolution reason<textarea value={alertReason} onChange={(event) => setAlertReason(event.target.value)} maxLength={1000} /></label></div>
      {alerts.isPending ? <p role="status" className="dashboard-empty">Loading alerts…</p> : <div className="employee-table-wrap"><table><thead><tr><th>Date</th><th>Employee</th><th>Type</th><th>Assigned HR user</th><th>Status</th><th>Action</th></tr></thead><tbody>
        {alertRows.filter((row) => ['open', 'acknowledged', 'under_review'].includes(row.workflow_status ?? '')).map((row) => <tr key={row.id}><td>{row.work_date}</td><td>{row.employee_name ?? row.employee_id}</td><td>{row.exception_code}</td><td>{row.assigned_to_user_id ?? 'Unassigned'}</td><td><span className={`role-field role-status-badge status-${(row.workflow_status ?? 'pending').replaceAll('_', '-')}`}>{row.workflow_status === 'under_review' ? 'acknowledged' : row.workflow_status}</span></td><td><button type="button" className="secondary-button" disabled={changeAlert.isPending || (row.workflow_status !== 'open' && alertReason.trim().length < 5)} onClick={() => changeAlert.mutate({ id: row.id, action: row.workflow_status === 'open' ? 'acknowledge' : 'resolve' })}>{row.workflow_status === 'open' ? 'Acknowledge' : 'Resolve'}</button></td></tr>)}
        {!alertRows.some((row) => ['open', 'acknowledged', 'under_review'].includes(row.workflow_status ?? '')) && <tr key="no-open-alerts"><td colSpan={6}>No open alerts for this date range.</td></tr>}
      </tbody></table></div>}
    </section>

    <section className="glass-card employee-data-card"><h2>Versioned reconciliation rules</h2>
      <p className="page-lead">Rules apply to the eight present/missing combinations. Partial, unknown, holiday or otherwise unsupported inputs stay in review.</p>
      {activeRules.isError && <p role="alert" className="status error">Rule settings could not be loaded.</p>}
      <div className="employee-table-wrap"><table><thead><tr><th>Biometric</th><th>System login</th><th>TCR</th><th>Result</th></tr></thead><tbody>{rules.map((rule, index) => <tr key={`${rule.biometric_status}-${rule.system_login_status}-${rule.tcr_status}`}><td>{formatEnumText(rule.biometric_status)}</td><td>{formatEnumText(rule.system_login_status)}</td><td>{formatEnumText(rule.tcr_status)}</td><td><select aria-label={`Rule ${index + 1} result`} value={rule.result_status} onChange={(event) => setEditedRules((current) => (current ?? rules).map((item, itemIndex) => itemIndex === index ? { ...item, result_status: event.target.value } : item))}>{outcomes.map((value) => <option key={value} value={value}>{formatEnumText(value)}</option>)}</select></td></tr>)}</tbody></table></div>
      <div className="role-form"><label>TCR late grace after shift ends (minutes)<input type="number" min={0} max={1440} value={lateGraceMinutes} onChange={(event) => setLateGrace(event.target.value === '' ? 0 : Number(event.target.value))} /></label>
      <button type="button" className="primary-button" disabled={rules.length !== 8 || lateGraceMinutes < 0 || lateGraceMinutes > 1440 || publishRules.isPending} onClick={() => publishRules.mutate()}>Publish new rule version</button></div>
      <p className="status">Published versions: {(ruleHistory.data?.data ?? []).map((item) => `v${item.version ?? '?'} ${item.status ?? 'unknown'}`).join(' · ') || 'None'}</p>
    </section>
    {notice && <p role="status" className="status">{notice}</p>}
  </div>;
}
