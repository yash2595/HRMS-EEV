import { describe, expect, it } from 'vitest';
import {
  clampPlaybackRate,
  clampSeekTarget,
  enqueueBoundedHeartbeat,
  formatOrientationClock,
  mergeWatchedSegments,
  type OrientationHeartbeatPayload,
} from './orientationPlayer';

describe('orientationPlayer guards and segment math', () => {
  it('clamps playbackRate tampering above MAX_SPEED and flags tamper', () => {
    expect(clampPlaybackRate(16, 1.5)).toEqual({ rate: 1.5, tampered: true });
    expect(clampPlaybackRate(1.25, 1.5)).toEqual({ rate: 1.25, tampered: false });
    expect(clampPlaybackRate(0.5, 1.5, 0.75)).toEqual({ rate: 0.75, tampered: false });
  });

  it('blocks forward seeks beyond allowedMaxPosition and permits backward seeks', () => {
    expect(clampSeekTarget(3600, 120)).toEqual({ time: 120, blocked: true });
    expect(clampSeekTarget(45, 120)).toEqual({ time: 45, blocked: false });
    expect(clampSeekTarget(120.5, 120)).toEqual({ time: 120.5, blocked: false });
  });

  it('merges overlapping and adjacent watched segments cleanly', () => {
    expect(mergeWatchedSegments([[50, 100], [0, 49], [150, 200]], 500)).toEqual([
      [0, 100],
      [150, 200],
    ]);
  });

  it('formats clocks and bounds offline heartbeat queue', () => {
    expect(formatOrientationClock(65)).toBe('01:05');
    expect(formatOrientationClock(4505)).toBe('1:15:05');

    let q: OrientationHeartbeatPayload[] = [];
    for (let i = 1; i <= 70; i++) {
      q = enqueueBoundedHeartbeat(q, {
        session_id: 's1',
        seq: i,
        media_position: i * 10,
        playback_rate: 1,
        state: 'playing',
        visible: true,
        muted: false,
        captions_only: false,
        fullscreen: false,
        buffered_stall: false,
        client_mono: i * 10000,
      }, 60);
    }
    expect(q).toHaveLength(60);
    expect(q[0].seq).toBe(11);
    expect(q[59].seq).toBe(70);
  });
});
