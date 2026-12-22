const assert = require('node:assert/strict');
const test = require('node:test');
const { ConnectionHealth } = require('../src/connection-health.cjs');
const { connectionPresentation } = require('../src/companion-display.cjs');

const T0 = Date.parse('2026-12-14T11:57:00.000Z');

test('a single heartbeat timeout is degraded, never connection lost', () => {
  const health = new ConnectionHealth();
  health.recordSuccess(T0);
  const snap = health.recordFailure('request timed out', T0 + 45_000);
  assert.equal(snap.connectionHealth, 'degraded');
  assert.equal(snap.consecutiveHeartbeatFailures, 1);
  assert.equal(snap.lastHeartbeatSuccessAtUtc, new Date(T0).toISOString());
});

test('two failures stay degraded; sustained failure becomes lost', () => {
  const health = new ConnectionHealth();
  health.recordSuccess(T0);
  assert.equal(health.recordFailure('timeout', T0 + 30_000).connectionHealth, 'degraded');
  assert.equal(health.recordFailure('timeout', T0 + 60_000).connectionHealth, 'degraded');
  // Third failure but outage still under 90s: still not lost.
  assert.equal(health.recordFailure('timeout', T0 + 80_000).connectionHealth, 'degraded');
  // Fourth failure past 90s outage: lost.
  assert.equal(health.recordFailure('timeout', T0 + 95_000).connectionHealth, 'lost');
});

test('outage past the 180s freshness window is lost regardless of count', () => {
  const health = new ConnectionHealth();
  health.recordSuccess(T0);
  health.recordFailure('timeout', T0 + 30_000);
  assert.equal(health.snapshot(T0 + 181_000).connectionHealth, 'lost');
});

test('recovery resets failures and reports recovered', () => {
  const health = new ConnectionHealth();
  health.recordSuccess(T0);
  health.recordFailure('timeout', T0 + 30_000);
  health.recordFailure('timeout', T0 + 60_000);
  health.recordFailure('timeout', T0 + 95_000);
  const snap = health.recordSuccess(T0 + 120_000);
  assert.equal(snap.connectionHealth, 'online');
  assert.equal(snap.recovered, true);
  assert.equal(snap.consecutiveHeartbeatFailures, 0);
  assert.equal(snap.heartbeatOutageSeconds, 0);
});

test('degraded banner is quiet retrying with data-safe message, not lost', () => {
  const view = connectionPresentation({
    paired: true, sessionBound: true, tracking: false, eligible: true,
    networkState: 'offline', connectionHealth: 'degraded',
    lastHeartbeatSuccessAtUtc: new Date(T0).toISOString(),
    serverWorkState: 'system_work',
  });
  assert.doesNotMatch(view.heading, /connection lost/i);
  assert.match(view.heading, /Reconnecting/);
  assert.match(view.detail, /saved on this computer|recording continues locally/i);
  assert.equal(view.pill, 'Reconnecting');
});

test('lost banner shows exact last-success time and data-safe message', () => {
  const view = connectionPresentation({
    paired: true, sessionBound: true, tracking: false, eligible: true,
    networkState: 'offline', connectionHealth: 'lost',
    lastHeartbeatSuccessAtUtc: new Date(T0).toISOString(),
    heartbeatOutageSeconds: 240,
    serverWorkState: 'system_work',
  });
  assert.match(view.heading, /E2V connection lost/);
  assert.match(view.detail, /Last connected/);
  assert.match(view.detail, /saved on this computer|recording continues locally/i);
});
