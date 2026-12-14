const { DEVICE_UUID } = require('./deep-link.cjs');

function classifyPairingFailure(error, phase) {
  const status = Number(error?.status);
  if (status === 400 || status === 422) return 'link_expired_or_used';
  if (status === 401 || status === 403) return 'enrollment_rejected';
  if (status === 404) return 'api_endpoint_missing';
  if (status === 409) return 'pairing_conflict';
  if (status === 426) return 'https_required';
  if (status === 429) return 'rate_limited';
  if (status >= 500) return 'server_error';
  if (phase === 'response') return 'invalid_server_response';
  if (phase === 'storage') return 'credential_storage_failed';
  if (error?.name === 'TimeoutError' || error?.name === 'AbortError') return 'network_timeout';
  return 'network_error';
}

class DesktopPairingLifecycle {
  constructor({ api, getCredentials, setCredentials, clearCredentials, credentialStore, saveCredentials, persistDeviceUuid, now = Date.now }) {
    this.api = api;
    this.getCredentials = getCredentials;
    this.setCredentials = setCredentials;
    this.clearCredentials = clearCredentials ?? (() => {
      this.setCredentials(null);
      this.credentialStore?.clear?.();
    });
    this.credentialStore = credentialStore;
    this.saveCredentials = saveCredentials;
    this.persistDeviceUuid = persistDeviceUuid;
    this.now = now;
    this.inFlight = false;
  }

  async pair(pairingCode, clientDeviceUuid) {
    if (this.inFlight) return { status: 'already_pairing' };
    this.inFlight = true;
    try {
      const existing = this.getCredentials();
      const existingExpiry = Date.parse(existing?.credentialExpiresAtUtc ?? '');
      if (existing?.accessToken) {
        if (existing.credentialExpiresAtUtc && Number.isFinite(existingExpiry) && existingExpiry <= this.now()) {
          this.clearCredentials();
        } else {
          // A locally stored token can outlive a server-side device revocation.
          // Verify it before deciding this app is still paired, otherwise a revoked
          // install can never consume the employee's newly issued pairing link.
          try {
            const active = await this.api.me(existing.accessToken);
            const serverExpiry = Date.parse(active?.credential_expires_at_utc ?? '');
            if (active?.status === 'active'
              && Number(active.device_id) === Number(existing.deviceId)
              && Number.isFinite(serverExpiry)
              && serverExpiry > this.now()) {
              return { status: 'already_paired' };
            }
            return { status: 'verification_unavailable' };
          } catch (error) {
            if (error?.status === 401) {
              this.clearCredentials();
            } else {
              return { status: 'verification_unavailable' };
            }
          }
        }
      }
      if (typeof pairingCode !== 'string' || !/^[a-f0-9]{64}$/i.test(pairingCode)
        || typeof clientDeviceUuid !== 'string' || !DEVICE_UUID.test(clientDeviceUuid)) return { status: 'invalid_link' };
      if (!this.credentialStore?.available()) return { status: 'encryption_unavailable' };

      let issuedToken;
      let phase = 'request';
      // In-memory credentials as they were before this attempt replaced
      // them; a failed pairing restores them instead of leaving the app
      // silently unpaired in memory while storage still holds them.
      let previousCredentials = this.getCredentials();
      let credentialsReplaced = false;
      try {
        const clientUuid = clientDeviceUuid.toLowerCase();
        const result = await this.api.consumeEnrollment(pairingCode.toLowerCase(), clientUuid);
        if (typeof result?.access_token === 'string') issuedToken = result.access_token;
        phase = 'response';
        const expiresAt = Date.parse(result?.expires_at_utc ?? '');
        if (typeof result?.access_token !== 'string' || !/^\d+\|[\x21-\x7E]{32,512}$/.test(result.access_token)
          || !Number.isInteger(Number(result?.device_id)) || Number(result.device_id) < 1
          || !Number.isFinite(expiresAt) || expiresAt <= this.now()) throw new Error('Invalid enrollment response.');

        phase = 'storage';
        previousCredentials = this.getCredentials();
        this.setCredentials({
          version: 1,
          deviceId: Number(result.device_id),
          accessToken: result.access_token,
          credentialExpiresAtUtc: result.expires_at_utc,
          clientDeviceUuid: clientUuid,
          offlineAuthorization: null,
        });
        credentialsReplaced = true;
        this.saveCredentials();
        // Persist the device UUID only AFTER the credential save has
        // succeeded: writing the UUID first left a fresh identity on disk
        // with no pairing behind it when credential storage failed.
        const persistedUuid = this.persistDeviceUuid(clientUuid);
        if (persistedUuid !== clientUuid) throw new Error('Device identity persistence failed.');
        return { status: 'paired', deviceId: Number(result.device_id) };
      } catch (error) {
        this.setCredentials(previousCredentials ?? null);
        if (credentialsReplaced) {
          // Storage may already hold the new (about to be revoked)
          // credential; restore the previous one, or clear the slot.
          try {
            if (previousCredentials) this.saveCredentials();
            else this.credentialStore?.clear?.();
          } catch {}
        }
        if (issuedToken) {
          try { await this.api.revoke(issuedToken); } catch {}
        }
        return {
          status: 'failed',
          reason: classifyPairingFailure(error, phase),
          ...(Number.isInteger(error?.retryAfterSeconds) && error.retryAfterSeconds > 0
            ? { retryAfterSeconds: error.retryAfterSeconds } : {}),
        };
      }
    } finally {
      this.inFlight = false;
    }
  }
}

module.exports = { DesktopPairingLifecycle, classifyPairingFailure };
