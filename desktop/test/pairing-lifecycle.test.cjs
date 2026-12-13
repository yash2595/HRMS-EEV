const assert = require('node:assert/strict');
const test = require('node:test');
const { DesktopPairingLifecycle } = require('../src/pairing-lifecycle.cjs');

const pairingCode = 'a'.repeat(64);
const deviceUuid = '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da';
const accessToken = `27|${'Az9b'.repeat(10) + '1234abcd'}`;
const now = Date.parse('2026-12-04T12:00:00.000Z');

function fixture({ response, encryptionAvailable = true, saveError = null, consume, me, existingCredentials = null } = {}) {
  let credentials = existingCredentials;
  const calls = { consume: [], revoke: [], me: [], clear: 0, persistUuid: [], saved: 0 };
  const lifecycle = new DesktopPairingLifecycle({
    api: {
      async me(token) {
        calls.me.push(token);
        if (me) return me();
        return { device_id: 9, status: 'active', credential_expires_at_utc: '2027-01-03T12:00:00.000000Z' };
      },
      async consumeEnrollment(code, uuid) {
        calls.consume.push([code, uuid]);
        return consume ? consume() : response ?? {
          device_id: 9, access_token: accessToken, expires_at_utc: '2027-01-03T12:00:00.000000Z',
        };
      },
      async revoke(token) { calls.revoke.push(token); },
    },
    getCredentials: () => credentials,
    setCredentials: (value) => { credentials = value; },
    clearCredentials: () => { calls.clear += 1; credentials = null; },
    credentialStore: { available: () => encryptionAvailable },
    saveCredentials: () => { calls.saved += 1; if (saveError) throw saveError; },
    persistDeviceUuid: (uuid) => { calls.persistUuid.push(uuid); return uuid; },
    now: () => now,
  });
  return { lifecycle, calls, get credentials() { return credentials; }, set credentials(value) { credentials = value; } };
}

test('pairing consumes a single-use enrollment and stores only the device credential payload', async () => {
  const f = fixture();
  assert.deepEqual(await f.lifecycle.pair(pairingCode.toUpperCase(), deviceUuid.toUpperCase()), { status: 'paired', deviceId: 9 });
  assert.deepEqual(f.calls.consume, [[pairingCode, deviceUuid]]);
  assert.deepEqual(f.calls.persistUuid, [deviceUuid]);
  assert.equal(f.credentials.clientDeviceUuid, deviceUuid);
  assert.equal(f.credentials.accessToken, accessToken);
  assert.equal(f.credentials.systemAccessSessionId, undefined);
  assert.equal(f.calls.saved, 1);
  assert.deepEqual(f.calls.revoke, []);

  const sanctumToken = '42|aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789abcd';
  const sanctum = fixture({ response: { device_id: 12, access_token: sanctumToken, expires_at_utc: '2027-01-03T12:00:00.000000Z' } });
  assert.deepEqual(await sanctum.lifecycle.pair(pairingCode, deviceUuid), { status: 'paired', deviceId: 12 });
  assert.equal(sanctum.credentials.accessToken, sanctumToken);
});

test('pairing rejects invalid, expired, repeated and unencrypted enrollment attempts', async () => {
  const f = fixture({ encryptionAvailable: false });
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'encryption_unavailable' });
  assert.deepEqual(await f.lifecycle.pair('bad-code', deviceUuid), { status: 'invalid_link' });
  assert.equal(f.calls.consume.length, 0);
  f.credentials = { deviceId: 9, accessToken: 'already-paired' };
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'already_paired' });
  assert.deepEqual(f.calls.me, ['already-paired']);
  const expired = fixture({ response: { device_id: 9, access_token: accessToken, expires_at_utc: '2026-12-04T11:59:59Z' } });
  assert.deepEqual(await expired.lifecycle.pair(pairingCode, deviceUuid), { status: 'failed', reason: 'invalid_server_response' });
  assert.deepEqual(expired.calls.revoke, [accessToken]);
});

test('pairing failures preserve safe reason codes for expired, TLS, throttled, and server errors', async () => {
  for (const [status, expectedReason] of [
    [422, 'link_expired_or_used'],
    [426, 'https_required'],
    [500, 'server_error'],
  ]) {
    const failure = Object.assign(new Error('private API response text'), { status });
    const f = fixture({ consume: async () => { throw failure; } });
    assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'failed', reason: expectedReason });
  }

  const throttled = Object.assign(new Error('Too many requests'), { status: 429, retryAfterSeconds: 47 });
  const limited = fixture({ consume: async () => { throw throttled; } });
  assert.deepEqual(await limited.lifecycle.pair(pairingCode, deviceUuid), {
    status: 'failed', reason: 'rate_limited', retryAfterSeconds: 47,
  });
});

test('pairing distinguishes API network errors from encrypted credential storage errors', async () => {
  const unreachable = fixture({ consume: async () => { throw new TypeError('fetch failed'); } });
  assert.deepEqual(await unreachable.lifecycle.pair(pairingCode, deviceUuid), { status: 'failed', reason: 'network_error' });

  const storage = fixture({ saveError: new Error('store unavailable') });
  assert.deepEqual(await storage.lifecycle.pair(pairingCode, deviceUuid), { status: 'failed', reason: 'credential_storage_failed' });
  assert.deepEqual(storage.calls.revoke, [accessToken]);
  assert.equal(storage.credentials, null);
});

test('a server-revoked saved credential is cleared and a fresh pairing link can be consumed', async () => {
  const revoked = Object.assign(new Error('Unauthenticated.'), { status: 401 });
  const f = fixture({
    existingCredentials: { deviceId: 5, accessToken: 'revoked-token', credentialExpiresAtUtc: '2027-01-03T12:00:00.000000Z' },
    me: async () => { throw revoked; },
  });

  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'paired', deviceId: 9 });
  assert.deepEqual(f.calls.me, ['revoked-token']);
  assert.equal(f.calls.clear, 1);
  assert.deepEqual(f.calls.consume, [[pairingCode, deviceUuid]]);
  assert.equal(f.credentials.accessToken, accessToken);
});

test('a temporary server/network failure does not erase saved credentials or consume a new link', async () => {
  const saved = { deviceId: 5, accessToken: 'saved-token', credentialExpiresAtUtc: '2027-01-03T12:00:00.000000Z' };
  const f = fixture({ existingCredentials: saved, me: async () => { throw new TypeError('fetch failed'); } });

  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'verification_unavailable' });
  assert.equal(f.credentials, saved);
  assert.equal(f.calls.clear, 0);
  assert.equal(f.calls.consume.length, 0);
});

test('an unexpected verification response preserves credentials instead of clearing or replacing them', async () => {
  const saved = { deviceId: 5, accessToken: 'saved-token', credentialExpiresAtUtc: '2027-01-03T12:00:00.000000Z' };
  const f = fixture({ existingCredentials: saved, me: async () => null });

  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'verification_unavailable' });
  assert.equal(f.credentials, saved);
  assert.equal(f.calls.clear, 0);
  assert.equal(f.calls.consume.length, 0);
});

test('a credential that has expired locally is cleared before consuming a fresh link', async () => {
  const f = fixture({
    existingCredentials: { deviceId: 5, accessToken: 'expired-token', credentialExpiresAtUtc: '2026-12-04T11:59:59Z' },
  });

  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'paired', deviceId: 9 });
  assert.equal(f.calls.me.length, 0);
  assert.equal(f.calls.clear, 1);
  assert.equal(f.calls.consume.length, 1);
});

test('storage failure revokes a newly issued credential and leaves no local token', async () => {
  const f = fixture({ saveError: new Error('store unavailable') });
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'failed', reason: 'credential_storage_failed' });
  assert.deepEqual(f.calls.revoke, [accessToken]);
  assert.equal(f.credentials, null);
});

test('only one concurrent pairing exchange is allowed per app process', async () => {
  let release;
  const f = fixture({ consume: () => new Promise((resolve) => { release = resolve; }) });
  const pending = f.lifecycle.pair(pairingCode, deviceUuid);
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'already_pairing' });
  release({ device_id: 9, access_token: accessToken, expires_at_utc: '2027-01-03T12:00:00.000000Z' });
  assert.deepEqual(await pending, { status: 'paired', deviceId: 9 });
});

test('only one concurrent verification/pairing attempt is allowed per app process', async () => {
  let release;
  const f = fixture({
    existingCredentials: { deviceId: 9, accessToken: 'saved-token', credentialExpiresAtUtc: '2027-01-03T12:00:00.000000Z' },
    me: () => new Promise((resolve) => { release = resolve; }),
  });
  const pending = f.lifecycle.pair(pairingCode, deviceUuid);
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'already_pairing' });
  release({ device_id: 9, status: 'active', credential_expires_at_utc: '2027-01-03T12:00:00.000000Z' });
  assert.deepEqual(await pending, { status: 'already_paired' });
  assert.equal(f.calls.consume.length, 0);
});
