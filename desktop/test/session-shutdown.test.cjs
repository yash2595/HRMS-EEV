const assert = require('node:assert/strict');
const test = require('node:test');
const { shouldContinueForNewSession } = require('../src/session-shutdown.cjs');

test('a successfully linked new session cancels a pending delayed shutdown', () => {
  assert.equal(shouldContinueForNewSession(4, 5, true), true);
  assert.equal(shouldContinueForNewSession(4, 4, true), false);
  assert.equal(shouldContinueForNewSession(4, 5, false), false);
});

test('invalid, stale or malformed lifecycle state cannot keep the app running', () => {
  assert.equal(shouldContinueForNewSession(4, 5, undefined), false);
  assert.equal(shouldContinueForNewSession('4', 5, true), false);
  assert.equal(shouldContinueForNewSession(4, Number.NaN, true), false);
});
