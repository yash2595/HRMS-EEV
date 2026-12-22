const assert = require('node:assert/strict');
const test = require('node:test');
const { connectionPresentation, idleTelemetryPresentation } = require('../src/companion-display.cjs');

test('paired device without a browser session explains that portal connection is automatic', () => {
  assert.deepEqual(connectionPresentation({ paired: true, sessionBound: false, networkState: 'offline' }), {
    heading: 'E2V connection lost · retrying',
    detail: 'E2V could not reach the server. Connection checks retry automatically and saved activity stays on this computer; tracking starts once System Work is authorized.',
    pill: 'Reconnecting',
    activityHint: 'Waiting for HRMS connection',
    syncHint: 'No server connection; tracking has not started.',
    idleHint: 'Starts after session authorization',
  });
});

test('paired online desktop asks for the matching employee portal account and describes automatic linking', () => {
  const view = connectionPresentation({ paired: true, sessionBound: false, networkState: 'online' });
  assert.equal(view.heading, 'Paired · waiting for portal session');
  assert.match(view.detail, /same employee account that paired this computer/);
  assert.match(view.detail, /connect automatically/);
  assert.equal(view.pill, 'Waiting for portal');
});

test('a reachable HRMS with a pending handoff retry does not tell an already-signed-in employee to sign in again', () => {
  const view = connectionPresentation({ paired: true, sessionBound: false, networkState: 'online', handoffRetrying: true });
  assert.equal(view.heading, 'Portal link retrying');
  assert.equal(view.pill, 'Link retrying');
  assert.match(view.detail, /retries on its own/);
  assert.match(view.detail, /Tracking starts after the connection finishes/);
});

test('locally detected idle is visible without claiming recorded work time', () => {
  const view = connectionPresentation({ paired: true, sessionBound: false, inputState: 'idle' });
  assert.equal(view.heading, 'Idle detected · portal session not linked');
  assert.equal(view.pill, 'Idle · not recorded');
  assert.equal(view.syncHint, 'Waiting for the employee portal session; tracking has not started.');
});

test('linked session without a server lease explains that System Work authorization is needed', () => {
  const view = connectionPresentation({ paired: true, sessionBound: true, eligible: false, networkState: 'online' });
  assert.equal(view.heading, 'Portal linked · not clocked in');
  assert.equal(view.pill, 'Not clocked in');
  assert.equal(view.activityHint, 'Starts after portal clock-in (System Work)');
  assert.equal(view.syncHint, 'Connected to server');
  assert.match(view.detail, /not clocked in to System Work/);
  assert.match(view.detail, /click “Clock in”/);
});

test('every paused state names the exact reason and next action', () => {
  const base = { paired: true, sessionBound: true, eligible: false, networkState: 'online' };
  const nonSystem = connectionPresentation({ ...base, serverWorkState: 'non_system_work' });
  assert.equal(nonSystem.heading, 'Non-System Work · tracking off');
  assert.match(nonSystem.detail, /off by that mode choice/);
  assert.match(nonSystem.detail, /switch Work Activity Mode to “System Work”/);

  const onBreak = connectionPresentation({ ...base, serverWorkState: 'break' });
  assert.equal(onBreak.heading, 'On break · tracking paused');
  assert.match(onBreak.detail, /End Break/);

  const paused = connectionPresentation({ ...base, serverWorkState: 'system_work', collectionPaused: true });
  assert.equal(paused.heading, 'Collection paused by you');
  assert.match(paused.detail, /Resume collection/);

  const lease = connectionPresentation({ ...base, serverWorkState: 'system_work' });
  assert.equal(lease.heading, 'System Work · tracking not started yet');
  assert.match(lease.detail, /keeps checking every few seconds/);
  assert.match(lease.detail, /WFH approval covers today/);
  assert.doesNotMatch(lease.detail, /has not authorized System Work collection/);

  const location = connectionPresentation({ ...base, serverWorkState: 'system_work', locationSampleRequired: true });
  assert.equal(location.heading, 'System Work · office location needed');
  assert.match(location.detail, /inside the office area/);
});

test('tracking and system security states take precedence over connection guidance', () => {
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, tracking: true, state: 'active' }).pill, 'Active (Input observed)');
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, suspended: true }).pill, 'System suspended');
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, screenLocked: true }).pill, 'Screen locked');
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, screenLocked: true, tracking: true, state: 'idle' }).pill, 'Idle (No input)');
});

test('missing Windows idle telemetry is shown as unavailable instead of false recent input', () => {
  assert.deepEqual(idleTelemetryPresentation(null, 300), { label: 'Unavailable', color: '#aab8be' });
  assert.deepEqual(idleTelemetryPresentation(Number.NaN, 300), { label: 'Unavailable', color: '#aab8be' });
});

test('idle display reflects whole-second input telemetry and the HRMS threshold', () => {
  assert.deepEqual(idleTelemetryPresentation(0, 300), { label: 'Just now (0s)', color: '#5ee0a0' });
  assert.deepEqual(idleTelemetryPresentation(299.8, 300), { label: '299s ago', color: '#5ee0a0' });
  assert.deepEqual(idleTelemetryPresentation(300, 300), { label: '300s ago', color: '#5ee0a0' });
  assert.deepEqual(idleTelemetryPresentation(301, 300), { label: '301s ago', color: '#ffd089' });
});

test('offline continuation says recording continues locally and will sync', () => {
  const view = connectionPresentation({
    paired: true, sessionBound: true, tracking: true, eligible: true,
    state: 'active', networkState: 'offline', offlineContinuation: true,
  });
  assert.equal(view.detail, 'You are offline. E2V is recording on this computer and will sync automatically when the internet returns. Keep E2V open and clock out from the portal as usual.');
  assert.equal(view.syncHint, 'Offline / queued safely');
});
