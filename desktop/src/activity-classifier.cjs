const DEFAULT_IDLE_THRESHOLD_SECONDS = 5 * 60;
// Server policy bounds (IdleControlSetting): 60..3600 seconds. A value
// outside them (e.g. milliseconds sent by mistake, 300000) must never be
// adopted — it would keep Idle at 0 for hours on a screen-on, no-input
// laptop. Keep the last trusted threshold instead.
const MIN_IDLE_THRESHOLD_SECONDS = 60;
const MAX_IDLE_THRESHOLD_SECONDS = 3600;

function normalizeIdleThresholdSeconds(value, fallback = DEFAULT_IDLE_THRESHOLD_SECONDS) {
  if (Number.isInteger(value) && value >= MIN_IDLE_THRESHOLD_SECONDS
    && value <= MAX_IDLE_THRESHOLD_SECONDS) return value;
  return Number.isInteger(fallback) && fallback >= MIN_IDLE_THRESHOLD_SECONDS
    && fallback <= MAX_IDLE_THRESHOLD_SECONDS ? fallback : DEFAULT_IDLE_THRESHOLD_SECONDS;
}

function classifyInactivity(idleSeconds, thresholdSeconds = DEFAULT_IDLE_THRESHOLD_SECONDS, { screenLocked = false, suspended = false } = {}) {
  // A locked screen is positive no-input evidence, not missing telemetry.
  // Treating lock as 'unknown' left Idle at 0 forever on laptops where the
  // flag stuck true while the screen was ON: a screensaver counts as
  // 'locked' in getSystemIdleState but exiting it fires no unlock-screen
  // event, and a missed unlock event had the same effect. Classify by the
  // OS idle age exactly as when unlocked (retroactive after the
  // threshold), locked or not. Suspend is different: the machine is
  // asleep, so that time stays unclassified.
  void screenLocked;
  if (suspended || !Number.isFinite(idleSeconds) || !Number.isInteger(thresholdSeconds)
    || thresholdSeconds < 1 || idleSeconds < 0) return 'unknown';
  return idleSeconds > thresholdSeconds ? 'idle' : 'active';
}

function estimateClassificationTransitionMs({
  previousState,
  nextState,
  sampledAtMs,
  idleSeconds,
  thresholdSeconds,
  previousSampleAtMs,
}) {
  if (!Number.isFinite(sampledAtMs)) return null;
  let transitionAtMs = sampledAtMs;
  // Lower bound for the transition. An idle->active transition can never be
  // earlier than the previous sample (input was observed then). An
  // active->idle transition is RETROACTIVE (Dec 2026): the full no-input
  // period counts as idle, backdated to the last input
  // (sampledAt - idleSeconds), not to the threshold crossing. The previous
  // sample is therefore not a lower bound for it.
  let lowerBoundMs = 0;
  if (Number.isFinite(idleSeconds) && idleSeconds >= 0 && Number.isInteger(thresholdSeconds) && thresholdSeconds > 0) {
    if (previousState === 'active' && nextState === 'idle') {
      transitionAtMs = sampledAtMs - Math.max(0, idleSeconds) * 1000;
    } else if (previousState === 'idle' && nextState === 'active') {
      transitionAtMs = sampledAtMs - idleSeconds * 1000;
      lowerBoundMs = Number.isFinite(previousSampleAtMs) ? Math.min(sampledAtMs, previousSampleAtMs) : sampledAtMs;
    }
  }
  return Math.max(lowerBoundMs, Math.min(sampledAtMs, transitionAtMs));
}

module.exports = {
  DEFAULT_IDLE_THRESHOLD_SECONDS,
  MIN_IDLE_THRESHOLD_SECONDS,
  MAX_IDLE_THRESHOLD_SECONDS,
  normalizeIdleThresholdSeconds,
  classifyInactivity,
  estimateClassificationTransitionMs,
};
