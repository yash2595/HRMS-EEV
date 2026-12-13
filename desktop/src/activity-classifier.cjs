const DEFAULT_IDLE_THRESHOLD_SECONDS = 5 * 60;

function classifyInactivity(idleSeconds, thresholdSeconds = DEFAULT_IDLE_THRESHOLD_SECONDS, { screenLocked = false, suspended = false } = {}) {
  if (screenLocked || suspended || !Number.isFinite(idleSeconds) || !Number.isInteger(thresholdSeconds)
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

module.exports = { DEFAULT_IDLE_THRESHOLD_SECONDS, classifyInactivity, estimateClassificationTransitionMs };
