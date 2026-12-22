import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ApiError, api } from './api';
import {
  ALLOWED_ORIENTATION_SPEEDS,
  clampPlaybackRate,
  clampSeekTarget,
  enqueueBoundedHeartbeat,
  formatOrientationClock,
  type OrientationHeartbeatPayload,
  type SegmentRange,
} from './orientationPlayer';

type OrientationPlayerProps = {
  videoUrl: string;
  durationSeconds: number;
  maxPlaybackRate: number;
  minPlaybackRate?: number;
  initialVerifiedPosition: number;
  initialWatchedSegments?: SegmentRange[];
  initialCoveragePct?: number;
  captions?: Array<{ lang: string; label: string; url: string }>;
  onCompleted: () => void;
  onProgressSync?: (verifiedUpTo: number, coveragePct: number) => void;
};

type SessionStartResponse = {
  data: {
    session_id: string;
    token: string;
    allowed_max_position: number;
    verified_up_to: number;
    resume_at: number;
    next_seq: number;
    watched_segments: SegmentRange[];
    coverage_pct: number;
    remaining_ranges: SegmentRange[];
    completed: boolean;
  };
};

type HeartbeatResponse = {
  data: {
    ack: boolean;
    action?: 'CONTINUE' | 'PAUSE' | 'REWIND_TO' | 'ATTENTION_CHECK' | 'SUPERSEDED';
    verified_up_to: number;
    allowed_max_position: number;
    watched_segments?: SegmentRange[];
    coverage_pct?: number;
    remaining_ranges?: SegmentRange[];
    completed?: boolean;
    flags?: string[];
  };
};

const SPEED_PREF_KEY = 'eev.orientation.speed.v1';
const CAPTIONS_PREF_KEY = 'eev.orientation.captions.v1';

export function OrientationVideoPlayer({
  videoUrl,
  durationSeconds,
  maxPlaybackRate,
  minPlaybackRate = 0.75,
  initialVerifiedPosition,
  initialWatchedSegments = [],
  initialCoveragePct = 0,
  captions = [
    { lang: 'en', label: 'English', url: '/api/v1/onboarding/orientation/captions/en' },
    { lang: 'hi', label: 'Hindi', url: '/api/v1/onboarding/orientation/captions/hi' },
  ],
  onCompleted,
  onProgressSync,
}: OrientationPlayerProps) {
  const onCompletedRef = useRef(onCompleted);
  onCompletedRef.current = onCompleted;
  const containerRef = useRef<HTMLDivElement | null>(null);
  const videoRef = useRef<HTMLVideoElement | null>(null);
  const progressBarRef = useRef<HTMLDivElement | null>(null);

  const [sessionId, setSessionId] = useState<string | null>(null);
  const seqRef = useRef(1);
  const offlineQueueRef = useRef<OrientationHeartbeatPayload[]>([]);
  const pendingEventsRef = useRef<Array<{ type: string; at_s?: number; detail?: string }>>([]);

  const [playing, setPlaying] = useState(false);
  const [stalled, setStalled] = useState(false);
  const [muted, setMuted] = useState(false);
  const [captionsOnly, setCaptionsOnly] = useState(false);
  const [captionsEnabled, setCaptionsEnabled] = useState<boolean>(() => {
    try { return window.localStorage.getItem(CAPTIONS_PREF_KEY) !== 'off'; } catch { return true; }
  });
  const [captionLang, setCaptionLang] = useState<string>('en');
  const [speed, setSpeed] = useState<number>(() => {
    try {
      const saved = Number(window.localStorage.getItem(SPEED_PREF_KEY) ?? '1');
      return clampPlaybackRate(saved, maxPlaybackRate, minPlaybackRate).rate;
    } catch { return 1; }
  });
  const [fullscreen, setFullscreen] = useState(false);

  const [currentTime, setCurrentTime] = useState(0);
  const [mediaDuration, setMediaDuration] = useState(durationSeconds);
  const [bufferedEnd, setBufferedEnd] = useState(0);
  const [allowedMax, setAllowedMax] = useState(initialVerifiedPosition);
  const [segments, setSegments] = useState<SegmentRange[]>(initialWatchedSegments);
  const [coveragePct, setCoveragePct] = useState(initialCoveragePct);
  const [resumePromptAt, setResumePromptAt] = useState<number | null>(null);

  const [statusNotice, setStatusNotice] = useState('');
  const [errorNotice, setErrorNotice] = useState('');
  const [superseded, setSuperseded] = useState(false);
  const [attentionPrompt, setAttentionPrompt] = useState(false);
  const mutedElapsedRef = useRef(0);
  const lastInteractionRef = useRef(0);

  useEffect(() => {
    lastInteractionRef.current = Date.now();
  }, []);

  const allowedSpeeds = useMemo(
    () => ALLOWED_ORIENTATION_SPEEDS.filter((s) => s >= minPlaybackRate && s <= maxPlaybackRate),
    [minPlaybackRate, maxPlaybackRate],
  );

  // Initialize playback session lease
  useEffect(() => {
    let cancelled = false;
    void api<SessionStartResponse>('/api/v1/onboarding/orientation/sessions', {
      method: 'POST',
      body: JSON.stringify({ device: navigator.platform || 'Web Browser' }),
    }).then((res) => {
      if (cancelled) return;
      const d = res.data;
      setSessionId(d.session_id);
      seqRef.current = d.next_seq || 1;
      setAllowedMax(d.allowed_max_position);
      setSegments(d.watched_segments ?? []);
      setCoveragePct(d.coverage_pct ?? 0);
      if (d.resume_at > 5 && !d.completed) {
        setResumePromptAt(d.resume_at);
      }
      if (d.completed) {
        onCompletedRef.current();
      }
    }).catch((err) => {
      if (!cancelled) {
        setErrorNotice(err instanceof ApiError ? err.message : 'Unable to start orientation playback session.');
      }
    });
    return () => { cancelled = true; };
    // Session lease is created once per mount; parent re-renders must not recreate it.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const sendHeartbeat = useCallback(async (overrideState?: OrientationHeartbeatPayload['state']) => {
    const el = videoRef.current;
    if (!sessionId || !el || superseded) return;

    const { rate } = clampPlaybackRate(el.playbackRate, maxPlaybackRate, minPlaybackRate);
    if (Math.abs(el.playbackRate - rate) > 0.01) {
      el.playbackRate = rate;
      pendingEventsRef.current.push({ type: 'RATE_TAMPER', at_s: Math.floor(el.currentTime) });
    }

    const payload: OrientationHeartbeatPayload = {
      session_id: sessionId,
      seq: seqRef.current++,
      media_position: Math.floor(el.currentTime || 0),
      playback_rate: rate,
      state: overrideState ?? (stalled ? 'buffering' : el.paused ? 'paused' : 'playing'),
      visible: document.visibilityState === 'visible' && document.hasFocus(),
      muted: el.muted,
      captions_only: captionsOnly,
      fullscreen: Boolean(document.fullscreenElement),
      buffered_stall: stalled,
      client_mono: Math.round(performance.now()),
      events: pendingEventsRef.current.splice(0, 10),
    };

    if (!navigator.onLine) {
      offlineQueueRef.current = enqueueBoundedHeartbeat(offlineQueueRef.current, payload);
      return;
    }

    try {
      const res = await api<HeartbeatResponse>('/api/v1/onboarding/orientation/heartbeat', {
        method: 'POST',
        body: JSON.stringify(payload),
      });
      const d = res.data;
      if (d.action === 'SUPERSEDED') {
        setSuperseded(true);
        el.pause();
        setErrorNotice('Playback paused because another tab or device started a new orientation session.');
        return;
      }
      if (typeof d.allowed_max_position === 'number') {
        setAllowedMax(d.allowed_max_position);
      }
      if (Array.isArray(d.watched_segments)) {
        setSegments(d.watched_segments);
      }
      if (typeof d.coverage_pct === 'number') {
        setCoveragePct(d.coverage_pct);
        onProgressSync?.(d.verified_up_to, d.coverage_pct);
      }
      if (d.action === 'REWIND_TO' && el.currentTime > d.allowed_max_position + 2) {
        el.currentTime = d.allowed_max_position;
        setStatusNotice('You can only skip ahead to what you have already watched.');
      } else if (d.action === 'PAUSE') {
        el.pause();
        setStatusNotice('Playback paused while tab is hidden.');
      }
      if (d.completed) {
        onCompleted();
      }
    } catch {
      offlineQueueRef.current = enqueueBoundedHeartbeat(offlineQueueRef.current, payload);
    }
  }, [sessionId, superseded, maxPlaybackRate, minPlaybackRate, stalled, captionsOnly, onProgressSync, onCompleted]);

  // 10s periodic heartbeat while playing
  useEffect(() => {
    if (!playing || !sessionId || superseded) return;
    const timer = window.setInterval(() => {
      void sendHeartbeat('playing');
    }, 10_000);
    return () => window.clearInterval(timer);
  }, [playing, sessionId, superseded, sendHeartbeat]);

  // Flush offline queued heartbeats when network reconnects
  useEffect(() => {
    const onOnline = async () => {
      if (!sessionId || offlineQueueRef.current.length === 0) return;
      const queued = [...offlineQueueRef.current];
      offlineQueueRef.current = [];
      for (const item of queued) {
        try {
          await api('/api/v1/onboarding/orientation/heartbeat', { method: 'POST', body: JSON.stringify(item) });
        } catch {
          break;
        }
      }
    };
    window.addEventListener('online', onOnline);
    return () => window.removeEventListener('online', onOnline);
  }, [sessionId]);

  // Pagehide keepalive heartbeat + visibility integrity pause
  useEffect(() => {
    const onPageHide = () => {
      const el = videoRef.current;
      if (!sessionId || !el) return;
      const payload: OrientationHeartbeatPayload = {
        session_id: sessionId,
        seq: seqRef.current++,
        media_position: Math.floor(el.currentTime || 0),
        playback_rate: el.playbackRate || 1,
        state: 'paused',
        visible: false,
        muted: el.muted,
        captions_only: captionsOnly,
        fullscreen: false,
        buffered_stall: false,
        client_mono: Math.round(performance.now()),
        events: [{ type: 'PAGE_HIDE', at_s: Math.floor(el.currentTime || 0) }],
      };
      // fetch keepalive, NOT navigator.sendBeacon: beacon cannot set the
      // X-XSRF-TOKEN header, so the stateful Sanctum CSRF check 419'd and
      // the final position + PAGE_HIDE event were silently dropped.
      void api('/api/v1/onboarding/orientation/heartbeat', {
        method: 'POST', keepalive: true, body: JSON.stringify(payload),
      }).catch(() => {});
    };

    const pauseOnFocusLoss = () => {
      const el = videoRef.current;
      if (!el || el.paused) return;
      el.pause();
      setStatusNotice('Playback paused because you switched tabs or apps. Resume the video to continue.');
      void sendHeartbeat('paused');
    };
    const onVisibility = () => {
      if (document.visibilityState === 'hidden') pauseOnFocusLoss();
    };

    const onFsChange = () => setFullscreen(Boolean(document.fullscreenElement));
    window.addEventListener('pagehide', onPageHide);
    window.addEventListener('blur', pauseOnFocusLoss);
    document.addEventListener('visibilitychange', onVisibility);
    document.addEventListener('fullscreenchange', onFsChange);
    return () => {
      window.removeEventListener('pagehide', onPageHide);
      window.removeEventListener('blur', pauseOnFocusLoss);
      document.removeEventListener('visibilitychange', onVisibility);
      document.removeEventListener('fullscreenchange', onFsChange);
    };
  }, [sessionId, captionsOnly, sendHeartbeat]);

  // Muted > 60s notice & 20-min inactivity prompt
  useEffect(() => {
    if (!playing) return;
    const id = window.setInterval(() => {
      if (muted && !captionsOnly) {
        mutedElapsedRef.current += 1;
        if (mutedElapsedRef.current === 60) {
          setStatusNotice('Sound is off — muted playback is not credited unless you enable "I\'m watching with captions".');
        }
      } else {
        mutedElapsedRef.current = 0;
      }

      if (Date.now() - lastInteractionRef.current >= 20 * 60_000 && !attentionPrompt) {
        setAttentionPrompt(true);
      }
    }, 1000);
    return () => window.clearInterval(id);
  }, [playing, muted, captionsOnly, attentionPrompt]);

  // Sync HTML5 textTracks with captions state
  useEffect(() => {
    const el = videoRef.current;
    if (!el) return;
    for (let i = 0; i < el.textTracks.length; i++) {
      const track = el.textTracks[i];
      track.mode = captionsEnabled && track.language === captionLang ? 'showing' : 'hidden';
    }
  }, [captionsEnabled, captionLang]);

  const togglePlay = useCallback(() => {
    lastInteractionRef.current = Date.now();
    const el = videoRef.current;
    if (!el || superseded) return;
    if (el.paused) {
      el.playbackRate = speed;
      void el.play();
    } else {
      el.pause();
    }
  }, [speed, superseded]);

  const toggleFullscreen = useCallback(() => {
    lastInteractionRef.current = Date.now();
    const container = containerRef.current;
    if (!container) return;
    if (document.fullscreenElement) {
      void document.exitFullscreen();
    } else if (typeof container.requestFullscreen === 'function') {
      void container.requestFullscreen();
    }
  }, []);

  const handleSeek = (targetSeconds: number) => {
    lastInteractionRef.current = Date.now();
    const el = videoRef.current;
    if (!el) return;
    const { time, blocked } = clampSeekTarget(targetSeconds, allowedMax);
    el.currentTime = time;
    setCurrentTime(time);
    if (blocked) {
      pendingEventsRef.current.push({ type: 'SEEK_BLOCKED', at_s: Math.floor(targetSeconds) });
      setStatusNotice("You can only skip ahead to what you've already watched.");
    }
  };

  const changeSpeed = (newSpeed: number) => {
    lastInteractionRef.current = Date.now();
    const { rate } = clampPlaybackRate(newSpeed, maxPlaybackRate, minPlaybackRate);
    setSpeed(rate);
    try { window.localStorage.setItem(SPEED_PREF_KEY, String(rate)); } catch { /* ignore */ }
    if (videoRef.current) videoRef.current.playbackRate = rate;
  };

  const toggleCaptions = () => {
    lastInteractionRef.current = Date.now();
    const next = !captionsEnabled;
    setCaptionsEnabled(next);
    try { window.localStorage.setItem(CAPTIONS_PREF_KEY, next ? 'on' : 'off'); } catch { /* ignore */ }
  };

  const safeDuration = Math.max(1, durationSeconds || mediaDuration || 1);
  const verifiedPct = Math.min(100, Math.round((allowedMax / safeDuration) * 100));
  const currentPct = Math.min(100, (currentTime / safeDuration) * 100);
  const bufferedPct = Math.min(100, (bufferedEnd / safeDuration) * 100);

  return (
    <div
      ref={containerRef}
      className="orientation-player-shell"
      style={{ display: 'grid', gap: 10, background: 'rgba(6, 14, 18, 0.92)', color: '#eef7f4', padding: 14, border: '1px solid rgba(255,255,255,0.14)', borderRadius: 16 }}
      onKeyDown={(e) => {
        if (e.target instanceof HTMLInputElement || e.target instanceof HTMLSelectElement) return;
        if (e.key === ' ' || e.key.toLowerCase() === 'k') { e.preventDefault(); togglePlay(); }
        else if (e.key.toLowerCase() === 'm' && videoRef.current) { videoRef.current.muted = !videoRef.current.muted; setMuted(videoRef.current.muted); }
        else if (e.key.toLowerCase() === 'c') toggleCaptions();
        else if (e.key.toLowerCase() === 'f') toggleFullscreen();
        else if (e.key === 'ArrowLeft' && videoRef.current) { e.preventDefault(); handleSeek(videoRef.current.currentTime - 10); }
        else if (e.key === 'ArrowRight' && videoRef.current) { e.preventDefault(); handleSeek(videoRef.current.currentTime + 10); }
      }}
    >
      {resumePromptAt !== null && (
        <div className="onboarding-stage" role="region" aria-label="Resume playback" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
          <span>Saved progress found at <strong>{formatOrientationClock(resumePromptAt)}</strong>.</span>
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="primary-button" style={{ minHeight: 44 }} onClick={() => {
              if (videoRef.current) videoRef.current.currentTime = resumePromptAt;
              setCurrentTime(resumePromptAt);
              setResumePromptAt(null);
            }}>Resume from {formatOrientationClock(resumePromptAt)}</button>
            <button type="button" className="secondary-button" style={{ minHeight: 44 }} onClick={() => {
              if (videoRef.current) videoRef.current.currentTime = 0;
              setCurrentTime(0);
              setResumePromptAt(null);
            }}>Start over</button>
          </div>
        </div>
      )}

      <video
        ref={videoRef}
        className="orientation-video"
        src={videoUrl}
        playsInline
        preload="metadata"
        disablePictureInPicture
        controlsList="nodownload noplaybackrate"
        onContextMenu={(e) => e.preventDefault()}
        onLoadedMetadata={(e) => {
          e.currentTarget.playbackRate = speed;
          if (Number.isFinite(e.currentTarget.duration) && e.currentTarget.duration > 0) {
            setMediaDuration(e.currentTarget.duration);
          }
        }}
        onRateChange={(e) => {
          const { rate, tampered } = clampPlaybackRate(e.currentTarget.playbackRate, maxPlaybackRate, minPlaybackRate);
          if (tampered) {
            e.currentTarget.playbackRate = rate;
            setSpeed(rate);
            pendingEventsRef.current.push({ type: 'RATE_TAMPER', at_s: Math.floor(e.currentTarget.currentTime) });
            setStatusNotice(`Playback speed is capped at ${maxPlaybackRate}x.`);
          }
        }}
        onSeeking={(e) => {
          const { time, blocked } = clampSeekTarget(e.currentTarget.currentTime, allowedMax);
          if (blocked) {
            e.currentTarget.currentTime = time;
            pendingEventsRef.current.push({ type: 'SEEK_BLOCKED', at_s: Math.floor(e.currentTarget.currentTime) });
            setStatusNotice("You can only skip ahead to what you've already watched.");
          }
        }}
        onTimeUpdate={(e) => {
          setCurrentTime(e.currentTarget.currentTime);
          const buf = e.currentTarget.buffered;
          if (buf.length > 0) setBufferedEnd(buf.end(buf.length - 1));
        }}
        onPlay={() => { setPlaying(true); setStalled(false); void sendHeartbeat('playing'); }}
        onPause={() => { setPlaying(false); void sendHeartbeat('paused'); }}
        onWaiting={() => setStalled(true)}
        onPlaying={() => { setStalled(false); setPlaying(true); }}
        onEnded={() => { setPlaying(false); void sendHeartbeat('ended'); }}
      >
        {captions.map((c) => (
          <track key={c.lang} kind="captions" srcLang={c.lang} label={c.label} src={c.url} default={c.lang === 'en'} />
        ))}
      </video>

      {/* Three-layer accessible progress bar: verified segments, buffered, current */}
      <div
        ref={progressBarRef}
        role="slider"
        tabIndex={0}
        aria-label={`Video timeline (${Math.round(coveragePct)}% verified)`}
        aria-valuemin={0}
        aria-valuemax={safeDuration}
        aria-valuenow={Math.floor(currentTime)}
        style={{ position: 'relative', height: 14, borderRadius: 999, background: 'rgba(255,255,255,0.12)', cursor: 'pointer', overflow: 'hidden' }}
        onClick={(e) => {
          const rect = e.currentTarget.getBoundingClientRect();
          const ratio = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
          handleSeek(ratio * safeDuration);
        }}
      >
        <div style={{ position: 'absolute', left: 0, top: 0, bottom: 0, width: `${bufferedPct}%`, background: 'rgba(255,255,255,0.2)' }} />
        {segments.map(([s, end], idx) => (
          <div
            key={`${s}-${end}-${idx}`}
            style={{
              position: 'absolute',
              left: `${(s / safeDuration) * 100}%`,
              width: `${Math.max(0.5, ((end - s) / safeDuration) * 100)}%`,
              top: 0,
              bottom: 0,
              background: '#22c55e',
              opacity: 0.75,
            }}
          />
        ))}
        <div style={{ position: 'absolute', left: `${currentPct}%`, top: 0, bottom: 0, width: 4, background: '#ffffff', transform: 'translateX(-50%)' }} />
      </div>

      {/* Custom accessible controls (>= 44px touch targets) */}
      <div className="onboarding-actions" style={{ alignItems: 'center', flexWrap: 'wrap', gap: 8 }}>
        <button type="button" className="primary-button" style={{ minHeight: 44 }} disabled={superseded} onClick={togglePlay}>
          {playing ? 'Pause' : 'Play'}
        </button>
        <button type="button" className="secondary-button" style={{ minHeight: 44 }} onClick={() => {
          if (!videoRef.current) return;
          videoRef.current.muted = !videoRef.current.muted;
          setMuted(videoRef.current.muted);
        }}>
          {muted ? 'Unmute' : 'Mute'}
        </button>
        <label style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
          <span>Speed</span>
          <select aria-label="Playback speed" style={{ minHeight: 44 }} value={speed} onChange={(e) => changeSpeed(Number(e.target.value))}>
            {allowedSpeeds.map((s) => <option key={s} value={s}>{s}x</option>)}
          </select>
        </label>
        <button type="button" className="secondary-button" style={{ minHeight: 44 }} aria-pressed={captionsEnabled} onClick={toggleCaptions}>
          CC {captionsEnabled ? 'On' : 'Off'}
        </button>
        {captionsEnabled && (
          <select aria-label="Caption language" style={{ minHeight: 44 }} value={captionLang} onChange={(e) => setCaptionLang(e.target.value)}>
            {captions.map((c) => <option key={c.lang} value={c.lang}>{c.label}</option>)}
          </select>
        )}
        <button type="button" className="secondary-button" style={{ minHeight: 44 }} onClick={toggleFullscreen}>
          {fullscreen ? 'Exit fullscreen' : 'Fullscreen'}
        </button>
        <span style={{ marginLeft: 'auto', fontVariantNumeric: 'tabular-nums' }}>
          {formatOrientationClock(currentTime)} / {formatOrientationClock(safeDuration)} · {Math.round(coveragePct)}% verified (max {verifiedPct}%)
        </span>
      </div>

      {muted && !captionsOnly && (
        <label style={{ display: 'inline-flex', alignItems: 'center', gap: 8, minHeight: 44 }}>
          <input type="checkbox" checked={captionsOnly} onChange={(e) => setCaptionsOnly(e.target.checked)} style={{ width: 'auto' }} />
          <span>I&apos;m watching with captions (allow muted credit)</span>
        </label>
      )}

      {attentionPrompt && (
        <div className="onboarding-stage" role="alertdialog" aria-label="Attention check" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
          <span>Are you still watching? Confirm to continue playback credit.</span>
          <button type="button" className="primary-button" style={{ minHeight: 44 }} onClick={() => {
            lastInteractionRef.current = Date.now();
            setAttentionPrompt(false);
          }}>Yes, continue</button>
        </div>
      )}

      {statusNotice && <p className="status" role="status" aria-live="polite">{statusNotice}</p>}
      {errorNotice && <p className="form-error" role="alert">{errorNotice}</p>}
    </div>
  );
}
