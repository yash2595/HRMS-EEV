const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { ActivityStore } = require('../src/activity-store.cjs');
const { ActivityEngine } = require('../src/activity-engine.cjs');
const { resolvePausedState, PausedAccounting } = require('../src/paused-accounting.cjs');
const { connectionPresentation } = require('../src/companion-display.cjs');
const { nextHeartbeatDelayMs } = require('../src/heartbeat-policy.cjs');

// Shared reconciliation timeline (IST 2026-12-14, UTC = IST-5:30).
// The backend mirror is tests/Unit/PausedCollectionReconciliationTest.php
// with the SAME timeline and expected totals:
//   09:00-09:10 active 600 | 09:10-09:17 idle 420 (retroactive episode)
//   09:17-09:22 offline 300 | 09:22-09:32 break 600
//   09:32-09:52 non-system 1200 (idle detected, NOT counted as idle)
//   09:52-10:02 lease refused 600 -> unknown/unverified
//   10:02-10:12 active 600 (lease recovered)
//   gross 4320 = 1200 active + 420 idle + 300 offline + 600 break
//              + 1200 non-system + 600 unknown
//   plus 4 rejected intervals (164s) excluded everywhere.
const DAY_START = '2026-12-13T18:30:00.000Z'; // 2026-12-14 00:00 IST
const DAY_END = '2026-12-14T18:30:00.000Z';
const at = (hhmmss) => Date.parse(`2026-12-14T${hhmmss}Z`);
const iso = (ms) => new Date(ms).toISOString();

function insertInterval(store, { state, connectivity = 'connected', startMs, durationSeconds, rejection = null }) {
  store.start({
    sessionRef: '42',
    state,
    connectivityState: connectivity,
    startedAt: iso(startMs),
    authorization: {
      serverSessionId: '42',
      workModeIntervalId: '7',
      offlineLease: { lease_id: 'lease-1' },
    },
  });
  store.touch('42', iso(startMs + durationSeconds * 1000));
  store.end('42', iso(startMs + durationSeconds * 1000), 'segment_limit');
  const row = store.database.prepare(
    'SELECT sync_id FROM activity_intervals ORDER BY id DESC LIMIT 1',
  ).get();
  if (rejection) store.markRejected([row.sync_id], rejection);
  else store.markSynced([row.sync_id]);
  return row.sync_id;
}

test('every paused state lands in a named bucket with exact reason and dashboard mapping', () => {
  const base = { paired: true, sessionBound: true, networkState: 'online' };
  const cases = [
    [{ paired: false }, 'not_paired', null, false],
    [{ paired: true, sessionBound: false }, 'no_portal_session', null, false],
    [{ ...base, authorizationReasonCode: 'NO_ACTIVE_SESSION' }, 'not_clocked_in', null, false],
    [{ ...base, serverWorkState: 'break', authorizationReasonCode: 'ON_BREAK', attendanceSessionId: 42 }, 'break', 'break_seconds', true],
    [{ ...base, serverWorkState: 'non_system_work', authorizationReasonCode: 'NON_SYSTEM_WORK', attendanceSessionId: 42 }, 'non_system_work', 'declared_non_system_seconds', true],
    [{ ...base, serverWorkState: 'system_work', authorizationReasonCode: 'WFH_APPROVAL_MISSING', attendanceSessionId: 42 }, 'lease_not_issued', 'unknown_or_unverified_seconds', true],
    [{ ...base, serverWorkState: 'system_work', authorizationReasonCode: 'LOCATION_OUTSIDE_GEOFENCE', attendanceSessionId: 42 }, 'lease_not_issued', 'unknown_or_unverified_seconds', true],
    [{ ...base, serverWorkState: 'unknown', authorizationReasonCode: 'CLIENT_CLOCK_SKEW', attendanceSessionId: 42 }, 'lease_not_issued', 'unknown_or_unverified_seconds', true],
    [{ ...base, collectionPaused: true, attendanceSessionId: 42 }, 'paused_by_employee', 'unknown_or_unverified_seconds', true],
    [{ ...base, collectionPaused: true }, 'paused_by_employee', null, false],
    // Mid-session disconnect gap = Non-System Work, never idle (Yash rule).
    [{ ...base, networkState: 'offline', attendanceSessionId: 42 }, 'connection_lost', 'declared_non_system_seconds', true],
    [{ ...base, networkState: 'offline' }, 'connection_lost', null, false],
    [{ ...base, eligible: true, suspended: true, attendanceSessionId: 42 }, 'system_suspended', 'unknown_or_unverified_seconds', true],
  ];
  for (const [input, bucket, dashboardBucket, countsInSession] of cases) {
    const state = resolvePausedState(input);
    assert.equal(state.bucket, bucket, JSON.stringify(input));
    assert.equal(state.dashboardBucket, dashboardBucket, bucket);
    assert.equal(state.countsInSession, countsInSession, bucket);
    assert.ok(state.reason.length > 20, `${bucket} reason`);
    assert.ok(state.nextAction.length > 10, `${bucket} next action`);
  }
  // Collecting (incl. offline continuation under a lapsed lease) is not paused.
  assert.equal(resolvePausedState({ ...base, eligible: true, networkState: 'offline' }), null);
  assert.equal(resolvePausedState({ ...base, eligible: true }), null);
  // Auto-lock with an eligible lease is still collecting (idle by OS age).
  assert.equal(resolvePausedState({ ...base, eligible: true, screenLocked: true, attendanceSessionId: 42 }), null);
});

test('317s no-input while paused shows idle not counted with reason, not Idle 0 contradiction', () => {
  // Yash video 2026-12-14 ~16:39 IST: Active 7m 20s, Idle 0m 00s,
  // last input 317s ago, collection paused, 9 synced, 4 rejected.
  const tracker = new PausedAccounting();
  const state = resolvePausedState({
    paired: true,
    sessionBound: true,
    networkState: 'online',
    serverWorkState: 'unknown',
    authorizationReasonCode: 'NO_ACTIVE_SESSION',
    authorizationMessage: 'Portal is linked, but you are not clocked in, so tracking is paused.',
    authorizationNextAction: 'In the portal select System Work and Office or Remote/WFH, then click Clock in; tracking starts within about 10 seconds.',
  });
  const startMs = at('11:03:43'); // 16:33:43 IST, 317s before 16:39:00 IST
  tracker.observe(state, startMs);
  const paused = tracker.summary(Date.parse(DAY_START), Date.parse(DAY_END), at('11:09:00'));
  assert.equal(paused.current.bucket, 'not_clocked_in');
  assert.equal(paused.current.elapsedSeconds, 317);
  assert.equal(paused.current.countsInSession, false);
  assert.equal(paused.notCountedSeconds, 317);

  const view = connectionPresentation({
    paired: true,
    sessionBound: true,
    tracking: false,
    networkState: 'online',
    serverWorkState: 'unknown',
    authorizationReasonCode: 'NO_ACTIVE_SESSION',
    currentIdleSeconds: 317,
    idleThresholdSeconds: 300,
    inputState: 'idle',
    paused,
    stats: { rejectedCount: 4, rejectedSeconds: 164 },
  });
  assert.equal(view.heading, 'Idle 5m 17s — not counted, collection paused: Not clocked in');
  assert.match(view.idleHint, /Idle 5m 17s — not counted, collection paused: Not clocked in/);
  assert.match(view.idleHint, /click Clock in/);
  assert.match(view.detail, /not counted, collection paused/);
  assert.match(view.detail, /Idle is counted only inside a System Work session/);
  assert.match(view.syncHint, /4 record\(s\) were not accepted \(2m 44s is not counted in your totals\)/);
});

test('paused + idle + rejected sequence reconciles companion totals with server summary totals', () => {
  const store = new ActivityStore(':memory:');
  try {
    // Counted telemetry: 9 synced slices (checkpoint splits included).
    insertInterval(store, { state: 'active', startMs: at('03:30:00'), durationSeconds: 200 });
    insertInterval(store, { state: 'active', startMs: at('03:33:20'), durationSeconds: 200 });
    insertInterval(store, { state: 'active', startMs: at('03:36:40'), durationSeconds: 200 });
    insertInterval(store, { state: 'idle', startMs: at('03:40:00'), durationSeconds: 210 });
    insertInterval(store, { state: 'idle', startMs: at('03:43:30'), durationSeconds: 210 });
    insertInterval(store, { state: 'active', connectivity: 'offline', startMs: at('03:47:00'), durationSeconds: 300 });
    insertInterval(store, { state: 'active', startMs: at('04:32:00'), durationSeconds: 200 });
    insertInterval(store, { state: 'active', startMs: at('04:35:20'), durationSeconds: 200 });
    insertInterval(store, { state: 'active', startMs: at('04:38:40'), durationSeconds: 200 });
    // 4 rejected slices recorded during Non-System Work: excluded
    // everywhere, reasons retained (164s = the video's 7m20s-4m36s gap).
    for (let i = 0; i < 4; i += 1) {
      insertInterval(store, {
        state: 'active',
        startMs: at('04:02:00') + i * 41_000,
        durationSeconds: 41,
        rejection: '[INTERVAL_OUTSIDE_SYSTEM_WORK] Interval is outside authorized System Work.',
      });
    }

    // Paused accounting, each state learned 5s after it began (the
    // heartbeat poll) but backdated to the server state start.
    const tracker = new PausedAccounting();
    const base = { paired: true, sessionBound: true, networkState: 'online', attendanceSessionId: 42 };
    tracker.observe(resolvePausedState({ ...base, serverWorkState: 'break', authorizationReasonCode: 'ON_BREAK' }),
      at('03:52:05'), { sinceMs: at('03:52:00') });
    tracker.observe(resolvePausedState({ ...base, serverWorkState: 'non_system_work', authorizationReasonCode: 'NON_SYSTEM_WORK' }),
      at('04:02:05'), { sinceMs: at('04:02:00') });
    tracker.observe(resolvePausedState({ ...base, serverWorkState: 'system_work', authorizationReasonCode: 'WFH_APPROVAL_MISSING' }),
      at('04:22:05'), { sinceMs: at('04:22:00') });
    tracker.observe(null, at('04:32:00')); // lease recovered, tracking resumes

    const stats = store.todaySummary(DAY_START, DAY_END, 300, 2);
    const paused = tracker.summary(Date.parse(DAY_START), Date.parse(DAY_END), at('04:42:00'));

    // Companion payload == server/dashboard summary (backend mirror
    // test asserts these exact numbers from WorkModeSummaryCalculator
    // and DesktopPresenceMetricsCalculator).
    const companion = {
      activeSeconds: stats.activeSeconds,
      idleSeconds: stats.idleSeconds,
      offlineSeconds: stats.unverifiedSeconds,
      breakSeconds: paused.dashboardBuckets.break_seconds,
      nonSystemSeconds: paused.dashboardBuckets.declared_non_system_seconds,
      unknownSeconds: paused.dashboardBuckets.unknown_or_unverified_seconds,
    };
    assert.deepEqual(companion, {
      activeSeconds: 1200,
      idleSeconds: 420,
      offlineSeconds: 300,
      breakSeconds: 600,
      nonSystemSeconds: 1200,
      unknownSeconds: 600,
    });
    assert.equal(
      companion.activeSeconds + companion.idleSeconds + companion.offlineSeconds
        + companion.breakSeconds + companion.nonSystemSeconds + companion.unknownSeconds,
      4320, // gross session seconds 09:00-10:12 IST, nothing lost
    );
    assert.equal(stats.syncedCount, 9);
    assert.equal(stats.rejectedCount, 4);
    assert.equal(stats.rejectedSeconds, 164);
    assert.equal(paused.totalPausedSeconds, 2400);
    assert.equal(paused.countedInSessionSeconds, 2400);
    assert.equal(paused.notCountedSeconds, 0);
    assert.equal(paused.current, null);
    const rejectedReasons = store.recent(20).filter((row) => row.sync_rejection);
    assert.equal(rejectedReasons.length, 4);
    assert.match(rejectedReasons[0].sync_rejection, /INTERVAL_OUTSIDE_SYSTEM_WORK/);
  } finally {
    store.close();
  }
});

test('lease refusal self-heals: 5s heartbeat poll, paused segment closes, tracking resumes', () => {
  // While unauthorized the heartbeat polls every 5s (not the 15s
  // tracking interval), so a portal-side fix (End Break, mode switch,
  // WFH approval, clock-in) is picked up without any companion click.
  assert.equal(nextHeartbeatDelayMs({
    hasPortalSession: true, hasWorkAuthorization: false,
    heartbeatIntervalMs: 15_000, pendingSessionPollMs: 5_000,
  }), 5_000);
  assert.equal(nextHeartbeatDelayMs({
    hasPortalSession: true, hasWorkAuthorization: true,
    heartbeatIntervalMs: 15_000, pendingSessionPollMs: 5_000,
  }), 15_000);

  const store = new ActivityStore(':memory:');
  try {
    let nowMs = at('04:22:00');
    const engine = new ActivityEngine({
      store,
      now: () => new Date(nowMs),
      monotonicNow: () => nowMs,
      connectivityState: () => 'connected',
    });
    const tracker = new PausedAccounting();
    const refused = resolvePausedState({
      paired: true, sessionBound: true, networkState: 'online',
      serverWorkState: 'system_work', authorizationReasonCode: 'WFH_APPROVAL_MISSING',
      attendanceSessionId: 42,
    });
    tracker.observe(refused, at('04:22:05'), { sinceMs: at('04:22:00') });
    assert.equal(engine.status().tracking, false);

    // Portal session present + WFH approved: next heartbeat issues the
    // lease, eligibility flips, paused segment closes at recovery.
    nowMs = at('04:32:00');
    engine.setEligibility({
      authorized: true,
      connected: true,
      workMode: 'SYSTEM_WORK',
      sessionId: '42',
      authorization: {
        serverSessionId: '42',
        offlineLease: {
          lease_id: 'lease-2',
          issued_at_utc: iso(nowMs),
          expires_at_utc: iso(nowMs + 300_000),
        },
      },
    });
    tracker.observe(resolvePausedState({
      paired: true, sessionBound: true, eligible: engine.status().eligible, networkState: 'online',
    }), nowMs);
    const status = engine.sample('active', new Date(nowMs), nowMs);
    assert.equal(status.tracking, true);
    assert.equal(status.state, 'active');
    const paused = tracker.summary(Date.parse(DAY_START), Date.parse(DAY_END), nowMs);
    assert.equal(paused.dashboardBuckets.unknown_or_unverified_seconds, 600);
    assert.equal(paused.current, null);
  } finally {
    store.close();
  }
});

test('paused segments persist across restart without losing or double-counting session buckets', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-paused-'));
  const file = path.join(dir, 'activity.sqlite');
  try {
    const breakState = resolvePausedState({
      paired: true, sessionBound: true, networkState: 'online',
      serverWorkState: 'break', authorizationReasonCode: 'ON_BREAK', attendanceSessionId: 42,
    });
    let store = new ActivityStore(file);
    let tracker = new PausedAccounting({
      persistence: {
        open: (segment) => store.openPausedSegment(segment),
        touch: (id, seenAtMs) => store.touchPausedSegment(id, seenAtMs),
        close: (id, endedAtMs) => store.closePausedSegment(id, endedAtMs),
      },
    });
    tracker.observe(breakState, at('03:52:05'), { sinceMs: at('03:52:00') });
    tracker.observe(breakState, at('03:57:00')); // last seen before app stops
    store.close(); // app stops mid-break, segment left open

    // Restart at 04:02:00, break still active since 03:52:00.
    store = new ActivityStore(file); // recovers open segment at last-seen
    tracker = new PausedAccounting({
      persistence: {
        open: (segment) => store.openPausedSegment(segment),
        touch: (id, seenAtMs) => store.touchPausedSegment(id, seenAtMs),
        close: (id, endedAtMs) => store.closePausedSegment(id, endedAtMs),
      },
    });
    tracker.restore(store.pausedSegments(DAY_START, DAY_END));
    tracker.observe(breakState, at('04:02:00'), { sinceMs: at('03:52:00') });
    const paused = tracker.summary(Date.parse(DAY_START), Date.parse(DAY_END), at('04:02:00'));
    // Full 600s break: recovered [03:52,03:57] + reopened [03:57,04:02].
    assert.equal(paused.dashboardBuckets.break_seconds, 600);
    assert.equal(paused.buckets.break, 600);
    store.close();
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
