import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ApiError, api, apiBlob } from './api';
import { formatTimestamp } from './format';
import { MasterDriveSettings } from './MasterDriveSettings';
import { navItemForPath } from './navigation';
import type { Role } from './workspace';

// Admin Policy Management (Dec 2026, audit #24 + #26): one page for every
// admin-configurable policy, grouped into Office Time, Leave, Grace
// Periods, Breaks, Idle & Tracking and Attendance & Overtime. Each field
// shows its effective value, its default and whether an admin set it.
// Saving a section needs an audit reason (min 3 chars); every change is
// audited server-side. Uploaded documents are REFERENCE ONLY — rules
// never come from parsing them.

export type PolicySource = 'admin' | 'default' | 'managed_elsewhere';

export interface PolicyEntry {
  name: string;
  label: string;
  description: string;
  group: string;
  type: string;
  value: unknown;
  default: unknown;
  source: PolicySource;
  updated_at_utc: string | null;
  editable_here: boolean;
  update_endpoint: string | null;
  min: number | null;
  max: number | null;
  managed_by?: string | null;
}

export interface PolicyGroup {
  key: string;
  label: string;
  policies: PolicyEntry[];
}

export interface PolicyDocument {
  id: string;
  filename: string;
  original_filename: string;
  title: string | null;
  policy_group: string;
  mime_type: string;
  size_bytes: number;
  sha256: string;
  storage_path: string;
  uploaded_by_user_id: number | null;
  uploaded_at_utc: string | null;
}

export interface PolicySettingsData {
  groups: PolicyGroup[];
  documents: PolicyDocument[];
}

export const POLICY_GROUPS: { key: string; label: string }[] = [
  { key: 'office_time', label: 'Office Time' },
  { key: 'leave', label: 'Leave' },
  { key: 'grace_periods', label: 'Grace Periods' },
  { key: 'breaks', label: 'Breaks' },
  { key: 'idle_tracking', label: 'Idle & Tracking' },
  { key: 'attendance_overtime', label: 'Attendance & Overtime' },
];

export const POLICY_SETTINGS_URL = '/api/v1/admin/policy-settings';
export const POLICY_DOCUMENTS_URL = '/api/v1/admin/policy-documents';

export const TIMEZONE_OPTIONS = [
  'Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Australia/Sydney',
  'Europe/London', 'Europe/Berlin', 'America/New_York', 'America/Los_Angeles', 'UTC',
];

export function policySourceLabel(source: PolicySource | string): string {
  if (source === 'admin') return 'Admin-set';
  if (source === 'managed_elsewhere') return 'Managed elsewhere';
  return 'Default';
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value !== null && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : null;
}

function asPolicyEntry(value: unknown): PolicyEntry | null {
  const row = asRecord(value);
  if (!row || typeof row.name !== 'string' || typeof row.label !== 'string') return null;
  const source = row.source === 'admin' || row.source === 'managed_elsewhere' ? row.source : 'default';
  return {
    name: row.name,
    label: row.label,
    description: typeof row.description === 'string' ? row.description : '',
    group: typeof row.group === 'string' ? row.group : '',
    type: typeof row.type === 'string' ? row.type : 'int',
    value: row.value ?? null,
    default: row.default ?? null,
    source,
    updated_at_utc: typeof row.updated_at_utc === 'string' ? row.updated_at_utc : null,
    editable_here: row.editable_here !== false,
    update_endpoint: typeof row.update_endpoint === 'string' ? row.update_endpoint : null,
    min: typeof row.min === 'number' ? row.min : null,
    max: typeof row.max === 'number' ? row.max : null,
    managed_by: typeof row.managed_by === 'string' ? row.managed_by : null,
  };
}

function asPolicyDocument(value: unknown): PolicyDocument | null {
  const row = asRecord(value);
  if (!row || typeof row.id !== 'string' || typeof row.filename !== 'string') return null;
  return {
    id: row.id,
    filename: row.filename,
    original_filename: typeof row.original_filename === 'string' ? row.original_filename : row.filename,
    title: typeof row.title === 'string' ? row.title : null,
    policy_group: typeof row.policy_group === 'string' ? row.policy_group : '',
    mime_type: typeof row.mime_type === 'string' ? row.mime_type : '',
    size_bytes: typeof row.size_bytes === 'number' ? row.size_bytes : 0,
    sha256: typeof row.sha256 === 'string' ? row.sha256 : '',
    storage_path: typeof row.storage_path === 'string' ? row.storage_path : '',
    uploaded_by_user_id: typeof row.uploaded_by_user_id === 'number' ? row.uploaded_by_user_id : null,
    uploaded_at_utc: typeof row.uploaded_at_utc === 'string' ? row.uploaded_at_utc : null,
  };
}

export function policySettingsFromResponse(payload: unknown): PolicySettingsData | null {
  const data = asRecord(asRecord(payload)?.data);
  if (!data || !Array.isArray(data.groups)) return null;
  const groups: PolicyGroup[] = data.groups.flatMap((groupValue) => {
    const group = asRecord(groupValue);
    if (!group || typeof group.key !== 'string' || !Array.isArray(group.policies)) return [];
    const label = POLICY_GROUPS.find((known) => known.key === group.key)?.label
      ?? (typeof group.label === 'string' ? group.label : group.key);
    return [{ key: group.key, label, policies: group.policies.flatMap((entry) => {
      const parsed = asPolicyEntry(entry);
      return parsed === null ? [] : [parsed];
    }) }];
  });
  const documents = Array.isArray(data.documents)
    ? data.documents.flatMap((doc) => {
      const parsed = asPolicyDocument(doc);
      return parsed === null ? [] : [parsed];
    })
    : [];
  return { groups, documents };
}

export function formatPolicyValue(entry: PolicyEntry): string {
  if (entry.value === null || entry.value === undefined) return '—';
  if (entry.type === 'bool') return entry.value === true ? 'On' : 'Off';
  if (entry.type === 'float' && typeof entry.value === 'number') return String(entry.value);
  return String(entry.value);
}

export function formatPolicyDefault(entry: PolicyEntry): string {
  if (entry.default === null || entry.default === undefined) return '—';
  if (entry.type === 'bool') return entry.default === true ? 'On' : 'Off';
  return String(entry.default);
}

/** Initial text for an editable input, from the entry's effective value. */
export function draftValue(entry: PolicyEntry): string {
  if (entry.type === 'bool') return entry.value === true ? 'true' : 'false';
  if (entry.value === null || entry.value === undefined) return '';
  return String(entry.value);
}

/** Client-side validation for one draft input; null when valid. */
export function validatePolicyDraft(entry: PolicyEntry, raw: string): string | null {
  const trimmed = raw.trim();
  if (entry.type === 'bool') return null;
  if (entry.type === 'time') {
    return /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(trimmed) ? null : 'Enter a valid HH:MM time.';
  }
  if (entry.type === 'timezone') {
    return trimmed.length > 0 ? null : 'Choose a timezone.';
  }
  if (entry.type === 'float') {
    if (trimmed === '' || Number.isNaN(Number(trimmed))) return 'Enter a number.';
    const value = Number(trimmed);
    if (entry.min !== null && value < entry.min) return `Must be at least ${entry.min}.`;
    if (entry.max !== null && value > entry.max) return `Must be at most ${entry.max}.`;
    return null;
  }
  if (trimmed === '' || !/^-?\d+$/.test(trimmed)) return 'Enter a whole number.';
  const value = Number(trimmed);
  if (entry.min !== null && value < entry.min) return `Must be at least ${entry.min}.`;
  if (entry.max !== null && value > entry.max) return `Must be at most ${entry.max}.`;
  return null;
}

/** Coerce a valid draft to its payload value; undefined when invalid. */
export function coercePolicyDraft(entry: PolicyEntry, raw: string): unknown {
  if (validatePolicyDraft(entry, raw) !== null) return undefined;
  if (entry.type === 'bool') return raw === 'true';
  if (entry.type === 'float') return Number(raw.trim());
  if (entry.type === 'time' || entry.type === 'timezone') return raw.trim();
  return Number(raw.trim());
}

/**
 * Build the PATCH body for one section: only fields whose (valid) draft
 * differs from the effective value. Null when nothing changed.
 */
export function buildPolicyPatch(entries: PolicyEntry[], drafts: Record<string, string>, reason: string): { policies: Record<string, unknown>; reason: string } | null {
  const policies: Record<string, unknown> = {};
  for (const entry of entries) {
    if (!entry.editable_here) continue;
    const raw = drafts[entry.name] ?? draftValue(entry);
    const coerced = coercePolicyDraft(entry, raw);
    if (coerced === undefined) continue;
    if (coerced !== entry.value) policies[entry.name] = coerced;
  }
  if (Object.keys(policies).length === 0) return null;
  return { policies, reason: reason.trim() };
}

export function formatDocumentSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function groupLabel(key: string): string {
  return POLICY_GROUPS.find((group) => group.key === key)?.label ?? key;
}

export function AdminPolicyManagementPage({ role = 'Admin' }: { role?: Role } = {}) {
  const client = useQueryClient();
  const settings = useQuery({
    queryKey: ['admin-policy-settings'],
    queryFn: () => api<{ data?: unknown }>(POLICY_SETTINGS_URL),
  });
  const data = policySettingsFromResponse(settings.data);
  const [drafts, setDrafts] = useState<Record<string, string>>({});
  const [reasons, setReasons] = useState<Record<string, string>>({});
  const [notices, setNotices] = useState<Record<string, { text: string; error: boolean }>>({});
  const [uploadFile, setUploadFile] = useState<File | null>(null);
  const [uploadGroup, setUploadGroup] = useState('office_time');
  const [uploadTitle, setUploadTitle] = useState('');
  const [uploadNotice, setUploadNotice] = useState<{ text: string; error: boolean }>({ text: '', error: false });

  const saveSection = useMutation({
    mutationFn: ({ groupKey, body }: { groupKey: string; body: { policies: Record<string, unknown>; reason: string } }) =>
      api<{ data?: { updated?: PolicyEntry[] } }>(POLICY_SETTINGS_URL, {
        method: 'PATCH',
        body: JSON.stringify(body),
      }).then((res) => ({ groupKey, res })),
    onSuccess: ({ groupKey, res }) => {
      const count = Array.isArray(res.data?.updated) ? res.data.updated.length : 0;
      setNotices((prev) => ({ ...prev, [groupKey]: { text: `${count} polic${count === 1 ? 'y' : 'ies'} updated.`, error: false } }));
      setReasons((prev) => ({ ...prev, [groupKey]: '' }));
      void client.invalidateQueries({ queryKey: ['admin-policy-settings'] });
    },
    onError: (err, { groupKey }) => setNotices((prev) => ({
      ...prev,
      [groupKey]: { text: err instanceof ApiError ? err.message : 'Policy settings could not be saved.', error: true },
    })),
  });

  const uploadDocument = useMutation({
    mutationFn: (file: File) => {
      const body = new FormData();
      body.set('file', file);
      body.set('policy_group', uploadGroup);
      if (uploadTitle.trim()) body.set('title', uploadTitle.trim());
      return api<{ data?: PolicyDocument }>(POLICY_DOCUMENTS_URL, { method: 'POST', body });
    },
    onSuccess: () => {
      setUploadNotice({ text: 'Reference document uploaded. It is reference only — no rule is read from it.', error: false });
      setUploadFile(null);
      setUploadTitle('');
      void client.invalidateQueries({ queryKey: ['admin-policy-settings'] });
    },
    onError: (err) => setUploadNotice({ text: err instanceof ApiError ? err.message : 'Reference document could not be uploaded.', error: true }),
  });

  const deleteDocument = useMutation({
    mutationFn: (id: string) => api<{ data?: PolicyDocument }>(`${POLICY_DOCUMENTS_URL}/${encodeURIComponent(id)}`, { method: 'DELETE' }),
    onSuccess: () => {
      setUploadNotice({ text: 'Reference document deleted.', error: false });
      void client.invalidateQueries({ queryKey: ['admin-policy-settings'] });
    },
    onError: (err) => setUploadNotice({ text: err instanceof ApiError ? err.message : 'Reference document could not be deleted.', error: true }),
  });

  const downloadDocument = async (doc: PolicyDocument) => {
    try {
      const blob = await apiBlob(`${POLICY_DOCUMENTS_URL}/${encodeURIComponent(doc.id)}`);
      const url = URL.createObjectURL(blob);
      const anchor = document.createElement('a');
      anchor.href = url;
      anchor.download = doc.filename;
      document.body.appendChild(anchor);
      anchor.click();
      anchor.remove();
      URL.revokeObjectURL(url);
    } catch (err) {
      setUploadNotice({ text: err instanceof ApiError ? err.message : 'Reference document could not be downloaded.', error: true });
    }
  };

  return <div className="role-task-workspace">
    <div className="hero compact"><div><h1>Policy Settings</h1>{navItemForPath(role, '/policy-settings')?.description && <p>{navItemForPath(role, '/policy-settings')?.description}</p>}</div></div>
    <section className="glass-card employee-data-card" aria-label="Admin policy management">
      <p className="page-lead">
        Organization-wide policies in one place. Each field shows its effective value, its default, and whether
        an admin set it. Changes apply to the matching rule immediately once saved and are written to the audit log
        with your reason.
      </p>
      <p className="form-note" role="note">
        Uploaded documents below are reference only. Rules never come from parsing a document — a policy changes
        only through the settings on this page, with an audit reason.
      </p>
      {settings.isPending && <p role="status" className="dashboard-empty">Loading policy settings…</p>}
      {settings.isError && <p role="alert" className="status error">Policy settings could not be loaded. <button type="button" className="secondary-button" onClick={() => void settings.refetch()}>Retry</button></p>}
      {data && data.groups.map((group) => {
        const editable = group.policies.filter((entry) => entry.editable_here);
        const reason = reasons[group.key] ?? '';
        const draftErrors = editable.map((entry) => validatePolicyDraft(entry, drafts[entry.name] ?? draftValue(entry)));
        const hasInvalid = draftErrors.some((error) => error !== null);
        const patch = buildPolicyPatch(editable, drafts, reason);
        const canSave = reason.trim().length >= 3 && patch !== null && !hasInvalid && !saveSection.isPending;
        return <article key={group.key} className="glass-card policy-group" aria-label={`${group.label} policies`}>
          <h3>{group.label}</h3>
          {group.key === 'leave' && <p className="status">Leave entitlements, accrual and carry-forward are set per leave type in the versioned leave policy. <Link to="/leave">Open Leave Management</Link>.</p>}
          {group.key === 'breaks' && <p className="status">Break duration is set on each shift, not org-wide. <Link to="/shifts">Open Shifts &amp; schedules</Link>.</p>}
          {group.policies.map((entry) => {
            const raw = drafts[entry.name] ?? draftValue(entry);
            const error = entry.editable_here ? validatePolicyDraft(entry, raw) : null;
            return <div key={entry.name} className="role-form">
              <p><strong>{entry.label}</strong>{' '}
                <span className="status">{policySourceLabel(entry.source)} · effective {formatPolicyValue(entry)} · default {formatPolicyDefault(entry)}</span>
              </p>
              <p className="status">{entry.description}</p>
              {entry.editable_here && entry.type === 'bool' && <label className="notification-rule-toggle">
                <input type="checkbox" checked={raw === 'true'} onChange={(e) => setDrafts({ ...drafts, [entry.name]: e.target.checked ? 'true' : 'false' })} /> {raw === 'true' ? 'On' : 'Off'}
              </label>}
              {entry.editable_here && entry.type === 'time' && <label>{entry.label} (HH:MM)
                <input type="time" required value={raw} onChange={(e) => setDrafts({ ...drafts, [entry.name]: e.target.value })} />
              </label>}
              {entry.editable_here && entry.type === 'timezone' && <label>{entry.label}
                <select value={raw} onChange={(e) => setDrafts({ ...drafts, [entry.name]: e.target.value })}>
                  {!TIMEZONE_OPTIONS.includes(raw) && <option value={raw}>{raw}</option>}
                  {TIMEZONE_OPTIONS.map((zone) => <option key={zone} value={zone}>{zone}</option>)}
                </select>
              </label>}
              {entry.editable_here && (entry.type === 'int' || entry.type === 'float') && <label>{entry.label}{entry.min !== null && entry.max !== null ? ` (${entry.min}–${entry.max})` : ''}
                <input type="number" min={entry.min ?? undefined} max={entry.max ?? undefined} step={entry.type === 'float' ? 'any' : 1} required value={raw} onChange={(e) => setDrafts({ ...drafts, [entry.name]: e.target.value })} />
              </label>}
              {error && <p role="alert" className="status error">{error}</p>}
              {entry.updated_at_utc && <p className="status">Last updated: {formatTimestamp(entry.updated_at_utc)}</p>}
            </div>;
          })}
          {editable.length > 0 && <form className="role-form" onSubmit={(event) => {
            event.preventDefault();
            const body = buildPolicyPatch(editable, drafts, reason);
            if (body === null) return;
            setNotices((prev) => ({ ...prev, [group.key]: { text: '', error: false } }));
            saveSection.mutate({ groupKey: group.key, body });
          }}>
            <label>Audit reason (min 3 chars)
              <input required minLength={3} maxLength={1000} placeholder={`Explain why ${group.label.toLowerCase()} policies are updated`} value={reason} onChange={(e) => setReasons({ ...reasons, [group.key]: e.target.value })} />
            </label>
            <button className="primary-button" type="submit" disabled={!canSave}>{saveSection.isPending ? 'Saving…' : `Save ${group.label}`}</button>
          </form>}
          {notices[group.key]?.text && <p role={notices[group.key].error ? 'alert' : 'status'} className={notices[group.key].error ? 'status error' : 'status'}>{notices[group.key].text}</p>}
        </article>;
      })}
    </section>

    <MasterDriveSettings />

    <section className="glass-card employee-data-card" aria-label="Policy reference documents">
      <h2>Policy reference documents</h2>
      <p className="page-lead">
        Upload the policy PDFs or documents these settings implement, so admins can read the source policy next to
        the values. <strong>Reference only:</strong> no rule is ever parsed or extracted from an uploaded document.
      </p>
      <form className="role-form" onSubmit={(event) => {
        event.preventDefault();
        if (!uploadFile) return;
        setUploadNotice({ text: '', error: false });
        uploadDocument.mutate(uploadFile);
      }}>
        <label>Document (PDF, Word or plain text, max 10 MB)
          <input type="file" accept=".pdf,.doc,.docx,.txt" required onChange={(e) => setUploadFile(e.target.files?.[0] ?? null)} />
        </label>
        <label>Linked policy group
          <select value={uploadGroup} onChange={(e) => setUploadGroup(e.target.value)}>
            {POLICY_GROUPS.map((group) => <option key={group.key} value={group.key}>{group.label}</option>)}
          </select>
        </label>
        <label>Title (optional)
          <input maxLength={160} placeholder="e.g. Leave policy 2026" value={uploadTitle} onChange={(e) => setUploadTitle(e.target.value)} />
        </label>
        <button className="primary-button" type="submit" disabled={!uploadFile || uploadDocument.isPending}>{uploadDocument.isPending ? 'Uploading…' : 'Upload reference document'}</button>
      </form>
      {uploadNotice.text && <p role={uploadNotice.error ? 'alert' : 'status'} className={uploadNotice.error ? 'status error' : 'status'}>{uploadNotice.text}</p>}
      {data && data.documents.length === 0 && <p className="dashboard-empty">No reference documents uploaded yet.</p>}
      {data && data.documents.map((doc) => <article key={doc.id} className="role-lifecycle-row">
        <h3>{doc.title ?? doc.original_filename}</h3>
        <p className="status">{groupLabel(doc.policy_group)} · {formatDocumentSize(doc.size_bytes)} · {doc.uploaded_at_utc ? formatTimestamp(doc.uploaded_at_utc) : 'upload time unknown'}</p>
        <p className="status">File: {doc.original_filename} · SHA-256 {doc.sha256.slice(0, 12)}…</p>
        <div className="role-action-row">
          <button className="secondary-button" type="button" onClick={() => void downloadDocument(doc)}>Download</button>
          <button className="secondary-button" type="button" disabled={deleteDocument.isPending} onClick={() => {
            if (window.confirm(`Delete reference document “${doc.original_filename}”? This removes the stored file.`)) deleteDocument.mutate(doc.id);
          }}>Delete</button>
        </div>
      </article>)}
    </section>
  </div>;
}
