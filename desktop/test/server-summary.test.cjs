const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { ActivityStore } = require('../src/activity-store.cjs');
const { DesktopApiClient } = require('../src/desktop-api-client.cjs');
const { kpiPresentation } = require('../src/companion-display.cjs');
const {
  sanitizeServerSummary,
  businessWorkDate,
  serverSummaryIsForToday,
  serverSummaryIsStale,
  shouldFetchServerSummary,
} = require('../src/server-summary.cjs');

function temporaryDirectory(prefix) {
  return fs.mkdtempSync(path.join(os.tmpdir(), prefix));
}

const SUMMARY = {
  work_date: '2026-12-14',
  business_timezone: 'Asia/Kolkata',
  generated_at_utc: '2026-12-14T14:30:00.000Z',
  gross_seconds: 51551,
  system_active_seconds: 4644,
  idle_seconds: 1007,
  non_system_seconds: 42960,
  break_seconds: 1800,
  offline_unverified_seconds: 600,
  unknown_seconds: 540,
  productive_seconds: 47751,
  verified_productive_seconds: 4644,
  counted_active_seconds: 4644,
  counted_idle_seconds: 1007,
  excluded_idle_seconds: 0,
  productivity_percent: 82.2,
  synced_interval_count: 123,
  active_session_open: true,
};

test('pendingSummary counts only unsynced, unrejected time clipped to bounds, bucketed like todaySummary', () => {
  const directory = temporaryDirectory('eev-pending-summary-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const record = (sessionRef, state, connectivityState, startIso, endIso) => {
      store.start({ sessionRef, state, connectivityState, startedAt: startIso });
      if (endIso) store.end(sessionRef, endIso, 'segment_limit');
      return store.database.prepare(
        'SELECT sync_id FROM activity_intervals ORDER BY id DESC LIMIT 1',
      ).get().sync_id;
    };
    const day = (time) => `2026-12-14T${time}.000Z`;

    // Already in the server totals: excluded.
    const syncedId = record('s1', 'active', 'connected', day('09:00:00'), day('09:10:00'));
    store.markSynced([syncedId]);
    // Pending connected active + idle.
    record('s1', 'active', 'connected', day('09:10:00'), day('09:15:00'));
    record('s1', 'idle', 'connected', day('09:15:00'), day('09:20:00'));
    // Pending not-connected time is unverified regardless of input state.
    record('s1', 'active', 'offline', day('09:20:00'), day('09:25:00'));
    record('s1', 'idle', 'unknown', day('09:25:00'), day('09:27:00'));
    // Server-rejected: never reaches the dashboard, excluded.
    const rejectedId = record('s1', 'active', 'connected', day('09:27:00'), day('09:37:00'));
    store.markRejected([rejectedId], 'rejected for test');
    // Crosses the since bound: only the in-bounds part counts.
    record('s2', 'active', 'connected', '2026-12-13T23:55:00.000Z', day('00:05:00'));
    // Entirely before the bounds: excluded.
    record('s3', 'active', 'connected', '2026-12-13T20:00:00.000Z', '2026-12-13T21:00:00.000Z');
    // Open interval counts up to its last sample.
    record('s4', 'idle', 'connected', day('10:00:00'), null);
    store.touch('s4', day('10:02:00'));

    assert.deepEqual(store.pendingSummary(day('00:00:00'), '2026-12-15T00:00:00.000Z'), {
      activeSeconds: 600, // 300 pending + 300 clipped cross-boundary
      idleSeconds: 420, // 300 closed + 120 open
      unverifiedSeconds: 420, // 300 offline + 120 unknown
      count: 6,
    });
    // Invalid bounds are an empty delta, never a throw.
    assert.deepEqual(store.pendingSummary('not-a-date', day('00:00:00')), {
      activeSeconds: 0, idleSeconds: 0, unverifiedSeconds: 0, count: 0,
    });
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('KPI cards show server summary values exactly and pending time separately', () => {
  const pendingDelta = { activeSeconds: 600, idleSeconds: 120, unverifiedSeconds: 30, count: 4 };
  const view = kpiPresentation({
    serverSummary: SUMMARY,
    serverSummaryFetchedAtUtc: '2026-12-14T14:30:05.000Z',
    serverSummaryStale: false,
    pendingDelta,
    stats: { activeSeconds: 99999, idleSeconds: 8888, unverifiedSeconds: 777, productivityPercent: 11 },
  });
  assert.equal(view.source, 'server');
  assert.match(view.sourceLabel, /^Same totals as your dashboard · updated /);
  assert.equal(view.cards.systemActive.seconds, 4644);
  assert.equal(view.cards.systemActive.text, '1h 17m 24s');
  assert.equal(view.cards.idle.seconds, 1007);
  assert.equal(view.cards.idle.text, '16m 47s');
  assert.equal(view.cards.nonSystem.seconds, 42960);
  assert.equal(view.cards.nonSystem.text, '11h 56m 00s');
  assert.equal(view.cards.break.seconds, 1800);
  assert.equal(view.cards.offlineUnverified.seconds, 600);
  assert.equal(view.cards.productive.seconds, 47751);
  assert.equal(view.cards.productive.sub, 'Login − Idle − Break');
  assert.equal(view.cards.verifiedProductive.seconds, 4644);
  assert.equal(view.cards.productivity.percent, 82.2);
  assert.equal(view.cards.productivity.text, '82.2%');
  assert.match(view.cards.productivity.sub, /Counted active 1h 17m 24s · counted idle 16m 47s/);
  // Pending is a separate labeled line; card values are untouched by it.
  assert.match(view.pendingLine, /^\+12m 30s recorded on this computer, not yet synced/);
  assert.match(view.pendingLine, /active 10m 00s · idle 2m 00s · offline\/unverified 0m 30s/);
  assert.match(view.pendingLine, /will appear in both totals after sync$/);
  const withoutPending = kpiPresentation({
    serverSummary: SUMMARY, serverSummaryStale: false,
    pendingDelta: { activeSeconds: 0, idleSeconds: 0, unverifiedSeconds: 0, count: 0 },
  });
  assert.deepEqual(withoutPending.cards, view.cards);
  assert.equal(withoutPending.pendingLine, null);
});

test('stale server summary keeps server totals with a last-synced label', () => {
  const view = kpiPresentation({
    serverSummary: SUMMARY,
    serverSummaryFetchedAtUtc: '2026-12-14T14:30:05.000Z',
    serverSummaryStale: true,
    pendingDelta: { activeSeconds: 60, idleSeconds: 0, unverifiedSeconds: 0, count: 1 },
  });
  assert.equal(view.source, 'server');
  assert.equal(view.stale, true);
  assert.match(view.sourceLabel, /^Last synced with server \d{1,2}:\d{2}:\d{2}.* — showing server totals/);
  assert.equal(view.cards.systemActive.seconds, 4644);
  assert.match(view.pendingLine, /^\+1m 00s recorded on this computer, not yet synced — will appear/);
});

test('without a server summary the cards fall back to clearly labeled local totals', () => {
  const view = kpiPresentation({
    serverSummary: null,
    pendingDelta: { activeSeconds: 600, idleSeconds: 0, unverifiedSeconds: 0, count: 2 },
    stats: { activeSeconds: 600, idleSeconds: 300, unverifiedSeconds: 120, productivityPercent: 67 },
  });
  assert.equal(view.source, 'local');
  assert.equal(view.sourceLabel, 'Local only — waiting for first server sync; dashboard may differ until then');
  assert.equal(view.cards.systemActive.seconds, 600);
  assert.equal(view.cards.idle.seconds, 300);
  assert.equal(view.cards.offlineUnverified.seconds, 120);
  assert.equal(view.cards.productivity.text, '67%');
  for (const key of ['nonSystem', 'break', 'productive', 'verifiedProductive']) {
    assert.equal(view.cards[key].seconds, null, key);
    assert.equal(view.cards[key].text, '—', key);
  }
  // Local totals already include unsynced time: no pending line.
  assert.equal(view.pendingLine, null);
});

test('todaySummary client calls the desktop endpoint with the device token at a 30s timeout', async () => {
  let request;
  const durations = [];
  const originalTimeout = AbortSignal.timeout;
  AbortSignal.timeout = (milliseconds) => {
    durations.push(milliseconds);
    return originalTimeout(milliseconds);
  };
  try {
    const client = new DesktopApiClient('https://hrms.example.test', {
      fetchImpl: async (url, options) => {
        request = { url, options };
        return { ok: true, json: async () => ({ data: SUMMARY }) };
      },
    });
    const data = await client.todaySummary('device-token');
    assert.deepEqual(data, SUMMARY);
  } finally {
    AbortSignal.timeout = originalTimeout;
  }
  assert.equal(request.url, 'https://hrms.example.test/api/v1/desktop/today-summary');
  assert.equal(request.options.method, 'GET');
  assert.equal(request.options.headers.Authorization, 'Bearer device-token');
  assert.equal('body' in request.options, false);
  assert.deepEqual(durations, [30000]);
});

test('sanitizeServerSummary accepts the contract and rejects untrustworthy payloads', () => {
  const clean = sanitizeServerSummary({ ...SUMMARY, system_active_seconds: 4644.9, extra_junk: 'x' });
  assert.equal(clean.system_active_seconds, 4644);
  assert.equal('extra_junk' in clean, false);
  assert.equal(clean.productivity_percent, 82.2);
  assert.equal(sanitizeServerSummary({ ...SUMMARY, productivity_percent: null }).productivity_percent, null);
  assert.equal(sanitizeServerSummary({ ...SUMMARY, productivity_percent: 140 }).productivity_percent, 100);
  assert.equal(sanitizeServerSummary(null), null);
  assert.equal(sanitizeServerSummary({ ...SUMMARY, work_date: '14-12-2026' }), null);
  assert.equal(sanitizeServerSummary({ ...SUMMARY, idle_seconds: -1 }), null);
  const missing = { ...SUMMARY };
  delete missing.break_seconds;
  assert.equal(sanitizeServerSummary(missing), null);
});

test('work-date, staleness and fetch throttle rules', () => {
  const eveningUtc = new Date('2026-12-14T20:00:00.000Z');
  assert.equal(businessWorkDate(eveningUtc, 'Asia/Kolkata'), '2026-12-15');
  assert.equal(businessWorkDate(eveningUtc, 'UTC'), '2026-12-14');
  assert.equal(serverSummaryIsForToday(SUMMARY, new Date('2026-12-14T10:00:00.000Z'), 'Asia/Kolkata'), true);
  // Yesterday's persisted summary is never today's totals.
  assert.equal(serverSummaryIsForToday(SUMMARY, eveningUtc, 'Asia/Kolkata'), false);
  assert.equal(serverSummaryIsForToday(null, eveningUtc, 'Asia/Kolkata'), false);

  const nowMs = Date.parse('2026-12-14T14:32:00.000Z');
  assert.equal(serverSummaryIsStale({ fetchedAtUtc: '2026-12-14T14:31:30.000Z', fetchFailed: false, nowMs }), false);
  assert.equal(serverSummaryIsStale({ fetchedAtUtc: '2026-12-14T14:30:29.000Z', fetchFailed: false, nowMs }), true);
  assert.equal(serverSummaryIsStale({ fetchedAtUtc: '2026-12-14T14:31:59.000Z', fetchFailed: true, nowMs }), true);
  assert.equal(serverSummaryIsStale({ fetchedAtUtc: null, fetchFailed: false, nowMs }), true);

  assert.equal(shouldFetchServerSummary({ lastAttemptMs: 0, nowMs }), true);
  assert.equal(shouldFetchServerSummary({ lastAttemptMs: nowMs - 29_000, nowMs }), false);
  assert.equal(shouldFetchServerSummary({ lastAttemptMs: nowMs - 30_000, nowMs }), true);
  assert.equal(shouldFetchServerSummary({ lastAttemptMs: nowMs - 1_000, nowMs, force: true }), true);
});

test('main wires summary fetch after heartbeat and flush, exposes it in snapshot, clears on unpair', () => {
  const main = fs.readFileSync(path.join(__dirname, '../src/main.cjs'), 'utf8');
  assert.match(main, /serverSummary: credentials\?\.\accessToken \? serverSummary : null/);
  assert.match(main, /pendingDelta: store\?\.pendingSummary\(currentBusinessDayBounds\.startUtc, currentBusinessDayBounds\.endUtc\)/);
  assert.match(main, /void fetchServerSummary\(\);/);
  assert.match(main, /if \(serverTotalsChanged\) void fetchServerSummary\(\{ force: true \}\);/);
  assert.match(main, /function clearLocalAuthorization\(reason\) \{[\s\S]*?clearServerSummary\(\);/);
  // Fetch failure is caught inside fetchServerSummary and only marks
  // staleness; it must not record a connection-health failure.
  const fetchBody = main.match(/async function fetchServerSummary[\s\S]*?\n\}/)[0];
  assert.doesNotMatch(fetchBody, /connectionHealth\.recordFailure/);
  assert.match(fetchBody, /serverSummaryFetchFailed = true/);
});
