import { useState, type FormEvent } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { api, ApiError } from './api';
import { assistantFeatures, assistantRequest, type AssistantFeature, type AssistantFormValues } from './aiAssistant';
import { cleanRecordFields, formatEnumText, formatFieldLabel } from './format';

type Capability = { available: boolean; reason?: string };
type Capabilities = { runtime_configured: boolean; model: string; features: Record<AssistantFeature, Capability> };
type AssistantResponse = { data: Record<string, unknown> };

function todayInBusinessTimezone(): string {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
  const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
  return `${values.year}-${values.month}-${values.day}`;
}

function errorMessage(error: unknown): string {
  if (error instanceof ApiError && error.status === 503) return 'Local AI is unavailable or disabled. Your request was not saved.';
  if (error instanceof ApiError && error.status === 403) return 'This feature is not authorized in the active workspace.';
  if (error instanceof ApiError && error.status === 422) return 'Check the entered values and try again.';
  if (error instanceof ApiError && error.status === 409) return 'This feature is unavailable until its trusted data source is configured.';
  return 'The assistant could not complete the request. No business record was changed.';
}

function AssistantResultView({ payload }: { payload: Record<string, unknown> | null | undefined }) {
  if (!payload || typeof payload !== 'object') {
    return <div className="ai-result" aria-live="polite"><h3>Suggestion — review before use</h3>
      <p className="status">The assistant returned no usable result. Nothing was saved.</p></div>;
  }
  const feature = String(payload.feature ?? '');
  const status = typeof payload.status === 'string' ? payload.status : '';

  if (feature === 'tcr_draft') {
    return <div className="ai-result" aria-live="polite">
      <h3>Suggestion — review before use</h3>
      {payload.message ? <p>{String(payload.message)}</p> : null}
      {payload.description ? <p>{String(payload.description)}</p> : null}
      {Array.isArray(payload.source_references) && payload.source_references.length > 0 && (
        <p className="status">Based on {payload.source_references.length} recorded work summary {payload.source_references.length === 1 ? 'entry' : 'entries'}.</p>
      )}
    </div>;
  }

  if (feature === 'policy_question') {
    const citations = Array.isArray(payload.citations) ? payload.citations as Array<Record<string, unknown>> : [];
    return <div className="ai-result" aria-live="polite">
      <h3>Suggestion — review before use</h3>
      {status === 'insufficient_evidence' && <p className="status">Insufficient policy evidence for a complete answer.</p>}
      {payload.answer ? <p>{String(payload.answer)}</p> : null}
      {citations.length > 0 && (
        <div className="dashboard-group">
          <h4>Policy citations</h4>
          <ul className="data-card-list">{citations.map((cite, idx) => (
            <li className="data-card-item" key={String(cite.policy_id ?? idx)}>
              <strong>{String(cite.title ?? formatFieldLabel(String(cite.policy_type ?? 'Policy')))}</strong>
              <span className="role-field role-status-badge">Version {String(cite.version ?? '—')}</span>
            </li>
          ))}</ul>
        </div>
      )}
    </div>;
  }

  if (feature === 'document_extract') {
    const extraction = payload.extraction && typeof payload.extraction === 'object' ? payload.extraction as Record<string, unknown> : {};
    const fields = cleanRecordFields(extraction);
    return <div className="ai-result" aria-live="polite">
      <h3>Extracted facts — review before use</h3>
      <dl className="dashboard-metrics">
        {fields.map(([label, val], fieldIndex) => (
          <div className="dashboard-metric" key={`${label}:${fieldIndex}`}><dt>{label}</dt><dd>{val}</dd></div>
        ))}
      </dl>
    </div>;
  }

  if (feature === 'meeting_assist') {
    const actionItems = Array.isArray(payload.action_items) ? payload.action_items.map(String) : [];
    return <div className="ai-result" aria-live="polite">
      <h3>Meeting summary draft — review before use</h3>
      {payload.summary ? <p>{String(payload.summary)}</p> : null}
      {actionItems.length > 0 && (
        <div className="dashboard-group">
          <h4>Action items</h4>
          <ul className="data-card-list">{actionItems.map((item, idx) => <li className="data-card-item" key={idx}><span>{item}</span></li>)}</ul>
        </div>
      )}
    </div>;
  }

  if (feature === 'finance_insights') {
    const insights = Array.isArray(payload.insights) ? payload.insights as Array<Record<string, unknown>> : [];
    const metrics = payload.metrics && typeof payload.metrics === 'object' ? payload.metrics as Record<string, unknown> : {};
    return <div className="ai-result" aria-live="polite">
      <h3>Project finance insights — review before use</h3>
      {insights.length > 0 && (
        <ul className="data-card-list">{insights.map((ins, idx) => (
          <li className="data-card-item" key={idx}>
            <strong>{String(ins.message ?? '')}</strong>
            {Array.isArray(ins.metric_keys) && ins.metric_keys.length > 0 && (
              <span> ({ins.metric_keys.map((k) => formatFieldLabel(String(k))).join(', ')})</span>
            )}
          </li>
        ))}</ul>
      )}
      {Object.keys(metrics).length > 0 && (
        <dl className="dashboard-metrics">
          {cleanRecordFields(metrics).map(([label, val], fieldIndex) => (
            <div className="dashboard-metric" key={`${label}:${fieldIndex}`}><dt>{label}</dt><dd>{val}</dd></div>
          ))}
        </dl>
      )}
    </div>;
  }

  return <div className="ai-result" aria-live="polite">
    <h3>Suggestion — review before use</h3>
    {status && <p className="status">{formatEnumText(status)}</p>}
    <dl className="dashboard-metrics">
      {cleanRecordFields(payload).map(([label, val], fieldIndex) => (
        <div className="dashboard-metric" key={`${label}:${fieldIndex}`}><dt>{label}</dt><dd>{val}</dd></div>
      ))}
    </dl>
  </div>;
}

export function AiAssistantPage() {
  const [feature, setFeature] = useState<AssistantFeature>('tcr_draft');
  const [values, setValues] = useState<AssistantFormValues>({ question: '', workDate: todayInBusinessTimezone(), documentId: '', meetingId: '', projectId: '', from: '', to: '' });
  const capabilities = useQuery({
    queryKey: ['ai-capabilities'],
    queryFn: async () => (await api<{ data: Capabilities }>('/api/v1/ai/capabilities')).data,
    staleTime: 0,
  });
  const assist = useMutation({
    mutationFn: async () => api<AssistantResponse>('/api/v1/ai/assist', { method: 'POST', body: JSON.stringify(assistantRequest(feature, values)) }),
  });
  const features = capabilities.data?.features ?? ({} as Partial<Record<AssistantFeature, Capability>>);
  const selected = features[feature];

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    assist.mutate();
  }

  return <section className="ai-assistant resource-page" aria-labelledby="ai-heading">
    <div className="hero compact"><div><div className="hero-kicker">Private local assistance</div><h1 id="ai-heading">HRMS <span>Assistant</span></h1>
      <p>Suggestions use authorized records and require your review. Nothing is saved by this assistant.</p></div>
      <div className="hero-date">{capabilities.data?.runtime_configured ? capabilities.data.model : 'Local runtime disabled'}</div>
    </div>
    {capabilities.isPending && <p className="dashboard-empty" role="status">Checking workspace permissions…</p>}
    {capabilities.isError && <div className="form-error status-action-row" role="alert"><span>Capabilities could not be verified. Assistant actions remain closed.</span>
      <button className="secondary-button" type="button" onClick={() => void capabilities.refetch()}>Retry</button></div>}
    {capabilities.data && <>
      {!capabilities.data.runtime_configured && <p className="ai-notice" role="status">Local AI is disabled in this environment. No request will be sent until the private local runtime is enabled.</p>}
      <div className="ai-feature-grid" aria-label="Assistant features">
        {assistantFeatures.map((choice) => {
          const permission = features[choice.id];
          return <button key={choice.id} type="button" className={`ai-feature ${feature === choice.id ? 'active' : ''}`}
            aria-pressed={feature === choice.id} disabled={!permission?.available}
            onClick={() => { setFeature(choice.id); assist.reset(); }}>
            <strong>{choice.label}</strong><span>{permission?.available ? choice.description : permission?.reason ?? choice.description}</span>
          </button>;
        })}
      </div>
      {selected?.available && <form className="glass-card ai-form" onSubmit={submit}>
        <h2>{assistantFeatures.find((item) => item.id === feature)?.label}</h2>
        <p className="page-lead">{assistantFeatures.find((item) => item.id === feature)?.description}</p>
        {feature === 'tcr_draft' && <label>Work date
          <input type="date" value={values.workDate} max={todayInBusinessTimezone()} onChange={(event) => setValues({ ...values, workDate: event.target.value })} required />
        </label>}
        {feature === 'policy_question' && <label>Your policy question
          <textarea value={values.question} minLength={3} maxLength={1200} rows={4} onChange={(event) => setValues({ ...values, question: event.target.value })} required />
        </label>}
        {feature === 'document_extract' && <label>Authorized employee document ID
          <input type="number" min="1" step="1" value={values.documentId} onChange={(event) => setValues({ ...values, documentId: event.target.value })} required />
          <small>Use an ID visible in your authorized employee documents workflow.</small>
        </label>}
        {feature === 'meeting_assist' && <label>Authorized meeting ID
          <input type="number" min="1" step="1" value={values.meetingId} onChange={(event) => setValues({ ...values, meetingId: event.target.value })} required />
        </label>}
        {feature === 'finance_insights' && <>
          <label>Authorized project ID
            <input type="number" min="1" step="1" value={values.projectId} onChange={(event) => setValues({ ...values, projectId: event.target.value })} required />
          </label>
          <div className="ai-date-range"><label>From (optional)<input type="date" value={values.from} onChange={(event) => setValues({ ...values, from: event.target.value })} /></label>
            <label>To (optional)<input type="date" value={values.to} onChange={(event) => setValues({ ...values, to: event.target.value })} /></label></div>
        </>}
        {assist.isError && <p className="form-error" role="alert">{errorMessage(assist.error)}</p>}
        {assist.data && <AssistantResultView payload={assist.data.data ?? null} />}
        <div className="ai-actions"><button className="primary-button" type="submit" disabled={!capabilities.data.runtime_configured || assist.isPending || !selected.available}>
          {assist.isPending ? 'Preparing suggestion…' : 'Generate suggestion'}
        </button><span>AI cannot approve, submit or update HRMS records.</span></div>
      </form>}
    </>}
  </section>;
}
