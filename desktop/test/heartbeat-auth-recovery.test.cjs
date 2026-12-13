const test = require('node:test');
const assert = require('node:assert/strict');
const { heartbeatWithAuthRecovery } = require('../src/heartbeat-auth-recovery.cjs');

function httpError(status) {
  const error = new Error(`HTTP ${status}`);
  error.status = status;
  return error;
}

test('a transient 401 rotates once and the retried heartbeat succeeds without revocation', async () => {
  let sends = 0;
  let rotations = 0;
  let revoked = 0;
  const response = await heartbeatWithAuthRecovery({
    send: async () => {
      sends += 1;
      if (sends === 1) throw httpError(401);
      return { ok: true };
    },
    rotate: async () => { rotations += 1; },
    onRevoked: async () => { revoked += 1; },
  });
  assert.deepEqual(response, { ok: true });
  assert.equal(sends, 2);
  assert.equal(rotations, 1);
  assert.equal(revoked, 0);
});

test('genuine revocation: rotation rejected with 403 revokes exactly once', async () => {
  let revoked = 0;
  await assert.rejects(
    heartbeatWithAuthRecovery({
      send: async () => { throw httpError(403); },
      rotate: async () => { throw httpError(403); },
      onRevoked: async () => { revoked += 1; },
    }),
    /HTTP 403/,
  );
  assert.equal(revoked, 1);
});

test('genuine revocation: retried heartbeat still 401 revokes exactly once', async () => {
  let sends = 0;
  let revoked = 0;
  await assert.rejects(
    heartbeatWithAuthRecovery({
      send: async () => { sends += 1; throw httpError(401); },
      rotate: async () => {},
      onRevoked: async () => { revoked += 1; },
    }),
    /HTTP 401/,
  );
  assert.equal(sends, 2);
  assert.equal(revoked, 1);
});

test('a network failure during rotation preserves credentials (no revocation)', async () => {
  let revoked = 0;
  await assert.rejects(
    heartbeatWithAuthRecovery({
      send: async () => { throw httpError(401); },
      rotate: async () => { throw new Error('network request failed'); },
      onRevoked: async () => { revoked += 1; },
    }),
    /network request failed/,
  );
  assert.equal(revoked, 0);
});

test('non-auth heartbeat failures never rotate or revoke', async () => {
  let rotations = 0;
  let revoked = 0;
  await assert.rejects(
    heartbeatWithAuthRecovery({
      send: async () => { throw httpError(503); },
      rotate: async () => { rotations += 1; },
      onRevoked: async () => { revoked += 1; },
    }),
    /HTTP 503/,
  );
  assert.equal(rotations, 0);
  assert.equal(revoked, 0);
});
