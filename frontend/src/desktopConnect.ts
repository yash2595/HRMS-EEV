// One-click E2V desktop connect (Dec 2026).
//
// Single shared flow for every place the portal connects the desktop:
// the dashboard handoff banner (App.tsx DesktopHandoffNotice), the
// first-login wizard (DesktopOnboardingWizard) and the automatic
// auto-pair on login. One action only:
//
//   1. POST /api/v1/desktop/enrollments/auto-pair
//   2. take the returned launch_url (eevworkforce://device/pair?...) and
//      open it via window.location so the companion auto-launches —
//      no copy-paste step
//   3. poll GET /api/v1/desktop/status until connected
//
// When a session handoff link already exists for a paired device,
// openLaunchUrl() opens that link instead and polls the same way — the
// auto-pair endpoint 409s while a fresh active device exists, so it is
// only used when nothing is paired. No rule changes here: the
// one-active-device rule, clock-in gating and the 5-minute idle rule
// all stay server-side.
import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError, api, safeDesktopPairUrl } from './api';
import { LAST_DESKTOP_DEVICE_ID_KEY } from './desktopHandoffRecovery';
import { rememberedDesktopDeviceId, resolveDesktopReadiness, type DesktopStatusData } from './desktopReadiness';

export type DesktopConnectStatus = 'idle' | 'connecting' | 'launched' | 'connected' | 'failed';

export const DESKTOP_CONNECT_POLL_INTERVAL_MS = 2500;

export type DesktopConnectNavigator = (url: string) => void;

const defaultNavigate: DesktopConnectNavigator = (url: string) => {
  window.location.assign(url);
};

export const DESKTOP_STALE_REPLACE_AFTER_MS = 10 * 60 * 1000;

/**
 * A paired desktop is abandoned when the server says its heartbeat is
 * stale AND the last heartbeat is older than the server's auto-replace
 * window (10 minutes — the same window createEnrollment uses to
 * auto-revoke a stale device), or when the account was never registered.
 * A session link cannot revive an abandoned desktop: the companion that
 * owns it is gone (quit, reinstalled, another machine), so the only
 * working action is a fresh auto-pair, which auto-revokes the stale
 * device server-side. A merely-stale heartbeat (under 10 minutes) is
 * NOT abandoned — the companion may still check in.
 */
export function isDesktopAbandoned(readiness: {
  state?: string;
  last_heartbeat_at_utc?: string | null;
} | null | undefined): boolean {
  if (!readiness) return false;
  if (readiness.state === 'not_registered') return true;
  if (readiness.state !== 'stale') return false;
  const last = Date.parse(readiness.last_heartbeat_at_utc ?? '');
  if (!Number.isFinite(last)) return true;
  return Date.now() - last >= DESKTOP_STALE_REPLACE_AFTER_MS;
}

export function desktopConnectErrorMessage(failure: unknown): string {
  if (failure instanceof ApiError && failure.status === 409) {
    // The server's message already names the exact block (fresh device
    // paired vs a pending pairing code) — surface it instead of a
    // generic "already paired" line, which is wrong for the pending case.
    return failure.message.trim()
      ? failure.message
      : 'E2V Desktop is already set up for this account on another computer. Click “Pair this device” / “Connect E2V Desktop” to use this computer instead, or ask Admin/HR for help.';
  }
  if (failure instanceof ApiError && failure.status === 429) {
    const seconds = failure.retryAfterSeconds ?? 60;
    return `Too many connection requests. Try again in ${seconds} seconds. Your existing desktop pairing is unchanged.`;
  }
  if (failure instanceof ApiError && failure.status === 426) {
    const isLoopback = ['localhost', '127.0.0.1', '[::1]'].includes(window.location.hostname);
    return isLoopback
      ? 'Local pairing is blocked by the API TLS setting. Set APP_ENV=local and EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true in the API .env, then run php artisan config:clear and restart Laravel.'
      : 'Desktop pairing requires a secure HTTPS portal connection. Open the portal using its https:// address.';
  }
  if (failure instanceof ApiError) return failure.message;
  if (failure instanceof Error && failure.message.trim()) return failure.message;
  return 'E2V Desktop could not connect. Check your internet, keep E2V Workforce open, and try Connect again.';
}

/**
 * POST the auto-pair enrollment, validate the returned pair launch URL
 * and open it via window.location. Returns the launch URL so the caller
 * can offer it as a copy fallback. Throws on an invalid response or an
 * API error (409 = a fresh device is already paired).
 */
export async function requestDesktopAutoPair(
  navigate: DesktopConnectNavigator = defaultNavigate,
): Promise<{ launchUrl: string; deviceId: number | null }> {
  // This flow only runs while the server says not connected (explicit
  // Connect click or the auto-reconnect auto-pair path), so send
  // replace_existing=true: a fresh-heartbeating ghost pairing (old
  // profile/install still running after an upgrade) must not 409-block
  // re-pairing the visible companion forever. The server revokes the
  // replaced device with full cleanup and audits the replacement.
  const result = await api<{ data?: { launch_url?: string; device_id?: number } }>('/api/v1/desktop/enrollments/auto-pair', {
    method: 'POST',
    body: JSON.stringify({ platform: 'windows', replace_existing: true }),
  });
  const launchUrl = safeDesktopPairUrl(result.data?.launch_url);
  if (!launchUrl) {
    throw new Error('Connecting did not start. Keep E2V Workforce open and click Connect again. If it repeats, ask Admin/HR for help.');
  }
  navigate(launchUrl);
  const deviceId = Number(result.data?.device_id);
  return { launchUrl, deviceId: Number.isInteger(deviceId) && deviceId > 0 ? deviceId : null };
}

export type UseDesktopConnectOptions = {
  /** Poll interval for GET /api/v1/desktop/status while launched. Defaults to 2500ms; tests pass a shorter value. */
  pollIntervalMs?: number;
  /** Navigation used to open the deep link. Defaults to window.location.assign; tests inject a spy. */
  navigate?: DesktopConnectNavigator;
  /** Called once when the desktop reports connected. */
  onConnected?: () => void;
};

export function useDesktopConnect(options: UseDesktopConnectOptions = {}) {
  const [status, setStatus] = useState<DesktopConnectStatus>('idle');
  const [launchUrl, setLaunchUrl] = useState<string | null>(null);
  const [error, setError] = useState('');
  const pollIntervalMs = options.pollIntervalMs ?? DESKTOP_CONNECT_POLL_INTERVAL_MS;
  const statusRef = useRef<DesktopConnectStatus>('idle');
  const inFlightRef = useRef(false);
  const connectedNotifiedRef = useRef(false);
  // Device row this connect attempt created server-side. Polling must
  // watch THIS device, not the remembered id from an earlier pairing
  // (auto-pair always mints a new row, so the remembered id can never
  // match and the wait always timed out — 2026-12-21).
  const expectedDeviceIdRef = useRef<number | null>(null);
  const navigateRef = useRef(options.navigate);
  const onConnectedRef = useRef(options.onConnected);
  // Keep the latest callbacks in refs so the polling effect and the
  // connect callback stay stable while always using fresh values.
  useEffect(() => {
    navigateRef.current = options.navigate;
    onConnectedRef.current = options.onConnected;
  });

  useEffect(() => {
    statusRef.current = status;
  }, [status]);

  const markConnected = useCallback(() => {
    setStatus('connected');
    // A connected desktop proves any earlier connect error stale.
    setError('');
    if (!connectedNotifiedRef.current) {
      connectedNotifiedRef.current = true;
      onConnectedRef.current?.();
    }
  }, []);

  /** Drop a stale connect error without starting a new attempt. */
  const clearError = useCallback(() => {
    setError('');
  }, []);

  /** Open an already-issued desktop deep link (session handoff) and poll until connected. */
  const openLaunchUrl = useCallback((url: string) => {
    if (statusRef.current === 'connecting' || statusRef.current === 'launched') return;
    connectedNotifiedRef.current = false;
    // Session-handoff link: poll against the remembered device, never
    // a stale expected id from an earlier failed auto-pair.
    expectedDeviceIdRef.current = null;
    setLaunchUrl(url);
    setError('');
    (navigateRef.current ?? defaultNavigate)(url);
    setStatus('launched');
  }, []);

  /** One-click connect: auto-pair, open the returned link, poll until connected. */
  const connect = useCallback(async () => {
    if (inFlightRef.current || statusRef.current === 'connecting' || statusRef.current === 'launched') return;
    inFlightRef.current = true;
    connectedNotifiedRef.current = false;
    expectedDeviceIdRef.current = null;
    setStatus('connecting');
    setError('');
    try {
      const { launchUrl: url, deviceId } = await requestDesktopAutoPair(navigateRef.current ?? defaultNavigate);
      expectedDeviceIdRef.current = deviceId;
      setLaunchUrl(url);
      setStatus('launched');
    } catch (failure) {
      setStatus('failed');
      setError(desktopConnectErrorMessage(failure));
    } finally {
      inFlightRef.current = false;
    }
  }, []);

  // Poll GET /api/v1/desktop/status while launched, until the companion
  // connects. Capped at 120s (overnight audit 2026-12-14): a companion
  // that never opens must not leave the UI stuck on "Connecting…" forever.
  useEffect(() => {
    if (status !== 'launched') return;
    let cancelled = false;
    const startedAt = Date.now();
    const checkConnection = async () => {
      if (Date.now() - startedAt > 120_000) {
        if (!cancelled) {
          setStatus('failed');
          setError('E2V Desktop did not connect within 2 minutes. Check it is installed and open on this computer, allow the browser to open it if asked, then click Connect again.');
        }
        return;
      }
      try {
        const res = await api<{ data?: DesktopStatusData }>('/api/v1/desktop/status');
        // Same readiness truth as every other surface: fresh heartbeat
        // within max age and the bound device, not the raw boolean.
        const readiness = resolveDesktopReadiness({
          data: res.data ?? null,
          boundDeviceId: expectedDeviceIdRef.current ?? rememberedDesktopDeviceId(),
        });
        if (!cancelled && readiness.connected) {
          // Remember the device that actually connected so every other
          // surface stops comparing against the stale earlier pairing.
          if (readiness.deviceId) {
            try { window.localStorage.setItem(LAST_DESKTOP_DEVICE_ID_KEY, String(readiness.deviceId)); } catch { /* storage unavailable */ }
          }
          markConnected();
        }
      } catch {
        // Transient status failure: keep polling; the readiness query in
        // App surfaces a persistent problem separately.
      }
    };
    void checkConnection();
    const timer = window.setInterval(() => { void checkConnection(); }, pollIntervalMs);
    return () => {
      cancelled = true;
      window.clearInterval(timer);
    };
  }, [status, pollIntervalMs, markConnected]);

  const cancel = useCallback(() => {
    setStatus('idle');
    setError('');
    setLaunchUrl(null);
    expectedDeviceIdRef.current = null;
  }, []);

  return { status, launchUrl, error, connect, openLaunchUrl, clearError, cancel };
}
