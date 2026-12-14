const assert = require('node:assert/strict');
const test = require('node:test');
const { rotateCredentialAtomic } = require('../src/credential-rotation.cjs');
const { DesktopPairingLifecycle } = require('../src/pairing-lifecycle.cjs');

test('rotation commits the new token to memory only after the save succeeds', async () => {
  const order = [];
  let credentials = { version: 1, deviceId: 9, accessToken: 'old-token', credentialExpiresAtUtc: '2027-01-01T00:00:00Z' };
  const next = await rotateCredentialAtomic({
    rotate: async (token) => { order.push(`rotate:${token}`); return { access_token: 'new-token', expires_at_utc: '2027-01-08T00:00:00Z' }; },
    getCredentials: () => credentials,
    setCredentials: (value) => { order.push('commit'); credentials = value; },
    saveCredentials: (value) => { order.push(`save:${value.accessToken}`); },
  });
  assert.deepEqual(order, ['rotate:old-token', 'save:new-token', 'commit']);
  assert.equal(next.accessToken, 'new-token');
  assert.equal(credentials.accessToken, 'new-token');
});

test('rotation save failure keeps the old token in memory for retry', async () => {
  let credentials = { version: 1, deviceId: 9, accessToken: 'old-token', credentialExpiresAtUtc: '2027-01-01T00:00:00Z' };
  await assert.rejects(rotateCredentialAtomic({
    rotate: async () => ({ access_token: 'new-token', expires_at_utc: '2027-01-08T00:00:00Z' }),
    getCredentials: () => credentials,
    setCredentials: (value) => { credentials = value; },
    saveCredentials: () => { throw new Error('disk full'); },
  }), /disk full/);
  assert.equal(credentials.accessToken, 'old-token');
});

const pairingCode = 'a'.repeat(64);
const deviceUuid = '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da';
const accessToken = `27|${'Az9b'.repeat(10) + '1234abcd'}`;
const now = Date.parse('2026-12-04T12:00:00.000Z');

function pairingFixture({ saveError = null, persistError = null, existingCredentials = null } = {}) {
  let credentials = existingCredentials;
  const calls = { order: [], revoke: [], clear: 0 };
  const lifecycle = new DesktopPairingLifecycle({
    api: {
      async me() { return { device_id: 5, status: 'active', credential_expires_at_utc: '2027-01-03T12:00:00.000000Z' }; },
      async consumeEnrollment() {
        return { device_id: 9, access_token: accessToken, expires_at_utc: '2027-01-03T12:00:00.000000Z' };
      },
      async revoke(token) { calls.revoke.push(token); },
    },
    getCredentials: () => credentials,
    setCredentials: (value) => { credentials = value; },
    clearCredentials: () => { calls.clear += 1; credentials = null; },
    credentialStore: { available: () => true, clear: () => { calls.order.push('clear-store'); } },
    saveCredentials: () => { calls.order.push('save-credentials'); if (saveError) throw saveError; },
    persistDeviceUuid: (uuid) => {
      calls.order.push('persist-uuid');
      if (persistError) throw persistError;
      return uuid;
    },
    now: () => now,
  });
  return { lifecycle, calls, get credentials() { return credentials; } };
}

test('pairing persists the device UUID only after the credential save succeeds', async () => {
  const ok = pairingFixture();
  assert.deepEqual(await ok.lifecycle.pair(pairingCode, deviceUuid), { status: 'paired', deviceId: 9 });
  assert.deepEqual(ok.calls.order, ['save-credentials', 'persist-uuid']);

  const failing = pairingFixture({ saveError: new Error('store unavailable') });
  assert.deepEqual(await failing.lifecycle.pair(pairingCode, deviceUuid),
    { status: 'failed', reason: 'credential_storage_failed' });
  assert.equal(failing.calls.order.includes('persist-uuid'), false);
  assert.equal(failing.credentials, null);
  assert.deepEqual(failing.calls.revoke, [accessToken]);
});

test('pairing failure restores previous in-memory credentials', async () => {
  // Expired saved credential is cleared before consuming the fresh link;
  // when storage then fails, memory returns to the pre-attempt state
  // (null) instead of holding the revoked new token.
  const expired = { deviceId: 5, accessToken: 'expired-token', credentialExpiresAtUtc: '2026-12-04T11:59:59Z' };
  const f = pairingFixture({ saveError: new Error('store unavailable'), existingCredentials: expired });
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid),
    { status: 'failed', reason: 'credential_storage_failed' });
  assert.equal(f.credentials, null);
  assert.deepEqual(f.calls.revoke, [accessToken]);
});

test('UUID persistence failure after save revokes and restores previous state', async () => {
  const f = pairingFixture({ persistError: new Error('uuid write failed') });
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid),
    { status: 'failed', reason: 'credential_storage_failed' });
  assert.deepEqual(f.calls.order, ['save-credentials', 'persist-uuid', 'clear-store']);
  assert.equal(f.credentials, null);
  assert.deepEqual(f.calls.revoke, [accessToken]);
});
