import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { InvitationActivationCode } from './InvitationActivationCode';
import { OrientationAcknowledgement } from './OrientationAcknowledgement';
import { OrientationGreeting } from './OrientationGreeting';
import { OrientationVideoPlayer } from './OrientationVideoPlayer';
import { PolicyPdfReader, PolicyVideoReader } from './PolicyPdfReader';
import { activationCodeSuccessNotice, activeProvisioningRows, buildEmployeeProvisioningPayload, changeProvisioningDepartment, changeProvisioningOffice, employeeEmploymentTypeOptions, provisioningDesignations, provisioningTeams } from './employeeProvisioning';
import { formatDateOnly, formatEnumText, formatFieldLabel, formatTimestamp } from './format';
import {
  ADDITIONAL_PHOTO_ID_OPTIONS, apiBlob, buildEducationRecordPayload, buildEmploymentClassification, buildEmploymentRecordPayload,
  buildOnboardingAddressPayload, calculateEmploymentDuration, certificateTypeOptionsForQualification, EDUCATION_QUALIFICATION_OPTIONS,
  educationDraftFromOption, educationDraftFromRecord, employerDraftFromRecord, formatEmploymentDurationSummary,
  formatFriendlyDocumentLabel, isSchoolMarksheetOnlyQualification, loadCandidate, loadReviewDetails, loadReviewQueue,
  hasCompletePrimaryEmergencyContact, hasPrimaryEmergencyContact, matchEducationOptionKey, onboardingAddressAndContactsComplete, onboardingEducationComplete,
  onboardingEmploymentComplete, onboardingMandatoryIdentityDocsStatus, onboardingPersonalComplete, onboardingPoliciesComplete,
  onboardingSectionBlocker, onboardingSections, onboardingSectionUnlocked, onboardingVideoComplete, openDocument,
  parseYoutubePlaybackMessage, policyContentPath, provisionEmployee, reviewOnboarding, saveJson, uploadDocument, youtubePlayerUrl,
  type DocumentItem, type EducationDraft, type EmployerDraft, type Orientation,
} from './onboarding';

type YoutubePlayerInstance = {
  getCurrentTime?: () => number;
  getPlayerState?: () => number;
  getPlaybackRate?: () => number;
  setPlaybackRate?: (rate: number) => void;
  pauseVideo?: () => void;
};

type WindowWithYoutubeApi = Window & {
  YT?: {
    Player?: new (
      element: HTMLElement | string,
      options: {
        events?: {
          onReady?: (event: { target: YoutubePlayerInstance }) => void;
          onStateChange?: (event: { data: number; target: YoutubePlayerInstance }) => void;
        };
      },
    ) => YoutubePlayerInstance;
  };
  onYouTubeIframeAPIReady?: () => void;
};

let youtubeApiPromise: Promise<NonNullable<WindowWithYoutubeApi['YT']> | null> | null = null;

function ensureYoutubeIframeApi(): Promise<NonNullable<WindowWithYoutubeApi['YT']> | null> {
  if (typeof window === 'undefined') return Promise.resolve(null);
  const win = window as WindowWithYoutubeApi;
  if (win.YT?.Player) return Promise.resolve(win.YT);
  if (youtubeApiPromise) return youtubeApiPromise;
  youtubeApiPromise = new Promise((resolve) => {
    const finish = () => resolve(win.YT?.Player ? win.YT : null);
    const previousReady = win.onYouTubeIframeAPIReady;
    win.onYouTubeIframeAPIReady = () => {
      previousReady?.();
      finish();
    };
    const existing = document.querySelector<HTMLScriptElement>('script[src="https://www.youtube.com/iframe_api"]');
    if (!existing) {
      const script = document.createElement('script');
      script.src = 'https://www.youtube.com/iframe_api';
      script.async = true;
      script.onerror = () => resolve(null);
      document.head.appendChild(script);
    }
    window.setTimeout(finish, 4000);
  });
  return youtubeApiPromise;
}

type Props = { role: string; employeeId: number | null; mode?: 'candidate' | 'manage' };
type RecordValue = Record<string, string>;

const emptyAddress = () => ({ line_1: '', line_2: '', locality: '', city: '', district: '', state: '', postal_code: '', country_code: 'IN', proof_document_id: '' });
function initialAddresses(snapshot: Awaited<ReturnType<typeof loadCandidate>>) {
  const addressRecord = (raw: unknown) => {
    const row = raw && typeof raw === 'object' ? raw as Record<string, unknown> : {};
    return Object.fromEntries(Object.keys(emptyAddress()).map((key) => [key, String(row[key] ?? (key === 'country_code' ? 'IN' : ''))])) as ReturnType<typeof emptyAddress>;
  };
  const current = addressRecord(snapshot.addresses.current_address); const permanent = addressRecord(snapshot.addresses.permanent_address);
  const same = Boolean(snapshot.addresses.same_as_current_address) || (Boolean(snapshot.addresses.current_address) && Boolean(snapshot.addresses.permanent_address)
    && Object.keys(emptyAddress()).filter((key) => key !== 'proof_document_id').every((key) => current[key as keyof ReturnType<typeof emptyAddress>] === permanent[key as keyof ReturnType<typeof emptyAddress>]));
  return { same_as_current_address: same, current_address: current, permanent_address: permanent };
}

function Panel({ title, children }: { title: string; children: ReactNode }) {
  return <section className="glass-card onboarding-card"><h2>{title}</h2>{children}</section>;
}

function Field({ label, value, onChange, type = 'text', required = false, minLength, maxLength, min, max, step, pattern, placeholder, error, idPrefix }: {
  label: string; value: string; onChange: (value: string) => void; type?: string; required?: boolean; minLength?: number; maxLength?: number; min?: string; max?: string; step?: string; pattern?: string; placeholder?: string; error?: string; idPrefix?: string;
}) {
  const baseId = `onboarding-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
  const id = idPrefix ? `${idPrefix}-${baseId}` : baseId;
  return <label className="onboarding-field" htmlFor={id}><span>{label}{required && <span className="required-star" aria-hidden="true"> *</span>}</span>
    <input id={id} type={type} value={value} onChange={(event) => onChange(event.target.value)} required={required} minLength={minLength} maxLength={maxLength} min={min} max={max} step={step} pattern={pattern} placeholder={placeholder} />
    {error && <span role="alert" className="field-error">{error}</span>}
  </label>;
}

function SelectField({ label, value, onChange, options, required = false, error, idPrefix, emptyLabel = 'Choose…' }: {
  label: string; value: string; onChange: (value: string) => void; options: Array<[string, string]>; required?: boolean; error?: string; idPrefix?: string; emptyLabel?: string;
}) {
  const baseId = `onboarding-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
  const id = idPrefix ? `${idPrefix}-${baseId}` : baseId;
  return <label className="onboarding-field" htmlFor={id}><span>{label}{required && <span className="required-star" aria-hidden="true"> *</span>}</span><select id={id} value={value} onChange={(event) => onChange(event.target.value)} required={required}>
    <option value="">{emptyLabel}</option>{options.map(([key, name]) => <option key={key} value={key}>{name}</option>)}
  </select>{error && <span role="alert" className="field-error">{error}</span>}</label>;
}

function errorText(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 401) return 'Your secure session expired. Sign in again.';
    if (error.status === 403) return 'This action is not permitted for the current account or workspace.';
    if ([502, 504].includes(error.status)) return 'Server is restarting or temporarily unreachable. Please wait a few seconds and retry.';
    return error.message;
  }
  return 'The request could not be completed. Check your connection and retry.';
}

function formatVideoClock(totalSeconds: number): string {
  const safe = Math.max(0, Math.floor(Number.isFinite(totalSeconds) ? totalSeconds : 0));
  const seconds = String(safe % 60).padStart(2, '0');
  const minutes = Math.floor(safe / 60) % 60;
  const hours = Math.floor(safe / 3600);
  return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}` : `${minutes}:${seconds}`;
}

function CandidateOnboarding({ employeeId }: { employeeId: number }) {
  const query = useQuery({ queryKey: ['candidate-onboarding', employeeId], queryFn: () => loadCandidate(employeeId), staleTime: 0 });
  if (query.isPending) return <Panel title="Candidate onboarding"><p role="status" className="dashboard-empty">Loading your securely saved onboarding…</p></Panel>;
  if (query.isError || !query.data) return <Panel title="Candidate onboarding"><p role="alert" className="form-error">{errorText(query.error)}</p><button className="primary-button" onClick={() => void query.refetch()}>Retry</button></Panel>;
  return <CandidateForm employeeId={employeeId} snapshot={query.data} />;
}

function CandidateForm({ employeeId, snapshot }: { employeeId: number; snapshot: Awaited<ReturnType<typeof loadCandidate>> }) {
  const client = useQueryClient();
  const policiesComplete = onboardingPoliciesComplete(snapshot.policies);
  const videoComplete = onboardingVideoComplete(snapshot.orientation);
  const passwordAlreadyCompleted = snapshot.status.stage !== 'password_setup';
  const [passwordConfirmed, setPasswordConfirmed] = useState(passwordAlreadyCompleted);
  const [section, setSection] = useState(() => {
    if (['hr_review', 'approved', 'rejected'].includes(snapshot.status.stage)) return 8;
    if (!passwordAlreadyCompleted) return 0;
    if (!policiesComplete) return 1;
    if (!videoComplete) return 2;
    if (!onboardingPersonalComplete(snapshot.personal)) return 3;
    if (!onboardingAddressAndContactsComplete(snapshot.addresses, snapshot.emergencyContacts)) return 4;
    if (!onboardingEducationComplete(snapshot.education, snapshot.documents.data)) return 5;
    if (!onboardingEmploymentComplete(snapshot.classification, snapshot.employment, snapshot.documents.data)) return 6;
    return 8;
  });
  const [busy, setBusy] = useState(false); const [error, setError] = useState(''); const [notice, setNotice] = useState('');
  const [pwForm, setPwForm] = useState({ current_password: '', password: '', password_confirmation: '' });
  const [personalDraft, setPersonalDraft] = useState<RecordValue | null>(null);
  const personal = personalDraft ?? Object.fromEntries(['full_name', 'father_name', 'mother_name', 'date_of_birth', 'gender', 'personal_email', 'mobile_number', 'alternate_number'].map((key) => [key, String(snapshot.personal[key] ?? '')]));
  const setPersonal = (value: RecordValue) => setPersonalDraft(value);
  const [addressesDraft, setAddressesDraft] = useState<ReturnType<typeof initialAddresses> | null>(null);
  const addresses = addressesDraft ?? initialAddresses(snapshot);
  const setAddresses = (value: ReturnType<typeof initialAddresses>) => setAddressesDraft(value);
  const [addressProofDocTypes, setAddressProofDocTypes] = useState<{ current_address: string; permanent_address: string }>({
    current_address: 'masked_aadhaar',
    permanent_address: 'masked_aadhaar',
  });
  const [classificationDraft, setClassificationDraft] = useState<RecordValue | null>(null);
  const classification = classificationDraft ?? Object.fromEntries(['employment_category', 'declared_experience_years', 'declared_experience_months', 'previous_employer_count'].map((key) => [key, String(snapshot.classification[key] ?? '')]));
  const setClassification = (value: RecordValue) => setClassificationDraft(value);
  /* no client-side persistence; server refresh remains the recovery source */
  const [educationStep, setEducationStep] = useState<'select' | 'details'>(() => (
    snapshot.education.data.length > 0 ? 'details' : 'select'
  ));
  const [selectedEduKeys, setSelectedEduKeys] = useState<string[]>(() => {
    const keys = snapshot.education.data.map((record) => matchEducationOptionKey(String(record.qualification ?? '')));
    return Array.from(new Set(keys));
  });
  const [extraEduSlotIds, setExtraEduSlotIds] = useState<string[]>([]);
  const [educationDrafts, setEducationDrafts] = useState<Record<string, EducationDraft>>({});
  const [savingSlotKey, setSavingSlotKey] = useState<string | null>(null);
  const [employerDrafts, setEmployerDrafts] = useState<Record<string, EmployerDraft>>({});
  const [employerSalaryMonth, setEmployerSalaryMonth] = useState<Record<number, string>>({});
  const [employerOtherDocType, setEmployerOtherDocType] = useState<Record<number, string>>({});
  const [documentType, setDocumentType] = useState('identity');
  const [secondaryIdDocType, setSecondaryIdDocType] = useState('driving_licence');
  const [employmentHistoryId, setEmploymentHistoryId] = useState(''); const [evidencePeriod, setEvidencePeriod] = useState(''); const [docUploadError, setDocUploadError] = useState('');
  const [contact, setContact] = useState<RecordValue>({ contact_name: '', relationship: '', phone_number: '', alternate_phone_number: '', is_primary: 'true' });
  const [showContactForm, setShowContactForm] = useState(false);
  const [alternateDrafts, setAlternateDrafts] = useState<Record<string, string>>({});
  const [policyAckState, setPolicyAckState] = useState<{ key: string; checked: boolean }>({ key: '', checked: false });
  const [policyDocsState, setPolicyDocsState] = useState<{ key: string; blobs: Record<number, Blob>; errors: Record<number, string> }>({ key: '', blobs: {}, errors: {} });
  const [policyLoadAttempt, setPolicyLoadAttempt] = useState(0);
  const readingPolicyIds = useRef(new Set<number>());
  const [videoUrl, setVideoUrl] = useState<string | null>(null);
  const [videoError, setVideoError] = useState('');
  const [videoFinalizing, setVideoFinalizing] = useState(false);
  const [greetingDone, setGreetingDone] = useState(false);
  const [videoPlaying, setVideoPlaying] = useState(false);
  const [watchedSeconds, setWatchedSeconds] = useState(snapshot.orientation.verified_position_seconds ?? 0);
  const videoCurrentTime = useRef(snapshot.orientation.position_seconds ?? 0);
  const lastYtTimeUpdateMs = useRef(0);
  const youtubeRef = useRef<HTMLIFrameElement>(null);
  const ytPlayerRef = useRef<YoutubePlayerInstance | null>(null);
  const ytBoundIframeRef = useRef<HTMLIFrameElement | null>(null);
  const [ytStart] = useState(() => ({
    version: snapshot.orientation.content_version,
    seconds: Math.floor(snapshot.orientation.verified_position_seconds ?? 0),
  }));
  const youtubeEmbedSrc = useMemo(() => {
    if (!snapshot.orientation.content_url || snapshot.orientation.player_provider !== 'youtube') return '';
    const duration = snapshot.orientation.duration_seconds ?? 0;
    const initialSeconds = ytStart.version === snapshot.orientation.content_version
      ? ytStart.seconds
      : Math.floor(snapshot.orientation.verified_position_seconds ?? 0);
    const resumeAt = duration > 0 && initialSeconds < duration ? initialSeconds : 0;
    return youtubePlayerUrl(snapshot.orientation.content_url, window.location.origin, resumeAt);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [snapshot.orientation.content_url, snapshot.orientation.content_version, snapshot.orientation.player_provider, snapshot.orientation.duration_seconds]);
  const [ytPlaying, setYtPlaying] = useState(false);
  const deliverProgressRef = useRef<(position: number, force?: boolean) => Promise<void>>(async () => {});
  const progressRef = useRef<{
    contentVersion: string | null; sessionId: string | null; sequence: number;
    lastSent: number; lastSentMs: number; sending: boolean; pendingForcePos: number | null;
  }>({
    contentVersion: snapshot.orientation.content_version,
    sessionId: snapshot.orientation.playback_session_id ?? null,
    sequence: snapshot.orientation.next_event_sequence ?? 1,
    lastSent: snapshot.orientation.position_seconds ?? 0,
    lastSentMs: 0,
    sending: false,
    pendingForcePos: null,
  });

  useEffect(() => {
    const serverSeq = snapshot.orientation.next_event_sequence ?? 1;
    const serverVerified = snapshot.orientation.verified_position_seconds ?? 0;
    const current = progressRef.current;
    if (current.contentVersion !== snapshot.orientation.content_version) {
      progressRef.current = {
        contentVersion: snapshot.orientation.content_version,
        sessionId: snapshot.orientation.playback_session_id ?? null,
        sequence: serverSeq,
        lastSent: snapshot.orientation.position_seconds ?? 0,
        lastSentMs: Date.now(),
        sending: false,
        pendingForcePos: null,
      };
      videoCurrentTime.current = snapshot.orientation.position_seconds ?? 0;
      setWatchedSeconds(serverVerified);
      setYtPlaying(false);
      setVideoPlaying(false);
      setVideoFinalizing(false);
      setGreetingDone(false);
      return;
    }
    setWatchedSeconds((prev) => Math.max(prev, serverVerified));
    if (!current.sending && serverSeq > current.sequence) {
      current.sessionId = snapshot.orientation.playback_session_id ?? null;
      current.sequence = serverSeq;
      current.lastSent = snapshot.orientation.position_seconds ?? 0;
      current.lastSentMs = Date.now();
    }
  }, [snapshot.orientation]);

  const policyKey = snapshot.policies.map((p) => `${p.id}:${p.sha256}`).join('|');
  const policyAckChecked = policyAckState.key === policyKey && policyAckState.checked;
  const policiesLoading = section === 1 && snapshot.policies.length > 0 && policyDocsState.key !== policyKey;
  const allPoliciesRead = snapshot.policies.length > 0 && snapshot.policies.every((policy) => policy.read_completed || policy.accepted);
  useEffect(() => { readingPolicyIds.current.clear(); }, [policyKey]);
  useEffect(() => {
    if (section !== 1 || snapshot.policies.length === 0) return;
    let cancelled = false;
    const loaded: Record<number, Blob> = {};
    const errors: Record<number, string> = {};
    void Promise.all(snapshot.policies.map(async (policy) => {
      const path = policyContentPath(policy.content_url);
      if (!path) { errors[policy.id] = 'The policy link is invalid. Ask HR to republish this policy.'; return; }
      try {
        const blob = await apiBlob(path);
        const expectedType = policy.media_type === 'mp4' ? 'video/mp4' : 'application/pdf';
        if (blob.type && !blob.type.toLowerCase().startsWith(expectedType)) {
          errors[policy.id] = policy.media_type === 'mp4'
            ? 'The server did not return a video. Ask HR to reupload this policy.'
            : 'The server did not return a PDF. Ask HR to reupload this policy.';
          return;
        }
        if (!cancelled) loaded[policy.id] = blob;
      } catch (failure) {
        errors[policy.id] = errorText(failure);
      }
    })).then(() => {
      if (!cancelled) setPolicyDocsState({ key: policyKey, blobs: loaded, errors });
    });
    return () => { cancelled = true; };
  }, [section, policyKey, policyLoadAttempt]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (section !== 2 || !snapshot.orientation.configured || snapshot.orientation.completed_at_utc || snapshot.orientation.player_provider !== 'private_file' || videoUrl) return;
    let active = true;
    void apiBlob('/api/v1/onboarding/orientation/content').then((blob) => {
      if (active) setVideoUrl(URL.createObjectURL(blob));
    }).catch((failure) => {
      if (active) setVideoError(errorText(failure));
    });
    return () => { active = false; };
  }, [section, snapshot.orientation.configured, snapshot.orientation.completed_at_utc, snapshot.orientation.player_provider, videoUrl]);

  async function perform(label: string, action: () => Promise<unknown>, refresh = true, onSaved?: () => void) {
    setBusy(true); setError(''); setNotice('');
    try {
      await action();
      onSaved?.();
      if (refresh) await client.invalidateQueries({ queryKey: ['candidate-onboarding', employeeId] });
      setNotice(label);
    } catch (failure) { setError(errorText(failure)); }
    finally { setBusy(false); }
  }

  async function syncLatestEmployerConfirmation(expectedCount?: number) {
    const targetCount = expectedCount ?? Number(snapshot.classification.previous_employer_count ?? 0);
    if (!Number.isInteger(targetCount) || targetCount < 1) return;
    const employmentPayload = await api<{
      data?: {
        records?: Array<Record<string, unknown>>;
        experience?: {
          is_complete?: boolean;
          snapshot_hash?: string;
          latest_employer_candidates?: number[];
          confirmation?: { status?: string };
        };
      };
    }>('/api/v1/onboarding/employment-history');
    const savedRows = Array.isArray(employmentPayload.data?.records) ? employmentPayload.data.records : [];
    const exp = employmentPayload.data?.experience;
    const candidatesList = Array.isArray(exp?.latest_employer_candidates) ? exp.latest_employer_candidates : [];
    if (
      savedRows.length === targetCount
      && exp?.is_complete
      && exp.snapshot_hash
      && candidatesList.length > 0
      && exp.confirmation?.status !== 'current'
    ) {
      await saveJson('/api/v1/onboarding/employment-history/latest-employer', 'PUT', {
        record_id: Number(candidatesList[candidatesList.length - 1]),
        snapshot_hash: exp.snapshot_hash,
      });
    }
  }

  function field(setter: (value: RecordValue) => void, state: RecordValue, key: string) {
    return (value: string) => setter({ ...state, [key]: value });
  }

  async function markPolicyRead(policyId: number, mediaType: 'pdf' | 'mp4' = 'pdf'): Promise<boolean> {
    if (readingPolicyIds.current.has(policyId)) return false;
    readingPolicyIds.current.add(policyId);
    try {
      // Backend expects the acknowledgement matching the media type:
      // scroll for PDFs, video completion for MP4 policies.
      await saveJson(`/api/v1/onboarding/policies/${policyId}/read`, 'POST',
        mediaType === 'mp4' ? { video_completed: true } : { scroll_acknowledged: true });
      await client.refetchQueries({ queryKey: ['candidate-onboarding', employeeId] });
      return true;
    } catch (failure) {
      readingPolicyIds.current.delete(policyId);
      setError(errorText(failure));
      return false;
    }
  }

  async function acceptAllPoliciesAndContinue() {
    if (!allPoliciesRead || !policyAckChecked || policiesLoading || Object.keys(policyDocsState.errors).length > 0) return;
    await perform('All company policies accepted. Proceeding to your required HR orientation video.', async () => {
      for (const policy of snapshot.policies) {
        if (!policy.accepted) {
          await saveJson(`/api/v1/onboarding/policies/${policy.id}/accept`, 'POST', { scroll_acknowledged: true });
        }
      }
    }, true, () => setSection(2));
  }

  async function deliverVideoProgress(position: number, force = false) {
    const state = progressRef.current;
    const duration = snapshot.orientation.duration_seconds ?? 0;
    const forceFinalPosition = force || (duration > 0 && position >= duration);
    let targetPos = forceFinalPosition && duration > 0 && position >= duration - 0.5 ? duration : Math.floor(position);
    if (forceFinalPosition && duration > 0 && targetPos === duration) setVideoFinalizing(true);
    if (!state) return;
    if (state.sending) {
      if (forceFinalPosition) state.pendingForcePos = targetPos;
      return;
    }
    if (forceFinalPosition && state.sequence > 1 && targetPos <= state.lastSent) return;
    const maxRate = snapshot.orientation.max_playback_rate || 1;
    const elapsedSec = state.lastSentMs > 0 ? (Date.now() - state.lastSentMs) / 1000 : 0;
    if (!forceFinalPosition) {
      // Server validates elapsed integer seconds via Carbon diffInSeconds; leave a 0.35s cushion so boundary heartbeats do not trip 422.
      const serverAllowedPos = state.lastSent + Math.floor(Math.max(0, elapsedSec - 0.35) * maxRate);
      targetPos = Math.min(targetPos, serverAllowedPos);
      if (targetPos - state.lastSent < 2) return;
    }
    const clampedStart = state.sequence === 1 && state.sessionId === null ? 0 : targetPos;
    const neededSec = Math.max(0, (clampedStart - state.lastSent) / maxRate);
    if (forceFinalPosition && neededSec > elapsedSec - 0.35) {
      state.sending = true;
      const waitMs = Math.ceil((neededSec - elapsedSec + 0.4) * 1000);
      await new Promise((resolve) => window.setTimeout(resolve, waitMs));
    }
    if (!state.sending) state.sending = true;
    const eventId = crypto.randomUUID();
    try {
      const result = await saveJson<{ data: { session_id: string; next_event_sequence: number; position_seconds: number; verified_position_seconds?: number; completed?: boolean; completed_at_utc?: string | null } }>(
        '/api/v1/onboarding/orientation/progress', 'POST', {
          position_seconds: clampedStart, session_id: state.sessionId, event_id: eventId, sequence: state.sequence,
        },
      );
      const saved = result.data;
      state.sessionId = saved.session_id;
      state.sequence = saved.next_event_sequence;
      state.lastSent = saved.position_seconds;
      state.lastSentMs = Date.now();
      const verifiedPos = saved.verified_position_seconds ?? saved.position_seconds;
      setWatchedSeconds((prev) => Math.max(prev, verifiedPos));
      setVideoError('');
      client.setQueryData<Awaited<ReturnType<typeof loadCandidate>>>(['candidate-onboarding', employeeId], (current) => current
        ? {
            ...current,
            orientation: {
              ...current.orientation,
              playback_session_id: saved.session_id,
              next_event_sequence: saved.next_event_sequence,
              position_seconds: saved.position_seconds,
              verified_position_seconds: Math.max(current.orientation.verified_position_seconds ?? 0, verifiedPos),
              completed_at_utc: saved.completed_at_utc ?? current.orientation.completed_at_utc,
            },
          }
        : current);
      if (saved.completed && saved.completed_at_utc) {
        setVideoFinalizing(false);
        await client.invalidateQueries({ queryKey: ['candidate-onboarding', employeeId] });
        setNotice('Orientation video completed. You can now proceed to your profile and dashboard onboarding steps.');
      }
    } catch (failure) {
      setVideoFinalizing(false);
      setVideoError(errorText(failure));
      void client.refetchQueries({ queryKey: ['candidate-onboarding', employeeId] });
    }
    finally {
      state.sending = false;
      const queued = state.pendingForcePos;
      if (queued !== null) {
        state.pendingForcePos = null;
        void deliverVideoProgress(queued, true);
      }
    }
  }
  useEffect(() => {
    deliverProgressRef.current = deliverVideoProgress;
  });

  useEffect(() => {
    if (section !== 2 || snapshot.orientation.player_provider !== 'youtube' || snapshot.orientation.completed_at_utc) {
      return;
    }
    let disposed = false;
    let receivedEvent = false;
    const duration = snapshot.orientation.duration_seconds ?? 0;
    const maxRate = snapshot.orientation.max_playback_rate || 1;
    const sendCommand = (func: string, args: unknown[]) => {
      try {
        youtubeRef.current?.contentWindow?.postMessage(JSON.stringify({ event: 'command', func, args, id: 1, channel: 'widget' }), '*');
      } catch {
        // Ignore cross-origin timing errors while frame mounts.
      }
    };
    const pauseForFocusLoss = () => {
      if (document.visibilityState === 'visible' && document.hasFocus()) return;
      sendCommand('pauseVideo', []);
      ytPlayerRef.current?.pauseVideo?.();
      setYtPlaying(false);
    };
    const onVisibilityChange = () => {
      if (document.visibilityState === 'hidden') pauseForFocusLoss();
    };
    const subscribeYoutube = () => {
      try {
        youtubeRef.current?.contentWindow?.postMessage(JSON.stringify({ event: 'listening', id: 1, channel: 'widget' }), '*');
        sendCommand('addEventListener', ['onStateChange']);
        sendCommand('addEventListener', ['onPlaybackRateChange']);
      } catch {
        // Ignore cross-origin frame timing errors before load.
      }
    };
    const applyPlaybackUpdate = (playerState?: number, currentTime?: number, playbackRate?: number) => {
      if (disposed) return;
      if (document.visibilityState !== 'visible' || !document.hasFocus()) {
        pauseForFocusLoss();
        return;
      }
      receivedEvent = true;
      if (typeof playbackRate === 'number' && playbackRate > maxRate) {
        sendCommand('setPlaybackRate', [maxRate]);
        ytPlayerRef.current?.setPlaybackRate?.(maxRate);
      }
      if (playerState === 1) {
        setYtPlaying(true);
        if (progressRef.current.sequence === 1) void deliverProgressRef.current(0, true);
      } else if (playerState === 2 || playerState === 0 || playerState === 3) {
        setYtPlaying(false);
        if (playerState === 0 && duration > 0) {
          setVideoFinalizing(true);
          videoCurrentTime.current = duration;
          setWatchedSeconds((prev) => Math.max(prev, duration));
          void deliverProgressRef.current(duration, true);
        }
      }
      if (typeof currentTime === 'number' && Number.isFinite(currentTime) && currentTime >= 0) {
        const clamped = duration > 0 ? Math.min(duration, Math.max(0, currentTime)) : Math.max(0, currentTime);
        lastYtTimeUpdateMs.current = Date.now();
        videoCurrentTime.current = Math.max(videoCurrentTime.current, clamped);
        setWatchedSeconds((prev) => Math.max(prev, Math.floor(videoCurrentTime.current)));
        if (progressRef.current.sequence === 1 && currentTime > 0) {
          void deliverProgressRef.current(0, true);
        } else if (duration > 0 && clamped >= duration - 1) {
          void deliverProgressRef.current(duration, true);
        } else {
          void deliverProgressRef.current(clamped);
        }
      }
    };
    const handshakeTimer = window.setInterval(() => {
      if (!receivedEvent) subscribeYoutube();
    }, 800);
    const onMessage = (event: MessageEvent) => {
      if (!/^https:\/\/(www\.)?youtube(-nocookie)?\.com$/i.test(event.origin) || typeof event.data !== 'string') return;
      const payload = parseYoutubePlaybackMessage(event.data);
      if (!payload) return;
      applyPlaybackUpdate(payload.playerState, payload.currentTime, payload.playbackRate);
    };
    window.addEventListener('message', onMessage);
    window.addEventListener('blur', pauseForFocusLoss);
    document.addEventListener('visibilitychange', onVisibilityChange);
    subscribeYoutube();
    void ensureYoutubeIframeApi().then((YT) => {
      if (disposed || !YT?.Player || !youtubeRef.current || ytBoundIframeRef.current === youtubeRef.current) return;
      try {
        ytBoundIframeRef.current = youtubeRef.current;
        ytPlayerRef.current = new YT.Player(youtubeRef.current, {
          events: {
            onReady: (event) => {
              receivedEvent = true;
              const rate = event.target.getPlaybackRate?.();
              if (typeof rate === 'number' && rate > maxRate) event.target.setPlaybackRate?.(maxRate);
            },
            onStateChange: (event) => {
              const cur = event.target.getCurrentTime?.();
              const rate = event.target.getPlaybackRate?.();
              applyPlaybackUpdate(event.data, typeof cur === 'number' ? cur : undefined, typeof rate === 'number' ? rate : undefined);
            },
          },
        });
      } catch {
        ytBoundIframeRef.current = null;
      }
    });
    return () => {
      disposed = true;
      sendCommand('pauseVideo', []);
      ytPlayerRef.current = null;
      ytBoundIframeRef.current = null;
      setYtPlaying(false);
      window.clearInterval(handshakeTimer);
      window.removeEventListener('message', onMessage);
      window.removeEventListener('blur', pauseForFocusLoss);
      document.removeEventListener('visibilitychange', onVisibilityChange);
    };
  }, [section, snapshot.orientation.player_provider, snapshot.orientation.completed_at_utc, snapshot.orientation.duration_seconds, snapshot.orientation.max_playback_rate, youtubeEmbedSrc]);

  useEffect(() => {
    if (!ytPlaying || section !== 2 || snapshot.orientation.player_provider !== 'youtube' || snapshot.orientation.completed_at_utc) return;
    const duration = snapshot.orientation.duration_seconds ?? 0;
    const maxRate = snapshot.orientation.max_playback_rate || 1;
    const timer = window.setInterval(() => {
      const playerTime = ytPlayerRef.current?.getCurrentTime?.();
      const playerState = ytPlayerRef.current?.getPlayerState?.();
      if (typeof playerState === 'number' && (playerState === 2 || playerState === 0 || playerState === 3)) {
        setYtPlaying(false);
        if (playerState === 0 && duration > 0) {
          setVideoFinalizing(true);
          videoCurrentTime.current = duration;
          setWatchedSeconds((prev) => Math.max(prev, duration));
          void deliverProgressRef.current(duration, true);
        }
        return;
      }
      let next = videoCurrentTime.current;
      if (typeof playerTime === 'number' && Number.isFinite(playerTime) && playerTime > 0) {
        lastYtTimeUpdateMs.current = Date.now();
        next = Math.max(next, duration > 0 ? Math.min(duration, playerTime) : playerTime);
      } else if (Date.now() - lastYtTimeUpdateMs.current >= 900) {
        const rate = Math.min(maxRate, ytPlayerRef.current?.getPlaybackRate?.() ?? 1);
        next = duration > 0 ? Math.min(duration, next + Math.max(1, rate)) : next + Math.max(1, rate);
      }
      videoCurrentTime.current = next;
      setWatchedSeconds((prev) => Math.max(prev, Math.floor(next)));
      void deliverProgressRef.current(next, duration > 0 && next >= duration);
    }, 1000);
    return () => window.clearInterval(timer);
  }, [ytPlaying, section, snapshot.orientation.player_provider, snapshot.orientation.completed_at_utc, snapshot.orientation.duration_seconds, snapshot.orientation.max_playback_rate]);

  async function loadOrientationVideo(orientation: Orientation) {
    setVideoError('');
    if (!orientation.configured || orientation.player_provider !== 'private_file') {
      setVideoError(orientation.configured ? 'This approved orientation uses an external YouTube player.' : 'Orientation media has not been configured by HR. You cannot mark this step complete.');
      return;
    }
    await perform('Secure orientation video loaded.', async () => {
      const blob = await apiBlob('/api/v1/onboarding/orientation/content');
      setVideoUrl(URL.createObjectURL(blob));
    }, false);
  }

  useEffect(() => () => { if (videoUrl) URL.revokeObjectURL(videoUrl); }, [videoUrl]);

  const submitted = ['hr_review', 'approved'].includes(snapshot.status.stage);
  const updateField = (key: string, value: string) => setPersonal({ ...personal, [key]: value });
  const documentOptions = snapshot.documents.data;
  const upload = async (type: string, file: File | undefined, options: { employment_history_id?: number; employment_evidence_period?: string } = {}, onUploaded?: (doc: DocumentItem) => void) => {
    if (!file) return;
    if (file.size > 5 * 1024 * 1024) {
      setError(`This file is too large (${(file.size / 1024 / 1024).toFixed(1)} MB). Please upload a file up to 5 MB.`);
      return;
    }
    // Simple rule: supported format within size uploads automatically;
    // the server decides the real format and its exact alert shows above.
    await perform(`${type.replaceAll('_', ' ')} upload saved.`, async () => {
      const uploaded = await uploadDocument(employeeId, type, file, options);
      onUploaded?.(uploaded);
    });
  };
  const sectionBody = (() => {
    if (section === 0) return <Panel title="Step 1 · Reset or Confirm Password">
      {passwordAlreadyCompleted
        ? <p className="success-notice">Your account password is already verified. Continue to Step 2 (Policies) or update your password below if needed.</p>
        : <p className="status">Update your account password first before reviewing company policies and HR orientation.</p>}
      <form className="onboarding-form" onSubmit={(event: FormEvent) => {
        event.preventDefault();
        void perform('Password updated. Opening company policy documents.', async () => {
          await saveJson('/api/v1/onboarding/password', 'POST', pwForm);
          setPwForm({ current_password: '', password: '', password_confirmation: '' });
          setPasswordConfirmed(true);
        }, true, () => setSection(1));
      }}>
        <Field label="Current password" type="password" value={pwForm.current_password} onChange={(v) => setPwForm({ ...pwForm, current_password: v })} required />
        <Field label="New password (min 12 chars, upper/lower/number/symbol)" type="password" value={pwForm.password} onChange={(v) => setPwForm({ ...pwForm, password: v })} required minLength={12} />
        <Field label="Confirm new password" type="password" value={pwForm.password_confirmation} onChange={(v) => setPwForm({ ...pwForm, password_confirmation: v })} required minLength={12} />
        <div className="onboarding-actions">
          <button className="primary-button" disabled={busy}>{busy ? 'Updating password…' : 'Reset password & continue'}</button>
          {passwordAlreadyCompleted && <button type="button" className="secondary-button" disabled={busy} onClick={() => { setError(''); setNotice('Your verified password is unchanged.'); setSection(1); }}>Continue with verified password</button>}
        </div>
      </form>
    </Panel>;

    if (section === 1) {
      const lastPolicy = snapshot.policies[snapshot.policies.length - 1];
      const lastPolicyLoaded = Boolean(lastPolicy && policyDocsState.key === policyKey && policyDocsState.blobs[lastPolicy.id]);
      const acceptFooter = snapshot.policies.length > 0 ? <>
        <label className="onboarding-checkbox"><input type="checkbox" checked={policyAckChecked || policiesComplete} disabled={policiesComplete || !allPoliciesRead} onChange={(e) => setPolicyAckState({ key: policyKey, checked: e.target.checked })} /> I have read and accept all company policy documents listed above.</label>
        <div className="onboarding-actions">
          {!policiesComplete
            ? <button type="button" className="primary-button" disabled={busy || !policyAckChecked || !allPoliciesRead || policiesLoading || Object.keys(policyDocsState.errors).length > 0} onClick={() => void acceptAllPoliciesAndContinue()}>{busy ? 'Saving acceptance…' : 'Accept Policies & Continue'}</button>
            : <button type="button" className="primary-button" onClick={() => setSection(2)}>Continue to HR Orientation Video</button>}
        </div>
      </> : null;

      return <Panel title="Step 2 · Company Policy Documents">
      <p className="status">Read each policy in this page. Scroll inside every PDF to its last page and watch every policy video to the end, then confirm acceptance to unlock the orientation video.</p>
      {snapshot.policies.length === 0 && <p className="form-error" role="status">No current published policies are uploaded yet. HR or Admin must publish at least one policy before you can continue.</p>}
      {policiesLoading && <p role="status" className="dashboard-empty">Loading company policy documents…</p>}
      <div className="combined-policy-document">
        {snapshot.policies.map((policy, idx) => <div className="onboarding-record" key={policy.id}>
          <strong>{idx + 1}. {policy.title || formatEnumText(policy.policy_type)} · Version {policy.version}</strong>
          <span>Required · <span className={`role-field role-status-badge ${policy.accepted ? 'status-approved' : 'status-pending'}`}>{policy.accepted ? 'Accepted' : 'Pending acceptance'}</span></span>
          {policyDocsState.key === policyKey && policyDocsState.blobs[policy.id]
            ? policy.media_type === 'mp4'
              ? <PolicyVideoReader key={`${policy.id}:${policy.sha256}`} blob={policyDocsState.blobs[policy.id]} title={policy.title || formatEnumText(policy.policy_type)}
                  readCompleted={policy.read_completed || policy.accepted} onWatchedToEnd={() => markPolicyRead(policy.id, 'mp4')}
                  footer={idx === snapshot.policies.length - 1 ? acceptFooter : undefined} />
              : <PolicyPdfReader key={`${policy.id}:${policy.sha256}`} blob={policyDocsState.blobs[policy.id]} title={policy.title || formatEnumText(policy.policy_type)}
                  readCompleted={policy.read_completed || policy.accepted} onReachedEnd={() => markPolicyRead(policy.id)}
                  footer={idx === snapshot.policies.length - 1 ? acceptFooter : undefined} />
            : policyDocsState.key === policyKey && policyDocsState.errors[policy.id]
              ? <div><p className="form-error" role="alert">{policyDocsState.errors[policy.id]}</p>
                  <button type="button" className="secondary-button" onClick={() => { setPolicyDocsState({ key: '', blobs: {}, errors: {} }); setPolicyLoadAttempt((n) => n + 1); }}>Retry loading policy</button></div>
              : <p className="status" role="status">Loading policy…</p>}
        </div>)}
      </div>
      {snapshot.policies.length > 0 && !lastPolicyLoaded && <div className="onboarding-divider">{acceptFooter}</div>}
    </Panel>;
    }

    if (section === 2) {
      const duration = snapshot.orientation.duration_seconds ?? 0;
      const displayedWatched = duration > 0 ? Math.min(duration, Math.max(watchedSeconds, snapshot.orientation.verified_position_seconds ?? 0)) : Math.max(watchedSeconds, snapshot.orientation.verified_position_seconds ?? 0);
      const watchedPercent = duration > 0 ? Math.min(100, Math.round((displayedWatched / duration) * 100)) : 0;
      // Premium greeting page FIRST (name + designation auto-fetched from
      // the signed-in candidate's profile by the server), then the
      // candidate presses Start Video and the common orientation video
      // begins. The video player (private file or YouTube) does not mount
      // until that click, so nothing can play or be skipped past early;
      // the private-file blob is only prefetched in the background.
      const greeting = snapshot.orientation.greeting ?? null;
      const candidateName = greeting?.candidate_name?.trim()
        || String(snapshot.personal.full_name ?? '').trim()
        || 'Candidate';
      const showGreeting = Boolean(snapshot.orientation.configured && !snapshot.orientation.completed_at_utc && !greetingDone);
      return <Panel title="Step 3 · HR Policy Video">
      {!showGreeting && <p className="status">Watch the full HR policy walkthrough video from start to finish. Completed playback unlocks the next step.</p>}
      {!snapshot.orientation.configured ? <p className="form-error" role="status">Orientation video is not configured yet. HR or Admin must upload a video on Policies before you can proceed.</p> : <>
        {!showGreeting && <div className={`onboarding-stage onboarding-watch-progress${snapshot.orientation.completed_at_utc ? ' completed' : ''}`}>
          <div className="onboarding-watch-head">
            <div>
              <span className="onboarding-watch-kicker">Verified watch progress</span>
              <strong className="onboarding-watch-clock">
                {duration ? <>{formatVideoClock(displayedWatched)} <span className="onboarding-watch-total">/ {formatVideoClock(duration)}</span></> : 'Unavailable'}
              </strong>
            </div>
            {duration > 0 && (
              <span className={`onboarding-watch-badge${snapshot.orientation.completed_at_utc ? ' completed' : ytPlaying || videoPlaying ? ' live' : ''}`}>
                {snapshot.orientation.completed_at_utc ? 'Completed · 100%' : `${watchedPercent}% watched`}
              </span>
            )}
          </div>
          {duration > 0 && (
            <div
              className="onboarding-watch-track"
              role="progressbar"
              aria-label="Verified watch progress"
              aria-valuemin={0}
              aria-valuemax={duration}
              aria-valuenow={displayedWatched}
            >
              <div className="onboarding-watch-fill" style={{ width: `${watchedPercent}%` }} />
            </div>
          )}
        </div>}
        {showGreeting && <OrientationGreeting
          candidateName={greeting?.first_name?.trim() || candidateName}
          designation={greeting?.designation ?? null}
          audioUrl={greeting?.audio_url ?? null}
          audioMissing={greeting?.audio_missing ?? false}
          videoDurationSeconds={snapshot.orientation.duration_seconds ?? null}
          onDone={() => setGreetingDone(true)}
        />}
        {snapshot.orientation.completed_at_utc ? <>
          <p className="success-notice">Orientation video completed at {formatTimestamp(snapshot.orientation.completed_at_utc)}. All onboarding details are now unlocked.</p>
          <OrientationAcknowledgement initialAcknowledgedAt={snapshot.orientation.acknowledged_at_utc ?? null} />
          <button type="button" className="primary-button" onClick={() => setSection(3)}>Continue to Profile &amp; Onboarding Details</button>
        </> : snapshot.orientation.player_provider === 'youtube' && youtubeEmbedSrc ? <>
          {!showGreeting && <>
          <p className="status">Playback pauses if you switch tabs or apps. YouTube controls its logo and links; HR must use a private video upload to keep playback entirely in this app.</p>
          <div>
          <iframe id="onboarding-youtube-player" ref={youtubeRef} title="HR Orientation Video" src={youtubeEmbedSrc} allow="autoplay; encrypted-media" style={{ display: 'block', width: '100%', height: 420, border: 0, borderRadius: 12, background: '#000' }}
            onLoad={() => {
              try {
                youtubeRef.current?.contentWindow?.postMessage(JSON.stringify({ event: 'listening', id: 1, channel: 'widget' }), '*');
                youtubeRef.current?.contentWindow?.postMessage(JSON.stringify({ event: 'command', func: 'addEventListener', args: ['onStateChange'], id: 1, channel: 'widget' }), '*');
              } catch {
                // Ignore cross-origin frame timing errors.
              }
            }} />
          </div>
          </>}
        </> : <>
          {showGreeting
            ? null
            : !videoUrl ? <button type="button" className="primary-button" disabled={busy} onClick={() => void loadOrientationVideo(snapshot.orientation)}>Load orientation video</button> : <OrientationVideoPlayer
            videoUrl={videoUrl}
            durationSeconds={snapshot.orientation.duration_seconds ?? 0}
            maxPlaybackRate={snapshot.orientation.max_playback_rate || 1.5}
            initialVerifiedPosition={snapshot.orientation.verified_position_seconds || 0}
            onProgressSync={(verifiedUpTo: number) => setWatchedSeconds((prev) => Math.max(prev, verifiedUpTo))}
            onCompleted={() => { void client.refetchQueries({ queryKey: ['candidate-onboarding', employeeId] }); }}
          />}
        </>}
        {videoError && !snapshot.orientation.completed_at_utc && <p role="alert" className="form-error">{videoError}</p>}
        {videoFinalizing && !snapshot.orientation.completed_at_utc && <p role="status" className="status">Video finished. Confirming the complete watch time with the server…</p>}
      </>}
    </Panel>;
    }

    if (section === 3) {
      const dobMax = (() => {
        const d = new Date();
        d.setFullYear(d.getFullYear() - 18);
        return d.toISOString().slice(0, 10);
      })();
      return <Panel title="Personal information and profile photo"><p className="onboarding-required-hint">Fields marked with <span className="required-star">*</span> are required.</p><form className="onboarding-form" onSubmit={(event: FormEvent) => { event.preventDefault(); void perform('Personal details saved.', () => saveJson('/api/v1/onboarding/personal-information', 'PATCH', personal), true, () => setPersonalDraft(null)); }}>
      <Field label="Full name" value={personal.full_name ?? ''} onChange={updateField.bind(null, 'full_name')} required maxLength={160} />
      <Field label="Father / guardian name" value={personal.father_name ?? ''} onChange={updateField.bind(null, 'father_name')} required />
      <Field label="Mother / guardian name" value={personal.mother_name ?? ''} onChange={updateField.bind(null, 'mother_name')} required />
      <Field label="Date of birth" type="date" min="1940-01-01" max={dobMax} value={personal.date_of_birth ?? ''} onChange={updateField.bind(null, 'date_of_birth')} required />
      <SelectField label="Gender" value={personal.gender ?? ''} onChange={updateField.bind(null, 'gender')} required options={[
        ['male', 'Male'], ['female', 'Female'], ['other', 'Other'], ['prefer_not_to_say', 'Prefer not to say'],
      ]} />
      <Field label="Personal email" type="email" value={personal.personal_email ?? ''} onChange={updateField.bind(null, 'personal_email')} required />
      <Field label="Mobile number" type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="10-digit mobile number" value={personal.mobile_number ?? ''} onChange={(value) => updateField('mobile_number', value.replace(/\D/g, '').slice(0, 10))} required />
      <Field label="Alternate number (optional)" type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="Optional — 10-digit alternate number" value={personal.alternate_number ?? ''} onChange={(value) => updateField('alternate_number', value.replace(/\D/g, '').slice(0, 10))} />
      <button className="primary-button" disabled={busy || submitted}>{busy ? 'Saving…' : 'Save personal details'}</button>
    </form><div className="onboarding-divider"><strong>Profile photograph <span className="required-star" aria-hidden="true">*</span></strong><p className="status">Required. Upload a JPG, PNG or WebP image up to 5 MB.</p>
      <input aria-label="Upload profile photograph" className="onboarding-file-input" type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" disabled={busy || submitted}
        onChange={(event) => { const file = event.target.files?.[0]; event.currentTarget.value = ''; void upload('passport_photo', file); }} />
      {personal.photo_document_id && <div className="document-row" style={{ marginTop: 10 }}>
        <span>Profile photograph uploaded</span>
        <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Profile photograph opened.', async () => {
          const blob = await openDocument(employeeId, Number(personal.photo_document_id));
          const url = URL.createObjectURL(blob);
          const link = document.createElement('a');
          link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click();
          window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
        }, false)}>View uploaded photo</button>
      </div>}
    </div></Panel>;
    }

    if (section === 4) {
      const addressProofOptions = documentOptions
        .filter((document) => document.document_type === 'address_proof' && ['pending', 'verified'].includes(document.verification_status))
        .map((document): [string, string] => [String(document.id), `Address proof #${document.id} (${document.verification_status === 'pending' ? 'Uploaded — HR verification pending, you can continue' : 'Verified by HR'})`]);
      const addressProofTypeOptions: Array<[string, string]> = [
        ['masked_aadhaar', 'Masked Aadhaar Card'],
        ['voter_id', 'Voter ID Card'],
        ['passport', 'Passport'],
        ['driving_licence', 'Driving Licence'],
        ['rent_agreement', 'Rent Agreement'],
        ['electricity_bill', 'Electricity Bill'],
        ['water_bill', 'Water Bill'],
        ['gas_bill', 'Gas Bill'],
        ['other_hr_approved', 'Other HR-approved document'],
      ];
      return <><Panel title="Current and permanent address"><p className="onboarding-required-hint">Fields marked with <span className="required-star">*</span> are required. Use the official country code (e.g. IN).</p>
      <form className="onboarding-address-form" onSubmit={(event) => { event.preventDefault(); void perform('Addresses saved.', () => saveJson('/api/v1/onboarding/addresses-and-contacts', 'PATCH', buildOnboardingAddressPayload(addresses)), true, () => setAddressesDraft(null)); }}>
        <label className="onboarding-checkbox"><input type="checkbox" checked={addresses.same_as_current_address} onChange={(event) => setAddresses({ ...addresses, same_as_current_address: event.target.checked })} /> Permanent address is the same as current address</label>
        {(['current_address', ...(addresses.same_as_current_address ? [] : ['permanent_address'])] as Array<'current_address' | 'permanent_address'>).map((kind) => <fieldset key={kind} className="onboarding-fieldset"><legend>{kind === 'current_address' ? 'Current address' : 'Permanent address'}</legend>
          {Object.entries({ line_1: 'Address line 1', line_2: 'Address line 2', locality: 'Locality', city: 'City', district: 'District', state: 'State', postal_code: 'Postal code', country_code: 'Country code' }).map(([key, label]) => <Field key={`${kind}-${key}`} idPrefix={kind} label={label} value={addresses[kind][key as keyof ReturnType<typeof emptyAddress>]} onChange={(value) => setAddresses({ ...addresses, [kind]: { ...addresses[kind], [key]: value } })} required />)}
          <SelectField idPrefix={kind} label={`${kind === 'current_address' ? 'Current' : 'Permanent'} address proof`} value={addressProofDocTypes[kind]} onChange={(value) => setAddressProofDocTypes((current) => ({ ...current, [kind]: value }))}
            emptyLabel="Select document type…"
            options={addressProofTypeOptions} />
          <label className="onboarding-field"><span>Upload address proof</span><input aria-label={`Upload ${kind} proof`} className="onboarding-file-input" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" disabled={busy || submitted}
            onChange={(event) => {
              const file = event.target.files?.[0];
              event.currentTarget.value = '';
              void upload('address_proof', file, {}, (doc) => {
                setAddresses({ ...addresses, [kind]: { ...addresses[kind], proof_document_id: String(doc.id) } });
              });
            }} /></label>
          {addressProofOptions.length > 0 && <SelectField idPrefix={`${kind}-uploaded`} label={`Linked uploaded ${kind === 'current_address' ? 'current' : 'permanent'} proof`} value={addresses[kind].proof_document_id} onChange={(value) => setAddresses({ ...addresses, [kind]: { ...addresses[kind], proof_document_id: value } })}
            emptyLabel="Select uploaded proof (required)" required
            options={addressProofOptions} />}
        </fieldset>)}
        <button className="primary-button" disabled={busy || submitted}>{busy ? 'Saving…' : 'Save addresses'}</button>
      </form>
    </Panel><Panel title="Emergency contacts">
      {(() => {
        const savedContacts = snapshot.emergencyContacts.data;
        const hasPrimary = hasPrimaryEmergencyContact(snapshot.emergencyContacts);
        const primaryComplete = hasCompletePrimaryEmergencyContact(snapshot.emergencyContacts);
        const formVisible = !hasPrimary || showContactForm;
        return <>
          <p className="status">Only one emergency contact is required. Your first saved contact becomes your primary contact automatically. Both phone numbers of the primary contact are required.</p>
          {savedContacts.length > 0 && !hasPrimary && <p className="form-error" role="alert">Your contact is saved, but none is marked Primary yet. Click "Make primary" on one saved contact below to continue — you do not need to add it again.</p>}
          {primaryComplete && <p className="success-notice" role="status">Emergency contact saved. You can continue to the next section.</p>}
          {hasPrimary && !primaryComplete && <p className="form-error" role="alert">Still needed: alternate phone number for your primary emergency contact. Add it below to continue.</p>}
          {savedContacts.map((item, index) => {
            const isPrimary = item.is_primary === true || item.is_primary === 1 || item.is_primary === 'true';
            return <div className="onboarding-record" key={String(item.id ?? index)}>
              <strong>{String(item.contact_name ?? 'Contact')}{isPrimary ? ' · Primary' : ''}</strong>
              <span>{String(item.relationship ?? '')} · {String(item.phone_number ?? '')}{item.alternate_phone_number ? ` · Alternate: ${String(item.alternate_phone_number)}` : ''}</span>
              {!submitted && item.id != null && !item.alternate_phone_number && <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); void perform('Emergency contact alternate phone saved.', () => saveJson(`/api/v1/employees/${employeeId}/emergency-contacts/${String(item.id)}`, 'PATCH', { alternate_phone_number: alternateDrafts[String(item.id)] ?? '' })); }}>
                <Field idPrefix={`contact-${String(item.id)}`} label="Alternate phone number" type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="10-digit alternate phone number" value={alternateDrafts[String(item.id)] ?? ''} onChange={(value) => setAlternateDrafts({ ...alternateDrafts, [String(item.id)]: value.replace(/\D/g, '').slice(0, 10) })} required />
                <button type="submit" className="secondary-button" disabled={busy}>Save alternate phone</button>
              </form>}
              {!submitted && item.id != null && <span className="onboarding-record-actions">
                {!isPrimary && <button type="button" className="secondary-button" disabled={busy} onClick={() => void perform('Primary emergency contact updated.', () => saveJson(`/api/v1/employees/${employeeId}/emergency-contacts/${String(item.id)}`, 'PATCH', { is_primary: true }))}>Make primary</button>}
                <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Emergency contact deleted.', () => saveJson(`/api/v1/employees/${employeeId}/emergency-contacts/${String(item.id)}`, 'DELETE'))}>Delete</button>
              </span>}
            </div>;
          })}
          {primaryComplete && !showContactForm && !submitted && <button type="button" className="secondary-button" onClick={() => { setContact({ contact_name: '', relationship: '', phone_number: '', alternate_phone_number: '', is_primary: 'false' }); setShowContactForm(true); }}>Add another contact (optional)</button>}
          {formVisible && !submitted && <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); void perform('Emergency contact saved.', () => saveJson(`/api/v1/employees/${employeeId}/emergency-contacts`, 'POST', {
            contact_name: contact.contact_name, relationship: contact.relationship, phone_number: contact.phone_number,
            alternate_phone_number: contact.alternate_phone_number || null, is_primary: !hasPrimary || contact.is_primary === 'true',
          })).then(() => { setContact({ contact_name: '', relationship: '', phone_number: '', alternate_phone_number: '', is_primary: 'false' }); setShowContactForm(false); }); }}>
            <Field label="Contact name" value={contact.contact_name} onChange={field(setContact, contact, 'contact_name')} required />
            <Field label="Relationship" value={contact.relationship} onChange={field(setContact, contact, 'relationship')} required />
            <Field label="Phone number" type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="10-digit phone number" value={contact.phone_number} onChange={(value) => setContact({ ...contact, phone_number: value.replace(/\D/g, '').slice(0, 10) })} required />
            <Field label={!hasPrimary || contact.is_primary === 'true' ? 'Alternate phone number' : 'Alternate phone (optional)'} type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="10-digit alternate phone number" value={contact.alternate_phone_number} onChange={(value) => setContact({ ...contact, alternate_phone_number: value.replace(/\D/g, '').slice(0, 10) })} required={!hasPrimary || contact.is_primary === 'true'} />
            {hasPrimary && <SelectField label="Primary contact" value={contact.is_primary} onChange={field(setContact, contact, 'is_primary')} required options={[["true", "Yes"], ["false", "No"]]} />}
            <button className="primary-button" disabled={busy}>Save emergency contact</button>
          </form>}
        </>;
      })()}
    </Panel></>;
    }

    if (section === 5) {
      const savedRecords = snapshot.education.data;
      const savedOptionKeys = new Set(
        savedRecords.map((record) => matchEducationOptionKey(String(record.qualification ?? ''))),
      );
      const effectiveSelectedKeys = Array.from(new Set([...savedOptionKeys, ...selectedEduKeys]));
      const certificateDocs = documentOptions.filter(
        (doc) => doc.document_type === 'education_certificate' && doc.verification_status !== 'rejected',
      );
      const marksheetDocs = documentOptions.filter(
        (doc) => doc.document_type === 'education_marksheet' && doc.verification_status !== 'rejected',
      );

      type EduSlot = { slotKey: string; optionKey: string; existingRecord?: Record<string, unknown>; canRemoveDraft?: boolean };
      const eduSlots: EduSlot[] = [
        ...savedRecords.map((record) => ({
          slotKey: `rec:${String(record.id)}`,
          optionKey: matchEducationOptionKey(String(record.qualification ?? '')),
          existingRecord: record,
        })),
        ...effectiveSelectedKeys
          .filter((key) => !savedOptionKeys.has(key))
          .map((key) => ({ slotKey: `new:${key}`, optionKey: key, canRemoveDraft: true })),
        ...extraEduSlotIds.map((id) => ({ slotKey: id, optionKey: 'other', canRemoveDraft: true })),
      ];

      const toggleEduOption = (key: string) => {
        if (savedOptionKeys.has(key)) return;
        setSelectedEduKeys((current) => (
          current.includes(key) ? current.filter((item) => item !== key) : [...current, key]
        ));
      };

      const renderDocStatus = (doc: DocumentItem | undefined, attachedId: string, emptyLabel: string, kindLabel: string) => {
        if (doc) {
          return <div className="edu-doc-status attached">
            <span>{formatFriendlyDocumentLabel(doc, kindLabel)}</span>
            <button type="button" className="text-button" disabled={busy} onClick={() => void perform(`${kindLabel} opened.`, async () => {
              const blob = await openDocument(employeeId, doc.id);
              const url = URL.createObjectURL(blob);
              const link = document.createElement('a');
              link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click();
              window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
            }, false)}>View file</button>
          </div>;
        }
        if (attachedId) {
          return <div className="edu-doc-status attached"><span>{kindLabel} attached · Ready to save</span></div>;
        }
        return <div className="edu-doc-status"><span>{emptyLabel}</span></div>;
      };

      return <Panel title="Educational qualifications">
        <div className="edu-stepper" aria-label="Education onboarding progress">
          <button type="button" className={`edu-step-chip${educationStep === 'select' ? ' active' : ' done'}`} onClick={() => setEducationStep('select')}>
            <span className="edu-step-num">1</span>
            <span>Select qualifications</span>
          </button>
          <span className="edu-step-divider" aria-hidden="true" />
          <button
            type="button"
            className={`edu-step-chip${educationStep === 'details' ? ' active' : ''}`}
            disabled={eduSlots.length === 0}
            onClick={() => setEducationStep('details')}
          >
            <span className="edu-step-num">2</span>
            <span>Qualification details ({eduSlots.length})</span>
          </button>
        </div>

        {educationStep === 'select' ? (
          <div className="edu-picker-step">
            <p className="onboarding-required-hint">
              Select all qualifications you hold (you can pick multiple such as 10th, 12th, Diploma, Undergraduate, Postgraduate, PhD, or Professional Certifications).
            </p>
            <div className="edu-picker-grid">
              {EDUCATION_QUALIFICATION_OPTIONS.map((option) => {
                const isSaved = savedOptionKeys.has(option.key);
                const isSelected = effectiveSelectedKeys.includes(option.key);
                return <button
                  key={option.key}
                  type="button"
                  aria-pressed={isSelected}
                  className={`edu-picker-card${isSelected ? ' selected' : ''}${isSaved ? ' saved' : ''}`}
                  onClick={() => toggleEduOption(option.key)}
                >
                  <div className="edu-picker-card-top">
                    <span className="edu-picker-badge">{option.badge}</span>
                    <span className={`edu-picker-check${isSelected ? ' checked' : ''}`} aria-hidden="true">
                      {isSelected ? '✓' : '+'}
                    </span>
                  </div>
                  <strong>{option.title}</strong>
                  <span className="edu-picker-sub">{option.subtitle}</span>
                  {isSaved && <span className="edu-picker-saved-note">Saved in profile</span>}
                </button>;
              })}
            </div>
            <div className="edu-picker-footer">
              <div className="edu-picker-summary">
                <strong>{effectiveSelectedKeys.length} qualification{effectiveSelectedKeys.length === 1 ? '' : 's'} selected</strong>
                <span>
                  {effectiveSelectedKeys.length > 0
                    ? effectiveSelectedKeys
                      .map((key) => EDUCATION_QUALIFICATION_OPTIONS.find((item) => item.key === key)?.title ?? key)
                      .join(' · ')
                    : 'Choose at least one qualification to continue.'}
                </span>
              </div>
              <button
                type="button"
                className="primary-button"
                disabled={effectiveSelectedKeys.length === 0}
                onClick={() => setEducationStep('details')}
              >
                Continue to qualification details →
              </button>
            </div>
          </div>
        ) : (
          <div className="edu-details-step">
            <div className="edu-details-header">
              <p className="onboarding-required-hint">
                Complete each selected qualification card ({savedRecords.length} of {eduSlots.length} saved). Fields marked with <span className="required-star">*</span> are required.
              </p>
              <div className="onboarding-actions">
                <button type="button" className="secondary-button" onClick={() => setEducationStep('select')}>
                  ← Change selected qualifications
                </button>
                <button
                  type="button"
                  className="text-button"
                  onClick={() => setExtraEduSlotIds((current) => [...current, `extra:${Date.now()}:${current.length}`])}
                >
                  + Add another qualification
                </button>
              </div>
            </div>

            {eduSlots.length === 0 ? (
              <div className="onboarding-employer-card">
                <p className="status">No qualifications selected yet. Select your qualifications in Step 1 to generate the forms.</p>
                <button type="button" className="primary-button" onClick={() => setEducationStep('select')}>
                  Choose qualifications
                </button>
              </div>
            ) : (
              <div className="onboarding-employer-list">
                {eduSlots.map((slot, index) => {
                  const existing = slot.existingRecord;
                  const existingId = existing ? Number(existing.id) : null;
                  const draft = educationDrafts[slot.slotKey]
                    ?? (existing ? educationDraftFromRecord(existing) : educationDraftFromOption(slot.optionKey));
                  const optionMeta = EDUCATION_QUALIFICATION_OPTIONS.find((item) => item.key === slot.optionKey);
                  const idPrefix = `edu-${index + 1}`;
                  const updateEduField = (key: keyof EducationDraft) => (value: string) => {
                    setEducationDrafts((current) => {
                      const base = current[slot.slotKey]
                        ?? (existing ? educationDraftFromRecord(existing) : educationDraftFromOption(slot.optionKey));
                      const next: EducationDraft = { ...base, [key]: value };
                      if (key === 'qualification_status' && value !== 'completed') {
                        next.passing_year = '';
                      }
                      if (key === 'score_type' && value !== 'cgpa') {
                        next.score_max = '';
                      }
                      return { ...current, [slot.slotKey]: next };
                    });
                  };
                  const attachedCert = draft.certificate_document_id
                    ? documentOptions.find((doc) => doc.id === Number(draft.certificate_document_id))
                    : undefined;
                  const attachedMarksheet = draft.marksheet_document_id
                    ? documentOptions.find((doc) => doc.id === Number(draft.marksheet_document_id))
                    : undefined;
                  const isCertification = slot.optionKey === 'professional_certification'
                    || draft.qualification.trim().toLowerCase().startsWith('professional certification');
                  const isSchoolMarksheetOnly = !isCertification && isSchoolMarksheetOnlyQualification(draft.qualification, slot.optionKey);
                  const marksheetRequired = draft.qualification_status === 'completed';
                  const certRequired = draft.qualification_status === 'completed';
                  const scopedCertTypeOptions = certificateTypeOptionsForQualification(slot.optionKey, draft.qualification);
                  const docQualName = draft.qualification.trim() || optionMeta?.badge || 'education';

                  return <article className="onboarding-employer-card" key={slot.slotKey}>
                    <div className="onboarding-employer-head">
                      <div>
                        <strong>{optionMeta?.title ?? 'Qualification'}{eduSlots.length > 1 ? ` · ${index + 1} of ${eduSlots.length}` : ''}</strong>
                        {existing && <span> · {String(existing.course || existing.qualification || '')}</span>}
                      </div>
                      <span className={`onboarding-slot-badge ${existing ? 'saved' : 'pending'}`}>
                        {existing ? `Saved · ${formatEnumText(String(existing.verification_status ?? 'pending'))}` : 'Not saved yet'}
                      </span>
                    </div>

                    <form className="onboarding-form" onSubmit={(event) => {
                      event.preventDefault();
                      const payload = buildEducationRecordPayload(draft, Boolean(existingId));
                      setSavingSlotKey(`edu:${slot.slotKey}`);
                      void perform(
                        `${draft.qualification || 'Education'} record saved.`,
                        async () => {
                          try {
                            await saveJson(
                              `/api/v1/onboarding/education-records${existingId ? `/${existingId}` : ''}`,
                              existingId ? 'PATCH' : 'POST',
                              payload,
                            );
                            setEducationDrafts((current) => {
                              const next = { ...current };
                              delete next[slot.slotKey];
                              return next;
                            });
                            if (slot.slotKey.startsWith('extra:')) {
                              setExtraEduSlotIds((current) => current.filter((item) => item !== slot.slotKey));
                            }
                          } finally {
                            setSavingSlotKey((current) => (current === `edu:${slot.slotKey}` ? null : current));
                          }
                        },
                      );
                    }}>
                      <Field idPrefix={idPrefix} label="Qualification" value={draft.qualification} onChange={updateEduField('qualification')} required maxLength={160} placeholder="e.g. 10th, B.Tech, MBA, PhD" />
                      <Field idPrefix={idPrefix} label="Course" value={draft.course} onChange={updateEduField('course')} required maxLength={160} placeholder="e.g. Computer Science, Commerce" />
                      <Field idPrefix={idPrefix} label="Institution" value={draft.institution} onChange={updateEduField('institution')} required maxLength={190} placeholder="School, college, or institute name" />
                      <Field idPrefix={idPrefix} label="Board / university" value={draft.board_or_university} onChange={updateEduField('board_or_university')} required maxLength={190} placeholder="e.g. CBSE, AKTU, Mumbai University" />
                      <SelectField idPrefix={idPrefix} label="Qualification status" value={draft.qualification_status} onChange={updateEduField('qualification_status')} options={[["completed", "Completed"], ["pursuing", "Pursuing"], ["discontinued", "Discontinued"]]} required />
                      {draft.qualification_status === 'completed' && (
                        <Field idPrefix={idPrefix} label="Passing year" type="number" min="1900" max={String(new Date().getFullYear())} value={draft.passing_year} onChange={updateEduField('passing_year')} required />
                      )}
                      <SelectField idPrefix={idPrefix} label="Score type" value={draft.score_type} onChange={updateEduField('score_type')} options={[["percentage", "Percentage"], ["cgpa", "CGPA"]]} required />
                      <Field idPrefix={idPrefix} label="Score" type="number" min="0" max={draft.score_type === 'cgpa' ? (draft.score_max || '10') : '100'} step="0.01" value={draft.score_value} onChange={updateEduField('score_value')} required />
                      {draft.score_type === 'cgpa' && (
                        <SelectField idPrefix={idPrefix} label="Maximum score" value={draft.score_max} onChange={updateEduField('score_max')} options={[["4", "4.0"], ["10", "10.0"]]} required />
                      )}
                      <Field idPrefix={idPrefix} label="Specialization" value={draft.specialization} onChange={updateEduField('specialization')} maxLength={160} placeholder="Specialization or major" required />

                      <div className="edu-docs-section">
                        {!isSchoolMarksheetOnly && <div className="edu-doc-box">
                          <div className="edu-doc-box-head">
                            <strong>Certificate document{certRequired && <span className="required-star" aria-hidden="true"> *</span>}</strong>
                            {renderDocStatus(attachedCert, draft.certificate_document_id, 'Required — not uploaded', 'Certificate')}
                          </div>
                          <div className="onboarding-form">
                            {scopedCertTypeOptions.length === 1 ? (
                              <div className="onboarding-field">
                                <span>Certificate type</span>
                                <div className="onboarding-readonly-value">{scopedCertTypeOptions[0][1]}</div>
                              </div>
                            ) : (
                              <SelectField idPrefix={idPrefix} label="Certificate type" value={draft.certificate_type} onChange={updateEduField('certificate_type')} emptyLabel="Select certificate type…" options={scopedCertTypeOptions} />
                            )}
                            <label className="onboarding-field" htmlFor={`${idPrefix}-upload-cert`}>
                              <span>Upload {docQualName} certificate</span>
                              <input
                                id={`${idPrefix}-upload-cert`}
                                aria-label={`Upload education certificate for ${docQualName}`}
                                className="onboarding-file-input"
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"
                                disabled={busy || submitted}
                                onChange={(event) => {
                                  const file = event.target.files?.[0];
                                  event.currentTarget.value = '';
                                  void upload('education_certificate', file, {}, (doc) => {
                                    updateEduField('certificate_document_id')(String(doc.id));
                                  });
                                }}
                              />
                            </label>
                            {certificateDocs.length > 0 && (
                              <SelectField
                                idPrefix={`${idPrefix}-reuse-cert`}
                                label="Or use an uploaded certificate"
                                value={draft.certificate_document_id}
                                onChange={updateEduField('certificate_document_id')}
                                emptyLabel="Select an uploaded certificate"
                                options={certificateDocs.map((doc) => [String(doc.id), formatFriendlyDocumentLabel(doc, 'Certificate')])}
                              />
                            )}
                          </div>
                        </div>}

                        {!isCertification && <div className="edu-doc-box">
                          <div className="edu-doc-box-head">
                            <strong>Marksheet document{marksheetRequired && <span className="required-star" aria-hidden="true"> *</span>}</strong>
                            {renderDocStatus(
                              attachedMarksheet,
                              draft.marksheet_document_id,
                              'Required — not uploaded',
                              'Marksheet',
                            )}
                          </div>
                          <div className="onboarding-form">
                            <label className="onboarding-field" htmlFor={`${idPrefix}-upload-marksheet`}>
                              <span>Upload {docQualName} marksheet</span>
                              <input
                                id={`${idPrefix}-upload-marksheet`}
                                aria-label={`Upload education marksheet for ${docQualName}`}
                                className="onboarding-file-input"
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"
                                disabled={busy || submitted}
                                onChange={(event) => {
                                  const file = event.target.files?.[0];
                                  event.currentTarget.value = '';
                                  void upload('education_marksheet', file, {}, (doc) => {
                                    updateEduField('marksheet_document_id')(String(doc.id));
                                  });
                                }}
                              />
                            </label>
                            {marksheetDocs.length > 0 && (
                              <SelectField
                                idPrefix={`${idPrefix}-reuse-marksheet`}
                                label="Or use an uploaded marksheet"
                                value={draft.marksheet_document_id}
                                onChange={updateEduField('marksheet_document_id')}
                                emptyLabel="Select an uploaded marksheet"
                                options={marksheetDocs.map((doc) => [String(doc.id), formatFriendlyDocumentLabel(doc, 'Marksheet')])}
                              />
                            )}
                          </div>
                        </div>}
                      </div>

                      <div className="onboarding-actions">
                        <button className="primary-button" disabled={busy || submitted}>
                          {busy && savingSlotKey === `edu:${slot.slotKey}` ? 'Saving…' : existingId ? 'Update qualification' : 'Save qualification'}
                        </button>
                        {existingId && (
                          <button
                            type="button"
                            className="secondary-button"
                            disabled={busy}
                            onClick={() => void perform('Education evidence validation refreshed.', () => saveJson(`/api/v1/onboarding/education-records/${existingId}/validate`, 'POST', {}))}
                          >
                            Validate evidence
                          </button>
                        )}
                        {!existingId && slot.canRemoveDraft && (
                          <button
                            type="button"
                            className="text-button"
                            onClick={() => {
                              setSelectedEduKeys((current) => current.filter((item) => item !== slot.optionKey));
                              setExtraEduSlotIds((current) => current.filter((item) => item !== slot.slotKey));
                              setEducationDrafts((current) => {
                                const next = { ...current };
                                delete next[slot.slotKey];
                                return next;
                              });
                            }}
                          >
                            Remove form
                          </button>
                        )}
                      </div>
                    </form>
                  </article>;
                })}
              </div>
            )}
          </div>
        )}
      </Panel>;
    }

    if (section === 6) {
      const records = Array.isArray(snapshot.employment.records)
        ? (snapshot.employment.records as Array<Record<string, unknown>>)
        : [];
      const experience = snapshot.employment.experience && typeof snapshot.employment.experience === 'object'
        ? (snapshot.employment.experience as Record<string, unknown>)
        : null;
      const recordDurations = new Map<number, { duration?: { years?: number; months?: number; remainder_days?: number; actual_days?: number } }>();
      if (experience && Array.isArray(experience.record_durations)) {
        (experience.record_durations as Array<Record<string, unknown>>).forEach((entry) => {
          const id = Number(entry.id);
          if (Number.isInteger(id) && entry.duration && typeof entry.duration === 'object') {
            recordDurations.set(id, {
              duration: entry.duration as { years?: number; months?: number; remainder_days?: number; actual_days?: number },
            });
          }
        });
      }
      const parsedCount = Number(classification.previous_employer_count);
      const declaredCount = Number.isInteger(parsedCount) && parsedCount > 0 ? parsedCount : 0;
      const renderedSlots = classification.employment_category === 'experienced'
        ? Math.min(Math.max(declaredCount, records.length, 1), Math.max(25, records.length + 1))
        : 0;
      const classificationMatchesSaved = snapshot.classification.employment_category === classification.employment_category
        && String(snapshot.classification.declared_experience_years ?? '') === String(classification.declared_experience_years ?? '')
        && String(snapshot.classification.declared_experience_months ?? '') === String(classification.declared_experience_months ?? '')
        && String(snapshot.classification.previous_employer_count ?? '') === String(classification.previous_employer_count ?? '');
      const otherEmploymentDocOptions: Array<[string, string]> = [
        'employment_alternative_proof',
        'employment_combined_letter',
        'employment_service_certificate',
        'employment_previous_offer',
        'employment_appointment_letter',
        'employment_contract_excerpt',
        'employment_salary_revision',
        'employment_promotion_letter',
        'employment_resignation_acceptance',
        'employment_full_and_final',
        'employment_clearance_certificate',
        'employment_salary_certificate',
        'employment_letter_of_recommendation',
        'employment_professional_reference',
        'employment_salary_tds_declaration',
        'employment_annual_salary_tds_certificate',
        'employment_proof',
      ].map((type) => [type, formatEnumText(type)]);

      const saveOrganisationSlot = async (slotKey: string, existingId: number | null, draft: EmployerDraft) => {
        let targetEmployerCount = Number(snapshot.classification.previous_employer_count ?? 0);
        if (!classificationMatchesSaved || snapshot.classification.employment_category !== 'experienced') {
          const classificationPayload = buildEmploymentClassification(classification);
          await saveJson('/api/v1/onboarding/employment-classification', 'PATCH', classificationPayload);
          targetEmployerCount = classificationPayload.previous_employer_count ?? targetEmployerCount;
          setClassificationDraft(null);
        }
        const path = existingId ? `/api/v1/onboarding/employment-history/${existingId}` : '/api/v1/onboarding/employment-history';
        const method = existingId ? 'PATCH' : 'POST';
        await saveJson(path, method, buildEmploymentRecordPayload(draft, Boolean(existingId)));
        await syncLatestEmployerConfirmation(targetEmployerCount);
        setEmployerDrafts((current) => {
          const next = { ...current };
          delete next[slotKey];
          return next;
        });
      };

      return <><Panel title="Employment classification">
        <p className="status">Select Fresher or Experienced. Experienced candidates must enter total experience and the number of previous organisations to generate each organisation form.</p>
        <form className="onboarding-form" onSubmit={(event) => {
          event.preventDefault();
          const payload = buildEmploymentClassification(classification);
          void perform('Employment classification saved.', async () => {
            await saveJson('/api/v1/onboarding/employment-classification', 'PATCH', payload);
            if (payload.employment_category === 'experienced') {
              await syncLatestEmployerConfirmation(payload.previous_employer_count);
            }
          }, true, () => setClassificationDraft(null));
        }}>
          <SelectField label="Employment category" value={classification.employment_category ?? ''} onChange={(value) => setClassification({ employment_category: value, declared_experience_years: value === 'experienced' ? (classification.declared_experience_years || '0') : '', declared_experience_months: value === 'experienced' ? (classification.declared_experience_months || '0') : '', previous_employer_count: value === 'experienced' ? (classification.previous_employer_count || '1') : '' })} required options={[["fresher", "Fresher"], ["experienced", "Experienced"]]} />
          {classification.employment_category === 'experienced' && <>
            <Field label="Total years of experience" type="number" min="0" max="100" value={classification.declared_experience_years ?? ''} onChange={field(setClassification, classification, 'declared_experience_years')} required />
            <Field label="Total months of experience" type="number" min="0" max="11" value={classification.declared_experience_months ?? ''} onChange={field(setClassification, classification, 'declared_experience_months')} required />
            <Field label="Number of previous organisations" type="number" min="1" max="100" value={classification.previous_employer_count ?? ''} onChange={field(setClassification, classification, 'previous_employer_count')} required />
          </>}
          <button className="primary-button" disabled={busy || submitted}>Save classification</button>
        </form>
      </Panel>
      {classification.employment_category === 'fresher' && <Panel title="Previous employment details">
        <p className="status">Previous employment section is disabled for Fresher candidates. Experience letters, relieving letters, and salary slips are not required.</p>
      </Panel>}
      {classification.employment_category === 'experienced' && <Panel title="Previous employment details">
        <p className="onboarding-required-hint">
          {declaredCount > 0
            ? `Showing ${renderedSlots} dynamically generated previous organisation form${renderedSlots === 1 ? '' : 's'} (saved: ${records.length} of ${declaredCount}).`
            : 'Enter Number of previous organisations above to generate employment forms.'} Fields marked with <span className="required-star">*</span> are required.
        </p>
        {declaredCount > renderedSlots && <p className="status">Complete the first {renderedSlots} forms and save to continue adding remaining organisations up to {declaredCount}.</p>}
        <div className="onboarding-employer-list">
          {Array.from({ length: renderedSlots }, (_, index) => {
            const existing = records[index];
            const existingId = existing ? Number(existing.id) : null;
            const slotKey = existingId ? `rec:${existingId}` : `slot:${index}`;
            const draft = employerDrafts[slotKey] ?? employerDraftFromRecord(existing);
            const idPrefix = `org-${index + 1}`;
            const updateDraftField = (key: keyof EmployerDraft) => (value: string) => {
              setEmployerDrafts((current) => ({
                ...current,
                [slotKey]: { ...(current[slotKey] ?? employerDraftFromRecord(existing)), [key]: value },
              }));
            };
            const computedDuration = calculateEmploymentDuration(draft.joined_on, draft.left_on);
            const serverDuration = existingId ? recordDurations.get(existingId)?.duration : undefined;
            const durationDisplay = computedDuration
              ? (computedDuration.valid ? computedDuration.label : computedDuration.error)
              : serverDuration
                ? formatEmploymentDurationSummary(
                  Number(serverDuration.years ?? 0),
                  Number(serverDuration.months ?? 0),
                  Number(serverDuration.remainder_days ?? 0),
                  Number(serverDuration.actual_days ?? 0),
                )
                : 'Select joining date and last working date';
            const orgDocs = existingId
              ? documentOptions.filter((doc) => doc.employment_history_id === existingId)
              : [];
            const salaryMonth = existingId ? (employerSalaryMonth[existingId] ?? '') : '';
            const otherDocType = existingId ? (employerOtherDocType[existingId] ?? 'employment_alternative_proof') : 'employment_alternative_proof';

            return <article className="onboarding-employer-card" key={slotKey}>
              <div className="onboarding-employer-head">
                <div>
                  <strong>Previous organisation {index + 1}{renderedSlots > 1 ? ` of ${renderedSlots}` : ''}</strong>
                  {existing && <span> · {String(existing.company_name ?? '')}</span>}
                </div>
                <span className={`onboarding-slot-badge ${existing ? 'saved' : 'pending'}`}>
                  {existing ? 'Saved' : 'Not saved yet'}
                </span>
              </div>
              <form className="onboarding-form" onSubmit={(event) => {
                event.preventDefault();
                if (computedDuration && !computedDuration.valid) {
                  setError(computedDuration.error);
                  return;
                }
                setSavingSlotKey(`emp:${slotKey}`);
                void perform(
                  `Previous organisation ${index + 1} saved.`,
                  async () => {
                    try {
                      await saveOrganisationSlot(slotKey, existingId, draft);
                    } finally {
                      setSavingSlotKey((current) => (current === `emp:${slotKey}` ? null : current));
                    }
                  },
                );
              }}>
                <Field idPrefix={idPrefix} label="Company name" value={draft.company_name} onChange={updateDraftField('company_name')} required maxLength={255} />
                <Field idPrefix={idPrefix} label="Company address" value={draft.company_address} onChange={updateDraftField('company_address')} required maxLength={1000} />
                <Field idPrefix={idPrefix} label="Joining date" type="date" value={draft.joined_on} onChange={updateDraftField('joined_on')} required />
                <Field idPrefix={idPrefix} label="Last working date" type="date" value={draft.left_on} onChange={updateDraftField('left_on')} required />
                <div className="onboarding-field">
                  <span>Total employment duration</span>
                  <div className={`onboarding-readonly-value${computedDuration && !computedDuration.valid ? ' invalid' : ''}`}>
                    {durationDisplay}
                  </div>
                </div>
                <SelectField idPrefix={idPrefix} label="Experience type" value={draft.experience_kind} onChange={updateDraftField('experience_kind')} required options={[["professional", "Professional"], ["internship", "Internship"]]} />
                <Field idPrefix={idPrefix} label="Designation" value={draft.designation} onChange={updateDraftField('designation')} required maxLength={255} />
                <Field idPrefix={idPrefix} label="Department" value={draft.department} onChange={updateDraftField('department')} required maxLength={255} />
                <Field idPrefix={idPrefix} label="Reporting manager name" value={draft.reporting_manager_name} onChange={updateDraftField('reporting_manager_name')} required maxLength={255} />
                <Field idPrefix={idPrefix} label="Reporting manager email" type="email" value={draft.reporting_manager_email} onChange={updateDraftField('reporting_manager_email')} required maxLength={255} />
                <Field idPrefix={idPrefix} label="Reporting manager contact" type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="10-digit contact number" value={draft.reporting_manager_phone} onChange={(value) => updateDraftField('reporting_manager_phone')(value.replace(/\D/g, '').slice(0, 10))} required />
                <Field idPrefix={idPrefix} label="Last drawn annual CTC (INR)" type="number" min="0" step="0.01" value={draft.last_drawn_annual_ctc} onChange={updateDraftField('last_drawn_annual_ctc')} required />
                <Field idPrefix={idPrefix} label="Last drawn monthly CTC (INR)" type="number" min="0" step="0.01" value={draft.last_drawn_monthly_ctc} onChange={updateDraftField('last_drawn_monthly_ctc')} required />
                <Field idPrefix={idPrefix} label="Last drawn in-hand salary (INR)" type="number" min="0" step="0.01" value={draft.last_drawn_in_hand_salary} onChange={updateDraftField('last_drawn_in_hand_salary')} required />
                <div className="onboarding-actions">
                  <button className="primary-button" disabled={busy || submitted}>{busy && savingSlotKey === `emp:${slotKey}` ? 'Saving…' : existing ? `Update organisation ${index + 1}` : `Save organisation ${index + 1}`}</button>
                  {existingId && <button type="button" className="text-button" disabled={busy || submitted} onClick={() => void perform(`Organisation ${index + 1} removed.`, async () => {
                    await saveJson(`/api/v1/onboarding/employment-history/${existingId}`, 'DELETE');
                    await syncLatestEmployerConfirmation(declaredCount || Number(snapshot.classification.previous_employer_count ?? 0));
                    setEmployerDrafts((current) => {
                      const next = { ...current };
                      delete next[slotKey];
                      return next;
                    });
                  })}>Remove organisation</button>}
                </div>
              </form>
              <div className="onboarding-employer-docs">
                <strong>Documents for organisation {index + 1}</strong>
                {!existingId ? (
                  <p className="status">Save organisation {index + 1} details above to upload its Relieving Letter, Experience Letter, Salary Slips, and supporting documents.</p>
                ) : <>
                  {orgDocs.length > 0 && <div className="document-row-list">
                    {orgDocs.map((doc) => <div className="document-row" key={doc.id}>
                      <span>{formatEnumText(doc.document_type)}{doc.employment_evidence_period ? ` (${doc.employment_evidence_period.slice(0, 7)})` : ''} · {formatEnumText(doc.verification_status)}</span>
                      <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Protected document opened.', async () => {
                        const blob = await openDocument(employeeId, doc.id); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click(); window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
                      }, false)}>Open</button>
                    </div>)}
                  </div>}
                  <div className="onboarding-form">
                    <label className="onboarding-field" htmlFor={`${idPrefix}-relieving`}>
                      <span>Relieving letter</span>
                      <input id={`${idPrefix}-relieving`} type="file" className="onboarding-file-input" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" disabled={busy || submitted}
                        onChange={(event) => { const file = event.target.files?.[0]; event.currentTarget.value = ''; void upload('employment_relieving_letter', file, { employment_history_id: existingId }); }} />
                    </label>
                    <label className="onboarding-field" htmlFor={`${idPrefix}-experience`}>
                      <span>Experience letter</span>
                      <input id={`${idPrefix}-experience`} type="file" className="onboarding-file-input" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" disabled={busy || submitted}
                        onChange={(event) => { const file = event.target.files?.[0]; event.currentTarget.value = ''; void upload('employment_experience_certificate', file, { employment_history_id: existingId }); }} />
                    </label>
                    <label className="onboarding-field" htmlFor={`${idPrefix}-salary-month`}>
                      <span>Salary slip month (MM/YYYY)</span>
                      <input id={`${idPrefix}-salary-month`} type="text" inputMode="numeric" placeholder="MM/YYYY" value={salaryMonth} disabled={busy || submitted}
                        onChange={(event) => setEmployerSalaryMonth((current) => ({ ...current, [existingId]: event.target.value }))} />
                    </label>
                    <label className="onboarding-field" htmlFor={`${idPrefix}-salary-slip`}>
                      <span>Salary slips</span>
                      <input id={`${idPrefix}-salary-slip`} type="file" className="onboarding-file-input" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" disabled={busy || submitted || !salaryMonth}
                        onChange={(event) => {
                          const file = event.target.files?.[0];
                          event.currentTarget.value = '';
                          if (!file) return;
                          const monthMatch = /^(0[1-9]|1[0-2])\/(\d{4})$/.exec(salaryMonth);
                          if (!monthMatch) { setError('Enter the salary slip month as MM/YYYY before uploading.'); return; }
                          void upload('employment_salary_slip', file, { employment_history_id: existingId, employment_evidence_period: `${monthMatch[2]}-${monthMatch[1]}-01` });
                        }} />
                    </label>
                    <SelectField idPrefix={`${idPrefix}-other`} label="Other supporting document type" value={otherDocType}
                      onChange={(value) => setEmployerOtherDocType((current) => ({ ...current, [existingId]: value }))}
                      options={otherEmploymentDocOptions} />
                    <label className="onboarding-field" htmlFor={`${idPrefix}-other-file`}>
                      <span>Other supporting documents</span>
                      <input id={`${idPrefix}-other-file`} type="file" className="onboarding-file-input" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" disabled={busy || submitted || !otherDocType}
                        onChange={(event) => {
                          const file = event.target.files?.[0];
                          event.currentTarget.value = '';
                          void upload(otherDocType, file, { employment_history_id: existingId });
                        }} />
                    </label>
                  </div>
                </>}
              </div>
            </article>;
          })}
        </div>
      </Panel>}</>;
    }

    if (section === 7) {
      const employmentRecords = Array.isArray(snapshot.employment.records) ? snapshot.employment.records as Array<Record<string, unknown>> : [];
      const isFresher = snapshot.classification.employment_category === 'fresher';
      const kycDocs = onboardingMandatoryIdentityDocsStatus(documentOptions);
      const selectedSecondaryType = kycDocs.secondaryId?.document_type ?? secondaryIdDocType;
      const secondaryLabel = ADDITIONAL_PHOTO_ID_OPTIONS.find(([key]) => key === selectedSecondaryType)?.[1]
        ?? 'Driving Licence / Passport / Voter ID';
      const openDocButton = (doc: DocumentItem, label: string) => (
        <button type="button" className="text-button" disabled={busy} onClick={() => void perform(`${label} opened.`, async () => {
          const blob = await openDocument(employeeId, doc.id);
          const url = URL.createObjectURL(blob);
          const link = document.createElement('a');
          link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click();
          window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
        }, false)}>View file</button>
      );
      const renderIdentityDocCard = (
        id: string,
        title: string,
        hint: string,
        docType: string,
        attachedDoc: DocumentItem | null,
      ) => (
        <div className="edu-doc-box" key={id}>
          <div className="edu-doc-box-head">
            <strong>{title}</strong>
            <div className={`edu-doc-status${attachedDoc ? ' attached' : ''}`}>
              <span>{attachedDoc ? formatFriendlyDocumentLabel(attachedDoc, title) : 'Required — not uploaded'}</span>
              {attachedDoc && openDocButton(attachedDoc, title)}
            </div>
          </div>
          <p className="status" style={{ margin: 0 }}>{hint} Maximum file size: 5 MB.</p>
          <label className="onboarding-field" htmlFor={`doc-upload-${id}`}>
            <span>Upload {title}</span>
            <input
              id={`doc-upload-${id}`}
              type="file"
              className="onboarding-file-input"
              accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"
              disabled={busy || submitted}
              onChange={(event) => {
                const file = event.target.files?.[0];
                event.currentTarget.value = '';
                void upload(docType, file);
              }}
            />
          </label>
        </div>
      );
      const allDocTypes = [
        'identity', 'pan_card', 'masked_aadhaar', 'domicile_certificate',
        'passport_identity', 'voter_identity', 'driving_licence', 'voter_id_application_screenshot',
        'address_proof', 'education_certificate', 'education_marksheet', 'bank_account_proof', 'resume',
        ...(isFresher ? [] : [
          'employment_proof', 'employment_experience_certificate', 'employment_service_certificate', 'employment_relieving_letter', 'employment_combined_letter', 'employment_alternative_proof',
          'employment_salary_slip', 'employment_letter_of_recommendation', 'employment_professional_reference', 'employment_previous_offer', 'employment_appointment_letter',
          'employment_contract_excerpt', 'employment_salary_revision', 'employment_promotion_letter', 'employment_resignation_acceptance', 'employment_full_and_final',
          'employment_clearance_certificate', 'employment_salary_certificate', 'employment_salary_tds_declaration', 'employment_annual_salary_tds_certificate',
        ]),
      ];
      const activeDocumentType = allDocTypes.includes(documentType) ? documentType : 'identity';
      const requiresEmployer = activeDocumentType.startsWith('employment_');
      const missingEmployerForEmploymentDoc = requiresEmployer && !employmentHistoryId;

      return <Panel title="Identity & KYC documents">
        <p className="onboarding-required-hint">
          Upload clear PDF, JPG, PNG, or WebP copies, maximum 5 MB per file. All documents are compulsory and onboarding cannot be submitted without them ({kycDocs.uploadedCount} of 4 KYC uploaded, plus photo, address proof, resume and bank proof).{isFresher ? ' Experience and relieving letters are not required for Fresher candidates.' : ''}
        </p>

        <div className="edu-docs-section" style={{ marginBottom: 18 }}>
          {renderIdentityDocCard(
            'aadhaar',
            'Aadhaar Card (Masked)',
            'Upload front and back masked Aadhaar copy (mask the first 8 digits).',
            'masked_aadhaar',
            kycDocs.aadhaar,
          )}
          {renderIdentityDocCard(
            'pan',
            'PAN Card',
            'Upload a clear copy of your Permanent Account Number (PAN) card.',
            'pan_card',
            kycDocs.pan,
          )}
          {renderIdentityDocCard(
            'domicile',
            'Domicile Certificate',
            'Upload your state-issued Domicile Certificate.',
            'domicile_certificate',
            kycDocs.domicile,
          )}

          {renderIdentityDocCard(
            'resume',
            'Resume',
            'Upload your latest resume (PDF, JPG, PNG or WebP).',
            'resume',
            documentOptions.find((doc) => doc.document_type === 'resume' && doc.verification_status !== 'rejected') ?? null,
          )}
          {renderIdentityDocCard(
            'bank-proof',
            'Bank Account Proof',
            'Upload a cancelled cheque or bank statement/passbook copy showing your account details.',
            'bank_account_proof',
            documentOptions.find((doc) => doc.document_type === 'bank_account_proof' && doc.verification_status !== 'rejected') ?? null,
          )}

          <div className="edu-doc-box">
            <div className="edu-doc-box-head">
              <strong>Driving Licence / Passport / Voter ID (Any 1) <span className="required-star" aria-hidden="true">*</span></strong>
              <div className={`edu-doc-status${kycDocs.secondaryId ? ' attached' : ''}`}>
                <span>{kycDocs.secondaryId ? formatFriendlyDocumentLabel(kycDocs.secondaryId, formatEnumText(kycDocs.secondaryId.document_type)) : 'Not uploaded'}</span>
                {kycDocs.secondaryId && openDocButton(kycDocs.secondaryId, secondaryLabel)}
              </div>
            </div>
            <div className="onboarding-form">
              <SelectField
                idPrefix="secondary-id"
                label="Select available document" required
                value={secondaryIdDocType}
                onChange={setSecondaryIdDocType}
                options={[...ADDITIONAL_PHOTO_ID_OPTIONS]}
              />
              <label className="onboarding-field" htmlFor="doc-upload-secondary-id">
                <span>
                  {secondaryIdDocType === 'voter_id_application_screenshot'
                    ? 'Upload Voter ID application screenshot'
                    : `Upload ${ADDITIONAL_PHOTO_ID_OPTIONS.find(([k]) => k === secondaryIdDocType)?.[1] ?? 'selected document'}`}
                </span>
                <input
                  id="doc-upload-secondary-id"
                  type="file"
                  className="onboarding-file-input"
                  accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"
                  disabled={busy || submitted}
                  onChange={(event) => {
                    const file = event.target.files?.[0];
                    event.currentTarget.value = '';
                    void upload(secondaryIdDocType, file);
                  }}
                />
              </label>
            </div>
            {secondaryIdDocType === 'voter_id_application_screenshot' && (
              <p className="status" style={{ margin: 0 }}>
                Do not have a Driving Licence, Passport, or Voter ID? Apply online at{' '}
                <a href="https://voters.eci.gov.in/" target="_blank" rel="noopener noreferrer">voters.eci.gov.in</a>{' '}
                and upload a screenshot of your submitted application / acknowledgement receipt above.
              </p>
            )}
          </div>
        </div>

        <div className="onboarding-divider">
          <strong>Resume, bank proof &amp; additional documents</strong>
          <div className="onboarding-record">
            <strong>All uploaded documents</strong>
            {documentOptions.length === 0 ? <p className="dashboard-empty">No documents uploaded yet.</p> : documentOptions.map((doc: DocumentItem) => (
              <div className="document-row" key={doc.id}>
                <span>{formatFriendlyDocumentLabel(doc, formatEnumText(doc.document_type))}</span>
                {openDocButton(doc, formatEnumText(doc.document_type))}
              </div>
            ))}
          </div>
          <div className="onboarding-form" style={{ marginTop: 10 }}>
            <SelectField label="Additional document category" value={activeDocumentType} onChange={(val) => { setDocumentType(val); setDocUploadError(''); }} options={allDocTypes.map((type) => [type, formatEnumText(type)])} />
            {requiresEmployer && <>
              <SelectField label="Previous employer" value={employmentHistoryId} onChange={(val) => { setEmploymentHistoryId(val); setDocUploadError(''); }} options={employmentRecords.map((record) => [String(record.id), String(record.company_name)])} />
              {activeDocumentType === 'employment_salary_slip' && <Field label="Salary slip period (first day of month)" type="date" value={evidencePeriod} onChange={setEvidencePeriod} />}
            </>}
            <label className="onboarding-field" style={{ gridColumn: '1 / -1' }}>
              <span>Upload document</span>
              <input
                type="file"
                className="onboarding-file-input"
                accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"
                disabled={busy || submitted || missingEmployerForEmploymentDoc}
                onChange={(event) => {
                  const file = event.target.files?.[0];
                  event.currentTarget.value = '';
                  setDocUploadError('');
                  if (!file) return;
                  if (!activeDocumentType) { setDocUploadError('Choose a document category before selecting a file.'); return; }
                  if (requiresEmployer && !employmentHistoryId) { setDocUploadError('Select the matching previous employer before uploading.'); return; }
                  void upload(activeDocumentType, file, requiresEmployer ? { employment_history_id: Number(employmentHistoryId), employment_evidence_period: evidencePeriod || undefined } : {});
                }}
              />
            </label>
            {missingEmployerForEmploymentDoc && <p role="status" className="status" style={{ gridColumn: '1 / -1' }}>
              {employmentRecords.length === 0
                ? 'No previous employer added yet. Add one in Step 7 (Work history) first, or choose a general document category above.'
                : 'Select a previous employer above to enable file upload for this employment document.'}
            </p>}
            {docUploadError && <p role="alert" className="form-error" style={{ gridColumn: '1 / -1' }}>{docUploadError}</p>}
          </div>
        </div>
      </Panel>;
    }

    return <Panel title="Onboarding status"><div className="onboarding-stage"><span>Server-authoritative stage</span><strong>{formatEnumText(snapshot.status.stage)}</strong></div>
      {snapshot.status.review_notes && <div className="review-notes"><strong>HR feedback</strong><p>{snapshot.status.review_notes}</p></div>}
      <ul className="onboarding-checklist">{onboardingSections.slice(0, 8).map((label, index) => <li key={label}><button className="text-button" disabled={!onboardingSectionUnlocked(index, passwordConfirmed, snapshot)} onClick={() => { setError(''); setNotice(''); setSection(index); }}>{label}</button></li>)}</ul>
      {snapshot.status.stage === 'profile_pending' && <button className="primary-button" disabled={busy} onClick={() => void perform('Profile stage submitted. Required policy/orientation steps are still server checked.', () => saveJson('/api/v1/onboarding/profile-submit', 'POST', {}))}>Save profile and continue</button>}
      {snapshot.status.stage === 'rejected' && <p className="form-error">This submission was rejected. Contact HR for an authorized next step; this screen cannot reopen it.</p>}
      {snapshot.status.stage === 'ready_for_review' && <button className="primary-button" disabled={busy} onClick={() => void perform('Onboarding submitted for HR review. Dashboard access remains restricted.', async () => {
        if (snapshot.classification.employment_category === 'experienced') {
          await syncLatestEmployerConfirmation();
        }
        await saveJson('/api/v1/onboarding/submit', 'POST', {});
      })}>Submit onboarding to HR</button>}
      {snapshot.status.stage === 'hr_review' && <p className="status">Your onboarding is under review. Regular employee workspace access remains server-restricted.</p>}
      {snapshot.status.stage === 'approved' && <p className="success-notice">HR approved onboarding. The backend still enforces joining-date and account eligibility before employee workspace access.</p>}
    </Panel>;
  })();

  const canAdvance = section < onboardingSections.length - 1
    && onboardingSectionUnlocked(section + 1, passwordConfirmed, snapshot);
  const nextSectionBlocker = section < onboardingSections.length - 1
    ? onboardingSectionBlocker(section + 1, passwordConfirmed, snapshot)
    : null;

  return <div className="onboarding-page"><div className="hero compact"><div><div className="hero-kicker">Secure onboarding</div><h1>Candidate journey</h1><p>Follow each guided step: reset or confirm password, accept company policies, watch the full HR video, and submit your onboarding details to unlock your dashboard.</p></div></div>
    <div className="onboarding-progress"><div className="onboarding-stage"><span>Server status</span><strong>{formatEnumText(snapshot.status.stage)}</strong></div>
      <div className="onboarding-tabs" role="tablist" aria-label="Onboarding sections">{onboardingSections.map((label, index) => {
        const unlocked = onboardingSectionUnlocked(index, passwordConfirmed, snapshot);
        return <button key={label} type="button" role="tab" aria-selected={index === section} className={index === section ? 'active' : ''} disabled={!unlocked} onClick={() => { if (unlocked) { setError(''); setNotice(''); setSection(index); } }}>{index + 1}. {label}</button>;
      })}</div>
    </div>
    {nextSectionBlocker && section < onboardingSections.length - 1 && <p className="status onboarding-next-requirement" role="status">Next section locked: {nextSectionBlocker}</p>}
    {error && <p className="form-error" role="alert">{error}</p>}{notice && <p className="success-notice" role="status">{notice}</p>}
    {sectionBody}
    <div className="onboarding-actions"><button type="button" className="secondary-button" disabled={section === 0} onClick={() => { setError(''); setNotice(''); setSection(Math.max(0, section - 1)); }}>Previous</button>
      <button type="button" className="secondary-button" disabled={!canAdvance} onClick={() => { if (canAdvance) { setError(''); setNotice(''); setSection(section + 1); } }}>Next section</button>
      <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Saved progress reloaded.', async () => {
        setPersonalDraft(null);
        setAddressesDraft(null);
        setClassificationDraft(null);
        await client.refetchQueries({ queryKey: ['candidate-onboarding', employeeId], exact: true });
        await client.invalidateQueries({ queryKey: ['onboarding-status'] });
      }, false)}>{busy ? 'Reloading…' : 'Reload saved progress'}</button>
    </div>
  </div>;
}

function HrOnboarding({ role }: { role: string }) {
  const client = useQueryClient(); const canProvision = role === 'HR' || role === 'Admin';
  const queue = useQuery({ queryKey: ['onboarding-review-queue'], queryFn: loadReviewQueue, enabled: canProvision, staleTime: 0 });
  const catalogs = useQuery({ queryKey: ['onboarding-provisioning-catalogs'], enabled: canProvision, queryFn: async () => {
    const [departments, designations, offices, teams, employees] = await Promise.all([
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/departments?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/designations?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/offices?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/teams?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/employee-directory?reporting_manager_eligible=1&per_page=100'),
    ]);
    return { departments: departments.data, designations: designations.data, offices: offices.data, teams: teams.data, employees: employees.data };
  }});
  const [selected, setSelected] = useState<number | null>(null); const details = useQuery({ queryKey: ['onboarding-review-details', selected], queryFn: () => loadReviewDetails(selected!), enabled: selected !== null, staleTime: 0 });
  const emptyProvisioningForm = () => ({ full_name: '', easy_timepro_id: '', official_email: '', mobile_number: '', department_id: '', designation_id: '', office_id: '', reporting_manager_employee_id: '', team_id: '', joining_date: '', pre_onboarding_date: '', employment_type: 'Full-time' });
  const [form, setForm] = useState<RecordValue>(emptyProvisioningForm);
  const [provisionErrors, setProvisionErrors] = useState<Record<string, string[]>>({});
  const [pendingRecovery, setPendingRecovery] = useState<{ invitationId: number; email: string } | null>(null);
  const [issuedActivation, setIssuedActivation] = useState<{ invitationId: number; code: string; employeeName: string; employeeNumber: string; email: string } | null>(null);
  const [decision, setDecision] = useState('correction_required'); const [notes, setNotes] = useState(''); const [error, setError] = useState(''); const [notice, setNotice] = useState(''); const [busy, setBusy] = useState(false);
  const submissionLock = useRef(false);
  const c = catalogs.data;
  async function perform(label: string, action: () => Promise<unknown>, refresh = true, captureProvisionErrors = false) {
    if (submissionLock.current) return;
    submissionLock.current = true;
    setBusy(true); setError(''); setNotice('');
    try { await action(); if (refresh) { await client.invalidateQueries({ queryKey: ['onboarding-review-queue'] }); await client.invalidateQueries({ queryKey: ['onboarding-review-details'] }); }
      setNotice(label);
    } catch (failure) {
      if (captureProvisionErrors && failure instanceof ApiError && failure.code === 'invitation_delivery_failed') {
        setProvisionErrors(failure.errors ?? {});
        const failureData = failure.data;
        const activationCode = typeof failureData?.activation_code === 'string' ? failureData.activation_code : '';
        const email = form.official_email.trim() || issuedActivation?.email || pendingRecovery?.email || '';
        if (activationCode) {
          setIssuedActivation((current) => ({
            invitationId: Number(failureData?.invitation_id ?? 0),
            code: activationCode,
            employeeName: form.full_name.trim() || current?.employeeName || 'Employee',
            employeeNumber: typeof failureData?.employee_number === 'string' ? failureData.employee_number : current?.employeeNumber || '',
            email,
          }));
          setError('');
          setNotice(activationCodeSuccessNotice(email, 'inline'));
        } else {
          setError(errorText(failure));
        }
        if (failureData?.invitation_id) {
          setPendingRecovery((current) => ({ invitationId: Number(failureData.invitation_id), email: form.official_email.trim() || current?.email || '' }));
          setForm(emptyProvisioningForm());
          void client.invalidateQueries({ queryKey: ['employee-invitations'] });
        }
      } else {
        setError(errorText(failure));
        if (captureProvisionErrors && failure instanceof ApiError) {
          setProvisionErrors(failure.errors ?? {});
        }
      }
    }
    finally { submissionLock.current = false; setBusy(false); }
  }
  if (!canProvision) return <Panel title="Onboarding management"><p role="alert" className="form-error">HR onboarding management requires an authorized HR/Admin workspace. Backend permissions remain authoritative.</p></Panel>;

  return <div className="onboarding-page"><div className="hero compact"><div><div className="hero-kicker">{role === 'Admin' ? 'Admin workspace' : 'HR workspace'}</div><h1>Candidate onboarding</h1><p>Provision invitations and review submitted employee forms and private documents within your authorized scope.</p></div></div>
    {error && <p role="alert" className="form-error">{error}</p>}{notice && <p role="status" className="success-notice">{notice}</p>}
    {issuedActivation && <Panel title="One-time employee activation code">
      <div className="invitation-identity-grid">
        <div><span>Employee</span><strong>{issuedActivation.employeeName}</strong></div>
        <div><span>Employee ID (easy TimePro ID)</span><strong>{issuedActivation.employeeNumber || 'See employee record'}</strong></div>
        <div><span>Official email</span><strong>{issuedActivation.email || '—'}</strong></div>
      </div>
      <InvitationActivationCode key={issuedActivation.invitationId} code={issuedActivation.code} />
    </Panel>}
    {pendingRecovery && <Panel title="Pending invitation delivery recovery"><p className="form-note">Pending account created{pendingRecovery.email ? ` for ${pendingRecovery.email}` : ''}. Use the code above with the official email, or reissue to create a fresh code and invalidate the current one.</p><div className="onboarding-actions"><button className="primary-button" type="button" disabled={busy} onClick={() => void perform('Invitation reissued. The new activation code is shown above.', async () => { const response = await api<{ data?: unknown }>(`/api/v1/employee-invitations/${pendingRecovery.invitationId}/reissue`, { method: 'POST', body: '{}' }); const issued = response.data && typeof response.data === 'object' ? response.data as Record<string, unknown> : {}; if (typeof issued.activation_code === 'string') setIssuedActivation({ invitationId: Number(issued.id ?? 0), code: issued.activation_code, employeeName: issuedActivation?.employeeName ?? 'Employee', employeeNumber: issuedActivation?.employeeNumber ?? '', email: pendingRecovery.email }); setPendingRecovery(null); await client.invalidateQueries({ queryKey: ['employee-invitations'] }); }, false, true)}>{busy ? 'Reissuing…' : 'Reissue invitation'}</button><button className="secondary-button" type="button" disabled={busy} onClick={() => void perform('Pending invitation cancelled.', async () => { await api(`/api/v1/employee-invitations/${pendingRecovery.invitationId}/cancel`, { method: 'POST', body: '{}' }); setPendingRecovery(null); setIssuedActivation((current) => current?.invitationId === pendingRecovery.invitationId ? null : current); await client.invalidateQueries({ queryKey: ['employee-invitations'] }); }, false)}>Cancel invitation</button></div></Panel>}
    <Panel title="Provision and invite a candidate">{catalogs.isPending ? <p role="status" className="dashboard-empty">Loading authorized organization records…</p> : catalogs.isError || !c ? <p role="alert" className="form-error">Organization data could not be verified. No invitation was created.</p> : <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); setProvisionErrors({});
      const payload = buildEmployeeProvisioningPayload(form);
      void perform('Candidate provisioned. Invitation email delivery succeeded.', async () => {
        const result = await provisionEmployee(payload);
        if (result.invitation_delivery_status !== 'sent') throw new Error('The server did not confirm invitation delivery.');
        if (typeof result.activation_code === 'string') setIssuedActivation({ invitationId: Number(result.invitation_id ?? 0), code: result.activation_code, employeeName: String(result.full_name ?? form.full_name), employeeNumber: String(result.employee_number ?? ''), email: String(result.official_email ?? form.official_email) });
        setForm(emptyProvisioningForm());
        await Promise.all([
          client.invalidateQueries({ queryKey: ['onboarding-provisioning-catalogs'] }),
          client.invalidateQueries({ queryKey: ['role-panels'] }),
          client.invalidateQueries({ queryKey: ['role-dashboard'] }),
          client.invalidateQueries({ queryKey: ['provision-catalog'] }),
        ]);
      }, false, true);
    }}>
      <Field label="Candidate full name" value={form.full_name} onChange={(value) => setForm({ ...form, full_name: value })} required maxLength={255} error={provisionErrors.full_name?.[0]} />
      <Field label="easy TimePro ID (becomes the HRMS Employee ID)" value={form.easy_timepro_id} onChange={(value) => setForm({ ...form, easy_timepro_id: value.trimStart() })} required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]{0,31}" placeholder="Exactly as in easy TimePro, e.g. 1001" error={provisionErrors.easy_timepro_id?.[0]} />
      <Field label="Official email" type="email" value={form.official_email} onChange={(value) => setForm({ ...form, official_email: value })} required maxLength={254} error={provisionErrors.official_email?.[0]} />
      <Field label="Mobile number" type="tel" maxLength={10} pattern="[0-9]{10}" placeholder="10-digit mobile number" value={form.mobile_number} onChange={(value) => setForm({ ...form, mobile_number: value.replace(/\D/g, '').slice(0, 10) })} required error={provisionErrors.mobile_number?.[0]} />
      <SelectField label="Department" value={form.department_id} onChange={(value) => setForm((current) => changeProvisioningDepartment(current, value))} required options={activeProvisioningRows(c.departments).map((row) => [String(row.id), String(row.name)])} error={provisionErrors.department_id?.[0]} />
      <SelectField label="Designation" value={form.designation_id} onChange={(value) => setForm({ ...form, designation_id: value })} required options={provisioningDesignations(c.designations, form.department_id).map((row) => [String(row.id), String(row.name)])} error={provisionErrors.designation_id?.[0]} />
      <SelectField label="Office" value={form.office_id} onChange={(value) => setForm((current) => changeProvisioningOffice(current, value, c.teams))} required options={activeProvisioningRows(c.offices).map((row) => [String(row.id), `${String(row.name)}${row.city ? ` · ${String(row.city)}` : ''}`])} error={provisionErrors.office_id?.[0]} />
      <SelectField label="Reporting manager" value={form.reporting_manager_employee_id} onChange={(value) => setForm({ ...form, reporting_manager_employee_id: value })} required options={c.employees.map((row) => [String(row.id), `${String(row.name)} · ${String(row.employee_number)}`])} error={provisionErrors.reporting_manager_employee_id?.[0]} />
      <SelectField label="Team" value={form.team_id} onChange={(value) => setForm({ ...form, team_id: value })} options={provisioningTeams(c.teams, form.department_id, form.office_id).map((row) => [String(row.id), String(row.name)])} error={provisionErrors.team_id?.[0]} />
      <Field label="Joining date" type="date" value={form.joining_date} onChange={(value) => setForm({ ...form, joining_date: value })} required error={provisionErrors.joining_date?.[0]} />
      <Field label="Pre-onboarding date" type="date" value={form.pre_onboarding_date} onChange={(value) => setForm({ ...form, pre_onboarding_date: value })} required max={form.joining_date || undefined} error={provisionErrors.pre_onboarding_date?.[0]} />
      <SelectField label="Employment type" value={form.employment_type} onChange={(value) => setForm({ ...form, employment_type: value })} options={employeeEmploymentTypeOptions.map((value) => [value, value])} required error={provisionErrors.employment_type?.[0]} />
      <button className="primary-button" disabled={busy}>{busy ? 'Submitting…' : 'Create candidate and send invitation'}</button>
      <p className="status">Invitation delivery is completed only by the backend mail service. If mail configuration or delivery is unavailable, the API will return an error and the account will remain pending.</p>
    </form>}</Panel>
    <Panel title="Submitted onboarding review queue">{queue.isPending ? <p role="status" className="dashboard-empty">Loading scoped review queue…</p> : queue.isError ? <div><p role="alert" className="form-error">Review queue is unavailable or not authorized.</p><button className="secondary-button" type="button" onClick={() => void queue.refetch()}>Retry</button></div>
      : queue.data?.data.length ? queue.data.data.map((candidate) => <div className="onboarding-record" key={String(candidate.employee_id)}><strong>{String(candidate.employee_name)} · {String(candidate.employee_number)}</strong>
        <span>Submission {String(candidate.submission_version)} · {candidate.submitted_at_utc ? formatTimestamp(String(candidate.submitted_at_utc)) : 'Recently submitted'}</span>
        <button className="secondary-button" type="button" onClick={() => setSelected(Number(candidate.employee_id))}>Review details</button>
      </div>) : <p className="dashboard-empty">No submissions are currently assigned to this authorized review scope.</p>}</Panel>
    {selected !== null && <Panel title="Candidate review details">{details.isPending ? <p role="status" className="dashboard-empty">Loading scoped candidate record…</p> : details.isError ? <p role="alert" className="form-error">Details are unavailable or outside your review scope.</p> : details.data ? <>
      <CandidateReviewSummary details={details.data} />
      <h3>Authorized documents</h3><div className="document-row-list">{Array.isArray(details.data.documents) && (details.data.documents as DocumentItem[]).map((doc) => <div className="document-row" key={doc.id}><span>{formatEnumText(doc.document_type)} · {formatEnumText(doc.verification_status)}</span>
        <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Protected document opened in a private, audited download.', async () => { const blob = await apiBlob(`/api/v1/employees/${selected}/documents/${doc.id}/download`); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click(); window.setTimeout(() => URL.revokeObjectURL(url), 60_000); }, false)}>Open private document</button></div>)}</div>
      <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); void perform('Review decision saved. The candidate remains restricted until server eligibility allows access.', () => reviewOnboarding(selected, decision, notes)); }}>
        <SelectField label="Review decision" value={decision} onChange={setDecision} options={[["approved", "Approve"], ["correction_required", "Request corrections"], ["rejected", "Reject"]]} required />
        <label className="onboarding-field">Review notes<textarea value={notes} onChange={(event) => setNotes(event.target.value)} rows={4} required={decision !== 'approved'} maxLength={2000} /></label>
        <button className="primary-button" disabled={busy || (decision !== 'approved' && !notes.trim())}>{busy ? 'Saving…' : 'Record review decision'}</button>
        <button type="button" className="text-button" onClick={() => setSelected(null)}>Close review</button>
      </form>
    </> : null}</Panel>}
  </div>;
}

export function CandidateReviewSummary({ details }: { details: Record<string, unknown> }) {
  const emp = details.employee && typeof details.employee === 'object' ? details.employee as Record<string, unknown> : null;
  const sub = details.submission && typeof details.submission === 'object' ? details.submission as Record<string, unknown> : null;
  const personal = details.personal_information && typeof details.personal_information === 'object' ? details.personal_information as Record<string, unknown> : null;
  const addresses = Array.isArray(details.addresses) ? details.addresses as Array<Record<string, unknown>> : [];
  const contacts = Array.isArray(details.emergency_contacts) ? details.emergency_contacts as Array<Record<string, unknown>> : [];
  const education = Array.isArray(details.education_records) ? details.education_records as Array<Record<string, unknown>> : [];
  const employment = Array.isArray(details.employment_history) ? details.employment_history as Array<Record<string, unknown>> : [];
  const policies = Array.isArray(details.policy_acceptances) ? details.policy_acceptances as Array<Record<string, unknown>> : [];
  const orientation = details.orientation && typeof details.orientation === 'object' ? details.orientation as Record<string, unknown> : null;
  const history = Array.isArray(details.submission_history) ? details.submission_history as Array<Record<string, unknown>> : [];
  const teams = emp && Array.isArray(emp.teams) ? emp.teams as Array<Record<string, unknown>> : [];
  const managers = emp && Array.isArray(emp.reporting_managers) ? emp.reporting_managers as Array<Record<string, unknown>> : [];

  return <div className="review-detail">
    <section className="review-section review-profile-section">
      <div className="review-profile-heading"><div><p className="review-kicker">Employee profile</p><h4>{String(emp?.name ?? 'Employee')}</h4><p>{String(emp?.employee_number ?? 'Employee ID unavailable')} · {String(emp?.official_email ?? 'Official email not provided')}</p></div><span className="review-version-badge">Submission v{String(sub?.version ?? '—')}</span></div>
      <ReviewFieldGrid record={emp} fields={REVIEW_EMPLOYEE_FIELDS} />
      <div className="review-assignment-grid">
        <div><span>Teams</span><strong>{teams.length ? teams.map((team) => `${String(team.name ?? 'Team')}${team.membership_type ? ` · ${formatEnumText(String(team.membership_type))}` : ''}`).join(', ') : 'No team assigned'}</strong></div>
        <div><span>Reporting manager</span><strong>{managers.length ? managers.map((manager) => `${String(manager.name ?? 'Manager')}${manager.employee_number ? ` · ${String(manager.employee_number)}` : ''}`).join(', ') : 'Not assigned'}</strong></div>
      </div>
      <p className="review-submitted-at">Submitted {sub?.submitted_at_utc ? formatTimestamp(String(sub.submitted_at_utc)) : 'time unavailable'} · Status: {formatEnumText(String(sub?.status ?? 'submitted'))}</p>
      {typeof sub?.review_notes === 'string' && sub.review_notes !== '' && <p className="review-notes-callout"><strong>Latest reviewer notes:</strong> {sub.review_notes}</p>}
    </section>
    <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">01 · Personal</p><h4>Personal information</h4></div></div><ReviewFieldGrid record={personal} fields={REVIEW_PERSONAL_FIELDS} /></section>
    <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">02 · Address history</p><h4>Addresses</h4></div><span>{addresses.length} record{addresses.length === 1 ? '' : 's'}</span></div>{addresses.length === 0 ? <p className="review-empty">No address records were submitted.</p> : addresses.map((address, index) => <article className="review-record-card" key={String(address.id ?? index)}><h5>{formatEnumText(String(address.address_type ?? 'Address'))} address</h5><ReviewFieldGrid record={address} fields={REVIEW_ADDRESS_FIELDS} /></article>)}</section>
    <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">03 · Emergency</p><h4>Emergency contacts</h4></div><span>{contacts.length} record{contacts.length === 1 ? '' : 's'}</span></div>{contacts.length === 0 ? <p className="review-empty">No emergency contacts were submitted.</p> : contacts.map((contact, index) => <article className="review-record-card" key={String(contact.id ?? index)}><h5>{String(contact.contact_name ?? 'Contact')}</h5><ReviewFieldGrid record={contact} fields={REVIEW_CONTACT_FIELDS} /></article>)}</section>
    <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">04 · Qualifications</p><h4>Education</h4></div><span>{education.length} record{education.length === 1 ? '' : 's'}</span></div>{education.length === 0 ? <p className="review-empty">No education records were submitted.</p> : education.map((record, index) => <article className="review-record-card" key={String(record.id ?? index)}><h5>{String(record.qualification ?? 'Qualification')}{record.institution ? ` · ${String(record.institution)}` : ''}</h5><ReviewFieldGrid record={record} fields={REVIEW_EDUCATION_FIELDS} /></article>)}</section>
    <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">05 · Experience</p><h4>Employment history</h4></div><span>{employment.length} record{employment.length === 1 ? '' : 's'}</span></div>{employment.length === 0 ? <p className="review-empty">No prior employment records were submitted.</p> : employment.map((job, index) => <article className="review-record-card" key={String(job.id ?? index)}><h5>{String(job.company_name ?? 'Employer')}{job.designation ? ` · ${String(job.designation)}` : ''}</h5><ReviewFieldGrid record={job} fields={REVIEW_EMPLOYMENT_FIELDS} /></article>)}<p className="review-privacy-note">Payroll and bank-account values remain in their separately permissioned review workflow.</p></section>
    <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">06 · Acknowledgements</p><h4>Company policies</h4></div><span>{policies.length} accepted</span></div>{policies.length === 0 ? <p className="review-empty">No policy acceptance records were found for this submission.</p> : policies.map((policy, index) => <article className="review-record-card review-policy-record" key={`${String(policy.policy_type ?? 'policy')}:${String(policy.version ?? index)}`}><h5>{String(policy.title ?? formatFieldLabel(String(policy.policy_type ?? 'Policy')))} · v{String(policy.version ?? '—')}</h5><ReviewFieldGrid record={policy} fields={REVIEW_POLICY_FIELDS} /></article>)}</section>
    <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">07 · Orientation</p><h4>Policy video progress</h4></div></div>{orientation ? <ReviewFieldGrid record={orientation} fields={REVIEW_ORIENTATION_FIELDS} /> : <p className="review-empty">No orientation progress record was saved.</p>}</section>
    {history.length > 0 && <section className="review-section"><div className="review-section-heading"><div><p className="review-kicker">Record history</p><h4>Submission and review timeline</h4></div></div><div className="review-history-list">{history.map((entry, index) => <article className="review-history-item" key={String(entry.version ?? index)}><strong>Submission v{String(entry.version ?? '—')} · {formatEnumText(String(entry.status ?? 'submitted'))}</strong><span>Submitted {entry.submitted_at_utc ? formatTimestamp(String(entry.submitted_at_utc)) : '—'}{entry.reviewed_at_utc ? ` · Reviewed ${formatTimestamp(String(entry.reviewed_at_utc))}` : ''}{entry.reviewer_name ? ` · ${String(entry.reviewer_name)}` : ''}</span>{typeof entry.review_notes === 'string' && entry.review_notes !== '' && <p>{entry.review_notes}</p>}</article>)}</div></section>}
  </div>;
}

/**
 * Review-screen allowlists: only these fields may render, per section.
 * Anything else the API returns — internal ids, document ids, sort
 * order, tracking state, future/raw fields — never reaches the screen,
 * even if the backend payload grows. Headings above each grid already
 * show name/employee number/official email, address type, contact name,
 * qualification/institution, company/designation and policy title/version.
 */
const REVIEW_EMPLOYEE_FIELDS = [
  'joining_date', 'pre_onboarding_date', 'employment_type',
  'employment_category', 'status', 'department', 'designation', 'office',
  'office_city', 'office_state', 'declared_experience_years',
  'declared_experience_months', 'previous_employer_count',
] as const;
const REVIEW_PERSONAL_FIELDS = [
  'father_name', 'mother_name', 'date_of_birth', 'gender', 'personal_email',
  'mobile_number', 'alternate_number',
] as const;
const REVIEW_ADDRESS_FIELDS = [
  'line_1', 'line_2', 'locality', 'city', 'district', 'state', 'postal_code',
  'country_code', 'verification_status',
] as const;
const REVIEW_CONTACT_FIELDS = [
  'relationship', 'phone_number', 'alternate_phone_number', 'is_primary',
] as const;
const REVIEW_EDUCATION_FIELDS = [
  'course', 'board_or_university', 'passing_year', 'score_type', 'score_value',
  'score_max', 'specialization', 'qualification_status', 'verification_status',
] as const;
const REVIEW_EMPLOYMENT_FIELDS = [
  'company_address', 'joined_on', 'left_on', 'department',
  'reporting_manager_name', 'reporting_manager_email', 'reporting_manager_phone',
  'experience_kind',
] as const;
const REVIEW_POLICY_FIELDS = ['mandatory', 'scrolled_to_end_at_utc', 'accepted_at_utc'] as const;
const REVIEW_ORIENTATION_FIELDS = [
  'watched_seconds', 'duration_seconds', 'completed_at_utc', 'last_watched_at_utc',
] as const;

function ReviewFieldGrid({ record, fields: allowedFields }: {
  record: Record<string, unknown> | null | undefined;
  fields: readonly string[];
}) {
  const fields = record
    ? allowedFields
      .filter((key) => key in record)
      // Scalar values only: a nested object/array under an allowlisted
      // key is never dumped raw onto the review screen.
      .filter((key) => record[key] === null || ['string', 'number', 'boolean'].includes(typeof record[key]))
      .map((key) => [key, record[key]] as const)
    : [];
  return fields.length === 0 ? <p className="review-empty">No values were provided for this section.</p> : <dl className="review-field-grid">{fields.map(([key, value]) => <div className="review-field" key={key}><dt>{formatFieldLabel(key)}</dt><dd>{formatReviewValue(value, key)}</dd></div>)}</dl>;
}

function formatReviewValue(value: unknown, key: string): string {
  if (value === null || value === undefined || value === '') return 'Not provided';
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  if (typeof value === 'string') {
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return formatDateOnly(value);
    if (/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/.test(value)) return formatTimestamp(value);
    if (key.endsWith('_status') || key.endsWith('_type') || ['gender', 'country_code'].includes(key)) return formatEnumText(value);
    return value;
  }
  if (typeof value === 'number') return String(value);
  return 'Not provided';
}

export function OnboardingWorkflow({ role, employeeId, mode }: Props) {
  if (mode !== 'candidate' && (role === 'HR' || role === 'Admin')) return <HrOnboarding role={role} />;
  if (employeeId === null) return <Panel title="Onboarding unavailable"><p role="alert" className="form-error">No employee identity is linked to this authenticated account.</p></Panel>;
  return <CandidateOnboarding employeeId={employeeId} />;
}
