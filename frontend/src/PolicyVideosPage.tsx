// E2V Policy Videos (Yash, 2026-12-17): chapter-wise 2–3 minute HR
// policy videos on the employee dashboard, so an employee can review
// one policy chapter without watching the full orientation film.
// Contract: GET /api/v1/policy-videos (list + own progress),
// PUT /api/v1/policy-videos/{id}/progress (idempotent progress save),
// PATCH /api/v1/policy-videos/{id} (Admin/HR only: set/clear link).

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { navItemForPath } from './navigation';
import type { Role } from './workspace';

export const POLICY_VIDEOS_URL = '/api/v1/policy-videos';

export type PolicyVideoFilter = 'all' | 'available' | 'coming_soon' | 'not_started' | 'in_progress' | 'completed';

export interface PolicyVideoProgress {
  policy_video_id: number;
  watched_seconds: number;
  last_position_seconds: number;
  duration_seconds: number | null;
  percent: number;
  completed: boolean;
}

export interface PolicyVideo {
  id: number;
  slug: string;
  episode_code: string;
  title: string;
  description: string | null;
  sort_order: number;
  video_url: string | null;
  source_type: 'upload' | 'link' | null;
  video_kind: 'youtube' | 'mp4' | 'upload' | null;
  current_version: number | null;
  original_filename: string | null;
  size_bytes: number | null;
  uploaded_at: string | null;
  uploaded_by_name: string | null;
  embed_url: string | null;
  duration_seconds: number | null;
  progress: PolicyVideoProgress | null;
}

export interface PolicyVideosPayload {
  videos: PolicyVideo[];
  canManage: boolean;
  total: number;
  available: number;
  completed: number;
  maxUploadMb: number;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    ? value as Record<string, unknown> : null;
}

function asProgress(value: unknown): PolicyVideoProgress | null {
  const row = asRecord(value);
  if (!row || typeof row.policy_video_id !== 'number') return null;
  return {
    policy_video_id: row.policy_video_id,
    watched_seconds: typeof row.watched_seconds === 'number' ? row.watched_seconds : 0,
    last_position_seconds: typeof row.last_position_seconds === 'number' ? row.last_position_seconds : 0,
    duration_seconds: typeof row.duration_seconds === 'number' ? row.duration_seconds : null,
    percent: typeof row.percent === 'number' ? Math.min(100, Math.max(0, row.percent)) : 0,
    completed: row.completed === true,
  };
}

function asPolicyVideo(value: unknown): PolicyVideo | null {
  const row = asRecord(value);
  if (!row || typeof row.id !== 'number' || typeof row.title !== 'string'
    || typeof row.episode_code !== 'string') return null;
  return {
    id: row.id,
    slug: typeof row.slug === 'string' ? row.slug : '',
    episode_code: row.episode_code,
    title: row.title,
    description: typeof row.description === 'string' ? row.description : null,
    sort_order: typeof row.sort_order === 'number' ? row.sort_order : 0,
    video_url: typeof row.video_url === 'string' && row.video_url !== '' ? row.video_url : null,
    source_type: row.source_type === 'upload' || row.source_type === 'link' ? row.source_type : null,
    video_kind: row.video_kind === 'youtube' || row.video_kind === 'mp4' || row.video_kind === 'upload'
      ? row.video_kind : null,
    current_version: typeof row.current_version === 'number' ? row.current_version : null,
    original_filename: typeof row.original_filename === 'string' ? row.original_filename : null,
    size_bytes: typeof row.size_bytes === 'number' ? row.size_bytes : null,
    uploaded_at: typeof row.uploaded_at === 'string' ? row.uploaded_at : null,
    uploaded_by_name: typeof row.uploaded_by_name === 'string' ? row.uploaded_by_name : null,
    embed_url: typeof row.embed_url === 'string' && row.embed_url !== '' ? row.embed_url : null,
    duration_seconds: typeof row.duration_seconds === 'number' ? row.duration_seconds : null,
    progress: asProgress(row.progress),
  };
}

export function policyVideosFromResponse(payload: unknown): PolicyVideosPayload {
  const root = asRecord(payload);
  const data = Array.isArray(root?.data) ? root.data : [];
  const videos = data.flatMap((row) => {
    const parsed = asPolicyVideo(row);
    return parsed === null ? [] : [parsed];
  }).sort((a, b) => a.sort_order - b.sort_order || a.id - b.id);
  const meta = asRecord(root?.meta);
  return {
    videos,
    canManage: meta?.can_manage === true,
    total: typeof meta?.total === 'number' ? meta.total : videos.length,
    available: typeof meta?.available === 'number' ? meta.available : videos.filter((v) => v.video_url).length,
    completed: typeof meta?.completed === 'number'
      ? meta.completed : videos.filter((v) => v.progress?.completed).length,
    maxUploadMb: typeof meta?.max_upload_mb === 'number' ? meta.max_upload_mb : 500,
  };
}

export function filterPolicyVideos(
  videos: PolicyVideo[],
  search: string,
  filter: PolicyVideoFilter,
): PolicyVideo[] {
  const query = search.trim().toLowerCase();
  return videos.filter((video) => {
    if (query !== ''
      && !`${video.episode_code} ${video.title} ${video.description ?? ''}`.toLowerCase().includes(query)) {
      return false;
    }
    const percent = video.progress?.percent ?? 0;
    const completed = video.progress?.completed === true;
    switch (filter) {
      case 'available': return video.video_url !== null;
      case 'coming_soon': return video.video_url === null;
      case 'completed': return completed;
      case 'in_progress': return percent > 0 && !completed;
      case 'not_started': return percent === 0 && !completed;
      default: return true;
    }
  });
}

/** Client mirror of the server rule; null when the link may be saved. */
export function validatePolicyVideoUrl(value: string): string | null {
  const url = value.trim();
  if (url === '') return null; // Clearing = back to "coming soon".
  let parsed: URL;
  try {
    parsed = new URL(url);
  } catch {
    return 'Enter a valid https YouTube URL or https hosted MP4 URL.';
  }
  const host = parsed.hostname.toLowerCase();
  const youtubeHosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'youtube-nocookie.com', 'www.youtube-nocookie.com'];
  const isYoutube = youtubeHosts.includes(host)
    && (/^[A-Za-z0-9_-]{6,20}$/.test(parsed.searchParams.get('v') ?? '')
      || /^\/(embed|shorts|live)\/[A-Za-z0-9_-]{6,20}/.test(parsed.pathname)
      || (host === 'youtu.be' && /^\/[A-Za-z0-9_-]{6,20}/.test(parsed.pathname)));
  const isMp4 = parsed.pathname.toLowerCase().endsWith('.mp4');
  if (parsed.protocol !== 'https:' || parsed.username !== '' || parsed.password !== ''
    || host === 'localhost' || host.endsWith('.local') || (!isYoutube && !isMp4)) {
    return 'Enter a valid https YouTube URL or https hosted MP4 URL.';
  }
  return null;
}

/** Client mirror of the server upload rule; null when the file may be uploaded. */
export function validatePolicyVideoFile(file: File, maxUploadMb: number): string | null {
  const lower = file.name.toLowerCase();
  if (!lower.endsWith('.mp4') && !lower.endsWith('.webm')) {
    return 'Policy video must be an MP4 or WebM file.';
  }
  if (file.size > maxUploadMb * 1024 * 1024) {
    return `Policy video must not be larger than ${maxUploadMb} MB.`;
  }
  return null;
}

export function formatFileSize(bytes: number | null): string {
  if (bytes === null) return '';
  if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function embedUrlWithStart(embedUrl: string, startSeconds: number): string {
  if (startSeconds <= 5) return embedUrl;
  const separator = embedUrl.includes('?') ? '&' : '?';
  return `${embedUrl}${separator}start=${Math.floor(startSeconds)}`;
}

export function formatVideoDuration(seconds: number | null): string {
  // No known duration yet = chapter not published/measured; never
  // invent a "2–3 min" length for it.
  if (seconds === null || seconds <= 0) return 'Coming soon';
  const minutes = Math.floor(seconds / 60);
  const rest = seconds % 60;
  return `${minutes}:${String(rest).padStart(2, '0')}`;
}

function progressLabel(video: PolicyVideo): string {
  if (video.progress?.completed) return 'Completed';
  const percent = video.progress?.percent ?? 0;
  if (percent > 0) return `${percent}% watched`;
  return video.video_url ? 'Not started' : 'Coming soon';
}

function describeError(error: unknown, fallback: string): string {
  return error instanceof ApiError ? error.message : fallback;
}

interface ProgressReport {
  watched_seconds: number;
  last_position_seconds: number;
  duration_seconds?: number | null;
  percent?: number;
  completed?: boolean;
}

export function PolicyVideosPage({ role }: { role: Role }) {
  const queryClient = useQueryClient();
  const [search, setSearch] = useState('');
  const [filter, setFilter] = useState<PolicyVideoFilter>('all');
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [notice, setNotice] = useState('');
  const [progressError, setProgressError] = useState('');
  const [failedProgress, setFailedProgress] = useState<{ video: PolicyVideo; report: ProgressReport } | null>(null);
  const lastSavedRef = useRef<Map<number, number>>(new Map());

  const videosQuery = useQuery({
    queryKey: ['policy-videos'],
    queryFn: () => api<unknown>(POLICY_VIDEOS_URL).then(policyVideosFromResponse),
  });

  const payload = videosQuery.data;
  const videos = useMemo(() => payload?.videos ?? [], [payload]);
  const visible = useMemo(() => filterPolicyVideos(videos, search, filter), [videos, search, filter]);
  const selected = videos.find((video) => video.id === selectedId) ?? null;
  // Server meta is authoritative; the role prop only covers the
  // brief moment before the list (and its meta) has loaded.
  const canManage = payload ? payload.canManage : role === 'Admin' || role === 'HR';

  // Returns true only when the server confirmed the save. Callers that
  // show a success message (Mark as completed) MUST check this — a
  // failed save must never look like a saved one.
  const saveProgress = useCallback(async (video: PolicyVideo, report: ProgressReport, force = false): Promise<boolean> => {
    const now = Date.now();
    const last = lastSavedRef.current.get(video.id) ?? 0;
    if (!force && now - last < 4000) return false;
    lastSavedRef.current.set(video.id, now);
    try {
      const response = await api<{ data?: unknown }>(`${POLICY_VIDEOS_URL}/${video.id}/progress`, {
        method: 'PUT',
        body: JSON.stringify(report),
      });
      const saved = asProgress(response.data);
      if (!saved) throw new Error('Progress save was not confirmed by the server.');
      queryClient.setQueryData<PolicyVideosPayload>(['policy-videos'], (current) => {
        if (!current) return current;
        const nextVideos = current.videos.map((row) => (
          row.id === video.id ? { ...row, progress: saved } : row
        ));
        return {
          ...current,
          videos: nextVideos,
          completed: nextVideos.filter((row) => row.progress?.completed).length,
        };
      });
      setProgressError('');
      setFailedProgress((current) => (current?.video.id === video.id ? null : current));
      return true;
    } catch (error) {
      lastSavedRef.current.delete(video.id);
      // Periodic playback reports stay silent (the next report retries
      // and the video must not be interrupted), but a forced/completed
      // save is something the user is waiting on: surface it with retry.
      if (force || report.completed) {
        setNotice('');
        setFailedProgress({ video, report });
        setProgressError(describeError(error, 'Your progress could not be saved. Please try again.'));
      }
      return false;
    }
  }, [queryClient]);

  // YouTube embeds report playback position via postMessage when the
  // embed URL carries enablejsapi=1 (the server adds it). Listening
  // here gives real watched %/resume for YouTube chapters too; the
  // "Mark as completed" button remains as a guaranteed fallback.
  useEffect(() => {
    if (!selected || selected.video_kind !== 'youtube') return undefined;
    const onMessage = (event: MessageEvent) => {
      if (!/^https:\/\/(www\.)?youtube(-nocookie)?\.com$/.test(event.origin)) return;
      let message: Record<string, unknown> | null = null;
      try {
        message = asRecord(typeof event.data === 'string' ? JSON.parse(event.data) : event.data);
      } catch {
        return;
      }
      const info = asRecord(message?.info);
      if (!info) return;
      const currentTime = typeof info.currentTime === 'number' ? info.currentTime : null;
      const duration = typeof info.duration === 'number' && info.duration > 0 ? info.duration : null;
      if (message?.event === 'onStateChange' && info.playerState === 0) {
        void saveProgress(selected, {
          watched_seconds: Math.floor(duration ?? currentTime ?? 0),
          last_position_seconds: Math.floor(currentTime ?? duration ?? 0),
          duration_seconds: duration ? Math.floor(duration) : null,
          completed: true,
        }, true);
      } else if (currentTime !== null && currentTime > 0) {
        void saveProgress(selected, {
          watched_seconds: Math.floor(currentTime),
          last_position_seconds: Math.floor(currentTime),
          duration_seconds: duration ? Math.floor(duration) : null,
        });
      }
    };
    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [selected, saveProgress]);

  const markCompleted = async (video: PolicyVideo) => {
    const duration = video.progress?.duration_seconds ?? video.duration_seconds;
    setNotice('');
    const saved = await saveProgress(video, {
      watched_seconds: duration ?? video.progress?.watched_seconds ?? 0,
      last_position_seconds: duration ?? video.progress?.last_position_seconds ?? 0,
      duration_seconds: duration,
      percent: 100,
      completed: true,
    }, true);
    // Success is shown only after the server confirms the save; on
    // failure saveProgress has already shown the error + retry.
    if (saved) setNotice(`“${video.title}” marked as completed.`);
  };

  const retryFailedProgress = async () => {
    if (!failedProgress) return;
    const { video, report } = failedProgress;
    const saved = await saveProgress(video, report, true);
    if (saved && report.completed) setNotice(`“${video.title}” marked as completed.`);
    else if (saved) setNotice(`Progress for “${video.title}” saved.`);
  };

  return (
    <div className="role-task-workspace">
      <div className="hero compact"><div><h1>Policy videos</h1>{navItemForPath(role, '/policy-videos')?.description && <p>{navItemForPath(role, '/policy-videos')?.description}</p>}</div></div>
      <section className="glass-card" aria-label="Policy videos">
        <p className="page-lead">
          Short 2–3 minute videos for every E2V HR policy chapter. Watch one chapter at a
          time, resume where you left off, and track your progress here.
        </p>
        {payload && (
          <p className="form-note" role="status">
            {payload.completed} of {payload.total} chapters completed · {payload.available} available to watch
          </p>
        )}
        <form className="role-form role-filter-bar" onSubmit={(event) => event.preventDefault()}>
          <label>
            Search chapters
            <input
              type="search"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
              placeholder="Search by chapter, e.g. leave"
            />
          </label>
          <label>
            Show
            <select value={filter} onChange={(event) => setFilter(event.target.value as PolicyVideoFilter)}>
              <option value="all">All chapters</option>
              <option value="available">Available</option>
              <option value="coming_soon">Coming soon</option>
              <option value="not_started">Not started</option>
              <option value="in_progress">In progress</option>
              <option value="completed">Completed</option>
            </select>
          </label>
        </form>
        {notice && <p role="status" className="success-notice">{notice}</p>}
        {progressError && (
          <div role="alert" className="status error status-action-row">
            <span>{progressError}</span>
            {failedProgress && (
              <button type="button" className="secondary-button" onClick={() => void retryFailedProgress()}>
                Retry saving progress
              </button>
            )}
          </div>
        )}
        {videosQuery.isPending && <p role="status" className="dashboard-empty">Loading policy videos…</p>}
        {videosQuery.isError && (
          <p role="alert" className="status error">
            {describeError(videosQuery.error, 'Policy videos could not be loaded.')}{' '}
            <button type="button" className="secondary-button" onClick={() => void videosQuery.refetch()}>Retry</button>
          </p>
        )}
        {videosQuery.isSuccess && visible.length === 0 && (
          <p className="dashboard-empty">No policy video chapters match your search.</p>
        )}
      </section>

      {selected && selected.video_url && (
        <section className="glass-card" aria-label={`Now playing: ${selected.title}`}>
          <h2>{selected.episode_code} · {selected.title}</h2>
          {selected.video_kind === 'youtube' && selected.embed_url ? (
            <iframe
              key={`${selected.id}-${selected.progress?.completed ? 'done' : 'resume'}`}
              title={`Policy video: ${selected.title}`}
              src={embedUrlWithStart(
                selected.embed_url,
                selected.progress?.completed ? 0 : (selected.progress?.last_position_seconds ?? 0),
              )}
              style={{ width: '100%', aspectRatio: '16 / 9', border: 0, borderRadius: 12 }}
              allow="accelerometer; autoplay; encrypted-media; picture-in-picture"
              allowFullScreen
              onLoad={(event) => {
                event.currentTarget.contentWindow?.postMessage(
                  JSON.stringify({ event: 'listening', id: `policy-video-${selected.id}` }),
                  'https://www.youtube-nocookie.com',
                );
              }}
            />
          ) : (
            <video
              key={selected.id}
              title={`Policy video: ${selected.title}`}
              src={selected.video_url}
              controls
              preload="metadata"
              style={{ width: '100%', borderRadius: 12 }}
              onLoadedMetadata={(event) => {
                const resume = selected.progress?.completed
                  ? 0 : (selected.progress?.last_position_seconds ?? 0);
                if (resume > 5 && resume < event.currentTarget.duration) {
                  event.currentTarget.currentTime = resume;
                }
              }}
              onTimeUpdate={(event) => {
                const el = event.currentTarget;
                void saveProgress(selected, {
                  watched_seconds: Math.floor(el.currentTime),
                  last_position_seconds: Math.floor(el.currentTime),
                  duration_seconds: Number.isFinite(el.duration) ? Math.floor(el.duration) : null,
                });
              }}
              onPause={(event) => {
                const el = event.currentTarget;
                void saveProgress(selected, {
                  watched_seconds: Math.floor(el.currentTime),
                  last_position_seconds: Math.floor(el.currentTime),
                  duration_seconds: Number.isFinite(el.duration) ? Math.floor(el.duration) : null,
                }, true);
              }}
              onEnded={(event) => {
                const el = event.currentTarget;
                void saveProgress(selected, {
                  watched_seconds: Math.floor(el.duration || el.currentTime),
                  last_position_seconds: Math.floor(el.currentTime),
                  duration_seconds: Number.isFinite(el.duration) ? Math.floor(el.duration) : null,
                  completed: true,
                }, true);
              }}
            />
          )}
          <div className="role-action-row">
            <span className="form-note">{progressLabel(selected)}</span>
            {!selected.progress?.completed && (
              <button type="button" className="secondary-button" onClick={() => void markCompleted(selected)}>
                Mark as completed
              </button>
            )}
            <button type="button" className="secondary-button" onClick={() => setSelectedId(null)}>
              Close player
            </button>
          </div>
        </section>
      )}

      <section className="glass-card" aria-label="Policy video chapters">
        <h2>Chapters</h2>
        <ul className="data-card-list">
          {visible.map((video) => (
            <PolicyVideoCard
              key={video.id}
              video={video}
              canManage={canManage}
              maxUploadMb={payload?.maxUploadMb ?? 500}
              isSelected={video.id === selectedId}
              onWatch={() => { setSelectedId(video.id); setNotice(''); }}
            />
          ))}
        </ul>
      </section>
    </div>
  );
}

function PolicyVideoCard({
  video,
  canManage,
  maxUploadMb,
  isSelected,
  onWatch,
}: {
  video: PolicyVideo;
  canManage: boolean;
  maxUploadMb: number;
  isSelected: boolean;
  onWatch: () => void;
}) {
  const queryClient = useQueryClient();
  const [link, setLink] = useState(video.source_type === 'link' ? (video.video_url ?? '') : '');
  const [linkError, setLinkError] = useState('');
  const [savedNote, setSavedNote] = useState('');

  useEffect(() => {
    setLink(video.source_type === 'link' ? (video.video_url ?? '') : '');
  }, [video.video_url, video.source_type]);

  const saveLink = useMutation({
    mutationFn: () => api<{ data?: unknown }>(`${POLICY_VIDEOS_URL}/${video.id}`, {
      method: 'PATCH',
      body: JSON.stringify({ video_url: link.trim() === '' ? null : link.trim() }),
    }),
    onSuccess: () => {
      setSavedNote(link.trim() === '' ? 'Link cleared — chapter is coming soon again.' : 'Video link saved.');
      void queryClient.invalidateQueries({ queryKey: ['policy-videos'] });
    },
    onError: (error) => setLinkError(describeError(error, 'The video link could not be saved.')),
  });

  const [uploadFile, setUploadFile] = useState<File | null>(null);
  const [uploadError, setUploadError] = useState('');
  const [uploadNote, setUploadNote] = useState('');

  const uploadVideo = useMutation({
    mutationFn: (file: File) => {
      const form = new FormData();
      form.append('file', file);
      return api<{ data?: unknown }>(`${POLICY_VIDEOS_URL}/${video.id}/upload`, {
        method: 'POST',
        body: form,
      });
    },
    onSuccess: () => {
      setUploadFile(null);
      setUploadNote('Video uploaded. Only this latest version is kept — the previous file was deleted.');
      void queryClient.invalidateQueries({ queryKey: ['policy-videos'] });
    },
    onError: (error) => setUploadError(describeError(error, 'The policy video could not be uploaded.')),
  });

  const removeVideo = useMutation({
    mutationFn: () => api<{ data?: unknown }>(`${POLICY_VIDEOS_URL}/${video.id}/video`, {
      method: 'DELETE',
    }),
    onSuccess: () => {
      setUploadNote('Video removed. This chapter is coming soon again.');
      void queryClient.invalidateQueries({ queryKey: ['policy-videos'] });
    },
    onError: (error) => setUploadError(describeError(error, 'The policy video could not be removed.')),
  });

  const percent = video.progress?.percent ?? 0;
  const resumeAt = video.progress && !video.progress.completed
    ? video.progress.last_position_seconds : 0;

  return (
    <li className="data-card-item">
      <h3>{video.episode_code} · {video.title}</h3>
      {video.description && <p>{video.description}</p>}
      <p className="form-note">
        {video.duration_seconds ? `${formatVideoDuration(video.duration_seconds)} · ` : ''}{progressLabel(video)}
        {video.current_version !== null && ` · Version ${video.current_version}`}
        {video.source_type === 'upload' && ' · Uploaded video'}
        {resumeAt > 5 && ` · Resume at ${formatVideoDuration(resumeAt)}`}
      </p>
      <div
        role="progressbar"
        aria-label={`${video.title} progress`}
        aria-valuenow={percent}
        aria-valuemin={0}
        aria-valuemax={100}
        style={{ height: 8, borderRadius: 999, background: 'rgba(127,127,127,0.25)', overflow: 'hidden' }}
      >
        <div style={{ width: `${percent}%`, height: '100%', background: 'currentColor', opacity: 0.75 }} />
      </div>
      <div className="role-action-row">
        {video.video_url ? (
          <button type="button" className="primary-button" onClick={onWatch} aria-pressed={isSelected}>
            {video.progress?.completed ? 'Watch again' : resumeAt > 5 ? 'Resume video' : 'Watch video'}
          </button>
        ) : (
          <span className="form-note">Coming soon — this chapter video is not published yet.</span>
        )}
      </div>
      {canManage && (
        <form
          className="role-form"
          aria-label={`Upload video for ${video.title}`}
          onSubmit={(event) => {
            event.preventDefault();
            if (!uploadFile) {
              setUploadError('Choose an MP4 or WebM video file first.');
              return;
            }
            const error = validatePolicyVideoFile(uploadFile, maxUploadMb);
            setUploadError(error ?? '');
            setUploadNote('');
            if (error === null) uploadVideo.mutate(uploadFile);
          }}
        >
          <label>
            {video.video_url ? 'Replace video file (Admin/HR)' : 'Upload video file (Admin/HR)'}
            <input
              type="file"
              accept=".mp4,.webm,video/mp4,video/webm"
              disabled={uploadVideo.isPending}
              onChange={(event) => setUploadFile(event.target.files?.[0] ?? null)}
            />
          </label>
          <p className="form-note">
            MP4 or WebM, up to {maxUploadMb} MB. Replacing deletes the previous file —
            only the latest video is kept.
            {video.original_filename && ` Current file: ${video.original_filename}`}
            {video.size_bytes !== null && ` (${formatFileSize(video.size_bytes)})`}
            {video.uploaded_by_name && ` · by ${video.uploaded_by_name}`}
          </p>
          <div className="role-action-row">
            <button type="submit" className="secondary-button" disabled={uploadVideo.isPending || !uploadFile}>
              {uploadVideo.isPending ? 'Uploading… please wait' : video.video_url ? 'Upload replacement' : 'Upload video'}
            </button>
            {video.video_url && (
              <button
                type="button"
                className="secondary-button"
                disabled={removeVideo.isPending || uploadVideo.isPending}
                onClick={() => {
                  if (!window.confirm(`Remove the video for “${video.title}”? The chapter will show as coming soon again.`)) return;
                  setUploadError(''); setUploadNote(''); removeVideo.mutate();
                }}
              >
                {removeVideo.isPending ? 'Removing…' : 'Remove video'}
              </button>
            )}
          </div>
          {uploadVideo.isPending && <p role="status" className="status">Uploading video… keep this page open until it finishes.</p>}
          {uploadError && <p role="alert" className="status error">{uploadError}</p>}
          {uploadNote && <p role="status" className="success-notice">{uploadNote}</p>}
        </form>
      )}
      {canManage && (
        <form
          className="role-form"
          aria-label={`Set video link for ${video.title}`}
          onSubmit={(event) => {
            event.preventDefault();
            const error = validatePolicyVideoUrl(link);
            setLinkError(error ?? '');
            setSavedNote('');
            if (error === null) saveLink.mutate();
          }}
        >
          <label>
            Video link (Admin/HR)
            <input
              type="url"
              value={link}
              onChange={(event) => setLink(event.target.value)}
              placeholder="https://www.youtube.com/watch?v=… or https://…/chapter.mp4"
            />
          </label>
          <button type="submit" className="secondary-button" disabled={saveLink.isPending}>
            {link.trim() === '' ? 'Clear link' : 'Save link'}
          </button>
          {linkError && <p role="alert" className="status error">{linkError}</p>}
          {savedNote && <p role="status" className="success-notice">{savedNote}</p>}
        </form>
      )}
    </li>
  );
}
