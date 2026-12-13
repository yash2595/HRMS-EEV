import { useRef, useState, type FormEvent } from 'react';
import { ApiError } from './api';
import { formatTimestamp } from './format';
import {
  saveOrientationVoiceConfig, uploadGreetingAudio,
  type OrientationVoiceConfig, type OrientationVoiceConfigInput,
} from './onboarding';

export type VoiceSetupEmployee = { id: number; name: string };

type OrientationVoiceSetupProps = {
  voice: OrientationVoiceConfig | null;
  employees: VoiceSetupEmployee[];
  onSaved?: () => void;
};

type VoiceProvider = OrientationVoiceConfigInput['provider'];

function normalizeProvider(value: string | null): VoiceProvider {
  const normalized = (value ?? '').trim().toLowerCase();
  if (normalized === 'azure') return 'azure';
  if (normalized === 'manual') return 'manual';
  return 'elevenlabs';
}

/**
 * Admin/HR one-time AI voice setup for orientation greetings.
 *
 * The voice is configured ONCE; the server then generates each candidate's
 * greeting clip on demand in that same voice (the video's voice) and caches
 * it. No names are entered anywhere here, and generic TTS is never used.
 * The API key is sent to the server only and is never rendered back.
 *
 * The manual override below is for a single name that needs a different
 * clip — it is not the normal flow. It reuses the employee directory the
 * file already loads; no new picker was built for it.
 */
export function OrientationVoiceSetup({ voice, employees, onSaved }: OrientationVoiceSetupProps) {
  const [savedVoice, setSavedVoice] = useState<OrientationVoiceConfig | null>(null);
  const currentVoice = savedVoice ?? voice;
  const configured = Boolean(currentVoice?.configured);

  const [provider, setProvider] = useState<VoiceProvider>(() => normalizeProvider(currentVoice?.provider ?? null));
  const [voiceId, setVoiceId] = useState(currentVoice?.voice_id ?? '');
  const [model, setModel] = useState(currentVoice?.model ?? '');
  const [apiKey, setApiKey] = useState('');
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState('');
  const [messageIsError, setMessageIsError] = useState(false);

  const [overrideEmployeeId, setOverrideEmployeeId] = useState('');
  const [overrideFile, setOverrideFile] = useState<File | null>(null);
  const overrideFileRef = useRef<HTMLInputElement>(null);
  const [overrideBusy, setOverrideBusy] = useState(false);
  const [overrideMessage, setOverrideMessage] = useState('');
  const [overrideIsError, setOverrideIsError] = useState(false);

  const saveVoice = async (event: FormEvent) => {
    event.preventDefault();
    if (provider !== 'manual' && !voiceId.trim()) {
      setMessage('Enter the voice ID from your AI dubbing tool.');
      setMessageIsError(true);
      return;
    }
    setSaving(true);
    setMessage('');
    setMessageIsError(false);
    try {
      const saved = await saveOrientationVoiceConfig({
        provider,
        voice_id: voiceId.trim(),
        ...(model.trim() ? { model: model.trim() } : {}),
        ...(apiKey.trim() ? { api_key: apiKey.trim() } : {}),
      });
      setSavedVoice(saved);
      setApiKey('');
      setMessage('AI voice saved. Greetings will now be generated automatically in the video\u2019s voice.');
      onSaved?.();
    } catch (failure) {
      setMessage(failure instanceof ApiError ? failure.message : 'Could not save the AI voice configuration.');
      setMessageIsError(true);
    } finally {
      setSaving(false);
    }
  };

  const uploadOverride = async (event: FormEvent) => {
    event.preventDefault();
    if (!overrideEmployeeId || !overrideFile) {
      setOverrideMessage('Select an employee and a greeting audio file.');
      setOverrideIsError(true);
      return;
    }
    setOverrideBusy(true);
    setOverrideMessage('');
    setOverrideIsError(false);
    try {
      const result = await uploadGreetingAudio(Number(overrideEmployeeId), overrideFile);
      setOverrideMessage(`Greeting audio uploaded (${formatTimestamp(result.uploaded_at_utc)}). This clip is a manual override for that name only.`);
      setOverrideFile(null);
      if (overrideFileRef.current) overrideFileRef.current.value = '';
    } catch (failure) {
      setOverrideMessage(failure instanceof ApiError ? failure.message : 'Could not upload the greeting audio.');
      setOverrideIsError(true);
    } finally {
      setOverrideBusy(false);
    }
  };

  return (
    <section className="glass-card employee-data-card">
      <h2>AI voice for greetings</h2>
      {!configured
        ? <p className="status">Configure the AI voice once — the greeting for each candidate is generated automatically in the video&apos;s voice.</p>
        : <p className="status">
            Current voice: {String(currentVoice?.provider ?? '')} · Voice ID {String(currentVoice?.voice_id ?? '')}
            {currentVoice?.model ? ` · Model ${currentVoice.model}` : ''}. The API key is stored on the server and never shown here.
          </p>}
      <form className="role-form role-form-grid" onSubmit={(event) => void saveVoice(event)}>
        <label>Provider
          <select value={provider} onChange={(e) => setProvider(e.target.value as VoiceProvider)}>
            <option value="elevenlabs">ElevenLabs</option>
            <option value="azure">Azure</option>
            <option value="manual">Manual — uploads only, no generation</option>
          </select>
        </label>
        <label>Voice ID
          <input
            value={voiceId}
            required={provider !== 'manual'}
            maxLength={190}
            onChange={(e) => setVoiceId(e.target.value)}
            placeholder="Voice ID from the same AI dubbing tool as the video"
          />
        </label>
        <label>Model (optional)
          <input value={model} maxLength={120} onChange={(e) => setModel(e.target.value)} placeholder="e.g. eleven_v3" />
        </label>
        <label>API key (optional — only if not set in server env)
          <input type="password" autoComplete="off" value={apiKey} maxLength={500} onChange={(e) => setApiKey(e.target.value)} placeholder="Stored on the server, never shown" />
        </label>
        <button className="primary-button" disabled={saving}>{saving ? 'Saving…' : 'Save AI voice'}</button>
      </form>
      {message && <p role={messageIsError ? 'alert' : 'status'} className={`status ${messageIsError ? 'error' : ''}`}>{message}</p>}

      <h3>Manual greeting override</h3>
      <p className="status">Only for a single name that needs a different clip. Normal greetings are generated automatically — do not upload per candidate.</p>
      <form className="role-form role-form-grid" onSubmit={(event) => void uploadOverride(event)}>
        <label>Employee
          <select required value={overrideEmployeeId} onChange={(e) => setOverrideEmployeeId(e.target.value)}>
            <option value="">Select employee</option>
            {employees.map((employee) => <option key={employee.id} value={String(employee.id)}>{employee.name}</option>)}
          </select>
        </label>
        <label>Greeting audio (.mp3 or .wav)
          <input ref={overrideFileRef} type="file" accept="audio/mpeg,audio/wav" required onChange={(e) => setOverrideFile(e.target.files?.[0] ?? null)} />
        </label>
        <button className="primary-button" disabled={overrideBusy || !overrideEmployeeId || !overrideFile}>
          {overrideBusy ? 'Uploading…' : 'Upload greeting audio'}
        </button>
      </form>
      {overrideMessage && <p role={overrideIsError ? 'alert' : 'status'} className={`status ${overrideIsError ? 'error' : ''}`}>{overrideMessage}</p>}
    </section>
  );
}
