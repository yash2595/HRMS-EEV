const test = require('node:test');
const assert = require('node:assert/strict');
const { nextHeartbeatDelayMs, shouldClearBoundSession, sessionIdToAdopt } = require('../src/heartbeat-policy.cjs');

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

test('a stale heartbeat response never tears down a link made while it was in flight', () => {
  // 2026-12-13: connected, then clock-in disconnected again. The heartbeat
  // was sent before linking (sentSessionId null); its "no session" response
  // arrived after the link (currentSessionId 112) and unlinked the app.
  assert.equal(shouldClearBoundSession({
    browserSessionActive: false,
    sentSessionId: null,
    currentSessionId: 112,
    handoffRetrying: false,
    handoffLinkFailed: false,
  }), false);
  // Same protection when the link moved to a newer portal session.
  assert.equal(shouldClearBoundSession({
    browserSessionActive: false,
    sentSessionId: 110,
    currentSessionId: 112,
    handoffRetrying: false,
    handoffLinkFailed: false,
  }), false);
});

test('unlinks only when the server rejects the session still held', () => {
  assert.equal(shouldClearBoundSession({
    browserSessionActive: false,
    sentSessionId: 112,
    currentSessionId: 112,
    handoffRetrying: false,
    handoffLinkFailed: false,
  }), true);
  // Never while a handoff is retrying or just failed: the fresh link wins.
  assert.equal(shouldClearBoundSession({
    browserSessionActive: false,
    sentSessionId: 112,
    currentSessionId: 112,
    handoffRetrying: true,
    handoffLinkFailed: false,
  }), false);
  assert.equal(shouldClearBoundSession({
    browserSessionActive: true,
    sentSessionId: 112,
    currentSessionId: 112,
    handoffRetrying: false,
    handoffLinkFailed: false,
  }), false);
});

test('adopts the server-bound session id when it differs from ours', () => {
  assert.equal(sessionIdToAdopt(112, null), 112);
  assert.equal(sessionIdToAdopt(112, 110), 112);
  assert.equal(sessionIdToAdopt(112, 112), null);
  assert.equal(sessionIdToAdopt(null, 112), null);
  assert.equal(sessionIdToAdopt(0, null), null);
  assert.equal(sessionIdToAdopt(undefined, null), null);
});
