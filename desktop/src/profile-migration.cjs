const fs = require('node:fs');
const path = require('node:path');

// Profile migration (2026-12-14): production / local-review / cloud-review
// builds each use their own userData folder ("EEV Workforce",
// "EEV Workforce Local Review", "EEV Workforce Cloud Review"). Installing a
// different build mode therefore looked like a brand-new, unpaired device
// with a fresh UUID and zero telemetry, while the old paired profile kept
// heartbeating. On startup, a profile with NO saved credentials imports the
// most recently used sibling EEV profile: files are COPIED (the source
// profile is never moved or deleted) and only into slots that are missing
// or empty in this profile, so existing local data is never overwritten.
// The encrypted credential is DPAPI-protected for the same Windows user,
// so the copy decrypts in the new profile on the same account.
// Copy order matters: the credential lands last, as the commit marker, so
// an interrupted migration never leaves a pairing pointing at a
// half-copied activity database.
const MIGRATED_FILES = Object.freeze([
  'work-mode-activity.sqlite',
  'work-mode-activity.sqlite-wal',
  'work-mode-activity.sqlite-shm',
  'client-device-id.txt',
  'desktop-settings.json',
  'desktop-credentials.bin',
]);

function nonEmptyFile(fsImpl, filePath) {
  try {
    const stat = fsImpl.statSync(filePath);
    return stat.isFile() && stat.size > 0 ? stat : null;
  } catch {
    return null;
  }
}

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
  const parentDirectory = path.dirname(userDataPath);
  const ownProfile = path.basename(userDataPath);
  let entries;
  try {
    entries = fsImpl.readdirSync(parentDirectory, { withFileTypes: true });
  } catch {
    result.reason = 'profile_parent_unreadable';
    return result;
  }
  const candidates = [];
  for (const entry of entries) {
    if (!entry.isDirectory() || entry.name === ownProfile) continue;
    if (!entry.name.startsWith('EEV Workforce')) continue;
    const credentialStat = nonEmptyFile(
      fsImpl,
      path.join(parentDirectory, entry.name, 'desktop-credentials.bin'),
    );
    if (credentialStat) candidates.push({ name: entry.name, modifiedMs: credentialStat.mtimeMs });
  }
  if (candidates.length === 0) {
    result.reason = 'no_sibling_profile_with_credentials';
    return result;
  }
  candidates.sort((a, b) => b.modifiedMs - a.modifiedMs);
  const source = candidates[0];
  const sourceDirectory = path.join(parentDirectory, source.name);
  try {
    fsImpl.mkdirSync(userDataPath, { recursive: true });
  } catch {
    result.reason = 'profile_directory_unwritable';
    return result;
  }
  for (const fileName of MIGRATED_FILES) {
    const sourcePath = path.join(sourceDirectory, fileName);
    const targetPath = path.join(userDataPath, fileName);
    if (!nonEmptyFile(fsImpl, sourcePath)) continue;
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
  result.migrated = result.copiedFiles.includes('desktop-credentials.bin');
  result.sourceProfile = result.migrated ? source.name : null;
  result.reason = result.migrated ? 'imported_sibling_profile' : 'sibling_copy_failed';
  return result;
}

module.exports = { MIGRATED_FILES, migrateSiblingProfile };
