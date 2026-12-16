// Sync retry gate (D6, 2026-12-16).
//
// Before this, the heartbeat flushed pending activity every ~15s
// regardless of the sync chain's backoff, so a failing
// activity-batches endpoint was hit indefinitely at heartbeat cadence,
// and a 429 Retry-After was parsed but ignored. One shared gate now
// governs every automatic flush (heartbeat, sync chain, state-flip):
// after a failure, automatic flushes wait out the jittered backoff —
// or the server's Retry-After when it is longer. Explicit user action
// (Sync now) and the quit flush may force past the gate.
const { jitteredBackoff, nextBackoffCap } = require('./retry-backoff.cjs');

class SyncGate {
  constructor({ initialMs = 60_000, maxMs = 600_000, random = Math.random } = {}) {
    this.initialMs = initialMs;
    this.maxMs = maxMs;
    this.random = random;
    this.capMs = initialMs;
    this.nextAllowedAtMs = 0;
  }

  /** Automatic flushes may run only at/after nextAllowedAtMs. */
  canFlush(nowMs = Date.now(), { force = false } = {}) {
    return force === true || nowMs >= this.nextAllowedAtMs;
  }

  /** Milliseconds until an automatic flush is allowed again. */
  waitMs(nowMs = Date.now()) {
    return Math.max(0, this.nextAllowedAtMs - nowMs);
  }

  recordSuccess() {
    this.capMs = this.initialMs;
    this.nextAllowedAtMs = 0;
  }

  /**
   * Record a failed flush/heartbeat and return the delay before the
   * next automatic attempt. A server Retry-After (429) always wins
   * when it is longer than the jittered backoff.
   */
  recordFailure(error, nowMs = Date.now()) {
    const backoff = jitteredBackoff(this.capMs, this.initialMs, this.maxMs, this.random);
    this.capMs = nextBackoffCap(this.capMs, this.initialMs, this.maxMs);
    const retryAfterMs = Number.isFinite(Number(error?.retryAfterSeconds))
      ? Math.max(0, Number(error.retryAfterSeconds)) * 1000
      : 0;
    const delay = Math.max(backoff, retryAfterMs);
    this.nextAllowedAtMs = nowMs + delay;
    return delay;
  }
}

/** Delay for a scheduled retry: backoff, but never before Retry-After. */
function retryDelayMs(error, backoffMs) {
  const retryAfterMs = Number.isFinite(Number(error?.retryAfterSeconds))
    ? Math.max(0, Number(error.retryAfterSeconds)) * 1000
    : 0;
  return Math.max(backoffMs, retryAfterMs);
}

module.exports = { SyncGate, retryDelayMs };
