const fs = require('node:fs');
const path = require('node:path');

// Profile migration (2026-12-14, pairing-decrypt fix): production /
// local-review / cloud-review builds each use their own userData folder
// ("E2V Workforce", "E2V Workforce Local Review", "E2V Workforce Cloud
// Review"). Installing a different build mode therefore looked like a
// brand-new, unpaired device while the old paired profile kept
// heartbeating. On startup, a profile with NO saved credentials imports
// the most recently used sibling E2V profile: files are COPIED (the
// source profile is never moved or deleted).
//
// CRITICAL: Electron safeStorage on Windows is Chromium OSCrypt, not raw
// DPAPI. The AES key lives in the profile's "Local State" file
// (os_crypt.encrypted_key, itself DPAPI-wrapped for the Windows user).
// Copying desktop-credentials.bin WITHOUT the sibling "Local State"
// therefore produces a credential that can never decrypt in the new
// profile ("Not paired — could not be decrypted", seen live 2026-12-14
// on companion v0.1.22). The import below always carries Local State
// together with the credential, and main.cjs runs it BEFORE app-ready
// so Chromium OSCrypt initialises from the imported Local State. If the
// sibling has no Local State, its credential is unusable anywhere else
// and is deliberately NOT copied — the companion falls through to
// automatic portal re-pairing instead of a decrypt-failed loop.
//
// Copy order matters: Local State first, the credential last as the
// commit marker, so an interrupted migration never leaves a pairing
// pointing at a half-copied activity database or a mismatched key.
const MIGRATED_FILES = Object.freeze([
  'Local State',
  'work-mode-activity.sqlite',
  'work-mode-activity.sqlite-wal',
  'work-mode-activity.sqlite-shm',
  'client-device-id.txt',
  'desktop-settings.json',
  'desktop-credentials.bin',
]);

const RELAUNCH_MARKER_FILE = 'profile-migration-relaunch.json';

function nonEmptyFile(fsImpl, filePath) {
  try {
    const stat = fsImpl.statSync(filePath);
    return stat.isFile() && stat.size > 0 ? stat : null;
  } catch {
    return null;
  }
}

function siblingCandidates({ userDataPath, fsImpl }) {
  const parentDirectory = path.dirname(userDataPath);
  const ownProfile = path.basename(userDataPath);
  let entries;
  try {
    entries = fsImpl.readdirSync(parentDirectory, { withFileTypes: true });
  } catch {
    return null;
  }
  const candidates = [];
  for (const entry of entries) {
    if (!entry.isDirectory() || entry.name === ownProfile) continue;
    if (!entry.name.startsWith('EEV Workforce') && !entry.name.startsWith('E2V Workforce')) continue;
    const directory = path.join(parentDirectory, entry.name);
    const credentialStat = nonEmptyFile(fsImpl, path.join(directory, 'desktop-credentials.bin'));
    if (!credentialStat) continue;
    candidates.push({
      name: entry.name,
      directory,
      credentialModifiedMs: credentialStat.mtimeMs,
      hasLocalState: Boolean(nonEmptyFile(fsImpl, path.join(directory, 'Local State'))),
    });
  }
  candidates.sort((a, b) => b.credentialModifiedMs - a.credentialModifiedMs);
  return candidates;
}

// Import the newest sibling pairing (with its Local State key) into a
// profile that has no credential of its own. Safe to call pre-ready.
function migrateSiblingProfile({ userDataPath, fsImpl = fs } = {}) {
  const result = { migrated: false, sourceProfile: null, copiedFiles: [], reason: null };
  if (typeof userDataPath !== 'string' || !userDataPath) {
    result.reason = 'no_user_data_path';
    return result;
  }
  // Never touch a profile that already has its own pairing credential.
  if (nonEmptyFile(fsImpl, path.join(userDataPath, 'desktop-credentials.bin'))) {
    result.reason = 'own_credentials_present';
    return result;
  }
  const candidates = siblingCandidates({ userDataPath, fsImpl });
  if (candidates === null) {
    result.reason = 'profile_parent_unreadable';
    return result;
  }
  if (candidates.length === 0) {
    result.reason = 'no_sibling_profile_with_credentials';
    return result;
  }
  const source = candidates.find((candidate) => candidate.hasLocalState);
  if (!source) {
    // A credential without its Local State key can never decrypt here.
    // Do not copy it: that only manufactures a decrypt_failed startup.
    result.reason = 'sibling_credential_unusable_no_local_state';
    result.sourceProfile = candidates[0].name;
    return result;
  }
  try {
    fsImpl.mkdirSync(userDataPath, { recursive: true });
  } catch {
    result.reason = 'profile_directory_unwritable';
    return result;
  }
  for (const fileName of MIGRATED_FILES) {
    const sourcePath = path.join(source.directory, fileName);
    const targetPath = path.join(userDataPath, fileName);
    if (!nonEmptyFile(fsImpl, sourcePath)) continue;
    if (fileName === 'Local State') {
      // This profile has no pairing credential, so its Local State key
      // protects nothing the employee needs; the imported credential
      // only decrypts under the sibling key. Preserve the replaced
      // file as a backup, then install the sibling key. This must
      // happen before Chromium reads Local State (pre-ready) to take
      // effect in this process.
      try {
        if (nonEmptyFile(fsImpl, targetPath)) {
          const backupPath = `${targetPath}.pre-migration.bak`;
          if (!fsImpl.existsSync(backupPath)) fsImpl.copyFileSync(targetPath, backupPath);
        }
        fsImpl.copyFileSync(sourcePath, targetPath);
        result.copiedFiles.push(fileName);
      } catch {
        result.reason = 'local_state_copy_failed';
        return result;
      }
      continue;
    }
    // Only fill missing/empty slots; never overwrite this profile's data.
    if (nonEmptyFile(fsImpl, targetPath)) continue;
    try {
      fsImpl.copyFileSync(sourcePath, targetPath);
      result.copiedFiles.push(fileName);
    } catch {
      // A single unreadable file must not block importing the rest; the
      // credential copy is what restores pairing.
    }
  }
  result.migrated = result.copiedFiles.includes('desktop-credentials.bin')
    && result.copiedFiles.includes('Local State');
  result.sourceProfile = result.migrated ? source.name : null;
  result.reason = result.migrated ? 'imported_sibling_profile' : 'sibling_copy_failed';
  return result;
}

// After a decrypt_failed/corrupt load (unreadable file already preserved
// as .bak, credential slot free), a sibling pairing can still be
// imported — but Chromium already initialised OSCrypt from this
// profile's Local State, so the import only decrypts after a relaunch.
// Import once per sibling credential version, guarded by a marker file
// so a still-broken import can never relaunch-loop.
function importSiblingForRelaunch({ userDataPath, fsImpl = fs } = {}) {
  const result = { imported: false, sourceProfile: null, reason: null };
  if (typeof userDataPath !== 'string' || !userDataPath) {
    result.reason = 'no_user_data_path';
    return result;
  }
  if (nonEmptyFile(fsImpl, path.join(userDataPath, 'desktop-credentials.bin'))) {
    result.reason = 'own_credentials_present';
    return result;
  }
  const candidates = siblingCandidates({ userDataPath, fsImpl }) ?? [];
  const source = candidates.find((candidate) => candidate.hasLocalState);
  if (!source) {
    result.reason = 'no_importable_sibling_profile';
    return result;
  }
  const markerPath = path.join(userDataPath, RELAUNCH_MARKER_FILE);
  const markerValue = `${source.name}:${Math.round(source.credentialModifiedMs)}`;
  try {
    const existing = JSON.parse(fsImpl.readFileSync(markerPath, 'utf8'));
    if (existing?.imported === markerValue) {
      result.reason = 'relaunch_already_attempted';
      return result;
    }
  } catch {}
  const migration = migrateSiblingProfile({ userDataPath, fsImpl });
  if (!migration.migrated) {
    result.reason = migration.reason;
    return result;
  }
  try {
    fsImpl.writeFileSync(markerPath, JSON.stringify({ imported: markerValue }), { mode: 0o600 });
  } catch {}
  result.imported = true;
  result.sourceProfile = migration.sourceProfile;
  result.reason = 'imported_for_relaunch';
  return result;
}

module.exports = { MIGRATED_FILES, RELAUNCH_MARKER_FILE, migrateSiblingProfile, importSiblingForRelaunch };
