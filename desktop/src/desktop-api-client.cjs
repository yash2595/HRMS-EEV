const LOOPBACK_HOSTS = new Set(['127.0.0.1', 'localhost', '[::1]']);

class DesktopApiClient {
  constructor(baseUrl, { fetchImpl = globalThis.fetch, allowLoopbackHttp = false } = {}) {
    let parsed;
    try { parsed = new URL(baseUrl); } catch { throw new Error('Configure a valid HTTPS HRMS API origin.'); }
    const loopback = parsed.hostname === 'localhost' || parsed.hostname === '127.0.0.1' || parsed.hostname === '[::1]';
    const trustedProtocol = parsed.protocol === 'https:'
      || (parsed.protocol === 'http:' && loopback && (allowLoopbackHttp === true || process.env.EEV_ALLOW_LOOPBACK_HTTP === '1'));
    if (!trustedProtocol || !parsed.hostname || parsed.username || parsed.password
      || parsed.search || parsed.hash || !['', '/'].includes(parsed.pathname)) {
      throw new Error('The HRMS API must use a trusted HTTPS origin; HTTP is allowed only for an explicitly enabled loopback review build.');
    }
    if (typeof fetchImpl !== 'function') throw new Error('A secure HTTP client is unavailable.');
    this.origin = parsed.origin;
    this.fetch = fetchImpl;
  }

  me(accessToken) {
    return this.request('/api/v1/desktop/me', { method: 'GET', accessToken, timeoutMs: 75000 });
  }

  consumeEnrollment(pairingCode, clientDeviceUuid) {
    return this.request('/api/v1/desktop/enrollments/consume', {
      method: 'POST',
      body: { pairing_code: pairingCode, client_device_uuid: clientDeviceUuid },
      timeoutMs: 75000,
    });
  }

  consumeSessionHandoff(accessToken, handoffCode) {
    return this.request('/api/v1/desktop/session-handoffs/consume', {
      method: 'POST', accessToken, body: { handoff_code: handoffCode }, timeoutMs: 75000,
    });
  }

  heartbeat(accessToken, activityState, clientTimeUtc, systemAccessSessionId, { locationSharingEnabled = false, locationSample = null, appVersion = null } = {}) {
    return this.request('/api/v1/desktop/heartbeat', {
      // 30s: generous for a cold/slow free-tier server, short enough
      // that retries (15s jittered backoff) recover quickly and the
      // sustained-failure alarm is truthful. The old 75s timeout held
      // one heartbeat hostage past the 180s freshness window's edge.
      method: 'POST', accessToken, timeoutMs: 30000, body: {
        activity_state: activityState,
        client_time_utc: clientTimeUtc,
        system_access_session_id: systemAccessSessionId,
        ...(typeof appVersion === 'string' && appVersion ? { app_version: appVersion } : {}),
        ...(locationSharingEnabled === true ? { location_sharing_enabled: true } : {}),
        ...(locationSharingEnabled === true && locationSample ? { location_sample: locationSample } : {}),
      },
    });
  }

  // Dashboard-identical Activity Breakdown totals for today. The server
  // is the single source of truth for companion KPI cards; local totals
  // are only a labeled fallback until the first successful fetch.
  todaySummary(accessToken) {
    return this.request('/api/v1/desktop/today-summary', { method: 'GET', accessToken, timeoutMs: 30000 });
  }

  syncBatch(accessToken, batch, timeoutMs = 75000) {
    return this.request('/api/v1/desktop/activity-batches', { method: 'POST', accessToken, body: batch, timeoutMs });
  }

  rotate(accessToken) {
    return this.request('/api/v1/desktop/device/credentials/rotate', { method: 'POST', accessToken, timeoutMs: 75000 });
  }

  revoke(accessToken) {
    return this.request('/api/v1/desktop/device/revoke', { method: 'POST', accessToken });
  }

  async request(path, { method, accessToken, body, timeoutMs = 15000 } = {}) {
    const response = await this.fetch(`${this.origin}${path}`, {
      method,
      redirect: 'error',
      credentials: 'omit',
      signal: AbortSignal.timeout(Math.max(1000, Math.min(75000, Number(timeoutMs) || 15000))),
      headers: {
        Accept: 'application/json',
        'Cache-Control': 'no-store',
        Pragma: 'no-cache',
        ...(body ? { 'Content-Type': 'application/json' } : {}),
        ...(accessToken ? { Authorization: `Bearer ${accessToken}` } : {}),
      },
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
    let payload = null;
    try { payload = await response.json(); } catch {}
    if (!response.ok) {
      const error = new Error(typeof payload?.message === 'string' ? payload.message : 'The HRMS request was rejected.');
      error.status = response.status;
      if (typeof payload?.error_code === 'string') error.code = payload.error_code;
      const retryAfterSeconds = Number(response.headers?.get?.('Retry-After'));
      if (Number.isFinite(retryAfterSeconds) && retryAfterSeconds > 0) {
        error.retryAfterSeconds = Math.min(3600, Math.ceil(retryAfterSeconds));
      }
      throw error;
    }
    return payload?.data ?? null;
  }
}

module.exports = { DesktopApiClient };
