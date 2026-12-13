const crypto = require('node:crypto');
const { parseDeepLink } = require('./deep-link.cjs');
const { isRetryableRequestFailure } = require('./request-failure.cjs');

function startupAuthorizationIntent(links) {
  if (!Array.isArray(links)) return 'awaiting_start';
  if (links.length === 0) return 'resume_if_authorized';
  for (const link of links) {
    const intent = parseDeepLink(link);
    if (intent?.type === 'start') return 'explicit_start';
    if (intent?.type === 'end') return 'explicit_end';
  }

  return 'awaiting_start';
}

class DesktopSessionLifecycle {
  constructor({ api, getCredentials, setCredentials, saveCredentials, engine, onSessionStarted, onSessionEnded }) {
    this.api = api;
    this.getCredentials = getCredentials;
    this.setCredentials = setCredentials;
    this.saveCredentials = saveCredentials;
    this.engine = engine;
    this.onSessionStarted = onSessionStarted;
    this.onSessionEnded = onSessionEnded;
    this.inFlightHandoffs = new Set();
    this.consumedHandoffs = new Set();
    this.pendingHandoffs = new Map();
  }

  async handle(url) {
    const intent = parseDeepLink(url);
    if (!intent) return { status: 'ignored' };
    return intent.type === 'start'
      ? this.startSession(intent.handoffCode)
      : this.endSession(intent.sessionRef);
  }

  async startSession(handoffCode) {
    const credentials = this.getCredentials();
    if (!credentials?.accessToken || !Number.isInteger(credentials.deviceId)) return { status: 'not_paired' };

    const codeHash = crypto.createHash('sha256').update(handoffCode).digest('hex');
    if (this.consumedHandoffs.has(codeHash) || this.inFlightHandoffs.has(codeHash)) return { status: 'duplicate' };
    for (const pendingHash of this.pendingHandoffs.keys()) {
      if (pendingHash !== codeHash) this.pendingHandoffs.delete(pendingHash);
    }
    this.inFlightHandoffs.add(codeHash);
    try {
      let result;
      try {
        result = await this.api.consumeSessionHandoff(credentials.accessToken, handoffCode);
      } catch (error) {
        if (isRetryableRequestFailure(error)) {
          if (!this.pendingHandoffs.has(codeHash)) {
            this.pendingHandoffs.set(codeHash, { code: handoffCode, expiresAt: Date.now() + 10 * 60_000 });
          }
          return { status: 'retrying' };
        }
        this.pendingHandoffs.delete(codeHash);
        throw error;
      }
      if (!Number.isInteger(Number(result?.device_id)) || Number(result.device_id) !== credentials.deviceId
        || !Number.isInteger(Number(result?.employee_id)) || Number(result.employee_id) < 1
        || !Number.isInteger(Number(result?.system_access_session_id)) || Number(result.system_access_session_id) < 1
        || !/^[a-f0-9]{64}$/.test(String(result?.session_ref ?? ''))
        || typeof result?.server_now_utc !== 'string' || !Number.isFinite(Date.parse(result.server_now_utc))) {
        this.pendingHandoffs.delete(codeHash);
        return { status: 'invalid_response' };
      }

      this.engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
      this.engine?.checkpoint('browser_session_replaced');
      this.setCredentials({
        ...credentials,
        employeeId: Number(result.employee_id),
        systemAccessSessionId: Number(result.system_access_session_id),
        sessionRef: result.session_ref,
        offlineAuthorization: null,
      });
      try {
        this.saveCredentials();
      } catch (error) {
        this.setCredentials(credentials);
        throw error;
      }
      this.onSessionStarted?.();
      this.consumedHandoffs.add(codeHash);
      this.pendingHandoffs.delete(codeHash);
      return { status: 'started', deviceId: Number(result.device_id) };
    } finally {
      this.inFlightHandoffs.delete(codeHash);
    }
  }

  async retryPendingHandoff() {
    for (const [codeHash, pending] of this.pendingHandoffs) {
      if (pending.expiresAt <= Date.now()) {
        this.pendingHandoffs.delete(codeHash);
        continue;
      }
      return this.startSession(pending.code);
    }
    return { status: 'none' };
  }

  async endSession(sessionRef) {
    const credentials = this.getCredentials();
    if (!/^[a-f0-9]{64}$/.test(String(credentials?.sessionRef ?? ''))
      || !/^[a-f0-9]{64}$/.test(String(sessionRef ?? ''))
      || !crypto.timingSafeEqual(
      Buffer.from(String(credentials.sessionRef)),
      Buffer.from(String(sessionRef)),
      )) return { status: 'session_mismatch' };

    this.engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
    this.engine?.checkpoint('browser_logout');
    this.setCredentials({
      ...credentials,
      employeeId: null,
      systemAccessSessionId: null,
      sessionRef: null,
      offlineAuthorization: null,
    });
    this.pendingHandoffs.clear();
    this.saveCredentials();
    await this.onSessionEnded?.('browser_logout');
    return { status: 'ended' };
  }
}

module.exports = { DesktopSessionLifecycle, startupAuthorizationIntent };
