const assert = require('node:assert/strict');
const test = require('node:test');
const { runManualSync } = require('../src/manual-sync.cjs');

test('manual sync waits for heartbeat and queued activity upload', async () => {
  const calls = [];
  const result = await runManualSync({
    heartbeat: async () => { calls.push('heartbeat'); },
    flushPending: async () => { calls.push('flush'); return 3; },
  });
  assert.deepEqual(calls, ['heartbeat', 'flush']);
  assert.deepEqual(result, { status: 'complete', syncedCount: 3 });
});

test('manual sync converts a transient fetch failure into a retry result', async () => {
  const result = await runManualSync({
    heartbeat: async () => { throw new TypeError('fetch failed'); },
    flushPending: async () => { assert.fail('activity upload must wait until heartbeat recovers'); },
  });
  assert.equal(result.status, 'retrying');
  assert.equal(result.error.message, 'fetch failed');
});
