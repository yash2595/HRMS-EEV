export const ALLOWED_ORIENTATION_SPEEDS = [0.75, 1, 1.25, 1.5] as const;

export type SegmentRange = [number, number];

export type OrientationHeartbeatPayload = {
  session_id: string;
  seq: number;
  media_position: number;
  playback_rate: number;
  state: 'playing' | 'paused' | 'buffering' | 'ended';
  visible: boolean;
  muted: boolean;
  captions_only: boolean;
  fullscreen: boolean;
  buffered_stall: boolean;
  client_mono: number;
  events?: Array<{ type: string; at_s?: number; detail?: string }>;
};

export function clampPlaybackRate(requestedRate: number, maxRate = 1.5, minRate = 0.75): { rate: number; tampered: boolean } {
  if (!Number.isFinite(requestedRate) || requestedRate <= 0) {
    return { rate: 1, tampered: true };
  }
  const tampered = requestedRate > maxRate + 0.01;
  const clamped = Math.max(minRate, Math.min(maxRate, requestedRate));
  return { rate: Number(clamped.toFixed(2)), tampered };
}

export function clampSeekTarget(requestedTime: number, allowedMaxPosition: number, slackSeconds = 1): { time: number; blocked: boolean } {
  const safeReq = Number.isFinite(requestedTime) ? Math.max(0, requestedTime) : 0;
  const safeMax = Number.isFinite(allowedMaxPosition) ? Math.max(0, allowedMaxPosition) : 0;
  if (safeReq > safeMax + slackSeconds) {
    return { time: safeMax, blocked: true };
  }
  return { time: safeReq, blocked: false };
}

export function mergeWatchedSegments(segments: SegmentRange[], durationSeconds?: number): SegmentRange[] {
  const normalized: SegmentRange[] = [];
  for (const seg of segments) {
    if (!Array.isArray(seg) || seg.length < 2) continue;
    let s = Math.max(0, Math.floor(Number(seg[0])));
    let e = Math.max(0, Math.ceil(Number(seg[1])));
    if (durationSeconds && durationSeconds > 0) {
      s = Math.min(s, durationSeconds);
      e = Math.min(e, durationSeconds);
    }
    if (e > s) normalized.push([s, e]);
  }
  if (normalized.length === 0) return [];
  normalized.sort((a, b) => a[0] - b[0] || a[1] - b[1]);
  const merged: SegmentRange[] = [[normalized[0][0], normalized[0][1]]];
  for (let i = 1; i < normalized.length; i++) {
    const last = merged[merged.length - 1];
    const [curS, curE] = normalized[i];
    if (curS <= last[1] + 1) {
      last[1] = Math.max(last[1], curE);
    } else {
      merged.push([curS, curE]);
    }
  }
  return merged;
}

export function formatOrientationClock(totalSeconds: number): string {
  const safe = Math.max(0, Math.floor(Number.isFinite(totalSeconds) ? totalSeconds : 0));
  const hrs = Math.floor(safe / 3600);
  const mins = Math.floor((safe % 3600) / 60);
  const secs = safe % 60;
  const pad = (n: number) => String(n).padStart(2, '0');
  return hrs > 0 ? `${hrs}:${pad(mins)}:${pad(secs)}` : `${pad(mins)}:${pad(secs)}`;
}

export function enqueueBoundedHeartbeat(queue: OrientationHeartbeatPayload[], item: OrientationHeartbeatPayload, maxItems = 60): OrientationHeartbeatPayload[] {
  const next = [...queue, item];
  return next.length > maxItems ? next.slice(next.length - maxItems) : next;
}
