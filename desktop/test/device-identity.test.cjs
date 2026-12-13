const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { loadOrCreateDeviceUuid, saveDeviceUuid } = require('../src/device-identity.cjs');

test('device identity can be adopted from a validated pairing handoff and reused after restart', () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-device-identity-'));
  const filePath = path.join(directory, 'client-device-id.txt');
  try {
    const expected = '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da';
    assert.equal(saveDeviceUuid(filePath, expected.toUpperCase()), expected);
    assert.equal(loadOrCreateDeviceUuid(filePath), expected);
    assert.equal(fs.readFileSync(filePath, 'utf8'), `${expected}\n`);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('device identity persistence rejects malformed and non-version-four UUIDs', () => {
  const filePath = path.join(os.tmpdir(), 'eev-invalid-device-id.txt');
  assert.throws(() => saveDeviceUuid(filePath, 'not-a-uuid'), /Invalid desktop device identity/);
  assert.throws(() => saveDeviceUuid(filePath, '2f01ed5d-83b0-1d97-9ecf-60afcc6be6da'), /Invalid desktop device identity/);
});
