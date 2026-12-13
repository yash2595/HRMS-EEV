import { useEffect, useRef, useState } from 'react';

// How long the name-only card stays up when there is no greeting audio
// (or the audio cannot be played). Never a synthetic voice: no audio means
// the card only, then the video.
export const GREETING_NAME_ONLY_TIMEOUT_MS = 3000;
// Short beat after the greeting finishes before the video takes over, so the
// candidate sees the card complete instead of a hard cut.
const GREETING_ADVANCE_DELAY_MS = 600;

type OrientationGreetingProps = {
  candidateName: string;
  audioUrl: string | null;
  audioMissing?: boolean;
  onDone: () => void;
};

/**
 * Personal greeting pre-roll, shown before the orientation video starts.
 *
 * State machine: greeting -> (audio `ended` | 3s timeout when no/unplayable
 * audio) -> finished -> video. The "Continue to video" button stays disabled
 * until `finished`; it is a manual advance only, the card also advances on
 * its own 600ms after finishing. A failed audio file shows a non-blocking
 * note and falls back to the timed advance — the flow is never hard-blocked
 * on a bad clip.
 *
 * The <audio> is rendered with preload="auto" as soon as this component
 * mounts (i.e. as soon as the orientation data is on screen), so the clip
 * is already buffered when the candidate reaches it.
 */
export function OrientationGreeting({ candidateName, audioUrl, audioMissing = false, onDone }: OrientationGreetingProps) {
  const audioRef = useRef<HTMLAudioElement | null>(null);
  const doneRef = useRef(false);
  const [finished, setFinished] = useState(false);
  const [audioFailed, setAudioFailed] = useState(false);
  const hasAudio = Boolean(audioUrl) && !audioMissing;

  const advanceNow = () => {
    if (doneRef.current) return;
    doneRef.current = true;
    onDone();
  };

  // No audio (or the clip failed): timed advance only.
  useEffect(() => {
    if (hasAudio && !audioFailed) return;
    const timer = window.setTimeout(() => setFinished(true), GREETING_NAME_ONLY_TIMEOUT_MS);
    return () => window.clearTimeout(timer);
  }, [hasAudio, audioFailed]);

  // Try to play as soon as the element mounts. The candidate has already
  // interacted with the page by reaching this step; if the browser still
  // blocks autoplay, fall back to the timed advance instead of stalling.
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

  // Once the greeting is finished, advance to the video on a short delay.
  useEffect(() => {
    if (!finished) return;
    const timer = window.setTimeout(advanceNow, GREETING_ADVANCE_DELAY_MS);
    return () => window.clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [finished]);

  return (
    <div className="onboarding-stage" role="region" aria-label="Personal greeting">
      <h3 className="data-card-title">Welcome, {candidateName}</h3>
      <p className="status">A short personal greeting before your orientation video begins.</p>
      {hasAudio && (
        <audio
          ref={audioRef}
          src={audioUrl ?? undefined}
          preload="auto"
          onEnded={() => setFinished(true)}
          onError={() => setAudioFailed(true)}
        />
      )}
      {audioFailed && (
        <p className="form-note" role="status">The greeting audio could not be played — continuing to the video.</p>
      )}
      {!hasAudio && !audioFailed && (
        <p className="status">Your orientation video will start shortly.</p>
      )}
      <div className="onboarding-actions">
        <button type="button" className="primary-button" disabled={!finished} onClick={advanceNow}>
          Continue to video
        </button>
      </div>
    </div>
  );
}
