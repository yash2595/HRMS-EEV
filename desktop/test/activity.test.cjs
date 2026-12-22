const assert = require('node:assert/strict');
const os = require('node:os');
const path = require('node:path');
const fs = require('node:fs');
const { DatabaseSync } = require('node:sqlite');
const test = require('node:test');
const { ActivityEngine } = require('../src/activity-engine.cjs');
const { ActivityStore } = require('../src/activity-store.cjs');
const { DEFAULT_IDLE_THRESHOLD_SECONDS, normalizeIdleThresholdSeconds, classifyInactivity, estimateClassificationTransitionMs } = require('../src/activity-classifier.cjs');

function fixture() {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-work-mode-'));
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  let clock = time(0);
  let monotonic = 0;
  let connectivity = 'connected';
  const engine = new ActivityEngine({
    store, now: () => clock, monotonicNow: () => monotonic,
    connectivityState: () => connectivity,
  });
  const cleanup = () => {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  };
  return {
    directory, store, engine, cleanup,
    setNow: (second) => { clock = time(second); monotonic = second * 1000; },
    setConnectivity: (state) => { connectivity = state; },
  };
}

function time(second) { return new Date(Date.UTC(2026, 0, 1, 9, 0, second)); }

function recordInterval(store, sessionRef, state, startSecond, endSecond, endReason, connectivityState = 'connected') {
  store.start({
    sessionRef, state, connectivityState,
    startedAt: time(startSecond).toISOString(),
  });
  store.end(sessionRef, time(endSecond).toISOString(), endReason);
}

function authorize(engine, sessionId, workMode = 'SYSTEM_WORK', connected = true, leaseDurationMs = 5 * 60 * 1000) {
  if (workMode !== 'SYSTEM_WORK' || !connected) {
    engine.setEligibility({ authorized: false, connected, sessionId, workMode });
    return;
  }
  const issued = new Date(engine.now()).toISOString();
  const expiry = new Date(Date.parse(issued) + leaseDurationMs).toISOString();
  engine.setEligibility({
    authorized: true,
    connected: true,
    sessionId,
    workMode,
    authorization: {
      serverSessionId: sessionId,
      workModeIntervalId: 'mode-1',
      offlineLease: {
        lease_id: `lease-${sessionId}`,
        expires_at_utc: expiry,
      },
    },
  });
}

test('idle threshold separates active, idle, locked, suspended and unknown telemetry', () => {
  assert.equal(DEFAULT_IDLE_THRESHOLD_SECONDS, 300);
  assert.equal(classifyInactivity(299), 'active');
  assert.equal(classifyInactivity(300), 'active');
  assert.equal(classifyInactivity(301), 'idle');
  assert.equal(classifyInactivity(299, 300), 'active');
  assert.equal(classifyInactivity(300, 300), 'active');
  assert.equal(classifyInactivity(301, 300), 'idle');
  assert.equal(classifyInactivity(0, 300, { screenLocked: true }), 'active');
  assert.equal(classifyInactivity(301, 300, { screenLocked: true }), 'idle');
  assert.equal(classifyInactivity(900, 300, { suspended: true }), 'unknown');
  assert.equal(classifyInactivity(Number.NaN, 300), 'unknown');
});

test('idle state transitions are estimated at the input, not the threshold boundary', () => {
  // Retroactive idle (Dec 2026): 302s of no input at 312s means the last
  // input was at 10s — the full 302s is idle, not 300s active + 2s idle.
  // The previous sample is no longer a lower bound for active->idle.
  assert.equal(estimateClassificationTransitionMs({
    previousState: 'active', nextState: 'idle', sampledAtMs: 312_000,
    idleSeconds: 302, thresholdSeconds: 300, previousSampleAtMs: 10_000,
  }), 10_000);
  assert.equal(estimateClassificationTransitionMs({
    previousState: 'idle', nextState: 'active', sampledAtMs: 322_000,
    idleSeconds: 2, thresholdSeconds: 300, previousSampleAtMs: 312_000,
  }), 320_000);
  assert.equal(estimateClassificationTransitionMs({
    previousState: 'active', nextState: 'idle', sampledAtMs: 312_000,
    idleSeconds: 302, thresholdSeconds: 300, previousSampleAtMs: 311_500,
  }), 10_000);
});

test('delayed idle samples store retroactive boundaries and current totals', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-boundary', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    // Last input was at 10s (302s idle at 312s): the full period since the
    // last input is idle — 10s active, 302s idle, not 310s active + 2s idle.
    engine.sample('idle', time(312), 312_000, time(10));

    let [idle, active] = store.recent();
    assert.equal(active.ended_at_utc, time(10).toISOString());
    assert.equal(idle.started_at_utc, time(10).toISOString());
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(313).toISOString()), {
      activeSeconds: 10, idleSeconds: 302, unverifiedSeconds: 0,
      pendingCount: 1, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 3,
    });

    engine.sample('active', time(322), 322_000, time(320));
    [active, idle] = store.recent();
    assert.equal(idle.ended_at_utc, time(320).toISOString());
    assert.equal(active.started_at_utc, time(320).toISOString());
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(323).toISOString()), {
      activeSeconds: 12, idleSeconds: 310, unverifiedSeconds: 0,
      pendingCount: 2, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 4,
    });
  } finally { cleanup(); }
});

test('301 seconds of no input counts as 301 seconds idle and zero active', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-301', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('idle', time(301), 301_000, time(0));

    const [idle, active] = store.recent();
    assert.equal(active.state, 'active');
    assert.equal(active.started_at_utc, time(0).toISOString());
    assert.equal(active.ended_at_utc, time(0).toISOString());
    assert.equal(active.duration_seconds, 0);
    assert.equal(idle.state, 'idle');
    assert.equal(idle.started_at_utc, time(0).toISOString());
    assert.equal(idle.ended_at_utc, null);
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(302).toISOString()), {
      activeSeconds: 0, idleSeconds: 301, unverifiedSeconds: 0,
      pendingCount: 0, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 0,
    });
  } finally { cleanup(); }
});

test('auto-lock before threshold still becomes retroactive idle, not zero', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-autolock', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    // Laptop auto-locks at 70s (before 300s threshold); sampler keeps
    // classifying by OS idle age while locked.
    engine.setScreenLocked(true);
    engine.sample('active', time(70), 70_000);
    engine.sample('idle', time(312), 312_000, time(10));
    assert.equal(engine.status().screenLocked, true);
    assert.equal(engine.status().state, 'idle');
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(313).toISOString()), {
      activeSeconds: 10, idleSeconds: 302, unverifiedSeconds: 0,
      pendingCount: 1, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 3,
    });
    // Missed unlock event reconciliation path: poll clears the flag and
    // tracking continues without a restart.
    engine.setScreenLocked(false);
    engine.sample('active', time(322), 322_000, time(320));
    assert.equal(engine.status().state, 'active');
  } finally { cleanup(); }
});

test('screen ON, no input 5+ minutes, stuck locked flag: idle is exact, never zero', () => {
  // Regression (2026-12-21, second laptop): screen was active/unlocked
  // and untouched for 5+ minutes, yet Idle showed 0. Cause in the old
  // build: screenLocked stuck true (screensaver counts as 'locked' in
  // getSystemIdleState, its exit fires no unlock event; a missed unlock
  // event does the same) and classify returned 'unknown' forever. The
  // flag is never cleared in this test — idle must still count exactly.
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-stuck-locked', 'SYSTEM_WORK', true, 20 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    engine.setScreenLocked(true); // screensaver / missed unlock; never cleared
    // Last input at 10s; at 312s the OS idle age is 302s (> 300 threshold).
    assert.equal(classifyInactivity(302, 300, { screenLocked: engine.screenLocked }), 'idle');
    engine.sample('idle', time(312), 312_000, time(10));
    engine.sample('idle', time(600), 600_000, time(10));
    engine.checkpoint('heartbeat_checkpoint');
    assert.equal(engine.status().screenLocked, true);
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(601).toISOString()), {
      activeSeconds: 10, idleSeconds: 590, unverifiedSeconds: 0,
      pendingCount: 2, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 2,
    });
  } finally { cleanup(); }
});

test('missed resume event: stuck suspended flag does not pin idle at zero', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-stuck-suspended', 'SYSTEM_WORK', true, 20 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    engine.suspend(); // resume event never arrives
    // Screen is ON again and untouched; sampler reconciles in main, and
    // the engine itself must not stay suspended on an idle sample. The
    // sleep gap (10s..400s) stays unclassified — idle starts at 400s.
    engine.sample('idle', time(400), 400_000, time(400));
    assert.equal(engine.status().suspended, false);
    assert.equal(engine.status().state, 'idle');
    engine.sample('idle', time(460), 460_000, time(400));
    engine.checkpoint('heartbeat_checkpoint');
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(461).toISOString()), {
      activeSeconds: 10, idleSeconds: 60, unverifiedSeconds: 0,
      pendingCount: 2, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 14,
    });
  } finally { cleanup(); }
});

test('idle threshold outside the 60..3600 policy range is never adopted', () => {
  assert.equal(normalizeIdleThresholdSeconds(300, 300), 300);
  assert.equal(normalizeIdleThresholdSeconds(60, 300), 60);
  assert.equal(normalizeIdleThresholdSeconds(3600, 300), 3600);
  // Milliseconds-by-mistake or any out-of-range value keeps the trusted
  // threshold instead of pinning Idle at 0 for hours.
  assert.equal(normalizeIdleThresholdSeconds(300_000, 300), 300);
  assert.equal(normalizeIdleThresholdSeconds(0, 300), 300);
  assert.equal(normalizeIdleThresholdSeconds(Number.NaN, 300), 300);
  assert.equal(normalizeIdleThresholdSeconds(30, 300), 300);
});

test('idle after a heartbeat checkpoint still backdates to the last input', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-checkpoint-idle', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    // Heartbeat checkpoint closes the open interval just before the
    // threshold-crossing sample; the transition must still be retroactive.
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('idle', time(312), 312_000, time(10));

    const [idle, active] = store.recent();
    assert.equal(active.ended_at_utc, time(10).toISOString());
    assert.equal(idle.started_at_utc, time(10).toISOString());
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(313).toISOString()), {
      activeSeconds: 10, idleSeconds: 302, unverifiedSeconds: 0,
      pendingCount: 1, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 3,
    });
  } finally { cleanup(); }
});

test('retroactive idle reclassifies checkpoint slices stored since the last input', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-reclassify', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(12), 12_000);
    engine.sample('active', time(20), 20_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(22), 22_000);
    engine.sample('active', time(30), 30_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(32), 32_000);
    // Last input at 10s; slices [12,20] and [22,30] ran after it.
    engine.sample('idle', time(312), 312_000, time(10));

    const rows = store.recent(10);
    const byStart = new Map(rows.map((row) => [row.started_at_utc, row]));
    assert.equal(byStart.get(time(0).toISOString()).state, 'active');
    // Checkpoint splits are contiguous (overnight audit 2026-12-14): the
    // slice after a heartbeat checkpoint starts exactly where the previous
    // slice ended, so no 2s gaps leak into unknown time.
    assert.equal(byStart.get(time(10).toISOString()).state, 'idle');
    assert.equal(byStart.get(time(20).toISOString()).state, 'idle');
    const at30 = rows.filter((row) => row.started_at_utc === time(30).toISOString());
    assert.equal(at30.filter((row) => row.state === 'idle' && row.ended_at_utc === null).length, 1);
    assert.equal(at30.filter((row) => row.state === 'active' && row.duration_seconds === 0).length, 1);
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(313).toISOString()), {
      // Idle = the full retroactive episode [10,312] = 302s exactly.
      activeSeconds: 10, idleSeconds: 302, unverifiedSeconds: 0,
      pendingCount: 3, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 3,
    });
  } finally { cleanup(); }
});

test('already-synced slices are flagged for server reclassify and sent under the same event id', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-reclassify-synced', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(12), 12_000);
    engine.sample('active', time(20), 20_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(22), 22_000);
    const syncedIds = store.recent(10).map((row) => row.sync_id);
    assert.equal(store.markSynced(syncedIds), syncedIds.length);
    engine.sample('active', time(32), 32_000);
    engine.sample('idle', time(312), 312_000, time(10));

    const rows = store.recent(10);
    const byStart = new Map(rows.map((row) => [row.started_at_utc, row]));
    assert.equal(byStart.get(time(0).toISOString()).state, 'active');
    assert.equal(byStart.get(time(0).toISOString()).reclassify_pending, 0);
    // Contiguous checkpoint splits: the flipped slice is [10,20].
    assert.equal(byStart.get(time(10).toISOString()).state, 'idle');
    assert.equal(byStart.get(time(10).toISOString()).reclassify_pending, 1);
    assert.ok(syncedIds.includes(byStart.get(time(10).toISOString()).sync_id));
    const batches = store.pendingBatches(50);
    // Only the reclassified slice is due: the [0,10] slice was already
    // synced and is not reclassified, and the zero-length slice is dropped.
    assert.equal(batches.flat().length, 1);
    const reclassified = batches.flat().filter((row) => row.reclassify_pending === 1);
    assert.equal(reclassified.length, 1);
    assert.equal(reclassified[0].state, 'idle');
    assert.equal(store.clearReclassifyPending([reclassified[0].sync_id]), 1);
    assert.equal(store.pendingBatches(50).flat().filter((row) => row.reclassify_pending === 1).length, 0);
  } finally { cleanup(); }
});

test('retroactive idle splits a straddling unsynced slice at the last input', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-reclassify-split', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(50), 50_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(60), 60_000);
    engine.sample('active', time(100), 100_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(110), 110_000);
    // Last input at 75s, inside the [60,100] slice.
    engine.sample('idle', time(375), 375_000, time(75));

    const rows = store.recent(10);
    const byStart = new Map(rows.map((row) => [row.started_at_utc, row]));
    assert.equal(byStart.get(time(0).toISOString()).state, 'active');
    assert.equal(byStart.get(time(0).toISOString()).duration_seconds, 50);
    const activePart = byStart.get(time(60).toISOString());
    const idlePart = byStart.get(time(75).toISOString());
    assert.equal(activePart.state, 'active');
    assert.equal(activePart.ended_at_utc, time(75).toISOString());
    assert.equal(activePart.duration_seconds, 15);
    assert.equal(idlePart.state, 'idle');
    assert.equal(idlePart.ended_at_utc, time(100).toISOString());
    assert.equal(idlePart.duration_seconds, 25);
    assert.equal(idlePart.sync_state, 'pending');
    assert.notEqual(idlePart.sync_id, activePart.sync_id);
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(376).toISOString()), {
      activeSeconds: 65, idleSeconds: 290, unverifiedSeconds: 0,
      pendingCount: 3, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 18,
    });
  } finally { cleanup(); }
});

test('retroactive idle never reclassifies across a break', () => {
  const { engine, store, cleanup, setNow } = fixture();
  try {
    authorize(engine, 'session-reclassify-break', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(40), 40_000);
    setNow(50);
    engine.setBreak(true);
    engine.setBreak(false);
    authorize(engine, 'session-reclassify-break', 'SYSTEM_WORK', true, 10 * 60 * 1000);
    engine.sample('active', time(60), 60_000);
    // Claimed last input at 20s is inside the break; the [0,50] slice
    // ended by break_started must stay active.
    engine.sample('idle', time(320), 320_000, time(20));

    const rows = store.recent(10);
    const byStart = new Map(rows.map((row) => [row.started_at_utc, row]));
    assert.equal(byStart.get(time(0).toISOString()).state, 'active');
    assert.equal(byStart.get(time(0).toISOString()).end_reason, 'break_started');
    // Two rows start at 60s: the zero-length active slice and the new idle
    // interval; the break-ended slice before them must stay active.
    const at60 = rows.filter((row) => row.started_at_utc === time(60).toISOString());
    assert.equal(at60.filter((row) => row.state === 'idle' && row.ended_at_utc === null).length, 1);
    assert.equal(at60.filter((row) => row.state === 'active' && row.duration_seconds === 0).length, 1);
    assert.deepEqual(store.todaySummary(time(0).toISOString(), time(321).toISOString()), {
      activeSeconds: 50, idleSeconds: 260, unverifiedSeconds: 0,
      pendingCount: 1, syncedCount: 0, rejectedCount: 0, rejectedSeconds: 0, productivityPercent: 16,
    });
  } finally { cleanup(); }
});

test('301 seconds without input counts the full 301 seconds as idle in the live companion totals', () => {
  const { store, cleanup } = fixture();
  try {
    store.start({ sessionRef: 'one-session', state: 'active', connectivityState: 'connected', startedAt: time(0).toISOString() });
    store.end('one-session', time(300).toISOString(), 'idle_transition');
    store.start({ sessionRef: 'one-session', state: 'idle', connectivityState: 'connected', startedAt: time(300).toISOString() });
    store.end('one-session', time(301).toISOString(), 'test_checkpoint');

    const summary = store.todaySummary(time(0).toISOString(), time(302).toISOString(), 300);
    assert.equal(summary.activeSeconds, 0);
    assert.equal(summary.idleSeconds, 301);
    assert.equal(summary.productivityPercent, 0);
  } finally { cleanup(); }
});

test('retroactive idle totals bridge routine heartbeat gaps and count each idle run once', () => {
  const { store, cleanup } = fixture();
  try {
    recordInterval(store, 'gapped-session', 'active', 0, 100, 'heartbeat_checkpoint');
    recordInterval(store, 'gapped-session', 'active', 102, 200, 'authorization_renewal_checkpoint');
    recordInterval(store, 'gapped-session', 'active', 202, 300, 'classification_changed');
    recordInterval(store, 'gapped-session', 'idle', 300, 301, 'heartbeat_checkpoint');
    recordInterval(store, 'gapped-session', 'idle', 303, 310, 'classification_changed');

    const summary = store.todaySummary(time(0).toISOString(), time(311).toISOString(), 300, 2);
    assert.equal(summary.activeSeconds, 0);
    assert.equal(summary.idleSeconds, 310);
    assert.equal(summary.unverifiedSeconds, 0);
    assert.equal(summary.pendingCount, 5);
    assert.equal(summary.productivityPercent, 0);
  } finally { cleanup(); }
});

test('retroactive idle totals do not bridge an offline gap, even when it is shorter than one sample window', () => {
  const { store, cleanup } = fixture();
  try {
    recordInterval(store, 'offline-gap', 'active', 0, 100, 'heartbeat_checkpoint');
    recordInterval(store, 'offline-gap', 'active', 100, 102, 'telemetry_unavailable', 'offline');
    recordInterval(store, 'offline-gap', 'active', 102, 300, 'classification_changed');
    recordInterval(store, 'offline-gap', 'idle', 300, 301, 'heartbeat_checkpoint');

    const summary = store.todaySummary(time(0).toISOString(), time(302).toISOString(), 300, 2);
    assert.equal(summary.activeSeconds, 298);
    assert.equal(summary.idleSeconds, 1);
    assert.equal(summary.unverifiedSeconds, 2);
  } finally { cleanup(); }
});

test('retroactive idle totals do not bridge gaps larger than the sampler tolerance', () => {
  const { store, cleanup } = fixture();
  try {
    recordInterval(store, 'long-gap', 'active', 0, 100, 'heartbeat_checkpoint');
    recordInterval(store, 'long-gap', 'active', 104, 300, 'classification_changed');
    recordInterval(store, 'long-gap', 'idle', 300, 301, 'heartbeat_checkpoint');

    const summary = store.todaySummary(time(0).toISOString(), time(302).toISOString(), 300, 2);
    assert.equal(summary.activeSeconds, 296);
    assert.equal(summary.idleSeconds, 1);
    assert.equal(summary.unverifiedSeconds, 0);
  } finally { cleanup(); }
});

test('desktop sampler limits polling to five seconds for fresh status updates', () => {
  const html = fs.readFileSync(path.join(__dirname, '../src/index.html'), 'utf8');
  const main = fs.readFileSync(path.join(__dirname, '../src/main.cjs'), 'utf8');
  assert.match(html, /id="sample-interval"[^>]*min="2" max="5"/);
  assert.match(main, /sampleInterval > 5/);
  assert.match(main, /Math\.min\(settings\.sampleIntervalSeconds, 5\)/);
});

test('companion exposes idle threshold as a read-only HRMS policy', () => {
  const html = fs.readFileSync(path.join(__dirname, '../src/index.html'), 'utf8');
  assert.match(html, /id="idle-threshold-value"/);
  assert.doesNotMatch(html, /id="idle-threshold"/);
  assert.match(html, /HRMS sets the inactivity threshold; it cannot be changed on this computer/);
});

test('only authorized System Work intervals persist active and idle classifications', () => {
  const { engine, store, cleanup, setNow } = fixture();
  try {
    engine.sample('active', time(0), 0);
    assert.equal(store.recent().length, 0);
    authorize(engine, 'session-a');
    engine.sample('active', time(1), 1000);
    engine.sample('idle', time(6), 6000);
    setNow(7);
    authorize(engine, 'session-a', 'NON_SYSTEM_WORK');
    const [idle, active] = store.recent();
    assert.equal(active.state, 'active');
    assert.equal(active.connectivity_state, 'connected');
    assert.equal(active.end_reason, 'classification_changed');
    assert.equal(idle.state, 'idle');
    assert.equal(idle.connectivity_state, 'connected');
    assert.equal(idle.end_reason, 'eligibility_ended');
    assert.equal(store.recent().some((row) => 'productivity_score' in row || 'keystrokes' in row), false);
  } finally { cleanup(); }
});

test('an all-day Non System Work session records zero Electron intervals', () => {
  const { engine, store, cleanup, setNow } = fixture();
  try {
    // The employee clocks in and works ONLY in Non System Work all day
    // (meetings, calls, field work): the companion never becomes eligible,
    // so no activity interval is ever recorded — Electron tracking does
    // not happen in Non System Work, by design (2026-12-13).
    authorize(engine, 'session-nsw-only', 'NON_SYSTEM_WORK');
    engine.sample('active', time(0), 0);
    engine.sample('active', time(60), 60000);
    engine.sample('idle', time(300), 300000);
    setNow(3600);
    engine.sample('active', time(3600), 3600000);
    assert.equal(store.recent().length, 0);
    assert.equal(engine.status().tracking, false);
    assert.equal(engine.status().eligible, false);
  } finally { cleanup(); }
});

test('connectivity changes split intervals and offline telemetry stays separately labelled', () => {
  const { engine, store, cleanup, setNow, setConnectivity } = fixture();
  try {
    authorize(engine, 'session-network');
    engine.sample('active', time(0), 0);
    engine.sample('active', time(5), 5000);
    engine.checkpoint('network_checkpoint');
    setConnectivity('offline');
    setNow(6);
    engine.sample('idle', time(6), 6000);
    setNow(8);
    engine.sample('idle', time(8), 8000);
    engine.checkpoint('network_restored');

    const rows = store.recent();
    assert.equal(rows.length, 2);
    assert.equal(rows[0].connectivity_state, 'offline');
    assert.equal(rows[1].connectivity_state, 'connected');
    const batch = store.pendingBatches();
    assert.deepEqual(batch.flat().map((row) => row.connectivity_state).sort(), ['connected', 'offline']);
  } finally { cleanup(); }
});

test('connectivity change mid-segment splits at the sample without a checkpoint (QA D1)', () => {
  const { engine, store, cleanup, setConnectivity } = fixture();
  try {
    authorize(engine, 'session-connectivity-split', 'SYSTEM_WORK', true, 60 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(118), 118000);
    setConnectivity('offline');
    engine.sample('active', time(120), 120000);
    engine.sample('active', time(298), 298000);
    setConnectivity('connected');
    engine.sample('active', time(300), 300000);
    engine.sample('active', time(360), 360000);
    engine.stop(time(360), 'test_end');
    const rows = store.recent().slice().reverse();
    assert.deepEqual(rows.map((r) => [r.connectivity_state, r.duration_seconds, r.end_reason]), [
      ['connected', 120, 'connectivity_changed'],
      ['offline', 180, 'connectivity_changed'],
      ['connected', 60, 'test_end'],
    ]);
  } finally { cleanup(); }
});

test('breaks and disconnected eligibility close intervals without counting the gap', () => {
  const { engine, store, cleanup, setNow } = fixture();
  try {
    authorize(engine, 'session-b');
    engine.sample('active', time(2), 2000);
    setNow(3);
    engine.setBreak(true);
    engine.sample('idle', time(30), 30000);
    engine.setBreak(false);
    authorize(engine, 'session-b');
    engine.sample('active', time(40), 40000);
    setNow(41);
    authorize(engine, 'session-b', 'SYSTEM_WORK', false);
    const rows = store.recent();
    assert.equal(rows.length, 2);
    assert.equal(rows[0].end_reason, 'eligibility_ended');
    assert.equal(rows[1].end_reason, 'break_started');
    assert.equal(rows[1].duration_seconds, 1);
  } finally { cleanup(); }
});

test('screen lock keeps classifying by idle age; suspend gap stays unclassified', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-c');
    engine.sample('active', time(0), 0);
    engine.setScreenLocked(true);
    engine.sample('idle', time(40), 40000);
    engine.setScreenLocked(false);
    engine.resume();
    engine.sample('active', time(50), 50000);
    engine.suspend();
    engine.resume();
    engine.sample('idle', time(120), 120000);
    const rows = store.recent();
    assert.equal(rows.length, 4);
    assert.equal(rows[0].state, 'idle');
    assert.equal(rows[0].ended_at_utc, null);
    assert.equal(rows[1].end_reason, 'system_suspend');
    assert.equal(rows[2].state, 'idle');
    assert.equal(rows[3].state, 'active');
  } finally { cleanup(); }
});

test('clock changes close at the last trusted sample, exclude the gap, and keep tracking', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-d');
    engine.sample('active', time(0), 0);
    engine.sample('active', time(10), 10_000);
    engine.sample('active', new Date(time(10).getTime() + 180_000), 20_000);
    const [beforeChange] = store.recent();
    assert.equal(beforeChange.end_reason, 'clock_changed');
    assert.equal(beforeChange.duration_seconds, 10);
    assert.equal(store.recent().length, 1);
    // Tracking continuity: eligibility survives the jump; the next sample
    // starts a fresh interval on the corrected clock.
    assert.equal(engine.status().eligible, true);
    engine.sample('active', new Date(time(10).getTime() + 190_000), 30_000);
    assert.equal(engine.status().tracking, true);
    assert.equal(store.recent().length, 2);
  } finally { cleanup(); }
});

test('SQLite restart recovery closes at the last sample and rejects duplicate open intervals', () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-work-mode-restart-'));
  const databasePath = path.join(directory, 'activity.sqlite');
  let store = new ActivityStore(databasePath);
  store.start({ sessionRef: 'session-e', state: 'active', startedAt: time(0).toISOString() });
  store.touch('session-e', time(7).toISOString());
  assert.throws(() => store.start({ sessionRef: 'session-e', state: 'idle', startedAt: time(8).toISOString() }));
  store.close();
  store = new ActivityStore(databasePath);
  try {
    const [row] = store.recent();
    assert.equal(row.end_reason, 'app_restart');
    assert.equal(row.ended_at_utc, time(7).toISOString());
    assert.equal(row.duration_seconds, 7);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('SQLite uses durable WAL commits and atomically closes each interval once', () => {
  const { store, cleanup } = fixture();
  try {
    assert.equal(store.database.prepare('PRAGMA journal_mode').get().journal_mode, 'wal');
    assert.equal(store.database.prepare('PRAGMA synchronous').get().synchronous, 2);
    const syncId = store.start({ sessionRef: 'atomic-close', state: 'active', startedAt: time(0).toISOString() });
    store.touch('atomic-close', time(5).toISOString());
    assert.equal(store.end('atomic-close', time(6).toISOString(), 'checkpoint'), 1);
    assert.equal(store.end('atomic-close', time(7).toISOString(), 'duplicate_checkpoint'), 0);
    const [row] = store.recent();
    assert.equal(Number(store.database.prepare('SELECT id FROM activity_intervals WHERE sync_id = ?').get(row.sync_id).id), Number(syncId));
    assert.equal(row.ended_at_utc, time(6).toISOString());
    assert.equal(row.duration_seconds, 6);
    assert.equal(row.end_reason, 'checkpoint');
  } finally { cleanup(); }
});

test('switching authorized sessions ends the prior interval exactly once', () => {
  const { engine, store, cleanup, setNow } = fixture();
  try {
    authorize(engine, 'session-f');
    engine.sample('active', time(1), 1000);
    setNow(2);
    authorize(engine, 'session-g');
    engine.sample('active', time(2), 2000);
    assert.equal(store.recent().filter((row) => row.ended_at_utc === null).length, 1);
    assert.equal(store.recent()[1].end_reason, 'eligibility_ended');
  } finally { cleanup(); }
});

test('lease lapse never stops local collection: recording continues offline and will sync', () => {
  const { engine, store, cleanup, setNow, setConnectivity } = fixture();
  try {
    authorize(engine, 'session-expiry');
    engine.sample('active', time(0), 0);
    engine.sample('active', time(4), 4000);
    // Outage: heartbeat cannot renew the 5-minute lease. Collection must
    // continue past expiry (tracking continuity, 2026-12-13) — the old
    // behaviour stopped at the last sample and quit the app.
    setConnectivity('offline');
    setNow(301);
    engine.sample('active', time(301), 301000);
    setNow(900);
    engine.sample('idle', time(900), 900000);
    assert.equal(engine.status().eligible, true);
    assert.equal(engine.status().tracking, true);
    assert.equal(engine.status().offlineContinuation, true);
    const rows = store.recent();
    assert.ok(rows.length >= 2);
    assert.ok(rows.every((row) => row.end_reason !== 'authorization_expired'));
    // Buffered intervals stay pending locally for reconnect sync.
    assert.ok(store.pendingBatches().length >= 1);
  } finally { cleanup(); }
});

test('an expired stored lease restores offline collection after restart, a fresh one is required otherwise', () => {
  const { engine, cleanup, setNow } = fixture();
  try {
    setNow(3600);
    const authorization = {
      serverSessionId: 'session-restored',
      workModeIntervalId: 'mode-1',
      offlineLease: {
        lease_id: 'lease-restored',
        issued_at_utc: time(0).toISOString(),
        expires_at_utc: time(300).toISOString(),
      },
    };
    engine.setEligibility({
      authorized: true, connected: true, sessionId: 'session-restored',
      workMode: 'SYSTEM_WORK', authorization,
    });
    assert.equal(engine.status().eligible, false);
    engine.setEligibility({
      authorized: true, connected: true, sessionId: 'session-restored',
      workMode: 'SYSTEM_WORK', authorization, allowExpiredLease: true,
    });
    assert.equal(engine.status().eligible, true);
    assert.equal(engine.status().offlineContinuation, true);
    engine.sample('active', time(3600), 3600000);
    assert.equal(engine.status().tracking, true);
  } finally { cleanup(); }
});

test('server sessions split activity into bounded four-minute evidence segments', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-segment');
    engine.sample('active', time(0), 0);
    engine.sample('active', time(240), 240000);
    const rows = store.recent();
    assert.equal(rows.length, 2);
    assert.equal(rows[1].end_reason, 'segment_limit');
    assert.equal(rows[1].duration_seconds, 240);
  } finally { cleanup(); }
});

test('only acknowledged server event identifiers become synchronized and records remain stored', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-sync');
    engine.sample('active', time(0), 0);
    engine.sample('active', time(5), 5000);
    engine.checkpoint('sync');
    const pending = store.pendingBatches();
    assert.equal(pending.length, 1);
    assert.equal(pending[0][0].server_session_id, 'session-sync');
    assert.equal(store.markSynced(['unknown-id']), 0);
    assert.equal(store.markSynced([pending[0][0].sync_id]), 1);
    assert.equal(store.recent()[0].sync_state, 'synced');
    assert.equal(store.recent().length, 1);
  } finally { cleanup(); }
});

test('older local demo evidence is preserved and excluded from synchronization batches', () => {
  const { store, cleanup } = fixture();
  try {
    store.start({ sessionRef: 'old-demo', state: 'active', startedAt: time(0).toISOString() });
    store.end('old-demo', time(3).toISOString(), 'demo_stopped');
    assert.equal(store.recent()[0].sync_state, 'pending');
    assert.equal(store.pendingBatches().length, 0);
  } finally { cleanup(); }
});

test('existing local activity rows upgrade with unknown connectivity without rewriting history', () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-work-mode-legacy-'));
  const databasePath = path.join(directory, 'activity.sqlite');
  const legacy = new DatabaseSync(databasePath);
  legacy.exec(`
    CREATE TABLE activity_intervals (
      id INTEGER PRIMARY KEY, sync_id TEXT NOT NULL UNIQUE, session_ref TEXT NOT NULL,
      server_session_id TEXT, work_mode_interval_id TEXT, offline_lease_id TEXT,
      offline_lease_json TEXT, offline_lease_expires_at_utc TEXT,
      state TEXT NOT NULL CHECK (state IN ('active', 'idle')),
      started_at_utc TEXT NOT NULL, last_sampled_at_utc TEXT NOT NULL,
      ended_at_utc TEXT, duration_seconds INTEGER, end_reason TEXT,
      sync_state TEXT NOT NULL DEFAULT 'pending' CHECK (sync_state IN ('pending', 'synced'))
    );
    INSERT INTO activity_intervals (
      sync_id, session_ref, state, started_at_utc, last_sampled_at_utc,
      ended_at_utc, duration_seconds, end_reason, sync_state
    ) VALUES ('legacy-event', 'legacy-session', 'active', '2026-01-01T09:00:00.000Z',
      '2026-01-01T09:00:05.000Z', '2026-01-01T09:00:05.000Z', 5, 'segment_limit', 'synced');
  `);
  legacy.close();

  const store = new ActivityStore(databasePath);
  try {
    const [row] = store.recent();
    assert.equal(row.sync_id, 'legacy-event');
    assert.equal(row.connectivity_state, 'unknown');
    assert.equal(row.sync_state, 'synced');
    assert.equal(row.duration_seconds, 5);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('sub-second intervals do not stall sync batches and lease issued_at_utc clock skew is clamped', () => {
  const { engine, store, cleanup, setNow } = fixture();
  try {
    const lease = {
      lease_id: 'lease-clamp',
      issued_at_utc: '2026-01-01T09:00:05.000Z',
      expires_at_utc: '2026-01-01T09:05:05.000Z',
    };
    engine.setEligibility({
      authorized: true, connected: true, sessionId: 'session-clamp', workMode: 'SYSTEM_WORK',
      authorization: { serverSessionId: '99', workModeIntervalId: '7', offlineLease: lease },
    });
    // Zero-duration sample (<1s) that would fail backend >=1s rule
    engine.sample('active', time(3), 3000);
    engine.checkpoint('quick_stop');
    // Normal >=1s interval when wall clock is 2s behind lease issued_at_utc
    engine.sample('active', time(3), 3500);
    setNow(7);
    engine.sample('active', time(7), 7000);
    engine.checkpoint('valid_interval');

    const batches = store.pendingBatches();
    assert.equal(batches.length, 1);
    assert.equal(batches[0].length, 1);
    assert.equal(batches[0][0].started_at_utc, '2026-01-01T09:00:05.000Z');
    assert.equal(batches[0][0].ended_at_utc, '2026-01-01T09:00:07.000Z');
  } finally { cleanup(); }
});

test('companion totals never double-count retroactive idle after long active work', () => {
  // Overnight audit 2026-12-14: 400s continuous input, then no input,
  // input returns at 704 (idle episode 304s). Stored intervals are already
  // backdated to the last input; todaySummary must show active 400 /
  // idle 304, not the old double-counted 100 / 604.
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-long-active', 'SYSTEM_WORK', true, 30 * 60 * 1000);
    for (let second = 0; second <= 400; second += 2) {
      engine.sample('active', time(second), second * 1000);
    }
    engine.sample('idle', time(702), 702_000, time(400));
    engine.sample('active', time(704), 704_000, time(704));
    const summary = store.todaySummary(time(0).toISOString(), time(704).toISOString());
    assert.equal(summary.activeSeconds, 400);
    assert.equal(summary.idleSeconds, 304);
  } finally { cleanup(); }
});

test('idle crossing right after a heartbeat checkpoint still reclassifies retroactively', () => {
  // Overnight audit 2026-12-14: checkpoint closes the open interval, then
  // the threshold-crossing sample arrives. lastState must carry the
  // transition so slices since the last input flip to idle.
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-crossing-checkpoint', 'SYSTEM_WORK', true, 30 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(400), 400_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('idle', time(702), 702_000, time(400));
    const summary = store.todaySummary(time(0).toISOString(), time(702).toISOString());
    assert.equal(summary.activeSeconds, 400);
    assert.equal(summary.idleSeconds, 302);
  } finally { cleanup(); }
});

test('heartbeat checkpoint splits are contiguous with no unknown leak', () => {
  const { engine, store, cleanup } = fixture();
  try {
    authorize(engine, 'session-contiguous', 'SYSTEM_WORK', true, 30 * 60 * 1000);
    engine.sample('active', time(0), 0);
    engine.sample('active', time(14), 14_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(16), 16_000);
    engine.sample('active', time(30), 30_000);
    engine.checkpoint('heartbeat_checkpoint');
    engine.sample('active', time(32), 32_000);
    engine.sample('active', time(60), 60_000);
    const summary = store.todaySummary(time(0).toISOString(), time(60).toISOString());
    assert.equal(summary.activeSeconds, 60);
    assert.equal(summary.idleSeconds, 0);
  } finally { cleanup(); }
});
