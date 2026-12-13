const test = require('node:test');
const assert = require('node:assert/strict');
const { consumePendingHandoff, tryConsumePendingHandoff } = require('../src/pending-handoff.cjs');

test('paired desktop consumes a server handoff even when its locally stored session is stale', async () => {
  const code = 'a'.repeat(64);
  const calls = [];
  const lifecycle = { handle: async (url) => { calls.push(url); return { status: 'started' }; } };
  assert.equal(await consumePendingHandoff({ pending_handoff_code: code }, lifecycle), true);
  assert.deepEqual(calls, [`eevworkforce://session/start?handoff=${code}`]);
  assert.equal(await consumePendingHandoff({ pending_handoff_code: 'invalid' }, lifecycle), false);
  assert.equal(await consumePendingHandoff({}, lifecycle), false);
  assert.equal(calls.length, 1);
});

test('a transient session-link failure is reported as retryable instead of taking down heartbeat state', async () => {
  const code = 'b'.repeat(64);
  const lifecycle = { handle: async () => ({ status: 'retrying' }) };
  assert.deepEqual(await tryConsumePendingHandoff({ pending_handoff_code: code }, lifecycle), {
    consumed: false, retrying: true, error: null,
  });
  assert.deepEqual(await tryConsumePendingHandoff({ pending_handoff_code: code }, {
    handle: async () => { throw new TypeError('fetch failed'); },
  }), {
    consumed: false, retrying: false, error: new TypeError('fetch failed'),
  });
});
