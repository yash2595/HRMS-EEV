class ActivityEngine {
  constructor({ store, now = () => new Date(), monotonicNow = () => Number(process.hrtime.bigint() / 1_000_000n), uuid = () => crypto.randomUUID(), connectivityState = () => 'unknown', maxClockDriftMs = 30_000, maxSegmentMs = 240_000 }) {
    this.store = store;
    this.now = now;
    this.uuid = uuid;
    this.connectivityState = connectivityState;
    this.maxClockDriftMs = maxClockDriftMs;
    this.monotonicNow = monotonicNow;
    this.maxSegmentMs = maxSegmentMs;
    this.eligibility = null;
    this.activeInterval = false;
    this.suspended = false;
    this.screenLocked = false;
    this.breakActive = false;
    this.lastSample = null;
    // Last classified state of a processed sample. Needed for retroactive
    // idle: a heartbeat checkpoint may have closed the open interval just
    // before the threshold-crossing sample, so the transition must still be
    // detected (and reclassified) even with no open interval. Reset
    // whenever tracking genuinely stops (break/lock/suspend/ineligible),
    // never on routine checkpoint/lease-renewal splits.
    this.lastState = null;
    // End of the last routine checkpoint split. The next interval starts
    // exactly there (same state, within one sample gap) so heartbeat
    // checkpoints never leak 0-2s slices into unknown time.
    this.checkpointEndMs = null;
    this.checkpointState = null;
  }

  setEligibility({ authorized, sessionId, workMode, onBreak = false, connected = true, authorization = null, allowExpiredLease = false }) {
    const leaseExpiry = Date.parse(authorization?.offlineLease?.expires_at_utc ?? '');
    const leaseIssuedRaw = Date.parse(authorization?.offlineLease?.issued_at_utc ?? '');
    const leaseIssuedMs = Number.isFinite(leaseIssuedRaw) ? leaseIssuedRaw : null;
    // Tracking continuity (2026-12-13): once the server has authorized
    // System Work, a lapsed 5-minute lease must not stop local collection.
    // The signed lease remains the identity evidence for buffered
    // intervals; the server re-authenticates the device on reconnect and
    // accepts late intervals only inside the attendance-session bounds.
    // allowExpiredLease is used when restoring that same authorization
    // after an app restart during an outage. Explicit server state
    // (break / Non System Work / logout / pause) still stops collection
    // through authorized=false.
    const leaseUsable = Number.isFinite(leaseExpiry)
      && (leaseExpiry > this.now().getTime() || allowExpiredLease === true);
    const next = authorized === true && connected === true && onBreak === false && workMode === 'SYSTEM_WORK'
      && typeof sessionId === 'string' && leaseUsable
      ? { sessionId, workMode, authorization, leaseIssuedMs, leaseExpiry, monotonicExpiry: this.monotonicNow() + (leaseExpiry - this.now().getTime()) }
      : null;
    if (this.eligibility && (!next || next.sessionId !== this.eligibility.sessionId
      || next.authorization?.offlineLease?.lease_id !== this.eligibility.authorization?.offlineLease?.lease_id)) {
      const sameSession = next?.sessionId === this.eligibility.sessionId;
      this.stop(this.lastSample?.wall ?? this.now(), sameSession ? 'authorization_renewed' : 'eligibility_ended');
    }
    this.eligibility = next;
  }

  setBreak(onBreak) {
    this.breakActive = onBreak === true;
    if (this.breakActive) {
      this.lastState = null;
      this.stop(this.now(), 'break_started');
    }
  }

  setScreenLocked(locked) {
    this.screenLocked = locked === true;
    if (this.screenLocked) {
      this.lastState = null;
      this.stop(this.lastSample?.wall ?? this.now(), 'screen_locked');
    }
  }

  suspend() {
    this.stop(this.lastSample?.wall ?? this.now(), 'system_suspend');
    this.suspended = true;
    this.lastSample = null;
    this.lastState = null;
  }

  resume() {
    this.suspended = false;
    this.lastSample = null;
  }

  sample(idleState, wall = this.now(), monotonicMs = Number(process.hrtime.bigint() / 1_000_000n), transitionAt = wall) {
    // Lease expiry deliberately does NOT stop sampling: collection
    // continues locally under the last server authorization and syncs
    // when the heartbeat reconnects (tracking continuity, 2026-12-13).
    if (idleState === 'locked') this.setScreenLocked(true);
    if (!this.eligibility || this.breakActive || this.suspended || this.screenLocked || !['active', 'idle'].includes(idleState)) {
      this.stop(this.lastSample?.wall ?? wall, this.suspended ? 'system_suspend' : this.screenLocked ? 'screen_locked' : 'telemetry_unavailable');
      this.lastSample = null;
      this.lastState = null;
      return this.status();
    }

    if (this.lastSample && this.hasClockJump(wall, monotonicMs)) {
      // Close at the last trusted sample so the jump itself is never
      // counted, but keep eligibility: the next sample starts a fresh
      // interval on the corrected clock instead of tracking stopping
      // until the next heartbeat (tracking continuity, 2026-12-13).
      this.stop(this.lastSample.wall, 'clock_changed');
      this.lastSample = null;
      this.lastState = null;
      return this.status();
    }

    const sessionRef = this.eligibility.sessionId;
    const state = idleState === 'idle' ? 'idle' : 'active';
    // Retroactive idle: the requested transition is the last input, which
    // can be ~300s before this sample. Keep it for both the open-interval
    // case and the checkpoint case below.
    const requestedTransitionMs = transitionAt instanceof Date ? transitionAt.getTime() : Number(transitionAt);
    const retroactiveIdle = this.lastState === 'active' && state === 'idle' && Number.isFinite(requestedTransitionMs);
    this.lastState = state;
    const classificationChanged = this.activeInterval && this.activeInterval.state !== state;
    let intervalStartMs = wall.getTime();
    if (classificationChanged) {
      // End the open interval at the last input (never before it started):
      // the open slice is genuinely active only up to the last input. The
      // previous-sample clamp used to live here; it capped retroactivity at
      // ~2s and is removed for this transition.
      intervalStartMs = Number.isFinite(requestedTransitionMs)
        ? Math.max(this.activeInterval.startedAtMs, Math.min(wall.getTime(), requestedTransitionMs))
        : wall.getTime();
      if (retroactiveIdle) {
        this.store.reclassifyActiveSince?.(sessionRef, requestedTransitionMs, this.activeInterval.startedAtMs);
      }
      this.store.end(this.activeInterval.sessionRef, new Date(intervalStartMs).toISOString(), 'classification_changed');
      this.activeInterval = false;
    } else if (retroactiveIdle && !this.activeInterval) {
      // A heartbeat checkpoint closed the open interval just before this
      // sample, so there is no open interval to end. Reclassify the ended
      // slices since the last input, and start the new idle interval where
      // the last ended slice stopped (last sample wall) so it neither
      // overlaps the reclassified slices nor leaves a gap.
      this.store.reclassifyActiveSince?.(
        sessionRef, requestedTransitionMs, this.lastSample?.wall?.getTime() ?? wall.getTime(),
      );
      intervalStartMs = Math.min(
        wall.getTime(),
        Math.max(requestedTransitionMs, this.lastSample?.wall?.getTime() ?? wall.getTime()),
      );
    }
    if (this.activeInterval && wall.getTime() - this.activeInterval.startedAtMs >= this.maxSegmentMs) {
      this.store.end(this.activeInterval.sessionRef, wall.toISOString(), 'segment_limit');
      this.activeInterval = false;
    }
    if (!this.activeInterval) {
      if (intervalStartMs === wall.getTime()
        && this.checkpointEndMs !== null
        && this.checkpointState === state
        && wall.getTime() - this.checkpointEndMs >= 0
        && wall.getTime() - this.checkpointEndMs <= 6_000) {
        intervalStartMs = this.checkpointEndMs;
      }
      this.checkpointEndMs = null;
      this.checkpointState = null;
      const effectiveStartMs = this.eligibility.leaseIssuedMs !== null
        ? Math.max(intervalStartMs, this.eligibility.leaseIssuedMs)
        : intervalStartMs;
      const effectiveWall = effectiveStartMs === intervalStartMs ? new Date(intervalStartMs) : new Date(effectiveStartMs);
      this.store.start({
        sessionRef, state, connectivityState: this.connectivityState(),
        startedAt: effectiveWall.toISOString(), authorization: this.eligibility.authorization,
      });
      this.activeInterval = { sessionRef, state, startedAtMs: effectiveStartMs };
      this.store.touch(sessionRef, new Date(Math.max(effectiveStartMs, wall.getTime())).toISOString());
      this.lastSample = { wall, monotonicMs };
      return this.status();
    }
    // Heating fix: last_sampled_at is crash-recovery evidence only;
    // writing SQLite on every 2s sample is churn. Persist every 15s;
    // interval close always writes the exact end time.
    if (!this.lastTouchPersistMs || wall.getTime() - this.lastTouchPersistMs >= 15000) {
      this.lastTouchPersistMs = wall.getTime();
      this.store.touch(sessionRef, wall.toISOString());
    }
    this.lastSample = { wall, monotonicMs };

    return this.status();
  }

  stop(at = this.lastSample?.wall ?? this.now(), reason = 'tracking_stopped') {
    this.checkpointEndMs = null;
    this.checkpointState = null;
    if (!this.activeInterval) return;
    this.store.end(this.activeInterval.sessionRef, at.toISOString(), reason);
    this.activeInterval = false;
  }

  checkpoint(reason = 'synchronization_checkpoint') {
    if (!this.activeInterval) return;
    const endWall = this.lastSample?.wall ?? this.now();
    this.store.end(this.activeInterval.sessionRef, endWall.toISOString(), reason);
    this.checkpointEndMs = endWall.getTime();
    this.checkpointState = this.activeInterval.state;
    this.activeInterval = false;
  }

  hasClockJump(wall, monotonicMs) {
    const wallDelta = wall.getTime() - this.lastSample.wall.getTime();
    const monotonicDelta = monotonicMs - this.lastSample.monotonicMs;
    return Math.abs(wallDelta - monotonicDelta) > this.maxClockDriftMs;
  }

  status() {
    return {
      tracking: Boolean(this.activeInterval),
      eligible: Boolean(this.eligibility),
      suspended: this.suspended,
      screenLocked: this.screenLocked,
      state: this.activeInterval?.state ?? null,
      sessionRef: this.eligibility?.sessionId ?? null,
      authorizedUntilUtc: this.eligibility ? new Date(this.eligibility.leaseExpiry).toISOString() : null,
      // True once the signed lease window has lapsed but local collection
      // is continuing offline under the last authorization (will sync).
      offlineContinuation: Boolean(this.eligibility) && this.now().getTime() >= this.eligibility.leaseExpiry,
    };
  }
}

const crypto = require('node:crypto');
module.exports = { ActivityEngine };
