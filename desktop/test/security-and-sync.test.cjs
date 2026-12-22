const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { CredentialStore } = require('../src/credential-store.cjs');
const { DesktopApiClient } = require('../src/desktop-api-client.cjs');
const { loadOrCreateDeviceUuid } = require('../src/device-identity.cjs');
const { ActivityStore } = require('../src/activity-store.cjs');
const { businessDayBounds } = require('../src/business-day.cjs');

function temporaryDirectory(prefix) {
  return fs.mkdtempSync(path.join(os.tmpdir(), prefix));
}

test('business-day boundaries follow the configured timezone including daylight-saving changes', () => {
  assert.deepEqual(businessDayBounds(new Date('2026-12-10T00:30:00.000Z'), 'Asia/Kolkata'), {
    startUtc: '2026-12-09T18:30:00.000Z',
    endUtc: '2026-12-10T18:30:00.000Z',
  });
  assert.deepEqual(businessDayBounds(new Date('2026-03-08T16:00:00.000Z'), 'America/New_York'), {
    startUtc: '2026-03-08T05:00:00.000Z',
    endUtc: '2026-03-09T04:00:00.000Z',
  });
});

test('credentials are encrypted at rest and decryption stays in the main process module', () => {
  const directory = temporaryDirectory('eev-credential-store-');
  const filePath = path.join(directory, 'desktop-credentials.bin');
  const safeStorage = {
    isEncryptionAvailable: () => true,
    encryptString: (value) => Buffer.from(`protected:${Buffer.from(value).toString('base64')}`),
    decryptString: (value) => Buffer.from(value.toString().slice('protected:'.length), 'base64').toString('utf8'),
  };
  try {
    const store = new CredentialStore({ safeStorage, filePath });
    const credentials = { version: 1, deviceId: 4, accessToken: 'private-token-value' };
    store.save(credentials);
    assert.equal(fs.readFileSync(filePath, 'utf8').includes(credentials.accessToken), false);
    assert.deepEqual(store.load(), credentials);
    store.clear();
    assert.equal(store.load(), null);
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('credential storage fails closed when OS encryption is unavailable', () => {
  const directory = temporaryDirectory('eev-credential-unavailable-');
  try {
    const store = new CredentialStore({ safeStorage: { isEncryptionAvailable: () => false }, filePath: path.join(directory, 'credentials') });
    assert.throws(() => store.save({ accessToken: 'secret' }), /encryption is unavailable/);
    assert.equal(fs.existsSync(path.join(directory, 'credentials')), false);
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('API client rejects non-HTTPS, URL credentials, query strings and custom paths', () => {
  for (const url of ['http://hrms.example', 'https://user:pass@hrms.example', 'https://hrms.example?x=1', 'https://hrms.example/prefix']) {
    assert.throws(() => new DesktopApiClient(url));
  }
});

test('loopback HTTP is available only when a review build explicitly enables it', () => {
  assert.throws(() => new DesktopApiClient('http://127.0.0.1:8000'));
  assert.throws(() => new DesktopApiClient('http://hrms.example.test', { allowLoopbackHttp: true }));
  assert.throws(() => new DesktopApiClient('http://127.0.0.1:8000/api', { allowLoopbackHttp: true }));
  assert.equal(new DesktopApiClient('http://127.0.0.1:8000', { allowLoopbackHttp: true }).origin, 'http://127.0.0.1:8000');
  assert.equal(new DesktopApiClient('https://hrms.example.test', { allowLoopbackHttp: true }).origin, 'https://hrms.example.test');
});

test('API requests require HTTPS and refuse redirects while keeping bearer token out of payload', async () => {
  let request;
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async (url, options) => {
      request = { url, options };
      return { ok: true, json: async () => ({ data: { accepted_event_uuids: [] } }) };
    },
  });
  await client.heartbeat('not-renderer-visible', 'unknown', '2026-12-02T09:00:00.000Z', 17);
  assert.equal(request.url, 'https://hrms.example.test/api/v1/desktop/heartbeat');
  assert.equal(request.options.redirect, 'error');
  assert.equal(request.options.credentials, 'omit');
  assert.equal(request.options.headers.Authorization, 'Bearer not-renderer-visible');
  assert.equal(request.options.body.includes('not-renderer-visible'), false);
  assert.deepEqual(JSON.parse(request.options.body), {
    activity_state: 'unknown', client_time_utc: '2026-12-02T09:00:00.000Z', system_access_session_id: 17,
  });
  assert.ok(request.options.signal);
});

test('API throttle responses expose a bounded Retry-After value to pairing diagnostics', async () => {
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async () => ({
      ok: false,
      status: 429,
      headers: { get: (name) => name.toLowerCase() === 'retry-after' ? '47' : null },
      json: async () => ({ message: 'Too many requests.' }),
    }),
  });

  await assert.rejects(client.consumeEnrollment('a'.repeat(64), '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da'), (error) => {
    assert.equal(error.status, 429);
    assert.equal(error.retryAfterSeconds, 47);
    return true;
  });
});

test('desktop heartbeat sends office location only after explicit sharing is enabled', async () => {
  let request;
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async (_url, options) => {
      request = options;
      return { ok: true, json: async () => ({ data: {} }) };
    },
  });
  await client.heartbeat('device-token', 'system_active', '2026-12-09T09:00:00.000Z', 17);
  assert.equal('location_sample' in JSON.parse(request.body), false);
  assert.equal('location_sharing_enabled' in JSON.parse(request.body), false);

  const sample = {
    latitude: 28.6,
    longitude: 77.2,
    accuracy_meters: 25,
    captured_at_utc: '2026-12-09T09:00:00.000Z',
  };
  await client.heartbeat('device-token', 'system_active', '2026-12-09T09:00:15.000Z', 17, {
    locationSharingEnabled: true,
    locationSample: sample,
  });
  assert.deepEqual(JSON.parse(request.body).location_sample, sample);
  assert.equal(JSON.parse(request.body).location_sharing_enabled, true);
});

test('paired desktop can send an online pre-session heartbeat without collection authorization', async () => {
  let request;
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async (url, options) => {
      request = { url, options };
      return { ok: true, json: async () => ({ data: {
        connection_state: 'online', browser_session_active: false, authorized_for_collection: false,
      } }) };
    },
  });

  const response = await client.heartbeat('device-token', 'unknown', '2026-12-10T10:00:00.000Z', null);

  assert.equal(request.url, 'https://hrms.example.test/api/v1/desktop/heartbeat');
  assert.deepEqual(JSON.parse(request.options.body), {
    activity_state: 'unknown', client_time_utc: '2026-12-10T10:00:00.000Z', system_access_session_id: null,
  });
  assert.equal(response.connection_state, 'online');
  assert.equal(response.browser_session_active, false);
  assert.equal(response.authorized_for_collection, false);
});

test('heartbeat times out at 30s for fast retry; handoff and uploads tolerate a slow server at 75s', async () => {
  const originalTimeout = AbortSignal.timeout;
  const durations = [];
  AbortSignal.timeout = (milliseconds) => {
    durations.push(milliseconds);
    return originalTimeout(milliseconds);
  };
  try {
    const client = new DesktopApiClient('https://hrms.example.test', {
      fetchImpl: async () => ({ ok: true, json: async () => ({ data: {} }) }),
    });
    await client.heartbeat('device-token', 'unknown', '2026-12-10T10:00:00.000Z', null);
    await client.consumeSessionHandoff('device-token', 'a'.repeat(64));
    await client.syncBatch('device-token', { intervals: [] });
    assert.deepEqual(durations, [30000, 75000, 75000]);
  } finally {
    AbortSignal.timeout = originalTimeout;
  }
});

test('pairing enrollment is exchanged only with the configured HTTPS origin', async () => {
  let request;
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async (url, options) => {
      request = { url, options };
      return { ok: true, json: async () => ({ data: { device_id: 7, access_token: 'token' } }) };
    },
  });
  await client.consumeEnrollment('a'.repeat(64), '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da');
  assert.equal(request.url, 'https://hrms.example.test/api/v1/desktop/enrollments/consume');
  assert.equal(request.options.redirect, 'error');
  assert.deepEqual(JSON.parse(request.options.body), {
    pairing_code: 'a'.repeat(64), client_device_uuid: '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da',
  });
});

test('device identity remains stable between launches', () => {
  const directory = temporaryDirectory('eev-device-id-');
  const identityPath = path.join(directory, 'device-id.txt');
  try {
    const first = loadOrCreateDeviceUuid(identityPath);
    const second = loadOrCreateDeviceUuid(identityPath);
    assert.match(first, /^[0-9a-f-]{36}$/i);
    assert.equal(second, first);
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('offline batches are capped at fifty records without dropping later records', () => {
  const directory = temporaryDirectory('eev-local-batches-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-1', expires_at_utc: '2026-12-02T09:05:00.000Z' };
    for (let index = 0; index < 55; index += 1) {
      const sessionRef = `session-${index}`;
      store.start({ sessionRef, state: 'active', startedAt: '2026-12-02T09:00:00.000Z', authorization: {
        serverSessionId: '50', workModeIntervalId: '20', offlineLease: lease,
      } });
      store.end(sessionRef, '2026-12-02T09:00:01.000Z', 'test');
    }
    const batches = store.pendingBatches(50);
    assert.deepEqual(batches.map((batch) => batch.length), [50, 5]);
    assert.equal(batches.flat().length, 55);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('loopback HTTP is permitted only for local loopback origins when explicitly enabled', () => {
  assert.throws(() => new DesktopApiClient('http://127.0.0.1:8000'));
  assert.throws(() => new DesktopApiClient('http://hrms.example', { allowLoopbackHttp: true }));
  const localClient = new DesktopApiClient('http://127.0.0.1:8000', { allowLoopbackHttp: true, fetchImpl: async () => ({ ok: true }) });
  assert.equal(localClient.origin, 'http://127.0.0.1:8000');
});

test('todaySummary aggregates active, idle, productivity, and sync counts accurately', () => {
  const directory = temporaryDirectory('eev-summary-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-sum', expires_at_utc: '2026-12-07T12:00:00.000Z' };
    store.start({
      sessionRef: 's-1', state: 'active', connectivityState: 'connected',
      startedAt: '2026-12-07T09:00:00.000Z',
      authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease },
    });
    store.end('s-1', '2026-12-07T09:03:00.000Z', 'idle_transition');
    store.start({
      sessionRef: 's-1', state: 'idle', connectivityState: 'connected',
      startedAt: '2026-12-07T09:03:00.000Z',
      authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease },
    });
    store.end('s-1', '2026-12-07T09:04:00.000Z', 'active_transition');
    const summary = store.todaySummary('2026-12-07T00:00:00.000Z');
    assert.equal(summary.activeSeconds, 180);
    assert.equal(summary.idleSeconds, 60);
    assert.equal(summary.pendingCount, 2);
    assert.equal(summary.syncedCount, 0);
    assert.equal(summary.productivityPercent, 75);
    assert.equal(summary.unverifiedSeconds, 0);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('todaySummary excludes server-rejected intervals from today totals', () => {
  const directory = temporaryDirectory('eev-summary-rejected-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-rejected', expires_at_utc: '2026-12-07T12:00:00.000Z' };
    for (const [sessionRef, state, start, end] of [
      ['s-accepted', 'active', '09:00:00', '09:04:36'],
      ['s-rejected-active', 'active', '09:04:36', '09:07:20'],
      ['s-rejected-idle', 'idle', '09:07:20', '09:08:20'],
    ]) {
      store.start({
        sessionRef, state, connectivityState: 'connected',
        startedAt: `2026-12-07T${start}.000Z`,
        authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease },
      });
      store.end(sessionRef, `2026-12-07T${end}.000Z`, 'test_end');
    }
    const rejectedIds = store.recent(10)
      .filter((row) => row.session_ref.startsWith('s-rejected'))
      .map((row) => row.sync_id);
    assert.equal(store.markRejected(rejectedIds, 'outside session window'), 2);

    const summary = store.todaySummary('2026-12-07T00:00:00.000Z');
    assert.equal(summary.activeSeconds, 276);
    assert.equal(summary.idleSeconds, 0);
    assert.equal(summary.rejectedCount, 2);
    assert.equal(summary.pendingCount, 1);
    assert.equal(summary.productivityPercent, 100);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('todaySummary excludes rejected offline intervals from unverified totals and input ratio', () => {
  const directory = temporaryDirectory('eev-summary-rejected-offline-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-rej-off', expires_at_utc: '2026-12-07T12:00:00.000Z' };
    const add = (sessionRef, state, connectivityState, start, end) => {
      store.start({ sessionRef, state, connectivityState, startedAt: `2026-12-07T${start}.000Z`,
        authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease } });
      store.end(sessionRef, `2026-12-07T${end}.000Z`, 'test_end');
    };
    add('s-ok-active', 'active', 'connected', '09:00:00', '09:01:00');
    add('s-ok-offline', 'active', 'offline', '09:01:00', '09:02:00');
    add('s-rej-offline', 'active', 'offline', '09:02:00', '09:04:00');
    add('s-rej-unknown-idle', 'idle', 'unknown', '09:04:00', '09:05:00');
    const rejectedIds = store.recent(10).filter((r) => r.session_ref.startsWith('s-rej')).map((r) => r.sync_id);
    store.markRejected(rejectedIds, 'outside session window');
    const summary = store.todaySummary('2026-12-07T00:00:00.000Z');
    assert.equal(summary.activeSeconds, 60);
    assert.equal(summary.idleSeconds, 0);
    assert.equal(summary.unverifiedSeconds, 60); // only the accepted offline minute
    assert.equal(summary.productivityPercent, 100);
    assert.equal(summary.rejectedCount, 2);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('rejected idle reclassification reverts to server-counted active and stops retrying', () => {
  const directory = temporaryDirectory('eev-reclassify-rejected-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-reclass', expires_at_utc: '2026-12-07T12:00:00.000Z' };
    store.start({ sessionRef: 's-1', state: 'active', connectivityState: 'connected',
      startedAt: '2026-12-07T09:00:00.000Z',
      authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease } });
    store.end('s-1', '2026-12-07T09:05:00.000Z', 'segment_limit');
    const [row] = store.recent(1);
    store.markSynced([row.sync_id]);
    // Retroactive idle flip of the synced row, then server rejects the flip.
    store.database.prepare("UPDATE activity_intervals SET state='idle', reclassify_pending=1 WHERE sync_id=?").run(row.sync_id);
    assert.equal(store.markRejected([row.sync_id], 'reclassification not allowed'), 1);
    const [after] = store.recent(1);
    assert.equal(after.state, 'active'); // matches what the server counts
    assert.equal(after.reclassify_pending, 0);
    assert.equal(after.sync_rejection, null);
    assert.equal(store.pendingBatches(50).flat().length, 0); // no infinite resend
    const summary = store.todaySummary('2026-12-07T00:00:00.000Z');
    assert.equal(summary.activeSeconds, 300);
    assert.equal(summary.syncedCount, 1);
    assert.equal(summary.rejectedCount, 0);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('todaySummary excludes offline and unknown intervals from active input metrics', () => {
  const directory = temporaryDirectory('eev-summary-connectivity-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-connectivity', expires_at_utc: '2026-12-07T12:00:00.000Z' };
    for (const [sessionRef, state, connectivityState, start, end] of [
      ['s-connected-active', 'active', 'connected', '09:00:00', '09:00:30'],
      ['s-connected-idle', 'idle', 'connected', '09:00:30', '09:01:00'],
      ['s-offline-active', 'active', 'offline', '09:01:00', '09:02:00'],
      ['s-unknown-idle', 'idle', 'unknown', '09:02:00', '09:03:00'],
    ]) {
      store.start({
        sessionRef, state, connectivityState,
        startedAt: `2026-12-07T${start}.000Z`,
        authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease },
      });
      store.end(sessionRef, `2026-12-07T${end}.000Z`, 'test_end');
    }

    const summary = store.todaySummary('2026-12-07T00:00:00.000Z');
    assert.equal(summary.activeSeconds, 30);
    assert.equal(summary.idleSeconds, 30);
    assert.equal(summary.unverifiedSeconds, 120);
    assert.equal(summary.productivityPercent, 50);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('todaySummary aggregates fractional seconds before rounding each metric', () => {
  const directory = temporaryDirectory('eev-summary-rounding-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-rounding', expires_at_utc: '2026-12-07T12:00:00.000Z' };
    for (let index = 0; index < 3; index += 1) {
      const start = new Date(Date.parse('2026-12-07T09:00:00.000Z') + index * 1500);
      store.start({
        sessionRef: `s-rounding-${index}`, state: 'active', connectivityState: 'connected',
        startedAt: start.toISOString(),
        authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease },
      });
      store.end(`s-rounding-${index}`, new Date(start.getTime() + 1500).toISOString(), 'test_end');
    }

    const summary = store.todaySummary('2026-12-07T00:00:00.000Z');
    assert.equal(summary.activeSeconds, 4);
    assert.equal(summary.idleSeconds, 0);
    assert.equal(summary.productivityPercent, 100);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('todaySummary clips intervals at the configured business-day boundaries', () => {
  const directory = temporaryDirectory('eev-summary-business-day-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const bounds = businessDayBounds(new Date('2026-12-10T00:30:00.000Z'), 'Asia/Kolkata');
    for (const [sessionRef, state, start, end] of [
      ['prior-midnight-active', 'active', '2026-12-09T18:29:58.000Z', '2026-12-09T18:30:02.000Z'],
      ['next-midnight-idle', 'idle', '2026-12-10T18:29:58.000Z', '2026-12-10T18:30:02.000Z'],
    ]) {
      store.start({ sessionRef, state, connectivityState: 'connected', startedAt: start });
      store.end(sessionRef, end, 'test_end');
    }

    const summary = store.todaySummary(bounds.startUtc, bounds.endUtc);
    assert.equal(summary.activeSeconds, 2);
    assert.equal(summary.idleSeconds, 2);
    assert.equal(summary.productivityPercent, 50);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('pending server batches preserve the local interval end reason', () => {
  const directory = temporaryDirectory('eev-end-reason-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const authorization = {
      serverSessionId: '41',
      workModeIntervalId: '42',
      offlineLease: {
        lease_id: 'lease-end-reason',
        expires_at_utc: '2026-12-09T10:00:00.000Z',
      },
    };
    store.start({
      sessionRef: 'reason-session', state: 'active', connectivityState: 'connected',
      startedAt: '2026-12-09T09:00:00.000Z', authorization,
    });
    store.end('reason-session', '2026-12-09T09:00:05.000Z', 'screen_locked');

    assert.equal(store.pendingBatches(50)[0][0].end_reason, 'screen_locked');
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('retroactive-idle reclassifications sync under an explicit key, never as plain intervals', () => {
  // The server only flips activity_state for rows under `reclassifications`;
  // an unflagged flip in `intervals` is still a tampered replay (409).
  // main.cjs must therefore split each batch by reclassify_pending and omit
  // whichever list is empty (the server requires at least one of the two).
  const main = fs.readFileSync(path.join(__dirname, '../src/main.cjs'), 'utf8');
  assert.match(main, /const pendingRows = rows\.filter\(\(row\) => row\.reclassify_pending !== 1\);/);
  assert.match(main, /const reclassifyRows = rows\.filter\(\(row\) => row\.reclassify_pending === 1\);/);
  assert.match(main, /\.\.\.\(pendingRows\.length > 0 \? \{ intervals: pendingRows\.map\(mapInterval\) \} : \{\}\)/);
  assert.match(main, /\.\.\.\(reclassifyRows\.length > 0 \? \{ reclassifications: reclassifyRows\.map\(mapInterval\) \} : \{\}\)/);
  // Confirmation handling lives in sync-confirmation.cjs (D4): the
  // reclassify flag clears for every confirmed id, duplicates included.
  const confirmation = fs.readFileSync(path.join(__dirname, '../src/sync-confirmation.cjs'), 'utf8');
  assert.match(confirmation, /reclassified_event_uuids/);
  assert.match(confirmation, /store\.clearReclassifyPending\(known\)/);
  assert.match(main, /applySyncConfirmation\(store, rows, result\)/);
});

test('periodic sync retry cap is declared before scheduleSync can fail', () => {
  // Regression: syncRetryCapMs was assigned/read in scheduleSync without a
  // declaration; a first-sync failure threw ReferenceError and killed the
  // periodic sync chain until restart.
  const main = fs.readFileSync(path.join(__dirname, '../src/main.cjs'), 'utf8');
  assert.match(main, /let syncRetryCapMs = INITIAL_SYNC_RETRY_MS;/);
});
