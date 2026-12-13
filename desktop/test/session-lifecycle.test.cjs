const assert = require('node:assert/strict');
const test = require('node:test');
const { DesktopSessionLifecycle, startupAuthorizationIntent } = require('../src/session-lifecycle.cjs');

const handoffCode = 'a'.repeat(64);
const sessionRef = 'b'.repeat(64);
const startUrl = `eevworkforce://session/start?handoff=${handoffCode}`;
const endUrl = `eevworkforce://session/end?session_ref=${sessionRef}`;

test('a saved session alone never restores authorization on desktop startup', () => {
  assert.equal(startupAuthorizationIntent([]), 'resume_if_authorized');
});

test('desktop authorization starts only from a fresh validated browser handoff', () => {
  assert.equal(startupAuthorizationIntent([startUrl]), 'explicit_start');
  assert.equal(startupAuthorizationIntent([endUrl]), 'explicit_end');
  assert.equal(startupAuthorizationIntent(['eevworkforce://session/start?handoff=invalid']), 'awaiting_start');
});

function fixture(overrides = {}) {
  let credentials = { version: 1, deviceId: 8, accessToken: 'device-token', employeeId: null, systemAccessSessionId: null, sessionRef: null, offlineAuthorization: null };
  const calls = { consume: [], save: 0, started: 0, ended: 0, engine: [] };
  const lifecycle = new DesktopSessionLifecycle({
    api: { async consumeSessionHandoff(token, code) { calls.consume.push([token, code]); return {
      device_id: 8, employee_id: 21, system_access_session_id: 34, session_ref: sessionRef, server_now_utc: '2026-12-03T06:00:00.000000Z',
    }; } },
    getCredentials: () => credentials,
    setCredentials: (next) => { credentials = next; },
    saveCredentials: () => { calls.save += 1; },
    onSessionStarted: () => { calls.started += 1; },
    engine: {
      setEligibility: (value) => calls.engine.push(['eligibility', value]),
      checkpoint: (reason) => calls.engine.push(['checkpoint', reason]),
    },
    onSessionEnded: async () => { calls.ended += 1; },
    ...overrides,
  });
  return { lifecycle, calls, get credentials() { return credentials; }, set credentials(value) { credentials = value; } };
}

test('session handoff exchanges a one-use code using the paired-device bearer and stores only the returned binding', async () => {
  const f = fixture();
  assert.deepEqual(await f.lifecycle.handle(startUrl), { status: 'started', deviceId: 8 });
  assert.deepEqual(f.calls.consume, [['device-token', handoffCode]]);
  assert.equal(f.credentials.systemAccessSessionId, 34);
  assert.equal(f.credentials.sessionRef, sessionRef);
  assert.equal(f.credentials.offlineAuthorization, null);
  assert.equal(JSON.stringify(f.credentials).includes(handoffCode), false);
  assert.equal(f.calls.save, 1);
  assert.equal(f.calls.started, 1);
  assert.deepEqual(await f.lifecycle.handle(startUrl), { status: 'duplicate' });
  assert.equal(f.calls.consume.length, 1);
});

test('transient handoff failures retain the one-time code in memory and retry it automatically', async () => {
  let attempts = 0;
  const f = fixture({ api: { async consumeSessionHandoff() {
    attempts += 1;
    if (attempts === 1) throw new TypeError('fetch failed');
    return {
      device_id: 8, employee_id: 21, system_access_session_id: 34,
      session_ref: sessionRef, server_now_utc: '2026-12-03T06:00:00.000000Z',
    };
  } } });

  assert.deepEqual(await f.lifecycle.handle(startUrl), { status: 'retrying' });
  assert.equal(f.credentials.systemAccessSessionId, null);
  assert.deepEqual(await f.lifecycle.retryPendingHandoff(), { status: 'started', deviceId: 8 });
  assert.equal(attempts, 2);
  assert.equal(f.credentials.systemAccessSessionId, 34);
  assert.equal(f.calls.save, 1);
});

test('concurrent duplicate launch links exchange the one-time handoff only once', async () => {
  let release;
  let consumeCalls = 0;
  const f = fixture({
    api: {
      async consumeSessionHandoff() {
        consumeCalls += 1;
        await new Promise((resolve) => { release = resolve; });
        return {
          device_id: 8,
          employee_id: 21,
          system_access_session_id: 34,
          session_ref: sessionRef,
          server_now_utc: '2026-12-03T06:00:00.000000Z',
        };
      },
    },
  });
  const first = f.lifecycle.handle(startUrl);
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual(await f.lifecycle.handle(startUrl), { status: 'duplicate' });
  assert.equal(consumeCalls, 1);
  release();
  assert.deepEqual(await first, { status: 'started', deviceId: 8 });
});

test('handoff rejects another device, malformed responses and unpaired launches', async () => {
  const f = fixture();
  f.credentials = { ...f.credentials, deviceId: 9 };
  assert.deepEqual(await f.lifecycle.handle(startUrl), { status: 'invalid_response' });
  f.credentials = { version: 1, deviceId: 8 };
  assert.deepEqual(await f.lifecycle.handle(startUrl), { status: 'not_paired' });
  assert.deepEqual(await f.lifecycle.handle('eevworkforce://session/start?handoff=invalid'), { status: 'ignored' });
});

test('logout link only stops its matching session, preserves device pairing and exits after cleanup callback', async () => {
  const f = fixture();
  f.credentials = { ...f.credentials, employeeId: 21, systemAccessSessionId: 34, sessionRef, offlineAuthorization: { lease_id: 'lease' } };
  assert.deepEqual(await f.lifecycle.handle(`eevworkforce://session/end?session_ref=${'c'.repeat(64)}`), { status: 'session_mismatch' });
  assert.equal(f.calls.ended, 0);
  assert.deepEqual(await f.lifecycle.handle(endUrl), { status: 'ended' });
  assert.equal(f.credentials.accessToken, 'device-token');
  assert.equal(f.credentials.deviceId, 8);
  assert.equal(f.credentials.systemAccessSessionId, null);
  assert.equal(f.credentials.sessionRef, null);
  assert.equal(f.credentials.offlineAuthorization, null);
  assert.equal(f.calls.ended, 1);
  assert.ok(f.calls.engine.some(([event, reason]) => event === 'checkpoint' && reason === 'browser_logout'));
});

test('failed secure storage does not leave a new browser session bound in memory', async () => {
  const f = fixture({ saveCredentials: () => { throw new Error('Storage unavailable'); } });
  await assert.rejects(f.lifecycle.handle(startUrl), /Storage unavailable/);
  assert.equal(f.credentials.systemAccessSessionId, null);
  assert.equal(f.credentials.sessionRef, null);
  assert.equal(f.credentials.accessToken, 'device-token');
  assert.equal(f.calls.started, 0);
});

test('handoff rejects missing identifiers and an invalid server timestamp', async () => {
  for (const invalid of [{ employee_id: null }, { system_access_session_id: 0 }, { server_now_utc: 'invalid' }]) {
    const f = fixture({ api: { async consumeSessionHandoff() {
      return { device_id: 8, employee_id: 21, system_access_session_id: 34,
        session_ref: sessionRef, server_now_utc: '2026-12-03T06:00:00Z', ...invalid };
    } } });
    assert.deepEqual(await f.lifecycle.handle(startUrl), { status: 'invalid_response' });
    assert.equal(f.calls.save, 0);
    assert.equal(f.calls.started, 0);
  }
});
