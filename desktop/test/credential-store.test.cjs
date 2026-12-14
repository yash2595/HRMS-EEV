const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { CredentialStore } = require('../src/credential-store.cjs');

function fixture({ decrypt } = {}) {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'eev-credential-status-'));
  const filePath = path.join(directory, 'desktop-credentials.bin');
  const safeStorage = {
    isEncryptionAvailable: () => true,
    encryptString: (value) => Buffer.from(`protected:${Buffer.from(value).toString('base64')}`),
    decryptString: decrypt ?? ((value) => Buffer.from(value.toString().slice('protected:'.length), 'base64').toString('utf8')),
  };
  return { directory, filePath, store: new CredentialStore({ safeStorage, filePath }) };
}

test('missing credential file reports missing, not corrupt', () => {
  const f = fixture();
  try {
    assert.deepEqual(f.store.loadWithStatus(), { status: 'missing', credentials: null, backupPath: null });
    assert.equal(f.store.load(), null);
  } finally { fs.rmSync(f.directory, { recursive: true, force: true }); }
});

test('corrupt credential is preserved as .bak and never silently overwritten', () => {
  const f = fixture();
  try {
    fs.writeFileSync(f.filePath, 'protected:not-json!!');
    const result = f.store.loadWithStatus();
    assert.equal(result.status, 'corrupt');
    assert.equal(result.credentials, null);
    assert.equal(result.backupPath, `${f.filePath}.bak`);
    assert.equal(fs.existsSync(f.filePath), false);
    assert.equal(fs.readFileSync(`${f.filePath}.bak`, 'utf8'), 'protected:not-json!!');
    // A second corrupt file does not overwrite the first backup.
    fs.writeFileSync(f.filePath, 'protected:still-not-json');
    const second = f.store.loadWithStatus();
    assert.equal(second.status, 'corrupt');
    assert.notEqual(second.backupPath, `${f.filePath}.bak`);
    assert.equal(fs.readFileSync(`${f.filePath}.bak`, 'utf8'), 'protected:not-json!!');
  } finally { fs.rmSync(f.directory, { recursive: true, force: true }); }
});

test('decrypt failure is distinguished from corruption and preserved', () => {
  const f = fixture({ decrypt: () => { throw new Error('DPAPI failed'); } });
  try {
    fs.writeFileSync(f.filePath, 'dpapi-blob-from-another-windows-user');
    const result = f.store.loadWithStatus();
    assert.equal(result.status, 'decrypt_failed');
    assert.equal(fs.readFileSync(`${f.filePath}.bak`, 'utf8'), 'dpapi-blob-from-another-windows-user');
  } finally { fs.rmSync(f.directory, { recursive: true, force: true }); }
});

test('unsupported credential version is distinguished and preserved', () => {
  const f = fixture();
  try {
    f.store.save({ version: 2, deviceId: 4, accessToken: 'token' });
    const result = f.store.loadWithStatus();
    assert.equal(result.status, 'version_mismatch');
    assert.equal(result.credentials, null);
    assert.equal(fs.existsSync(`${f.filePath}.bak`), true);
  } finally { fs.rmSync(f.directory, { recursive: true, force: true }); }
});

test('empty credential file is corrupt; valid credential still loads', () => {
  const f = fixture();
  try {
    fs.writeFileSync(f.filePath, '');
    assert.equal(f.store.loadWithStatus().status, 'corrupt');
    const credentials = { version: 1, deviceId: 4, accessToken: 'token' };
    f.store.save(credentials);
    assert.deepEqual(f.store.loadWithStatus(), { status: 'loaded', credentials, backupPath: null });
  } finally { fs.rmSync(f.directory, { recursive: true, force: true }); }
});

test('save round-trip verifies: undecryptable-after-save fails immediately', () => {
  // A credential that cannot be read back must fail at save/pairing time,
  // not show paired until the next restart turns it into decrypt_failed.
  const f = fixture({ decrypt: () => { throw new Error('OSCrypt key mismatch'); } });
  try {
    assert.throws(
      () => f.store.save({ version: 1, deviceId: 30, accessToken: 'token' }),
      /Unable to securely save desktop credentials/,
    );
  } finally { fs.rmSync(f.directory, { recursive: true, force: true }); }
});

test('save then load round-trips the exact credential (upgrade/restart shape)', () => {
  const f = fixture();
  try {
    const credential = { version: 1, deviceId: 30, accessToken: '30|secret', clientDeviceUuid: 'uuid' };
    f.store.save(credential);
    const reopened = new CredentialStore({ safeStorage: f.store.safeStorage, filePath: f.filePath });
    assert.equal(reopened.loadWithStatus().status, 'loaded');
    assert.deepEqual(reopened.load(), credential);
  } finally { fs.rmSync(f.directory, { recursive: true, force: true }); }
});
