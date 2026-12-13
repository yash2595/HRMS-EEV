const assert = require('node:assert/strict');
const test = require('node:test');
const { jitteredBackoff, nextBackoffCap } = require('../src/retry-backoff.cjs');

test('retry delay uses bounded jitter and doubles its cap up to the configured maximum', () => {
  assert.equal(jitteredBackoff(5000, 5000, 120000, () => 0), 2500);
  assert.equal(jitteredBackoff(5000, 5000, 120000, () => 1), 5000);
  assert.equal(jitteredBackoff(120000, 5000, 120000, () => 1), 120000);
  assert.equal(nextBackoffCap(5000, 5000, 120000), 10000);
  assert.equal(nextBackoffCap(90000, 5000, 120000), 120000);
  assert.equal(nextBackoffCap(120000, 5000, 120000), 120000);
});

test('invalid random samples cannot make a retry wait negative or exceed the cap', () => {
  assert.equal(jitteredBackoff(30000, 30000, 300000, () => -1), 15000);
  assert.equal(jitteredBackoff(30000, 30000, 300000, () => 4), 30000);
});
