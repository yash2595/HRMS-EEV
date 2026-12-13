const assert = require('node:assert/strict');
const test = require('node:test');
const { connectionPresentation, idleTelemetryPresentation } = require('../src/companion-display.cjs');

test('paired device without a browser session explains that portal connection is automatic', () => {
  assert.deepEqual(connectionPresentation({ paired: true, sessionBound: false, networkState: 'offline' }), {
    heading: 'EEV connection lost · retrying',
    detail: 'EEV could not reach the server. Connection checks will retry automatically; tracking starts once System Work is authorized.',
    pill: 'Reconnecting',
    activityHint: 'Waiting for HRMS connection',
    syncHint: 'No server connection; tracking has not started.',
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
  assert.match(view.detail, /retry automatically/);
  assert.match(view.detail, /Work time starts only after/);
});

test('locally detected idle is visible without claiming recorded work time', () => {
  const view = connectionPresentation({ paired: true, sessionBound: false, inputState: 'idle' });
  assert.equal(view.heading, 'Idle detected · portal session not linked');
  assert.equal(view.pill, 'Idle · not recorded');
  assert.equal(view.syncHint, 'Waiting for the employee portal session; tracking has not started.');
});

test('linked session without a server lease explains that System Work authorization is needed', () => {
  const view = connectionPresentation({ paired: true, sessionBound: true, eligible: false, networkState: 'online' });
  assert.equal(view.heading, 'Browser session linked; collection paused');
  assert.equal(view.pill, 'Waiting for System Work');
  assert.equal(view.activityHint, 'Waiting for System Work authorization');
  assert.equal(view.syncHint, 'Connected to server');
});

test('tracking and system security states take precedence over connection guidance', () => {
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, tracking: true, state: 'active' }).pill, 'Active (Input observed)');
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, suspended: true }).pill, 'System suspended');
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, screenLocked: true }).pill, 'Screen locked');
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
  assert.equal(view.detail, 'Offline — recording locally; will sync automatically when the connection returns.');
  assert.equal(view.syncHint, 'Offline / queued safely');
});
