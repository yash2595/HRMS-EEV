const fs = require('node:fs');
const path = require('node:path');

class CredentialStore {
  constructor({ safeStorage, filePath, fsImpl = fs }) {
    this.safeStorage = safeStorage;
    this.filePath = filePath;
    this.fs = fsImpl;
    // Outcome of the most recent loadWithStatus()/load() call, surfaced in
    // the companion snapshot so "Not paired" always carries an exact reason.
    this.lastLoadStatus = null;
    this.lastLoadBackupPath = null;
  }

  available() {
    return this.safeStorage?.isEncryptionAvailable?.() === true;
  }

  save(value) {
    if (!this.available()) throw new Error('Operating-system credential encryption is unavailable.');
    const plaintext = Buffer.from(JSON.stringify(value), 'utf8');
    const encrypted = this.safeStorage.encryptString(plaintext.toString('utf8'));
    const directory = path.dirname(this.filePath);
    this.fs.mkdirSync(directory, { recursive: true });
    const temporaryPath = `${this.filePath}.${process.pid}.${Date.now()}.tmp`;
    try {
      this.fs.writeFileSync(temporaryPath, encrypted, { mode: 0o600, flag: 'wx' });
      this.fs.renameSync(temporaryPath, this.filePath);
    } catch (error) {
      try { this.fs.rmSync(temporaryPath, { force: true }); } catch {}
      throw new Error('Unable to securely save desktop credentials.', { cause: error });
    } finally {
      plaintext.fill(0);
    }
  }

  // Distinguish WHY no credential loaded instead of collapsing everything
  // to null: missing vs corrupt vs decrypt-failed vs version mismatch vs
  // encryption unavailable. An unreadable credential file is renamed to
  // "<file>.bak" (never silently overwritten or deleted) so it stays
  // available for support and a later pairing writes a fresh file.
  loadWithStatus() {
    const finish = (status, credentials = null, backupPath = null) => {
      this.lastLoadStatus = status;
      this.lastLoadBackupPath = backupPath;
      return { status, credentials, backupPath };
    };
    let encrypted;
    try {
      encrypted = this.fs.readFileSync(this.filePath);
    } catch (error) {
      if (error?.code === 'ENOENT') return finish('missing');
      return finish('corrupt', null, this.preserveUnreadableFile());
    }
    if (!encrypted || encrypted.length === 0) {
      return finish('corrupt', null, this.preserveUnreadableFile());
    }
    if (!this.available()) return finish('encryption_unavailable');
    let plaintext;
    try {
      plaintext = this.safeStorage.decryptString(encrypted);
    } catch {
      // DPAPI decrypt failure: typically a different Windows user or a
      // damaged protected blob. Preserve the file; do not overwrite it.
      return finish('decrypt_failed', null, this.preserveUnreadableFile());
    }
    let value;
    try {
      value = JSON.parse(plaintext);
    } catch {
      return finish('corrupt', null, this.preserveUnreadableFile());
    }
    if (!value || typeof value !== 'object') {
      return finish('corrupt', null, this.preserveUnreadableFile());
    }
    if (value.version !== 1) {
      return finish('version_mismatch', null, this.preserveUnreadableFile());
    }
    if (typeof value.accessToken !== 'string' || !value.accessToken
      || typeof value.deviceId !== 'number') {
      return finish('corrupt', null, this.preserveUnreadableFile());
    }
    return finish('loaded', value);
  }

  preserveUnreadableFile() {
    try {
      let backupPath = `${this.filePath}.bak`;
      if (this.fs.existsSync(backupPath)) backupPath = `${this.filePath}.${Date.now()}.bak`;
      this.fs.renameSync(this.filePath, backupPath);
      return backupPath;
    } catch {
      return null;
    }
  }

  load() {
    return this.loadWithStatus().credentials;
  }

  clear() {
    try { this.fs.rmSync(this.filePath, { force: true }); } catch {}
  }
}

module.exports = { CredentialStore };
