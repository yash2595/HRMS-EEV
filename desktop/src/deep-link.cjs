const PROTOCOL = 'eevworkforce';
const DEVICE_UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

function parseDeepLink(value) {
  if (typeof value !== 'string' || value.length > 256) return null;

  let url;
  try { url = new URL(value); } catch { return null; }
  if (url.protocol !== `${PROTOCOL}:` || url.username || url.password || url.port || url.hash) return null;

  const keys = [...url.searchParams.keys()];
  if (url.hostname === 'device' && url.pathname === '/pair'
    && keys.length === 2 && keys.includes('pairing_code') && keys.includes('client_device_uuid')) {
    const pairingCodes = url.searchParams.getAll('pairing_code');
    const deviceUuids = url.searchParams.getAll('client_device_uuid');
    if (pairingCodes.length !== 1 || deviceUuids.length !== 1
      || !/^[a-f0-9]{64}$/i.test(pairingCodes[0]) || !DEVICE_UUID.test(deviceUuids[0])) return null;
    return {
      type: 'pair',
      pairingCode: pairingCodes[0].toLowerCase(),
      clientDeviceUuid: deviceUuids[0].toLowerCase(),
    };
  }
  if (url.hostname !== 'session') return null;

  if (url.pathname === '/start' && keys.length === 1 && keys[0] === 'handoff') {
    const values = url.searchParams.getAll('handoff');
    if (values.length !== 1 || !/^[a-f0-9]{64}$/i.test(values[0])) return null;
    return { type: 'start', handoffCode: values[0].toLowerCase() };
  }
  if (url.pathname === '/end' && keys.length === 1 && keys[0] === 'session_ref') {
    const values = url.searchParams.getAll('session_ref');
    if (values.length !== 1 || !/^[a-f0-9]{64}$/i.test(values[0])) return null;
    return { type: 'end', sessionRef: values[0].toLowerCase() };
  }

  return null;
}

function findDeepLink(argumentsList) {
  if (!Array.isArray(argumentsList)) return null;
  for (const argument of argumentsList) {
    if (typeof argument === 'string' && parseDeepLink(argument)) return argument;
  }
  return null;
}

function registerProtocolHandling(app, {
  argv = process.argv,
  defaultApp = process.defaultApp,
  executablePath = process.execPath,
  entryPath = process.argv[1],
  onDeepLink = () => {},
  onActivate = () => {},
} = {}) {
  const primary = app.requestSingleInstanceLock();
  if (!primary) return { primary: false, initialLink: null };

  if (defaultApp && entryPath) {
    app.setAsDefaultProtocolClient(PROTOCOL, executablePath, [require('node:path').resolve(entryPath)]);
  } else {
    app.setAsDefaultProtocolClient(PROTOCOL);
  }

  app.on('second-instance', (_event, commandLine) => {
    const link = findDeepLink(commandLine);
    // Flap fix: only surface the window for an actual pair/session
    // link (not session-end). A bare relaunch (startup task, installer,
    // portal auto-pair probe) must not pop the window repeatedly.
    if (link && !link.includes('/end')) onActivate();
    if (link) onDeepLink(link);
  });
  app.on('open-url', (event, url) => {
    event.preventDefault();
    if (parseDeepLink(url)) onDeepLink(url);
  });

  return { primary: true, initialLink: findDeepLink(argv) };
}

module.exports = { DEVICE_UUID, PROTOCOL, findDeepLink, parseDeepLink, registerProtocolHandling };
