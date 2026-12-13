function jitteredBackoff(capMs, minimumMs, maximumMs, random = Math.random) {
  const cap = Math.max(minimumMs, Math.min(maximumMs, Math.trunc(capMs)));
  const floor = Math.ceil(cap / 2);
  const sample = Math.max(0, Math.min(1, Number(random()) || 0));

  return Math.min(cap, floor + Math.floor(sample * (cap - floor + 1)));
}

function nextBackoffCap(capMs, minimumMs, maximumMs) {
  return Math.min(maximumMs, Math.max(minimumMs, Math.trunc(capMs) * 2));
}

module.exports = { jitteredBackoff, nextBackoffCap };
