const assert = require('node:assert/strict');
const { EventEmitter } = require('node:events');
const test = require('node:test');
const { findDeepLink, parseDeepLink, registerProtocolHandling } = require('../src/deep-link.cjs');

const handoff = 'a'.repeat(64);
const sessionRef = 'b'.repeat(64);
const pairingCode = 'c'.repeat(64);
const deviceUuid = '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da';

test('deep-link parser accepts only the exact start and matching-session end contracts', () => {
  assert.deepEqual(parseDeepLink(`eevworkforce://session/start?handoff=${handoff}`), {
    type: 'start', handoffCode: handoff,
  });
  assert.deepEqual(parseDeepLink(`eevworkforce://session/end?session_ref=${sessionRef}`), {
    type: 'end', sessionRef,
  });
  assert.equal(findDeepLink(['electron.exe', `eevworkforce://session/start?handoff=${handoff}`]), `eevworkforce://session/start?handoff=${handoff}`);
});

test('deep-link parser accepts only a single-use device enrollment with a version 4 UUID', () => {
  assert.deepEqual(parseDeepLink(`eevworkforce://device/pair?pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}`), {
    type: 'pair', pairingCode, clientDeviceUuid: deviceUuid,
  });
  for (const value of [
    `eevworkforce://device/pair?pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}&extra=1`,
    `eevworkforce://device/pair?pairing_code=${pairingCode}&pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}`,
    `eevworkforce://device/pair?pairing_code=${pairingCode}&client_device_uuid=not-a-uuid`,
    `eevworkforce://device/pair?pairing_code=${'d'.repeat(63)}&client_device_uuid=${deviceUuid}`,
    `eevworkforce://user:pass@device/pair?pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}`,
  ]) assert.equal(parseDeepLink(value), null);
});

test('deep-link parser rejects URL credentials, wrong destinations, extra and duplicate query parameters', () => {
  for (const value of [
    `other://session/start?handoff=${handoff}`,
    `eevworkforce://attacker/start?handoff=${handoff}`,
    `eevworkforce://session.evil/start?handoff=${handoff}`,
    `eevworkforce://user:pass@session/start?handoff=${handoff}`,
    `eevworkforce://session/start?handoff=${handoff}&extra=1`,
    `eevworkforce://session/start?handoff=${handoff}&handoff=${handoff}`,
    `eevworkforce://session/end?session_ref=${sessionRef}&session_ref=${sessionRef}`,
    `eevworkforce://session/start?handoff=${'c'.repeat(63)}`,
    `eevworkforce://session/stop?session_ref=${sessionRef}`,
  ]) assert.equal(parseDeepLink(value), null);
});

test('protocol registration acquires one app instance and routes only validated links', () => {
  class MockApp extends EventEmitter {
    requestSingleInstanceLock() { return true; }
    setAsDefaultProtocolClient(...args) { this.protocolArgs = args; }
  }
  const app = new MockApp();
  const received = [];
  let activated = 0;
  const result = registerProtocolHandling(app, {
    argv: ['electron.exe', 'app.js', `eevworkforce://session/start?handoff=${handoff}`],
    defaultApp: true,
    executablePath: 'electron.exe',
    entryPath: 'app.js',
    onDeepLink: (link) => received.push(link),
    onActivate: () => { activated += 1; },
  });
  assert.equal(result.primary, true);
  assert.equal(result.initialLink, `eevworkforce://session/start?handoff=${handoff}`);
  assert.equal(app.protocolArgs[0], 'eevworkforce');
  app.emit('second-instance', {}, ['electron.exe', `eevworkforce://session/end?session_ref=${sessionRef}`], '.');
  // Flap fix: session-end must not pop the window open.
  assert.equal(activated, 0);
  assert.deepEqual(received, [`eevworkforce://session/end?session_ref=${sessionRef}`]);
  const event = { preventDefault() { this.defaultPrevented = true; } };
  app.emit('open-url', event, `eevworkforce://session/end?session_ref=${sessionRef}`);
  assert.equal(event.defaultPrevented, true);
  assert.equal(received.length, 2);
});

test('a second process cannot become an independent companion instance', () => {
  const app = new EventEmitter();
  app.requestSingleInstanceLock = () => false;
  app.setAsDefaultProtocolClient = () => assert.fail('A losing process must not register itself.');
  const result = registerProtocolHandling(app, { argv: ['electron.exe'] });
  assert.deepEqual(result, { primary: false, initialLink: null });
  assert.equal(app.listenerCount('second-instance'), 0);
});

test('a launched pair link auto-consumes in main without manual paste', () => {
  // Auto-pair (Dec 2026): the portal launches eevworkforce://device/pair
  // and the desktop must consume it on arrival — paste via
  // desktop:apply-link is only the manual fallback. main.cjs queues the
  // launch link before startup, replays it once the session lifecycle
  // exists, and routes pair intents to pairFromDeepLink.
  const fs = require('node:fs');
  const path = require('node:path');
  const main = fs.readFileSync(path.join(__dirname, '../src/main.cjs'), 'utf8');
  assert.match(main, /if \(protocolRegistration\.initialLink\) queueDeepLink\(protocolRegistration\.initialLink\)/);
  assert.match(main, /const initialLinks = pendingDeepLinks\.splice\(0\);\n\s+const startupIntent = startupAuthorizationIntent\(initialLinks\);\n\s+for \(const link of initialLinks\) queueDeepLink\(link\);/);
  assert.match(main, /if \(intent\.type === 'pair'\) \{\n\s+return pairFromDeepLink\(intent\);\n\s+\}/);
  assert.match(main, /async function pairFromDeepLink\(intent\) \{\n\s+const result = await pairingLifecycle\.pair\(intent\.pairingCode, intent\.clientDeviceUuid\);/);
});

test('startup with stored credentials resumes authorization without a link', () => {
  // restoreSessionAuthorization is the startup path when no deep link was
  // launched: heartbeat first, fall back to the stored lease only if the
  // server cannot be reached.
  const fs = require('node:fs');
  const path = require('node:path');
  const main = fs.readFileSync(path.join(__dirname, '../src/main.cjs'), 'utf8');
  assert.match(main, /else if \(startupIntent === 'resume_if_authorized' && credentials\?\.accessToken\) \{\n\s+void restoreSessionAuthorization\(\);\n\s+\}/);
  assert.match(main, /async function restoreSessionAuthorization\(\) \{\n\s+try \{\n\s+await heartbeatNow\(\);/);
});
