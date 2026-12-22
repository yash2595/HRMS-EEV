import { useEffect, useRef, useState } from 'react';

// How long the name-only greeting page stays before "Start Video" unlocks
// when there is no greeting audio (or the audio cannot be played). Never a
// synthetic voice: no audio means the premium name card only.
export const GREETING_NAME_ONLY_TIMEOUT_MS = 3000;
// Stall guard: audio that neither ends nor errors must never hang the flow.
export const GREETING_STALL_TIMEOUT_MS = 15000;

type OrientationGreetingProps = {
  candidateName: string;
  designation?: string | null;
  audioUrl: string | null;
  audioMissing?: boolean;
  /** Duration of the common orientation video, shown as an info chip. */
  videoDurationSeconds?: number | null;
  onDone: () => void;
};

function formatDuration(totalSeconds?: number | null): string | null {
  if (!totalSeconds || !Number.isFinite(totalSeconds) || totalSeconds <= 0) return null;
  const minutes = Math.round(totalSeconds / 60);
  if (minutes < 1) return 'Under 1 minute';
  return `About ${minutes} minute${minutes === 1 ? '' : 's'}`;
}

/**
 * Premium orientation greeting page — the FIRST screen of the orientation
 * step (Director Sir's flow, confirmed by Yash 2026-12-17):
 *
 *   1. Greeting page: candidate name + designation, auto-fetched from the
 *      profile by the server (HR never types names), with the personal
 *      greeting audio when one is configured.
 *   2. "Start Video" button: the common orientation video (same for every
 *      employee) starts ONLY when the candidate clicks it. There is no
 *      auto-advance — the page waits for the candidate.
 *   3. The video itself is non-skippable (server-verified watch progress in
 *      OrientationVideoPlayer / the progress endpoint); this page only
 *      gates its start.
 *
 * "Start Video" stays disabled while the greeting audio is playing (or for
 * the short name-only beat when there is no audio), so the greeting cannot
 * be skipped past. A failed/blocked audio clip shows a non-blocking note
 * plus a "Play greeting" button and still unlocks Start on the timed
 * fallback — the flow is never hard-blocked on a bad clip.
 */
export function OrientationGreeting({
  candidateName,
  designation = null,
  audioUrl,
  audioMissing = false,
  videoDurationSeconds = null,
  onDone,
}: OrientationGreetingProps) {
  const audioRef = useRef<HTMLAudioElement | null>(null);
  const doneRef = useRef(false);
  const [finished, setFinished] = useState(false);
  const [audioFailed, setAudioFailed] = useState(false);
  const [audioPlaying, setAudioPlaying] = useState(false);
  const hasAudio = Boolean(audioUrl) && !audioMissing;
  const durationLabel = formatDuration(videoDurationSeconds);

  const startVideo = () => {
    if (doneRef.current || !finished) return;
    doneRef.current = true;
    onDone();
  };

  // No audio (or the clip failed): timed unlock only. With audio, a stall
  // guard still unlocks so a hung clip can never block orientation. The
  // unlock only ENABLES the button — starting the video is always the
  // candidate's click.
  useEffect(() => {
    if (finished) return;
    const wait = hasAudio && !audioFailed ? GREETING_STALL_TIMEOUT_MS : GREETING_NAME_ONLY_TIMEOUT_MS;
    const timer = window.setTimeout(() => setFinished(true), wait);
    return () => window.clearTimeout(timer);
  }, [hasAudio, audioFailed, finished]);

  // Try to play the greeting as soon as the page mounts. The candidate has
  // already interacted with the page by reaching this step; if the browser
  // still blocks autoplay, offer "Play greeting" and fall back to the timed
  // unlock instead of stalling.
  useEffect(() => {
    const el = audioRef.current;
    if (!hasAudio || !el) return;
    let cancelled = false;
    try {
      const result = el.play();
      if (result && typeof result.catch === 'function') {
        result.catch(() => { if (!cancelled) setAudioFailed(true); });
      }
    } catch {
      setAudioFailed(true);
    }
    return () => { cancelled = true; };
  }, [hasAudio]);

  const playGreeting = () => {
    const el = audioRef.current;
    if (!el) return;
    setAudioFailed(false);
    setFinished(false);
    try {
      el.currentTime = 0;
      const result = el.play();
      if (result && typeof result.catch === 'function') {
        result.catch(() => setAudioFailed(true));
      }
    } catch {
      setAudioFailed(true);
    }
  };

  const greetingStatus = audioPlaying
    ? 'Playing your personal greeting…'
    : finished
      ? 'Your orientation video is ready when you are.'
      : hasAudio && !audioFailed
        ? 'A short personal greeting before your orientation video begins.'
        : 'Your orientation video will be ready in a moment.';

  return (
    <div className="orientation-greeting" role="region" aria-label="Orientation greeting">
      <div className="orientation-greeting-glow orientation-greeting-glow-a" aria-hidden="true" />
      <div className="orientation-greeting-glow orientation-greeting-glow-b" aria-hidden="true" />
      <div className="orientation-greeting-grid" aria-hidden="true" />

      <div className="orientation-greeting-inner">
        <div className="orientation-greeting-brand">
          <span className="orientation-greeting-logo" aria-hidden="true">E2V</span>
          <span className="orientation-greeting-brand-text">
            <strong>E2V Workforce</strong>
            <span>Employee Orientation</span>
          </span>
        </div>

        <ol className="orientation-greeting-steps" aria-label="Orientation steps">
          <li className="is-current" aria-current="step"><span>1</span>Greeting</li>
          <li><span>2</span>Orientation video</li>
          <li><span>3</span>Acknowledgement</li>
        </ol>

        <p className="orientation-greeting-eyebrow">Welcome to the team</p>
        <h3 className="orientation-greeting-title">
          Welcome,{' '}
          <span className="orientation-greeting-name" aria-label={candidateName}>
            {candidateName.split('').map((letter, index) => (
              <span
                key={`${letter}-${index}`}
                aria-hidden="true"
                style={{ animationDelay: `${index * 45}ms` }}
              >
                {letter === ' ' ? '\u00A0' : letter}
              </span>
            ))}
          </span>
          {designation ? <span className="orientation-greeting-designation">{designation}</span> : null}
        </h3>
        <p className="orientation-greeting-subtitle">
          We are glad you are here. Your orientation begins with one common
          video for every new team member — how we work, our policies, and
          your first steps at E2V.
        </p>

        <ul className="orientation-greeting-chips">
          {durationLabel && <li>{durationLabel}</li>}
          <li>Same video for everyone</li>
          <li>Watch fully — skipping is off</li>
          <li>Progress is saved automatically</li>
        </ul>

        {hasAudio && (
          <audio
            ref={audioRef}
            src={audioUrl ?? undefined}
            preload="auto"
            onPlay={() => setAudioPlaying(true)}
            onPause={() => setAudioPlaying(false)}
            onEnded={() => { setAudioPlaying(false); setFinished(true); }}
            onError={() => { setAudioPlaying(false); setAudioFailed(true); }}
          />
        )}

        <p className="orientation-greeting-status" role="status" aria-live="polite">
          {greetingStatus}
        </p>
        {audioFailed && (
          <p className="orientation-greeting-note" role="status">
            The greeting audio could not be played automatically.
            {hasAudio && (
              <>
                {' '}
                <button type="button" className="orientation-greeting-link" onClick={playGreeting}>
                  Play greeting
                </button>
              </>
            )}
          </p>
        )}

        <div className="orientation-greeting-actions">
          <button
            type="button"
            className="orientation-greeting-start"
            disabled={!finished}
            onClick={startVideo}
          >
            <span className="orientation-greeting-play" aria-hidden="true" />
            Start Video
          </button>
          <span className="orientation-greeting-hint">
            {finished
              ? 'The video starts only when you press Start Video.'
              : 'Start Video unlocks as soon as your greeting finishes.'}
          </span>
        </div>
      </div>
    </div>
  );
}
