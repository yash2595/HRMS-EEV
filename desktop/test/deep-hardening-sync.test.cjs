// Regression tests for deep-hardening audit B defects D1-D9
// (2026-12-16): lease-renewal unknown leak, credential/settings write
// churn, snapshot day-scan growth, reclassify sync stall, aborted-quit
// sampler death, backoff/429 bypass, boundary clipping (server-side,
// covered in PHP), bare-relaunch window, stale retry copy.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { EventEmitter } = require('node:events');
const { ActivityEngine } = require('../src/activity-engine.cjs');
const { ActivityStore } = require('../src/activity-store.cjs');
const { SamplerController } = require('../src/sampler-controller.cjs');
const { SyncGate, retryDelayMs } = require('../src/sync-gate.cjs');
const { applySyncConfirmation } = require('../src/sync-confirmation.cjs');
const { registerProtocolHandling } = require('../src/deep-link.cjs');

function time(second) { return new Date(Date.UTC(2026, 0, 1, 9, 0, second)); }

function fixture() {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-hardening-'));
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  let clock = time(0);
  const engine = new ActivityEngine({
    store,
    now: () => clock,
    monotonicNow: () => clock.getTime(),
    connectivityState: () => 'connected',
  });
  return {
    store,
    engine,
    setNow(second) { clock = time(second); },
    cleanup() {
      store.close();
      fs.rmSync(directory, { recursive: true, force: true });
    },
  };
}

function authorize(engine, leaseId, issuedSecond) {
  engine.setEligibility({
    authorized: true,
    connected: true,
    sessionId: 'session-1',
    workMode: 'SYSTEM_WORK',
    authorization: {
      serverSessionId: 'session-1',
      workModeIntervalId: 'mode-1',
      offlineLease: {
        lease_id: leaseId,
        issued_at_utc: time(issuedSecond).toISOString(),
        expires_at_utc: time(issuedSecond + 300).toISOString(),
      },
    },
  });
}

// D1 property: sample q2s + heartbeat checkpoint/lease-renewal q15s
// (new lease UUID each time, issued at heartbeat moment) must cover
// 900/900s for every heartbeat phase. Before the fix this leaked
// ~112s/900s into unknown.
test('D1 lease renewal every heartbeat covers 900/900s at every phase', () => {
  for (let phase = 0; phase < 15; phase += 1) {
    const { store, engine, setNow, cleanup } = fixture();
    try {
      setNow(0);
      authorize(engine, 'lease-0', 0);
      let leaseNumber = 0;
      let nextHeartbeat = 15 + phase;
      for (let second = 0; second <= 900; second += 2) {
        while (nextHeartbeat <= second && nextHeartbeat < 900) {
          setNow(nextHeartbeat);
          engine.checkpoint('heartbeat_checkpoint');
          leaseNumber += 1;
          authorize(engine, `lease-${leaseNumber}`, nextHeartbeat);
          nextHeartbeat += 15;
        }
        setNow(second);
        engine.sample('active', time(second), second * 1000);
      }
      engine.stop(time(900), 'test_end');
      const rows = store.database.prepare(
        'SELECT COALESCE(SUM(duration_seconds), 0) AS covered, COUNT(*) AS slices FROM activity_intervals',
      ).get();
      assert.equal(rows.covered, 900, `phase ${phase}: covered ${rows.covered}/900`);
      const summary = store.todaySummary(time(0).toISOString(), time(900).toISOString());
      assert.equal(summary.activeSeconds, 900, `phase ${phase} active`);
      assert.equal(summary.idleSeconds, 0, `phase ${phase} idle`);
    } finally {
      cleanup();
    }
  }
});

// D4: lost reclassify response -> resend returns duplicate -> flag
// clears, progress counts, fresh batch behind it is not starved.
test('D4 duplicate confirmation clears reclassify flag and unblocks fresh sync', () => {
  const { store, cleanup } = fixture();
  try {
    const authorization = {
      serverSessionId: '7',
      workModeIntervalId: '9',
      offlineLease: { lease_id: 'lease-a', expires_at_utc: time(3600).toISOString() },
    };
    store.start({ sessionRef: 's', state: 'active', connectivityState: 'connected', startedAt: time(0).toISOString(), authorization });
    store.end('s', time(60).toISOString(), 'heartbeat_checkpoint');
    const [reclassifyRow] = store.recent(1);
    store.markSynced([reclassifyRow.sync_id]);
    store.database.prepare(
      "UPDATE activity_intervals SET state = 'idle', reclassify_pending = 1 WHERE sync_id = ?",
    ).run(reclassifyRow.sync_id);
    store.start({ sessionRef: 's', state: 'active', connectivityState: 'connected', startedAt: time(60).toISOString(), authorization });
    store.end('s', time(120).toISOString(), 'heartbeat_checkpoint');
    const freshRow = store.recent(2).find((row) => row.sync_id !== reclassifyRow.sync_id);

    let batches = store.pendingBatches(10);
    assert.equal(batches[0][0].sync_id, reclassifyRow.sync_id, 'reclassify sorts first');
    const confirmation = applySyncConfirmation(store, batches[0], {
      accepted_event_uuids: [],
      duplicate_event_uuids: [reclassifyRow.sync_id],
      reclassified_event_uuids: [],
    });
    assert.equal(confirmation.progress, 1, 'duplicate counts as progress');
    assert.equal(confirmation.reclassifyCleared, 1);
    batches = store.pendingBatches(10);
    assert.deepEqual(batches.flat().map((row) => row.sync_id), [freshRow.sync_id],
      'fresh batch reachable, reclassify row never resent');
  } finally {
    cleanup();
  }
});

// D5: stop() nulls the handle so ensure() after an aborted quit
// restarts sampling; ensure() with the same interval is a no-op.
test('D5 sampler restarts after stop (aborted quit) and dedupes ensure', () => {
  let samples = 0;
  const timers = new Map();
  let nextId = 1;
  const sampler = new SamplerController({
    sample: () => { samples += 1; },
    setIntervalImpl: (fn, ms) => { const id = nextId++; timers.set(id, { fn, ms }); return id; },
    clearIntervalImpl: (id) => timers.delete(id),
  });
  assert.equal(sampler.ensure(2), true);
  assert.equal(samples, 1);
  assert.equal(sampler.ensure(2), false, 'same interval: no rebuild');
  sampler.stop();
  assert.equal(sampler.running, false);
  assert.equal(timers.size, 0);
  assert.equal(sampler.ensure(2), true, 'restart after aborted quit');
  assert.equal(samples, 2);
  assert.equal(sampler.running, true);
  // main.cjs wiring: abort branch restarts the sampler.
  const main = fs.readFileSync(path.join(__dirname, '..', 'src', 'main.cjs'), 'utf8');
  const abort = main.slice(main.indexOf('shouldContinueForNewSession(closingGeneration'));
  assert.match(abort.slice(0, 600), /resetSampler\(\)/);
});

// D6: shared gate honors Retry-After over backoff; force bypasses.
test('D6 sync gate blocks automatic flush until backoff/Retry-After passes', () => {
  const gate = new SyncGate({ initialMs: 60_000, maxMs: 600_000, random: () => 0 });
  assert.equal(gate.canFlush(0), true);
  const delay = gate.recordFailure({ status: 429, retryAfterSeconds: 180 }, 0);
  assert.equal(delay, 180_000, 'Retry-After wins over 30s jittered backoff');
  assert.equal(gate.canFlush(179_999), false);
  assert.equal(gate.canFlush(179_999, { force: true }), true, 'manual/quit force');
  assert.equal(gate.canFlush(180_000), true);
  gate.recordSuccess();
  assert.equal(gate.waitMs(0), 0);
  assert.equal(retryDelayMs({ retryAfterSeconds: 90 }, 15_000), 90_000);
  assert.equal(retryDelayMs({}, 15_000), 15_000);
  const main = fs.readFileSync(path.join(__dirname, '..', 'src', 'main.cjs'), 'utf8');
  assert.match(main, /syncGate\.canFlush/);
  assert.match(main, /MAX_SYNC_REQUESTS_PER_FLUSH/);
});

// D3: started_at index exists, prune removes only old synced rows,
// summary cache invalidates on mutation.
test('D3 index, retention prune, and summary cache invalidation', () => {
  const { store, cleanup } = fixture();
  try {
    const index = store.database.prepare(
      "SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'activity_started_at'",
    ).get();
    assert.ok(index, 'started_at_utc index exists');
    const insert = (start, end, syncState, rejection = null) => {
      store.start({ sessionRef: `s-${start}`, state: 'active', connectivityState: 'connected', startedAt: time(start).toISOString() });
      store.end(`s-${start}`, time(end).toISOString(), 'heartbeat_checkpoint');
      const [row] = store.recent(1);
      if (syncState === 'synced') store.markSynced([row.sync_id]);
      if (rejection) store.markRejected([row.sync_id], rejection);
      return row;
    };
    insert(0, 60, 'synced'); // old synced -> pruned
    insert(120, 180, 'pending'); // old pending -> kept
    insert(240, 300, 'pending', 'rejected'); // old rejected -> kept
    insert(3600, 3660, 'synced'); // recent synced -> kept
    const deleted = store.pruneOldIntervals(time(1800).toISOString());
    assert.equal(deleted, 1);
    assert.equal(store.recent(10).length, 3);

    const first = store.todaySummary(time(0).toISOString(), time(7200).toISOString());
    first.activeSeconds = -999; // mutating the copy must not poison cache
    const second = store.todaySummary(time(0).toISOString(), time(7200).toISOString());
    assert.notEqual(second.activeSeconds, -999);
    insert(3720, 3780, 'pending');
    const third = store.todaySummary(time(0).toISOString(), time(7200).toISOString());
    assert.equal(third.activeSeconds, second.activeSeconds + 60, 'cache invalidates on write');
  } finally {
    cleanup();
  }
});

// D2 wiring: credential save only on lease identity change, settings
// write skipped when unchanged.
test('D2 credential/settings writes are change-gated in main', () => {
  const main = fs.readFileSync(path.join(__dirname, '..', 'src', 'main.cjs'), 'utf8');
  assert.match(main, /offlineAuthorization\?\.signature !== lease\.signature/);
  assert.match(main, /serialized === lastSettingsJson/);
});

// D8: bare relaunch after the startup grace shows the window;
// session-end never does; startup-race duplicate does not.
test('D8 bare relaunch surfaces window after startup grace only', () => {
  class MockApp extends EventEmitter {
    requestSingleInstanceLock() { return true; }
    setAsDefaultProtocolClient() {}
  }
  const app = new MockApp();
  let now = 1_000_000;
  let activated = 0;
  const received = [];
  registerProtocolHandling(app, {
    argv: ['electron.exe'],
    onActivate: () => { activated += 1; },
    onDeepLink: (link) => received.push(link),
    nowMs: () => now,
  });
  app.emit('second-instance', {}, ['electron.exe'], '.');
  assert.equal(activated, 0, 'startup-race duplicate suppressed');
  now += 61_000;
  app.emit('second-instance', {}, ['electron.exe'], '.');
  assert.equal(activated, 1, 'double-click while tray-resident shows window');
  app.emit('second-instance', {}, ['electron.exe', `eevworkforce://session/end?session_ref=${'a'.repeat(64)}`], '.');
  assert.equal(activated, 1, 'session-end never pops the window');
  assert.equal(received.length, 1);
});

// D9: no stale retry-interval copy anywhere in desktop/src.
test('D9 retry copy matches the 15s heartbeat', () => {
  const srcDir = path.join(__dirname, '..', 'src');
  for (const file of fs.readdirSync(srcDir)) {
    if (!file.endsWith('.cjs')) continue;
    const text = fs.readFileSync(path.join(srcDir, file), 'utf8');
    assert.doesNotMatch(text, /retries every 5 seconds|within about 10 seconds|every 5–15s/, file);
  }
});
