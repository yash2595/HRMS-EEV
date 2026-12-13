const assert = require('node:assert/strict');
const test = require('node:test');
const { updateInstallBlockReason } = require('../src/update-install-gate.cjs');

test('verified desktop updates install only after work tracking and browser session end', () => {
  assert.equal(updateInstallBlockReason({ isPackaged: false, downloaded: true }), 'Updates are available only in the installed desktop application.');
  assert.match(updateInstallBlockReason({ isPackaged: true, downloaded: true, tracking: true, sessionBound: false }), /active work session/);
  assert.match(updateInstallBlockReason({ isPackaged: true, downloaded: true, tracking: false, sessionBound: true }), /browser work session/);
  assert.equal(updateInstallBlockReason({ isPackaged: true, downloaded: true, tracking: false, sessionBound: false }), null);
  assert.match(updateInstallBlockReason({ isPackaged: true, downloaded: false, tracking: false, sessionBound: false }), /No verified update/);
});
