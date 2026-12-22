import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api, apiBlob } from './api';
import { policyContentPath } from './onboarding';
import { PolicyPdfReader, PolicyVideoReader } from './PolicyPdfReader';
import { formatEnumText } from './format';

type PolicyRecord = {
  id: number;
  policy_type: string;
  version: string;
  title: string;
  media_type: 'pdf' | 'mp4';
  original_filename: string | null;
  size_bytes: number;
  mandatory: boolean;
  accepted?: boolean;
  read_completed?: boolean;
  status?: 'draft' | 'published' | 'retired';
  content_url: string;
};
type PolicyPayload = { data?: { policies?: PolicyRecord[] } };

const categories = [
  ['company_policy', 'Company policy'], ['employee_handbook', 'Employee handbook'], ['code_of_conduct', 'Code of conduct'],
  ['privacy_policy', 'Privacy policy'], ['leave_policy', 'Leave policy'], ['attendance_tcr_policy', 'Attendance and TCR'],
  ['it_asset_usage_policy', 'IT and asset usage'], ['disciplinary_policy', 'Disciplinary policy'], ['nda', 'NDA'],
  ['offer_letter', 'Offer letter'],
] as const;

function displayBytes(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes < 1) return 'Size unavailable';
  return bytes < 1024 * 1024 ? `${Math.ceil(bytes / 1024)} KB` : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function PolicyManagement() {
  const client = useQueryClient();
  const query = useQuery({ queryKey: ['company-policy-library'], queryFn: () => api<PolicyPayload>('/api/v1/onboarding/policies/manage') });
  const [policyType, setPolicyType] = useState('company_policy');
  const [version, setVersion] = useState('');
  const [title, setTitle] = useState('');
  const [mandatory, setMandatory] = useState(true);
  const [file, setFile] = useState<File | null>(null);
  const [fileInputKey, setFileInputKey] = useState(0);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');
  const [editingId, setEditingId] = useState<number | null>(null);
  const [editTitle, setEditTitle] = useState('');
  const [editVersion, setEditVersion] = useState('');
  const [editOriginalVersion, setEditOriginalVersion] = useState('');
  const [editMandatory, setEditMandatory] = useState(true);
  const [editFile, setEditFile] = useState<File | null>(null);
  const refreshPolicies = async () => {
    await Promise.all([
      client.invalidateQueries({ queryKey: ['company-policy-library'] }),
      client.invalidateQueries({ queryKey: ['employee-policy-library'] }),
      client.invalidateQueries({ queryKey: ['onboarding'] }),
    ]);
  };
  const upload = useMutation({
    mutationFn: async () => {
      if (!file) throw new Error('Choose a PDF document or MP4 video.');
      const body = new FormData();
      body.set('policy_type', policyType); body.set('version', version.trim());
      body.set('title', title.trim()); body.set('mandatory', mandatory ? '1' : '0'); body.set('file', file);
      return api('/api/v1/onboarding/policies', { method: 'POST', body });
    },
    onSuccess: async () => {
      setNotice('Policy saved as a private draft. Preview it, then publish it — publishing replaces only the previous version of the same policy type.'); setError('');
      setVersion(''); setTitle(''); setFile(null); setFileInputKey((key) => key + 1);
      await refreshPolicies();
    },
    onError: (failure) => { setError(failure instanceof ApiError ? failure.message : 'Policy upload failed.'); setNotice(''); },
  });
  const saveEdit = useMutation({
    mutationFn: async (id: number) => {
      const body = new FormData();
      body.set('title', editTitle.trim());
      const trimmedVersion = editVersion.trim();
      if (trimmedVersion !== '' && trimmedVersion !== editOriginalVersion) body.set('version', trimmedVersion);
      body.set('mandatory', editMandatory ? '1' : '0');
      if (editFile) body.set('file', editFile);
      return api(`/api/v1/onboarding/policies/${id}/update`, { method: 'POST', body });
    },
    onSuccess: async (result) => {
      const status = (result as { data?: { status?: string } } | undefined)?.data?.status;
      setNotice(status === 'published'
        ? 'Policy updated. The new version is now published and active for employees.'
        : status === 'draft'
          ? 'Policy updated and saved as a draft. It is not visible to employees until you publish it.'
          : 'Policy updated.'); setError('');
      setEditingId(null); setEditFile(null);
      await refreshPolicies();
    },
    onError: (failure) => { setError(failure instanceof ApiError ? failure.message : 'Policy update failed.'); setNotice(''); },
  });
  const publish = useMutation({
    mutationFn: (id: number) => api(`/api/v1/onboarding/policies/${id}/publish`, { method: 'POST', body: JSON.stringify({}) }),
    onSuccess: async () => { setNotice('Policy published. Only the previous version of the same policy type was replaced; other policies stay published.'); setError(''); await refreshPolicies(); },
    onError: (failure) => { setError(failure instanceof ApiError ? failure.message : 'Policy could not be published.'); setNotice(''); },
  });
  const policies = query.data?.data?.policies ?? [];
  const activePolicies = policies.filter((policy) => policy.status !== 'retired');
  const retiredPolicies = policies.filter((policy) => policy.status === 'retired');

  return <section className="glass-card employee-data-card policy-library-management">
    <h2>Private company policies</h2>
    <p>PDFs and MP4 videos are stored in private storage, checked for file type, size and content before saving, and hidden from employees until you publish them.</p>
    <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); setError(''); setNotice(''); upload.mutate(); }}>
      <label>Policy category<select value={policyType} onChange={(event) => setPolicyType(event.target.value)}>{categories.map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
      <label>Version<input value={version} onChange={(event) => setVersion(event.target.value)} maxLength={32} placeholder="2026.1" required /></label>
      <label>Policy title<input value={title} onChange={(event) => setTitle(event.target.value)} maxLength={190} placeholder="Company policy title" required /></label>
      <label>PDF document or MP4 video<input key={fileInputKey} type="file" accept=".pdf,application/pdf,.mp4,video/mp4" onChange={(event) => setFile(event.target.files?.[0] ?? null)} required /></label>
      <p className="form-hint">PDF up to 5 MB · MP4 up to 40 MB. Uploads stay private and are validated for file type, size and content.</p>
      <label className="checkbox-field"><input type="checkbox" checked={mandatory} onChange={(event) => setMandatory(event.target.checked)} /> Require employees to review and accept this policy</label>
      <button className="primary-button" type="submit" disabled={upload.isPending || !file}>{upload.isPending ? 'Checking and saving…' : 'Upload private draft'}</button>
    </form>
    {error && <p className="status error" role="alert">{error}</p>}{notice && <p className="status" role="status">{notice}</p>}
    {query.isPending && <p role="status" className="dashboard-empty">Loading policy library…</p>}
    {query.isError && <p className="status error" role="alert">Private policy library could not be loaded. <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry</button></p>}
    {query.data && activePolicies.length === 0 && <p className="dashboard-empty">No active company policies have been uploaded yet.</p>}
    {activePolicies.map((policy) => {
      const isEditing = editingId === policy.id;
      return <article className="onboarding-record" key={policy.id}>
        <strong>{policy.title}</strong>
        <span>{formatEnumText(policy.policy_type)} · v{policy.version} · {policy.media_type.toUpperCase()} · {displayBytes(policy.size_bytes)} · {policy.mandatory ? 'Required' : 'Optional'} · <span className={`role-field role-status-badge status-${policy.status}`}>{formatEnumText(policy.status ?? 'published')}</span></span>
        <span>{policy.original_filename || 'Private policy file'}</span>
        <div className="onboarding-actions">
          <button type="button" className="secondary-button" onClick={() => {
            // apiBlob, not a plain anchor: errors stay in-app instead of
            // opening a raw JSON error page in a new tab.
            setError('');
            void apiBlob(`/api/v1/onboarding/policies/manage/${policy.id}/content`).then((blob) => {
              const url = URL.createObjectURL(blob);
              window.open(url, '_blank', 'noopener,noreferrer');
              window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
            }).catch((failure) => {
              setError(failure instanceof ApiError ? failure.message : 'The private file could not be opened.');
            });
          }}>Preview private file</button>
          <button type="button" className="secondary-button" onClick={() => {
            if (isEditing) { setEditingId(null); setEditFile(null); return; }
            setEditingId(policy.id); setEditTitle(policy.title); setEditVersion(policy.version); setEditOriginalVersion(policy.version); setEditMandatory(policy.mandatory); setEditFile(null);
          }}>{isEditing ? 'Close editor' : 'Edit policy'}</button>
          {policy.status === 'draft' && <button type="button" className="primary-button" disabled={publish.isPending} onClick={() => publish.mutate(policy.id)}>{publish.isPending ? 'Publishing…' : 'Publish & replace'}</button>}
        </div>
        {isEditing && <form className="employee-action-form" style={{ marginTop: 12 }} onSubmit={(event) => { event.preventDefault(); setError(''); setNotice(''); saveEdit.mutate(policy.id); }}>
          <label>Updated title<input required maxLength={190} value={editTitle} onChange={(e) => setEditTitle(e.target.value)} /></label>
          <label>Updated version<input required maxLength={32} value={editVersion} onChange={(e) => setEditVersion(e.target.value)} /></label>
          <label>Replacement PDF or MP4 (optional — auto-replaces published policy)<input type="file" accept=".pdf,application/pdf,.mp4,video/mp4" onChange={(e) => setEditFile(e.target.files?.[0] ?? null)} /></label>
          <label className="checkbox-field"><input type="checkbox" checked={editMandatory} onChange={(e) => setEditMandatory(e.target.checked)} /> Require employees to review and accept this policy</label>
          <button type="submit" className="primary-button" disabled={saveEdit.isPending}>{saveEdit.isPending ? 'Saving changes…' : 'Save policy changes'}</button>
        </form>}
      </article>;
    })}
    {retiredPolicies.length > 0 && <details style={{ marginTop: 12 }}>
      <summary style={{ cursor: 'pointer', fontSize: 13 }}>Previous replaced versions ({retiredPolicies.length})</summary>
      {retiredPolicies.map((policy) => <article className="onboarding-record" key={policy.id} style={{ opacity: 0.78 }}>
        <strong>{policy.title}</strong>
        <span>{formatEnumText(policy.policy_type)} · v{policy.version} · Replaced</span>
      </article>)}
    </details>}
  </section>;
}

export function EmployeePolicyLibrary() {
  const client = useQueryClient();
  const [openError, setOpenError] = useState('');
  const [notice, setNotice] = useState('');
  const [openPolicyId, setOpenPolicyId] = useState<number | null>(null);
  const [blobs, setBlobs] = useState<Record<number, Blob>>({});
  const [loadingId, setLoadingId] = useState<number | null>(null);
  const [ackChecked, setAckChecked] = useState<Record<number, boolean>>({});
  const [readDone, setReadDone] = useState<Record<number, boolean>>({});
  const query = useQuery({ queryKey: ['employee-policy-library'], queryFn: () => api<PolicyPayload>('/api/v1/onboarding/policies') });
  const policies = query.data?.data?.policies ?? [];
  const pendingMandatory = policies.filter((policy) => policy.mandatory && !policy.accepted);

  const openPolicy = async (policy: PolicyRecord) => {
    const path = policyContentPath(policy.content_url);
    if (!path) { setOpenError('The policy returned an invalid private content path.'); return; }
    setOpenError(''); setNotice('');
    setOpenPolicyId(policy.id);
    if (blobs[policy.id]) return;
    setLoadingId(policy.id);
    try {
      // Fetching the content also records "opened" server-side, which
      // the read acknowledgement below requires.
      const blob = await apiBlob(path);
      setBlobs((current) => ({ ...current, [policy.id]: blob }));
    } catch (err) {
      setOpenError(err instanceof ApiError ? err.message : 'Unable to open this policy. Please retry.');
      setOpenPolicyId(null);
    } finally {
      setLoadingId(null);
    }
  };

  const markRead = async (policy: PolicyRecord): Promise<boolean> => {
    try {
      await api(`/api/v1/onboarding/policies/${policy.id}/read`, {
        method: 'POST',
        body: JSON.stringify(policy.media_type === 'mp4' ? { video_completed: true } : { scroll_acknowledged: true }),
      });
      setReadDone((current) => ({ ...current, [policy.id]: true }));
      void client.invalidateQueries({ queryKey: ['employee-policy-library'] });
      return true;
    } catch (err) {
      setOpenError(err instanceof ApiError ? err.message : 'Your reading progress could not be saved.');
      return false;
    }
  };

  const accept = useMutation({
    mutationFn: (policy: PolicyRecord) => api(`/api/v1/onboarding/policies/${policy.id}/accept`, {
      method: 'POST', body: JSON.stringify({ scroll_acknowledged: true }),
    }),
    onSuccess: async (_result, policy) => {
      setNotice(`“${policy.title || formatEnumText(policy.policy_type)}” accepted. Thank you.`);
      setOpenError('');
      setOpenPolicyId(null);
      await client.invalidateQueries({ queryKey: ['employee-policy-library'] });
    },
    onError: (err) => {
      setNotice('');
      setOpenError(err instanceof ApiError ? err.message : 'This policy could not be accepted. Please retry.');
    },
  });

  return <section className="glass-card employee-data-card policy-library">
    <h2>Company policies</h2>
    <p>Published policies are available only to signed-in, authorized employees.</p>
    {pendingMandatory.length > 0 && <p className="status" role="status">
      {pendingMandatory.length} required {pendingMandatory.length === 1 ? 'policy needs' : 'policies need'} your review and acceptance below.
    </p>}
    {query.isPending && <p role="status" className="dashboard-empty">Loading company policies…</p>}
    {query.isError && <p className="status error" role="alert">Company policies could not be loaded. <button type="button" className="secondary-button" onClick={() => void query.refetch()}>Retry</button></p>}
    {openError && <p className="status error" role="alert">{openError}</p>}
    {notice && <p className="status" role="status">{notice}</p>}
    {query.data && !query.isError && policies.length === 0 && <p className="dashboard-empty">No published policies are available.</p>}
    {policies.map((policy) => {
      const path = policyContentPath(policy.content_url);
      const isOpen = openPolicyId === policy.id;
      const blob = blobs[policy.id];
      const readCompleted = Boolean(policy.read_completed || readDone[policy.id] || policy.accepted);
      return <article className="onboarding-record" key={policy.id}>
        <strong>{policy.title || formatEnumText(policy.policy_type)}</strong>
        <span>Version {policy.version} · {policy.media_type.toUpperCase()} · {policy.mandatory ? 'Required' : 'Optional'} · <span className={`role-field role-status-badge ${policy.accepted ? 'status-approved' : 'status-pending'}`}>{policy.accepted ? 'Accepted' : 'Review required'}</span></span>
        {!path && <p className="status error" role="alert">The policy returned an invalid private content path.</p>}
        {path && !isOpen && <div className="onboarding-actions">
          <button type="button" className="secondary-button" disabled={loadingId === policy.id} onClick={() => void openPolicy(policy)}>
            {loadingId === policy.id ? 'Opening…' : policy.accepted ? 'View policy' : policy.media_type === 'mp4' ? 'Watch and accept' : 'Read and accept'}
          </button>
        </div>}
        {path && isOpen && !blob && <p role="status" className="dashboard-empty">Loading policy…</p>}
        {path && isOpen && blob && <>
          {policy.media_type === 'mp4'
            ? <PolicyVideoReader blob={blob} title={policy.title || formatEnumText(policy.policy_type)}
                readCompleted={readCompleted} onWatchedToEnd={() => markRead(policy)} />
            : <PolicyPdfReader blob={blob} title={policy.title || formatEnumText(policy.policy_type)}
                readCompleted={readCompleted} onReachedEnd={() => markRead(policy)} />}
          {!policy.accepted && <>
            <label className="onboarding-checkbox">
              <input type="checkbox" checked={Boolean(ackChecked[policy.id])} disabled={!readCompleted}
                onChange={(event) => setAckChecked((current) => ({ ...current, [policy.id]: event.target.checked }))} />
              {' '}I have {policy.media_type === 'mp4' ? 'watched' : 'read'} and accept this policy.
            </label>
            <div className="onboarding-actions">
              <button type="button" className="primary-button"
                disabled={!readCompleted || !ackChecked[policy.id] || accept.isPending}
                onClick={() => accept.mutate(policy)}>
                {accept.isPending ? 'Saving acceptance…' : 'Accept this policy'}
              </button>
              <button type="button" className="secondary-button" onClick={() => setOpenPolicyId(null)}>Close</button>
            </div>
            {!readCompleted && <p className="status">{policy.media_type === 'mp4'
              ? 'Watch the video to the end to unlock acceptance.'
              : 'Scroll inside the PDF to its last page to unlock acceptance.'}</p>}
          </>}
          {policy.accepted && <div className="onboarding-actions">
            <button type="button" className="secondary-button" onClick={() => setOpenPolicyId(null)}>Close</button>
          </div>}
        </>}
      </article>;
    })}
  </section>;
}
