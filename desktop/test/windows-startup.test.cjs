const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { enableSignInStartup, enableWindowsSignInStartup } = require('../src/windows-startup.cjs');

test('packaged Windows companion configures visible sign-in startup', () => {
  const calls = [];
  const app = { isPackaged: true, setLoginItemSettings: (settings) => calls.push(settings) };
  assert.equal(enableWindowsSignInStartup(app, { platform: 'win32', executablePath: 'C:\\EEV\\companion.exe' }), true);
  assert.deepEqual(calls, [{ openAtLogin: true, path: 'C:\\EEV\\companion.exe' }]);
});

test('development, other operating systems and unsupported runtimes do not change startup settings', () => {
  const calls = [];
  const app = { isPackaged: false, setLoginItemSettings: (settings) => calls.push(settings) };
  assert.equal(enableWindowsSignInStartup(app, { platform: 'win32' }), false);
  assert.equal(enableWindowsSignInStartup(app, { platform: 'darwin', isPackaged: true }), false);
  assert.equal(enableWindowsSignInStartup({}, { platform: 'win32', isPackaged: true }), false);
  assert.deepEqual(calls, []);
});

test('cross-OS sign-in startup supports Windows, macOS, and Linux autostart entries', () => {
  const calls = [];
  const app = { isPackaged: true, setLoginItemSettings: (settings) => calls.push(settings) };
  assert.equal(enableSignInStartup(app, { platform: 'win32', executablePath: 'C:\\EEV\\EEV Workforce.exe' }), true);
  assert.equal(enableSignInStartup(app, { platform: 'darwin' }), true);
  assert.deepEqual(calls, [{ openAtLogin: true, path: 'C:\\EEV\\EEV Workforce.exe' }, { openAtLogin: true }]);

  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-xdg-'));
  try {
    assert.equal(enableSignInStartup(app, {
      platform: 'linux',
      executablePath: '/opt/EEV/eev-workforce',
      env: { XDG_CONFIG_HOME: tmpDir },
    }), true);
    const desktopFile = fs.readFileSync(path.join(tmpDir, 'autostart', 'eev-workforce.desktop'), 'utf8');
    assert.match(desktopFile, /Exec="\/opt\/EEV\/eev-workforce"/);
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }
});
