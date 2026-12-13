// One-click EEV desktop connect (Dec 2026).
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

export type DesktopConnectStatus = 'idle' | 'connecting' | 'launched' | 'connected' | 'failed';

export const DESKTOP_CONNECT_POLL_INTERVAL_MS = 2500;

export type DesktopConnectNavigator = (url: string) => void;

const defaultNavigate: DesktopConnectNavigator = (url: string) => {
  window.location.assign(url);
};

export function desktopConnectErrorMessage(failure: unknown): string {
  if (failure instanceof ApiError && failure.status === 409) {
    return 'A desktop is already paired to this account. Revoke it under Sessions & devices, then connect again.';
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
  return 'A secure desktop connection could not be created. Check your connection and try again.';
}

/**
 * POST the auto-pair enrollment, validate the returned pair launch URL
 * and open it via window.location. Returns the launch URL so the caller
 * can offer it as a copy fallback. Throws on an invalid response or an
 * API error (409 = a fresh device is already paired).
 */
export async function requestDesktopAutoPair(
  navigate: DesktopConnectNavigator = defaultNavigate,
): Promise<string> {
  const result = await api<{ data?: { launch_url?: string } }>('/api/v1/desktop/enrollments/auto-pair', {
    method: 'POST',
    body: JSON.stringify({ platform: 'windows' }),
  });
  const launchUrl = safeDesktopPairUrl(result.data?.launch_url);
  if (!launchUrl) {
    throw new Error('Auto-pair did not return a desktop link. Try again, or connect from Sessions & devices.');
  }
  navigate(launchUrl);
  return launchUrl;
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
    if (!connectedNotifiedRef.current) {
      connectedNotifiedRef.current = true;
      onConnectedRef.current?.();
    }
  }, []);

  /** Open an already-issued desktop deep link (session handoff) and poll until connected. */
  const openLaunchUrl = useCallback((url: string) => {
    if (statusRef.current === 'connecting' || statusRef.current === 'launched') return;
    connectedNotifiedRef.current = false;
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
    setStatus('connecting');
    setError('');
    try {
      const url = await requestDesktopAutoPair(navigateRef.current ?? defaultNavigate);
      setLaunchUrl(url);
      setStatus('launched');
    } catch (failure) {
      setStatus('failed');
      setError(desktopConnectErrorMessage(failure));
    } finally {
      inFlightRef.current = false;
    }
  }, []);

  // Poll GET /api/v1/desktop/status while launched, until the companion connects.
  useEffect(() => {
    if (status !== 'launched') return;
    let cancelled = false;
    const checkConnection = async () => {
      try {
        const res = await api<{ data?: { connected?: boolean } }>('/api/v1/desktop/status');
        if (!cancelled && res.data?.connected === true) markConnected();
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

  return { status, launchUrl, error, connect, openLaunchUrl };
}
