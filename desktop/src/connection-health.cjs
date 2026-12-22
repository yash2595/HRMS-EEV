// Connection health truth for the companion banner.
//
// One failed heartbeat (a single timeout on a slow/free-tier server,
// a one-second network blip) must NOT read as "connection lost" —
// that alarm fired on the first failure and panicked the employee
// while tracking and local buffering were working perfectly
// (2026-12-14 video: paired, Active 14m34s Idle 13m41s, banner
// "E2V connection lost — retrying / HTTPS heartbeat failed").
//
// States:
//   online   — last heartbeat succeeded.
//   degraded — 1..2 consecutive failures, or outage < 180s. Quiet
//              retrying; recording continues locally, data is safe.
//   lost     — >= 3 consecutive failures AND outage >= 90s, or
//              outage >= 180s (the server heartbeat-freshness
//              window) regardless of count. Only now may the UI say
//              "connection lost", with the exact last-success time.
// Recovery is automatic: the next success resets everything.
const LOST_FAILURE_COUNT = 3;
const LOST_MIN_OUTAGE_MS = 90_000;
const LOST_OUTAGE_MS = 180_000;

class ConnectionHealth {
  constructor() {
    this.consecutiveFailures = 0;
    this.lastSuccessAtMs = null;
    this.firstFailureAtMs = null;
    this.lastFailureReason = null;
  }

  recordSuccess(nowMs = Date.now()) {
    const recovered = this.consecutiveFailures > 0;
    this.consecutiveFailures = 0;
    this.firstFailureAtMs = null;
    this.lastFailureReason = null;
    this.lastSuccessAtMs = nowMs;
    return { state: 'online', recovered, ...this.snapshot(nowMs) };
  }

  recordFailure(reason, nowMs = Date.now()) {
    if (this.consecutiveFailures === 0) this.firstFailureAtMs = nowMs;
    this.consecutiveFailures += 1;
    this.lastFailureReason = typeof reason === 'string' && reason ? reason : null;
    return this.snapshot(nowMs);
  }

  outageMs(nowMs = Date.now()) {
    if (this.consecutiveFailures === 0) return 0;
    const since = this.lastSuccessAtMs ?? this.firstFailureAtMs;
    return since === null ? 0 : Math.max(0, nowMs - since);
  }

  state(nowMs = Date.now()) {
    if (this.consecutiveFailures === 0) return 'online';
    const outage = this.outageMs(nowMs);
    if (outage >= LOST_OUTAGE_MS) return 'lost';
    if (this.consecutiveFailures >= LOST_FAILURE_COUNT && outage >= LOST_MIN_OUTAGE_MS) return 'lost';
    return 'degraded';
  }

  snapshot(nowMs = Date.now()) {
    return {
      connectionHealth: this.state(nowMs),
      consecutiveHeartbeatFailures: this.consecutiveFailures,
      lastHeartbeatSuccessAtUtc: this.lastSuccessAtMs === null
        ? null : new Date(this.lastSuccessAtMs).toISOString(),
      heartbeatOutageSeconds: Math.floor(this.outageMs(nowMs) / 1000),
      lastHeartbeatFailureReason: this.lastFailureReason,
    };
  }
}

module.exports = { ConnectionHealth, LOST_FAILURE_COUNT, LOST_MIN_OUTAGE_MS, LOST_OUTAGE_MS };
