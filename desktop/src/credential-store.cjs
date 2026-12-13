const fs = require('node:fs');
const path = require('node:path');

class CredentialStore {
  constructor({ safeStorage, filePath, fsImpl = fs }) {
    this.safeStorage = safeStorage;
    this.filePath = filePath;
    this.fs = fsImpl;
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

  load() {
    if (!this.available() || !this.fs.existsSync(this.filePath)) return null;
    try {
      const encrypted = this.fs.readFileSync(this.filePath);
      const value = JSON.parse(this.safeStorage.decryptString(encrypted));
      if (value?.version !== 1 || typeof value.accessToken !== 'string' || typeof value.deviceId !== 'number') return null;
      return value;
    } catch {
      return null;
    }
  }

  clear() {
    try { this.fs.rmSync(this.filePath, { force: true }); } catch {}
  }
}

module.exports = { CredentialStore };
