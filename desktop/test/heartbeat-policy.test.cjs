const test = require('node:test');
const assert = require('node:assert/strict');
const { nextHeartbeatDelayMs } = require('../src/heartbeat-policy.cjs');

test('polls quickly for an automatic portal handoff when no session is bound', () => {
  assert.equal(nextHeartbeatDelayMs({
    hasPortalSession: false,
    hasWorkAuthorization: false,
    heartbeatIntervalMs: 15000,
    pendingSessionPollMs: 5000,
  }), 5000);
});

test('a stale saved session still polls quickly until work authorization is confirmed', () => {
  assert.equal(nextHeartbeatDelayMs({
    hasPortalSession: true,
    hasWorkAuthorization: false,
    heartbeatIntervalMs: 15000,
    pendingSessionPollMs: 5000,
  }), 5000);
});

test('uses the normal heartbeat interval once authorized', () => {
  assert.equal(nextHeartbeatDelayMs({
    hasPortalSession: true,
    hasWorkAuthorization: true,
    heartbeatIntervalMs: 15000,
    pendingSessionPollMs: 5000,
  }), 15000);
});
