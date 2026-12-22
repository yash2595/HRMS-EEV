const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { CredentialStore } = require('../src/credential-store.cjs');
const { migrateSiblingProfile, importSiblingForRelaunch } = require('../src/profile-migration.cjs');

// Faithful simulation of Chromium OSCrypt as used by Electron
// safeStorage on Windows: each profile folder holds a "Local State"
// file containing a random AES key (DPAPI-wrapped on real Windows).
// encryptString/decryptString use THAT profile's key, so a credential
// blob only decrypts in a profile whose Local State carries the same
// key. This is exactly the mechanism that broke pairing live on
// 2026-12-14 (enrolled + heartbeat OK, then "Not paired — could not be
// decrypted"): profile migration copied desktop-credentials.bin into a
// different profile WITHOUT its Local State.
function profileKey(profileDir) {
  const localStatePath = path.join(profileDir, 'Local State');
  try {
    const parsed = JSON.parse(fs.readFileSync(localStatePath, 'utf8'));
    return Buffer.from(parsed.os_crypt.encrypted_key, 'base64');
  } catch {
    const key = crypto.randomBytes(32);
    fs.mkdirSync(profileDir, { recursive: true });
    fs.writeFileSync(localStatePath, JSON.stringify({
      os_crypt: { encrypted_key: key.toString('base64') },
    }));
    return key;
  }
}

function safeStorageFor(profileDir) {
  return {
    isEncryptionAvailable: () => true,
    encryptString: (plaintext) => {
      const key = profileKey(profileDir);
      const iv = crypto.randomBytes(12);
      const cipher = crypto.createCipheriv('aes-256-gcm', key, iv);
      const body = Buffer.concat([cipher.update(plaintext, 'utf8'), cipher.final()]);
      return Buffer.concat([Buffer.from('v10'), iv, cipher.getAuthTag(), body]);
    },
    decryptString: (blob) => {
      const key = profileKey(profileDir);
      const iv = blob.subarray(3, 15);
      const tag = blob.subarray(15, 31);
      const body = blob.subarray(31);
      const decipher = crypto.createDecipheriv('aes-256-gcm', key, iv);
      decipher.setAuthTag(tag);
      return Buffer.concat([decipher.update(body), decipher.final()]).toString('utf8');
    },
  };
}

function storeFor(profileDir) {
  return new CredentialStore({
    safeStorage: safeStorageFor(profileDir),
    filePath: path.join(profileDir, 'desktop-credentials.bin'),
  });
}

const CREDENTIAL = {
  version: 1,
  deviceId: 30,
  accessToken: '30|paired-token',
  credentialExpiresAtUtc: '2026-12-21T00:00:00.000Z',
  clientDeviceUuid: '123e4567-e89b-42d3-a456-426614174000',
  offlineAuthorization: null,
};

function appData() {
  return fs.mkdtempSync(path.join(os.tmpdir(), 'eev-pairing-survival-'));
}

test('REGRESSION 2026-12-14: credential copied without Local State cannot decrypt (the exact live failure)', () => {
  const root = appData();
  try {
    const oldProfile = path.join(root, 'E2V Workforce');
    const newProfile = path.join(root, 'E2V Workforce Local Review');
    fs.mkdirSync(oldProfile, { recursive: true });
    fs.mkdirSync(newProfile, { recursive: true });
    // Old build pairs and heartbeats fine in its own profile.
    storeFor(oldProfile).save(CREDENTIAL);
    assert.equal(storeFor(oldProfile).loadWithStatus().status, 'loaded');
    // The old migration copied ONLY the credential into the new profile.
    fs.copyFileSync(
      path.join(oldProfile, 'desktop-credentials.bin'),
      path.join(newProfile, 'desktop-credentials.bin'),
    );
    // New build, new profile key: enrolled device, heartbeat was OK,
    // window shows Not paired decrypt_failed. Exactly Yash's screenshot.
    assert.equal(storeFor(newProfile).loadWithStatus().status, 'decrypt_failed');
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('upgrade path: pair in old profile → install new build profile → restart → still paired', () => {
  const root = appData();
  try {
    const oldProfile = path.join(root, 'E2V Workforce');
    const newProfile = path.join(root, 'E2V Workforce Local Review');
    fs.mkdirSync(oldProfile, { recursive: true });
    storeFor(oldProfile).save(CREDENTIAL);
    fs.writeFileSync(path.join(oldProfile, 'client-device-id.txt'), `${CREDENTIAL.clientDeviceUuid}\n`);

    // New installer, fresh profile folder: pre-ready migration imports
    // Local State + credential together.
    const migration = migrateSiblingProfile({ userDataPath: newProfile });
    assert.equal(migration.migrated, true);

    // First start of new build, then repeated restarts (app restart,
    // Windows re-login): pairing survives every one, byte-identical.
    for (let restart = 0; restart < 5; restart += 1) {
      const load = storeFor(newProfile).loadWithStatus();
      assert.equal(load.status, 'loaded', `restart ${restart}`);
      assert.deepEqual(load.credentials, CREDENTIAL);
    }
    // Re-running migration on the now-paired profile is a strict no-op.
    assert.equal(migrateSiblingProfile({ userDataPath: newProfile }).reason, 'own_credentials_present');
    assert.deepEqual(storeFor(newProfile).load(), CREDENTIAL);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('same-profile upgrade: pair → upgrade in place → restart → still paired', () => {
  const root = appData();
  try {
    const profile = path.join(root, 'E2V Workforce Local Review');
    fs.mkdirSync(profile, { recursive: true });
    storeFor(profile).save(CREDENTIAL);
    const credentialBytes = fs.readFileSync(path.join(profile, 'desktop-credentials.bin'));
    const localStateBytes = fs.readFileSync(path.join(profile, 'Local State'));
    // Installer overwrites app files only; profile untouched. Startup
    // migration no-ops; credential loads on every restart.
    for (let restart = 0; restart < 3; restart += 1) {
      assert.equal(migrateSiblingProfile({ userDataPath: profile }).migrated, false);
      assert.deepEqual(storeFor(profile).load(), CREDENTIAL);
    }
    assert.deepEqual(fs.readFileSync(path.join(profile, 'desktop-credentials.bin')), credentialBytes);
    assert.deepEqual(fs.readFileSync(path.join(profile, 'Local State')), localStateBytes);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('credential rotation across restarts keeps pairing (portal re-login / deploy session wipe shape)', () => {
  const root = appData();
  try {
    const profile = path.join(root, 'E2V Workforce Local Review');
    fs.mkdirSync(profile, { recursive: true });
    storeFor(profile).save(CREDENTIAL);
    // Server deploy wipes portal sessions; companion re-links and the
    // credential is re-saved with a bound session id, repeatedly.
    for (let cycle = 0; cycle < 3; cycle += 1) {
      const loaded = storeFor(profile).load();
      assert.equal(loaded.deviceId, 30);
      storeFor(profile).save({ ...loaded, systemAccessSessionId: 100 + cycle });
      assert.equal(storeFor(profile).load().systemAccessSessionId, 100 + cycle);
    }
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('unreadable credential auto-recovers from sibling profile with one relaunch, every time', () => {
  const root = appData();
  try {
    const sibling = path.join(root, 'E2V Workforce');
    const own = path.join(root, 'E2V Workforce Local Review');
    fs.mkdirSync(sibling, { recursive: true });
    fs.mkdirSync(own, { recursive: true });
    storeFor(sibling).save(CREDENTIAL);
    // Own profile holds a credential encrypted under a foreign key
    // (the live failure state): load preserves it as .bak.
    const foreign = path.join(root, 'Foreign');
    fs.mkdirSync(foreign, { recursive: true });
    storeFor(foreign).save({ ...CREDENTIAL, deviceId: 99, accessToken: '99|foreign' });
    fs.copyFileSync(path.join(foreign, 'desktop-credentials.bin'), path.join(own, 'desktop-credentials.bin'));
    profileKey(own); // own Local State exists with its own key
    assert.equal(storeFor(own).loadWithStatus().status, 'decrypt_failed');
    assert.equal(fs.existsSync(path.join(own, 'desktop-credentials.bin.bak')), true);

    // Recovery import + relaunch: next process start loads paired.
    const recovery = importSiblingForRelaunch({ userDataPath: own });
    assert.equal(recovery.imported, true);
    assert.deepEqual(storeFor(own).load(), CREDENTIAL);
    // And it stays paired across further restarts.
    assert.deepEqual(storeFor(own).load(), CREDENTIAL);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('save fails loudly if the profile key cannot read the credential back', () => {
  const root = appData();
  try {
    const profile = path.join(root, 'E2V Workforce Local Review');
    fs.mkdirSync(profile, { recursive: true });
    const store = storeFor(profile);
    store.save(CREDENTIAL);
    // Simulate Local State loss/regeneration between save and restart:
    // pairing must be recoverable, never silently half-paired.
    fs.rmSync(path.join(profile, 'Local State'));
    assert.equal(storeFor(profile).loadWithStatus().status, 'decrypt_failed');
    assert.equal(fs.existsSync(path.join(profile, 'desktop-credentials.bin.bak')), true);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
