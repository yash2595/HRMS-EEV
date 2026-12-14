const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { migrateSiblingProfile } = require('../src/profile-migration.cjs');

function appData() {
  return fs.mkdtempSync(path.join(os.tmpdir(), 'eev-profile-migration-'));
}

function writeProfile(root, name, files) {
  const directory = path.join(root, name);
  fs.mkdirSync(directory, { recursive: true });
  for (const [fileName, contents] of Object.entries(files)) {
    fs.writeFileSync(path.join(directory, fileName), contents);
  }
  return directory;
}

test('fresh profile imports the most recent sibling pairing by copy, never move', () => {
  const root = appData();
  try {
    const older = writeProfile(root, 'EEV Workforce Local Review', {
      'desktop-credentials.bin': 'old-credential',
      'client-device-id.txt': 'old-uuid\n',
    });
    const newer = writeProfile(root, 'EEV Workforce Cloud Review', {
      'desktop-credentials.bin': 'new-credential',
      'client-device-id.txt': 'new-uuid\n',
      'work-mode-activity.sqlite': 'sqlite-bytes',
      'desktop-settings.json': '{"sampleIntervalSeconds":3}',
    });
    const past = new Date(Date.now() - 60_000);
    fs.utimesSync(path.join(older, 'desktop-credentials.bin'), past, past);
    const own = writeProfile(root, 'EEV Workforce', {});

    const result = migrateSiblingProfile({ userDataPath: own });

    assert.equal(result.migrated, true);
    assert.equal(result.sourceProfile, 'EEV Workforce Cloud Review');
    assert.deepEqual(result.copiedFiles.sort(), [
      'client-device-id.txt',
      'desktop-credentials.bin',
      'desktop-settings.json',
      'work-mode-activity.sqlite',
    ]);
    assert.equal(fs.readFileSync(path.join(own, 'desktop-credentials.bin'), 'utf8'), 'new-credential');
    assert.equal(fs.readFileSync(path.join(own, 'client-device-id.txt'), 'utf8'), 'new-uuid\n');
    assert.equal(fs.readFileSync(path.join(own, 'work-mode-activity.sqlite'), 'utf8'), 'sqlite-bytes');
    // Source profile is left completely untouched.
    assert.equal(fs.readFileSync(path.join(newer, 'desktop-credentials.bin'), 'utf8'), 'new-credential');
    assert.equal(fs.readFileSync(path.join(newer, 'client-device-id.txt'), 'utf8'), 'new-uuid\n');
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('migration fills only missing or empty slots and never overwrites local data', () => {
  const root = appData();
  try {
    writeProfile(root, 'EEV Workforce', {
      'desktop-credentials.bin': 'sibling-credential',
      'client-device-id.txt': 'sibling-uuid\n',
      'work-mode-activity.sqlite': 'sibling-sqlite',
      'desktop-settings.json': '{"from":"sibling"}',
    });
    const own = writeProfile(root, 'EEV Workforce Cloud Review', {
      'client-device-id.txt': 'own-uuid\n',
      'work-mode-activity.sqlite': '',
    });

    const result = migrateSiblingProfile({ userDataPath: own });

    assert.equal(result.migrated, true);
    assert.equal(fs.readFileSync(path.join(own, 'client-device-id.txt'), 'utf8'), 'own-uuid\n');
    assert.equal(fs.readFileSync(path.join(own, 'work-mode-activity.sqlite'), 'utf8'), 'sibling-sqlite');
    assert.equal(fs.readFileSync(path.join(own, 'desktop-settings.json'), 'utf8'), '{"from":"sibling"}');
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('a profile with its own credentials is never migrated over', () => {
  const root = appData();
  try {
    writeProfile(root, 'EEV Workforce Local Review', { 'desktop-credentials.bin': 'sibling' });
    const own = writeProfile(root, 'EEV Workforce', { 'desktop-credentials.bin': 'own' });
    const result = migrateSiblingProfile({ userDataPath: own });
    assert.equal(result.migrated, false);
    assert.equal(result.reason, 'own_credentials_present');
    assert.equal(fs.readFileSync(path.join(own, 'desktop-credentials.bin'), 'utf8'), 'own');
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('no sibling pairing means no migration and no invented identity', () => {
  const root = appData();
  try {
    writeProfile(root, 'Some Other App', { 'desktop-credentials.bin': 'not-eev' });
    writeProfile(root, 'EEV Workforce Local Review', { 'client-device-id.txt': 'uuid-only\n' });
    const own = writeProfile(root, 'EEV Workforce', {});
    const result = migrateSiblingProfile({ userDataPath: own });
    assert.equal(result.migrated, false);
    assert.equal(result.reason, 'no_sibling_profile_with_credentials');
    assert.equal(fs.existsSync(path.join(own, 'desktop-credentials.bin')), false);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('same-profile upgrade leaves pairing and buffered activity byte-identical', () => {
  // Installer upgrade path: NSIS overwrites the app in place and never
  // touches %APPDATA% (deleteAppDataOnUninstall: false), so the upgraded
  // build starts on the SAME profile folder. Startup migration must be a
  // strict no-op there — pairing credential, device identity and the
  // activity database including unsynced WAL/SHM data stay untouched,
  // even if a sibling profile also exists.
  const root = appData();
  try {
    writeProfile(root, 'EEV Workforce Cloud Review', {
      'desktop-credentials.bin': 'sibling-credential',
      'work-mode-activity.sqlite': 'sibling-sqlite',
    });
    const files = {
      'desktop-credentials.bin': 'own-credential',
      'client-device-id.txt': 'own-uuid\n',
      'work-mode-activity.sqlite': 'own-sqlite',
      'work-mode-activity.sqlite-wal': 'unsynced-buffered-intervals',
      'work-mode-activity.sqlite-shm': 'own-shm',
      'desktop-settings.json': '{"from":"own"}',
    };
    const own = writeProfile(root, 'EEV Workforce', files);

    const result = migrateSiblingProfile({ userDataPath: own });

    assert.equal(result.migrated, false);
    assert.equal(result.reason, 'own_credentials_present');
    assert.deepEqual(result.copiedFiles, []);
    for (const [fileName, contents] of Object.entries(files)) {
      assert.equal(fs.readFileSync(path.join(own, fileName), 'utf8'), contents, fileName);
    }
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('sibling import also carries unsynced WAL/SHM buffered activity', () => {
  // Buffered-but-unsynced intervals live in the SQLite WAL until
  // checkpoint; importing only the .sqlite file would silently drop them.
  const root = appData();
  try {
    writeProfile(root, 'EEV Workforce', {
      'desktop-credentials.bin': 'paired-credential',
      'client-device-id.txt': 'paired-uuid\n',
      'work-mode-activity.sqlite': 'sqlite-bytes',
      'work-mode-activity.sqlite-wal': 'unsynced-buffered-intervals',
      'work-mode-activity.sqlite-shm': 'shm-bytes',
    });
    const own = writeProfile(root, 'EEV Workforce Cloud Review', {});

    const result = migrateSiblingProfile({ userDataPath: own });

    assert.equal(result.migrated, true);
    assert.equal(fs.readFileSync(path.join(own, 'work-mode-activity.sqlite-wal'), 'utf8'), 'unsynced-buffered-intervals');
    assert.equal(fs.readFileSync(path.join(own, 'work-mode-activity.sqlite-shm'), 'utf8'), 'shm-bytes');
    assert.equal(fs.readFileSync(path.join(own, 'desktop-credentials.bin'), 'utf8'), 'paired-credential');
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
