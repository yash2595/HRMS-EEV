import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api, apiBlob } from './api';
import { formatCurrencyAmount, formatDateOnly, formatEnumText, formatTimestamp } from './format';

/**
 * Spec-compliance worker-2 panels (2026-12-14): location notice banner,
 * own approved incentives, asset supporting documents, Admin company /
 * incentive-rule / probation configuration, and the performance-record
 * issue form (DAP/CAP/TAP/PIP + warning/appraisal/promotion letters).
 */

type Row = Record<string, unknown>;
type Payload = { data?: unknown; meta?: Record<string, unknown> };

function rows(value: unknown): Row[] {
  return Array.isArray(value) ? value.filter((row): row is Row => Boolean(row) && typeof row === 'object') : [];
}

function errorText(error: unknown, fallback: string): string {
  return error instanceof ApiError ? error.message : error instanceof Error ? error.message : fallback;
}

export const PLAN_TYPE_OPTIONS = [
  { value: 'pip', label: 'PIP' },
  { value: 'dap', label: 'DAP' },
  { value: 'cap', label: 'CAP' },
  { value: 'tap', label: 'TAP' },
  { value: 'warning_letter', label: 'Warning letter' },
  { value: 'appraisal_letter', label: 'Appraisal letter' },
  { value: 'promotion_letter', label: 'Promotion letter' },
] as const;

export function planTypeLabel(value: unknown): string {
  const found = PLAN_TYPE_OPTIONS.find((option) => option.value === value);
  return found ? found.label : String(value ?? 'Performance record');
}

/** PRD exit-status label; mirrors the server derivation for rows that lack it. */
export function exitStatusLabel(row: Row): string {
  if (typeof row.exit_status_label === 'string' && row.exit_status_label) return row.exit_status_label;
  const exitStatus = typeof row.exit_status === 'string' ? row.exit_status : typeof row.status === 'string' && row.exit_type ? row.status : null;
  if (exitStatus && ['draft', 'notice_period', 'pending_clearance'].includes(exitStatus)) return 'Notice';
  const archived = row.status === 'archived' || Boolean(row.archived_at) || exitStatus === 'completed';
  if (archived) {
    if (row.exit_type === 'resignation') return 'Resigned';
    if (row.exit_type === 'termination') return 'Terminated';
    if (row.exit_type) return 'Relieved';
    return 'Inactive';
  }
  if (row.status === 'inactive' || row.status === 'suspended') return 'Inactive';
  return 'Active';
}

/**
 * Location notice shown at first login / clock-in until accepted.
 * Non-blocking by design: clock-in and geofence rules are unchanged;
 * this only records acknowledgement and reminds.
 */
export function LocationNoticeBanner() {
  const client = useQueryClient();
  const query = useQuery({
    queryKey: ['me-location-notice'],
    queryFn: () => api<Payload>('/api/v1/me/location-notice'),
    staleTime: 300_000,
    retry: false,
  });
  const accept = useMutation({
    mutationFn: () => api('/api/v1/me/location-notice/accept', {
      method: 'POST',
      body: JSON.stringify({ acknowledged: true, source: 'portal' }),
    }),
    onSuccess: () => void client.invalidateQueries({ queryKey: ['me-location-notice'] }),
  });
  const data = (query.data?.data ?? {}) as Row;
  if (query.isPending || query.isError || data.accepted !== false) return null;
  return (
    <section className="glass-card" role="note" aria-label="Location notice">
      <h2>Location notice</h2>
      <p className="status">{String(data.notice_text ?? '')}</p>
      <p className="status">This notice does not block clock-in. Version: {String(data.notice_version ?? '')}</p>
      <button type="button" className="primary-button" disabled={accept.isPending} onClick={() => accept.mutate()}>
        {accept.isPending ? 'Recording…' : 'I acknowledge this location notice'}
      </button>
      {accept.isError && <p role="alert" className="status error">{errorText(accept.error, 'Acknowledgement was not recorded.')}</p>}
    </section>
  );
}

/** Own approved incentives on the employee salary page (self-scoped API). */
export function OwnApprovedIncentives() {
  const query = useQuery({
    queryKey: ['own-approved-incentives'],
    queryFn: () => api<Payload>('/api/v1/incentives/mine'),
    retry: false,
  });
  const incentives = rows(query.data?.data);
  return (
    <section className="glass-card employee-data-card">
      <h2>My approved incentives</h2>
      {query.isPending && <p role="status" className="status">Loading approved incentives…</p>}
      {query.isError && <p role="alert" className="status error">Approved incentives are unavailable.</p>}
      {!query.isPending && !query.isError && incentives.length === 0 && (
        <p className="dashboard-empty">No approved incentives yet. Approved incentives will appear here.</p>
      )}
      {incentives.map((incentive) => (
        <div className="role-lifecycle-row" key={String(incentive.id)}>
          <p className="status">
            <strong>{formatCurrencyAmount(Number(incentive.amount ?? 0), String(incentive.currency ?? 'INR'))}</strong>
            {' · '}{String(incentive.achievement ?? 'Incentive')}
            {incentive.decided_at_utc ? ` · Approved ${formatTimestamp(String(incentive.decided_at_utc))}` : ''}
          </p>
        </div>
      ))}
    </section>
  );
}

/**
 * Asset supporting documents. Admin/HR can upload; the assigned employee
 * (and Admin/HR) can list/download. Server enforces the scope.
 */
export function AssetDocumentsPanel({ assetIds, canUpload }: { assetIds?: number[]; canUpload?: boolean }) {
  const client = useQueryClient();
  const [assetId, setAssetId] = useState(assetIds && assetIds.length > 0 ? String(assetIds[0]) : '');
  const [title, setTitle] = useState('');
  const [kind, setKind] = useState('supporting');
  const [file, setFile] = useState<File | null>(null);
  const [notice, setNotice] = useState('');
  const documents = useQuery({
    queryKey: ['asset-documents', assetId],
    enabled: Boolean(assetId),
    queryFn: () => api<Payload>(`/api/v1/assets/${encodeURIComponent(assetId)}/documents`),
    retry: false,
  });
  const upload = useMutation({
    mutationFn: () => {
      const form = new FormData();
      form.set('title', title.trim());
      form.set('document_kind', kind);
      if (file) form.set('file', file);
      return api(`/api/v1/assets/${encodeURIComponent(assetId)}/documents`, { method: 'POST', body: form });
    },
    onSuccess: () => {
      setTitle(''); setFile(null); setNotice('Supporting document uploaded and scanned.');
      void client.invalidateQueries({ queryKey: ['asset-documents', assetId] });
    },
    onError: (error) => setNotice(errorText(error, 'Document was not uploaded.')),
  });
  const download = async (documentId: string) => {
    try {
      const blob = await apiBlob(`/api/v1/assets/${encodeURIComponent(assetId)}/documents/${encodeURIComponent(documentId)}/download`);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url; link.download = `asset-document-${documentId}`; link.rel = 'noopener';
      link.click();
      URL.revokeObjectURL(url);
    } catch (error) {
      setNotice(errorText(error, 'Document download failed.'));
    }
  };
  const documentRows = rows(documents.data?.data);
  return (
    <section className="glass-card employee-data-card">
      <h2>Asset supporting documents</h2>
      <label className="role-form">Asset
        {assetIds && assetIds.length > 0 ? (
          <select value={assetId} onChange={(event) => setAssetId(event.target.value)}>
            {assetIds.map((id) => <option key={id} value={String(id)}>Asset {id}</option>)}
          </select>
        ) : (
          <input type="number" min="1" value={assetId} onChange={(event) => setAssetId(event.target.value)} placeholder="Asset ID" />
        )}
      </label>
      {canUpload && (
        <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); upload.mutate(); }}>
          <label>Title<input required minLength={3} maxLength={190} value={title} onChange={(event) => setTitle(event.target.value)} /></label>
          <label>Kind<select value={kind} onChange={(event) => setKind(event.target.value)}>
            <option value="supporting">Supporting</option><option value="invoice">Invoice</option>
            <option value="warranty">Warranty</option><option value="handover">Handover</option>
            <option value="condition_photo">Condition photo</option><option value="other">Other</option>
          </select></label>
          <label>File (PDF, PNG or JPEG, max 5 MB)<input required type="file" accept=".pdf,.png,.jpg,.jpeg" onChange={(event) => setFile(event.target.files?.[0] ?? null)} /></label>
          <button className="secondary-button" disabled={!assetId || !file || upload.isPending}>{upload.isPending ? 'Uploading…' : 'Upload document'}</button>
        </form>
      )}
      {documents.isPending && assetId && <p role="status" className="status">Loading documents…</p>}
      {documents.isError && <p role="alert" className="status error">Documents are unavailable for this asset or workspace.</p>}
      {!documents.isPending && !documents.isError && assetId && documentRows.length === 0 && (
        <p className="dashboard-empty">No supporting documents for this asset.</p>
      )}
      {documentRows.map((document) => (
        <div className="role-lifecycle-row" key={String(document.id)}>
          <p className="status">{String(document.title ?? 'Document')} · {formatEnumText(String(document.document_kind ?? 'supporting'))}
            {document.uploaded_at_utc ? ` · ${formatTimestamp(String(document.uploaded_at_utc))}` : ''}</p>
          <button type="button" className="secondary-button" onClick={() => void download(String(document.id))}>Download</button>
        </div>
      ))}
      {notice && <p role={upload.isError ? 'alert' : 'status'} className={upload.isError ? 'status error' : 'status'}>{notice}</p>}
    </section>
  );
}

/** Issue a DAP/CAP/TAP/PIP plan or warning/appraisal/promotion letter. */
export function PerformanceRecordIssueForm({ employees, onIssued }: { employees: Row[]; onIssued?: () => void }) {
  const client = useQueryClient();
  const [form, setForm] = useState({ employee_id: '', plan_type: 'dap', issued_on: '', description: '', review_on: '' });
  const [notice, setNotice] = useState('');
  const issue = useMutation({
    mutationFn: () => api('/api/v1/performance/records', {
      method: 'POST',
      body: JSON.stringify({
        employee_id: Number(form.employee_id),
        plan_type: form.plan_type,
        issued_on: form.issued_on,
        description: form.description.trim(),
        review_on: form.review_on || null,
      }),
    }),
    onSuccess: () => {
      setNotice(`${planTypeLabel(form.plan_type)} issued; the employee has been notified.`);
      setForm({ employee_id: '', plan_type: 'dap', issued_on: '', description: '', review_on: '' });
      void client.invalidateQueries({ queryKey: ['performance-records-list'] });
      onIssued?.();
    },
    onError: (error) => setNotice(errorText(error, 'Record was not issued.')),
  });
  return (
    <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); issue.mutate(); }}>
      <h3>Issue plan / letter record</h3>
      <label>Employee<select required value={form.employee_id} onChange={(event) => setForm({ ...form, employee_id: event.target.value })}>
        <option value="">Choose employee</option>
        {employees.map((employee) => (
          <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)}</option>
        ))}
      </select></label>
      <label>Record type<select required value={form.plan_type} onChange={(event) => setForm({ ...form, plan_type: event.target.value })}>
        {PLAN_TYPE_OPTIONS.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
      </select></label>
      <label>Issued on<input required type="date" value={form.issued_on} onChange={(event) => setForm({ ...form, issued_on: event.target.value })} /></label>
      <label>Review on (optional)<input type="date" min={form.issued_on || undefined} value={form.review_on} onChange={(event) => setForm({ ...form, review_on: event.target.value })} /></label>
      <label className="role-form-full">Description<textarea required minLength={10} maxLength={10000} value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} /></label>
      <button className="primary-button" disabled={issue.isPending}>{issue.isPending ? 'Issuing…' : 'Issue record'}</button>
      {notice && <p role={issue.isError ? 'alert' : 'status'} className={issue.isError ? 'status error role-form-full' : 'status role-form-full'}>{notice}</p>}
    </form>
  );
}

/** Admin: company profiles, incentive rules, probation + location notice. */
export function AdminCompanyConfigPanel() {
  const client = useQueryClient();
  const [notice, setNotice] = useState('');
  const [company, setCompany] = useState({ code: '', legal_name: '', display_name: '', support_email: '', business_timezone: 'Asia/Kolkata', default_currency: 'INR' });
  const [rule, setRule] = useState({ code: '', name: '', effective_from: '', rules_json: '{\n  "eligibility": "",\n  "calculation": ""\n}', status: 'draft' });
  const [policy, setPolicy] = useState<{ probation: string; noticeText: string; reason: string } | null>(null);

  const profiles = useQuery({ queryKey: ['admin-company-profiles'], queryFn: () => api<Payload>('/api/v1/admin/company-profiles'), retry: false });
  const rules = useQuery({ queryKey: ['admin-incentive-rules'], queryFn: () => api<Payload>('/api/v1/admin/incentive-rules'), retry: false });
  const policyQuery = useQuery({ queryKey: ['admin-company-config-policy'], queryFn: () => api<Payload>('/api/v1/admin/company-config/policy'), retry: false });
  const policyData = (policyQuery.data?.data ?? {}) as Row;
  const policyForm = policy ?? {
    probation: policyData.probation_period_days !== undefined ? String(policyData.probation_period_days) : '90',
    noticeText: typeof policyData.location_notice_text === 'string' ? policyData.location_notice_text : '',
    reason: '',
  };

  const fail = (error: unknown) => setNotice(errorText(error, 'Configuration was not saved.'));
  const createCompany = useMutation({
    mutationFn: () => api('/api/v1/admin/company-profiles', { method: 'POST', body: JSON.stringify({
      code: company.code.trim(), legal_name: company.legal_name.trim(),
      display_name: company.display_name.trim() || null, support_email: company.support_email.trim() || null,
      business_timezone: company.business_timezone, default_currency: company.default_currency.trim().toUpperCase(),
    }) }),
    onSuccess: () => { setNotice('Company profile saved.'); void client.invalidateQueries({ queryKey: ['admin-company-profiles'] }); },
    onError: fail,
  });
  const createRule = useMutation({
    mutationFn: () => {
      let parsed: unknown;
      try { parsed = JSON.parse(rule.rules_json); } catch { throw new Error('Eligibility/calculation rules must be valid JSON.'); }
      return api('/api/v1/admin/incentive-rules', { method: 'POST', body: JSON.stringify({
        code: rule.code.trim(), name: rule.name.trim(), effective_from: rule.effective_from,
        eligibility_and_calculation_rules: parsed, status: rule.status,
      }) });
    },
    onSuccess: () => { setNotice('Incentive rule version saved.'); void client.invalidateQueries({ queryKey: ['admin-incentive-rules'] }); },
    onError: fail,
  });
  const activateRule = useMutation({
    mutationFn: (id: string) => api(`/api/v1/admin/incentive-rules/${encodeURIComponent(id)}`, {
      method: 'PATCH', body: JSON.stringify({ status: 'active' }),
    }),
    onSuccess: () => { setNotice('Incentive rule activated; previous active version retired.'); void client.invalidateQueries({ queryKey: ['admin-incentive-rules'] }); },
    onError: fail,
  });
  const savePolicy = useMutation({
    mutationFn: () => api('/api/v1/admin/company-config/policy', { method: 'PATCH', body: JSON.stringify({
      probation_period_days: Number(policyForm.probation),
      location_notice_text: policyForm.noticeText.trim(),
      reason: policyForm.reason.trim(),
    }) }),
    onSuccess: () => {
      setNotice('Probation period and location notice saved. Editing the notice text re-prompts employees.');
      setPolicy(null);
      void client.invalidateQueries({ queryKey: ['admin-company-config-policy'] });
      void client.invalidateQueries({ queryKey: ['me-location-notice'] });
    },
    onError: fail,
  });

  return (
    <section className="glass-card employee-data-card">
      <h2>Company configuration</h2>
      <h3>Company profiles</h3>
      {profiles.isError && <p role="alert" className="status error">Company profiles are unavailable.</p>}
      {rows(profiles.data?.data).map((profile) => (
        <div className="role-lifecycle-row" key={String(profile.id)}>
          <p className="status"><strong>{String(profile.display_name ?? profile.legal_name ?? profile.code)}</strong>
            {profile.default_currency ? ` · ${String(profile.default_currency)}` : ''}{profile.status ? ` · ${formatEnumText(String(profile.status))}` : ''}</p>
        </div>
      ))}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); createCompany.mutate(); }}>
        <label>Code<input required maxLength={48} pattern="[A-Za-z0-9_-]+" value={company.code} onChange={(event) => setCompany({ ...company, code: event.target.value })} /></label>
        <label>Legal name<input required maxLength={190} value={company.legal_name} onChange={(event) => setCompany({ ...company, legal_name: event.target.value })} /></label>
        <label>Display name<input maxLength={190} value={company.display_name} onChange={(event) => setCompany({ ...company, display_name: event.target.value })} /></label>
        <label>Support email<input type="email" maxLength={254} value={company.support_email} onChange={(event) => setCompany({ ...company, support_email: event.target.value })} /></label>
        <label>Business timezone<input required value={company.business_timezone} onChange={(event) => setCompany({ ...company, business_timezone: event.target.value })} /></label>
        <label>Default currency<input required maxLength={3} value={company.default_currency} onChange={(event) => setCompany({ ...company, default_currency: event.target.value })} /></label>
        <button className="secondary-button" disabled={createCompany.isPending}>Save company profile</button>
      </form>

      <h3>Incentive rules</h3>
      <p className="status">Versioned configuration only — no incentive formula is calculated from this until HR/Director rules are approved.</p>
      {rules.isError && <p role="alert" className="status error">Incentive rules are unavailable.</p>}
      {rows(rules.data?.data).map((incentiveRule) => (
        <div className="role-lifecycle-row" key={String(incentiveRule.id)}>
          <p className="status"><strong>{String(incentiveRule.name ?? incentiveRule.code)}</strong>
            {' · '}Version {String(incentiveRule.version ?? '—')} · from {incentiveRule.effective_from ? formatDateOnly(String(incentiveRule.effective_from)) : '—'} · {formatEnumText(String(incentiveRule.status ?? '—'))}</p>
          {incentiveRule.status !== 'active' && (
            <button type="button" className="secondary-button" disabled={activateRule.isPending}
              onClick={() => activateRule.mutate(String(incentiveRule.id))}>Activate</button>
          )}
        </div>
      ))}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); createRule.mutate(); }}>
        <label>Code<input required maxLength={48} pattern="[A-Za-z0-9_-]+" value={rule.code} onChange={(event) => setRule({ ...rule, code: event.target.value })} /></label>
        <label>Name<input required maxLength={160} value={rule.name} onChange={(event) => setRule({ ...rule, name: event.target.value })} /></label>
        <label>Effective from<input required type="date" value={rule.effective_from} onChange={(event) => setRule({ ...rule, effective_from: event.target.value })} /></label>
        <label>Status<select value={rule.status} onChange={(event) => setRule({ ...rule, status: event.target.value })}>
          <option value="draft">Draft</option><option value="active">Active</option>
        </select></label>
        <label className="role-form-full">Eligibility &amp; calculation rules (JSON, HR-approved wording)
          <textarea required value={rule.rules_json} onChange={(event) => setRule({ ...rule, rules_json: event.target.value })} /></label>
        <button className="secondary-button" disabled={createRule.isPending}>Save incentive rule version</button>
      </form>

      <h3>Probation &amp; location notice</h3>
      {policyQuery.isError && <p role="alert" className="status error">Policy values are unavailable.</p>}
      <form className="role-form role-form-grid" onSubmit={(event) => { event.preventDefault(); setNotice(''); savePolicy.mutate(); }}>
        <label>Probation period (days)<input required type="number" min="1" max="730" value={policyForm.probation}
          onChange={(event) => setPolicy({ ...policyForm, probation: event.target.value })} /></label>
        <label className="role-form-full">Location notice text (HR to review; editing re-prompts employees, never blocks clock-in)
          <textarea required minLength={20} maxLength={5000} value={policyForm.noticeText}
            onChange={(event) => setPolicy({ ...policyForm, noticeText: event.target.value })} /></label>
        <label className="role-form-full">Audit reason<input required minLength={3} maxLength={1000} value={policyForm.reason}
          onChange={(event) => setPolicy({ ...policyForm, reason: event.target.value })} /></label>
        <button className="primary-button" disabled={savePolicy.isPending || policyQuery.isPending}>Save policy values</button>
      </form>
      {notice && <p role="status" className="status">{notice}</p>}
    </section>
  );
}
