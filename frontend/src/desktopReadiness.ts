// Shared desktop readiness truth (Dec 2026 audit).
//
// Incident: Yash clocked in at 15:11 IST with the portal showing
// "Desktop connected / Online" while the companion itself said
// "Not paired · 0 synced". Every surface computed "connected" its own
// way from the raw `connected` boolean — App banner/topbar,
// EmployeeWorkspace banner/card/clock-in gate and the TaskTimer could
// (and did) disagree, a background tab kept a stale "Connected"
// forever, and any paired device's heartbeat counted for this browser.
//
// This module is now the ONE resolver every surface uses. Connected
// requires ALL of:
//   1. the status query is not in error;
//   2. the status data itself is fresh (client-side expiry — a
//      background tab whose polling was throttled flips to stale
//      instead of claiming Connected forever);
//   3. the server says connected === true;
//   4. the heartbeat age is within the server's max_age_seconds;
//   5. when this browser knows its bound/remembered device, the
//      server-reported device_id matches it (no any-device hole).
import { useEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from './api';
import { LAST_DESKTOP_DEVICE_ID_KEY } from './desktopHandoffRecovery';

export type DesktopStatusData = {
  connected?: boolean;
  /** Companion version reported by the server (desktop_devices.app_version). */
  app_version?: string | null;
  state?: string;
  code?: string | null;
  message?: string;
  last_heartbeat_at_utc?: string | null;
  device_id?: number | null;
  max_age_seconds?: number;
  bound_to_current_session?: boolean;
  another_device_connected?: boolean;
};

export type DesktopReadinessReason =
  | 'connected'
  | 'checking'
  | 'status_error'
  | 'stale_data'
  | 'not_connected'
  | 'heartbeat_stale'
  | 'device_mismatch'
  | 'another_device';

export type DesktopReadiness = {
  connected: boolean;
  reason: DesktopReadinessReason;
  /** Server-reported state (connected/stale/not_connected/…), when known. */
  state?: string;
  code?: string | null;
  message?: string;
  deviceId: number | null;
  heartbeatAgeSeconds: number | null;
  maxAgeSeconds: number;
  /** Companion version from the status payload, when the server sent one. */
  appVersion: string | null;
  /**
   * True only for a verified-connected companion whose reported version
   * is parseable and older than CURRENT_EEV_DESKTOP_VERSION. Unknown /
   * missing / unparseable versions never prompt (no false alarm), and a
   * disconnected companion gets the connect prompts instead.
   */
  outdated: boolean;
};

/**
 * How old the cached status response may be before "Connected" expires
 * client-side. Polling runs every 2.5s (disconnected) / 15s (connected)
 * including in background tabs, so 30s only trips when polling really
 * stopped (throttled tab, sleeping laptop, dead network).
 */
export const DESKTOP_STATUS_MAX_DATA_AGE_MS = 30_000;
export const DESKTOP_DEFAULT_MAX_AGE_SECONDS = 90;
/** Tolerated clock skew for a heartbeat stamped slightly in the future. */
const HEARTBEAT_FUTURE_SKEW_SECONDS = 30;

/**
 * Current E2V Desktop release employees should be on. One shared
 * constant for every surface (banner, clock-in area, wizard, installer
 * copy); a release bump can override it at build time with
 * VITE_EEV_DESKTOP_CURRENT_VERSION (rebuild required, like the download
 * URL). An unparseable override falls back to the built-in release so a
 * bad env value can never nag every employee to "update".
 */
export const CURRENT_EEV_DESKTOP_VERSION: string =
  parseDesktopVersion(import.meta.env.VITE_EEV_DESKTOP_CURRENT_VERSION)?.raw ?? '0.1.29';

/** Same-origin installer path on hrms.e2vllp.com (never a foreign host). */
export const EEV_DESKTOP_DOWNLOAD_PATH = '/downloads/E2V-Workforce-Setup.exe';

export type ParsedDesktopVersion = {
  parts: [number, number, number];
  prerelease: boolean;
  raw: string;
};

/**
 * Strict semver-ish parse: optional leading v, exactly three numeric
 * parts, optional -prerelease/+build suffix. Anything else (missing,
 * 'test', '0.1', 'latest') is unknown -> null, and unknown never
 * prompts. Build metadata (+...) does not affect ordering; a
 * prerelease of the same core version is older than the release.
 */
export function parseDesktopVersion(value: unknown): ParsedDesktopVersion | null {
  if (typeof value !== 'string') return null;
  const match = /^v?(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z.-]+))?(?:\+[0-9A-Za-z.-]+)?$/.exec(value.trim());
  if (!match) return null;
  const parts: [number, number, number] = [Number(match[1]), Number(match[2]), Number(match[3])];
  if (!parts.every((part) => Number.isSafeInteger(part))) return null;
  return { parts, prerelease: Boolean(match[4]), raw: parts.join('.') };
}

/** True only when both versions parse and `appVersion` is older. */
export function isOutdatedDesktopVersion(
  appVersion: unknown,
  currentVersion: string = CURRENT_EEV_DESKTOP_VERSION,
): boolean {
  const app = parseDesktopVersion(appVersion);
  const current = parseDesktopVersion(currentVersion);
  if (!app || !current) return false;
  for (let i = 0; i < 3; i += 1) {
    if (app.parts[i] !== current.parts[i]) return app.parts[i] < current.parts[i];
  }
  return app.prerelease && !current.prerelease;
}

/** Exact plain-language update prompt shown in banner + clock-in area. */
export function outdatedDesktopMessage(
  currentVersion: string = CURRENT_EEV_DESKTOP_VERSION,
): string {
  return `Your E2V Desktop is an older version. Download the latest (${currentVersion}) and install it over the old one — your pairing and saved time stay.`;
}

export function rememberedDesktopDeviceId(): number | undefined {
  try {
    const raw = window.localStorage.getItem(LAST_DESKTOP_DEVICE_ID_KEY);
    const parsed = raw ? Number(raw) : NaN;
    return Number.isInteger(parsed) && parsed > 0 ? parsed : undefined;
  } catch {
    return undefined;
  }
}

export function resolveDesktopReadiness(input: {
  data?: DesktopStatusData | null;
  isError?: boolean;
  dataUpdatedAt?: number;
  nowMs?: number;
  boundDeviceId?: number | null;
}): DesktopReadiness {
  const nowMs = input.nowMs ?? Date.now();
  const data = input.data ?? null;
  const maxAgeSeconds = typeof data?.max_age_seconds === 'number' && data.max_age_seconds > 0
    ? data.max_age_seconds
    : DESKTOP_DEFAULT_MAX_AGE_SECONDS;
  const base = {
    state: data?.state,
    code: data?.code ?? null,
    message: data?.message,
    deviceId: typeof data?.device_id === 'number' ? data.device_id : null,
    maxAgeSeconds,
    appVersion: typeof data?.app_version === 'string' && data.app_version.trim() !== ''
      ? data.app_version.trim()
      : null,
    outdated: false,
  };
  if (input.isError) {
    return { ...base, connected: false, reason: 'status_error', heartbeatAgeSeconds: null };
  }
  if (!data) {
    return { ...base, connected: false, reason: 'checking', heartbeatAgeSeconds: null };
  }
  if (input.dataUpdatedAt && input.dataUpdatedAt > 0
    && nowMs - input.dataUpdatedAt > DESKTOP_STATUS_MAX_DATA_AGE_MS) {
    return { ...base, connected: false, reason: 'stale_data', heartbeatAgeSeconds: null };
  }
  // Cross-machine truth: another machine's companion heartbeat must
  // never read as Connected on this browser, whatever the raw
  // boolean says. bound_to_current_session=false with connected=true
  // is the same hole and also fails closed.
  if (data.another_device_connected === true || data.state === 'another_device_connected') {
    return { ...base, connected: false, reason: 'another_device', heartbeatAgeSeconds: null };
  }
  if (data.connected !== true) {
    return { ...base, connected: false, reason: 'not_connected', heartbeatAgeSeconds: null };
  }
  if (data.bound_to_current_session === false) {
    return { ...base, connected: false, reason: 'another_device', heartbeatAgeSeconds: null };
  }
  const bound = input.boundDeviceId;
  // A server-confirmed binding to THIS browser session is stronger
  // proof than the remembered device id in localStorage. Auto-pair
  // creates a brand-new device row, so after a re-pair the remembered
  // id is stale by design; blocking on it made the portal wait the
  // full 2 minutes and report failure while the desktop was already
  // paired, bound and heartbeating (2026-12-21). The mismatch guard
  // still applies whenever the server has NOT bound the device to
  // this session.
  if (typeof bound === 'number' && bound > 0 && base.deviceId !== bound
    && data.bound_to_current_session !== true) {
    return { ...base, connected: false, reason: 'device_mismatch', heartbeatAgeSeconds: null };
  }
  const heartbeatMs = Date.parse(data.last_heartbeat_at_utc ?? '');
  if (!Number.isFinite(heartbeatMs)) {
    return { ...base, connected: false, reason: 'heartbeat_stale', heartbeatAgeSeconds: null };
  }
  const heartbeatAgeSeconds = (nowMs - heartbeatMs) / 1000;
  if (heartbeatAgeSeconds > maxAgeSeconds || heartbeatAgeSeconds < -HEARTBEAT_FUTURE_SKEW_SECONDS) {
    return { ...base, connected: false, reason: 'heartbeat_stale', heartbeatAgeSeconds };
  }
  return {
    ...base,
    connected: true,
    reason: 'connected',
    heartbeatAgeSeconds,
    outdated: isOutdatedDesktopVersion(base.appVersion),
  };
}

/**
 * The presence row that may be shown as this desktop's live state. Only
 * a row for the exact device the readiness resolver verified counts —
 * never the first row, never a raw fallback that can print
 * "Online · System active" while the status says disconnected.
 */
export function presenceRowForReadiness<T extends { device_id?: number | null }>(
  rows: readonly T[] | null | undefined,
  readiness: DesktopReadiness,
): T | undefined {
  if (!readiness.connected || readiness.deviceId === null || !rows) return undefined;
  return rows.find((row) => row.device_id === readiness.deviceId);
}

export type AutoReconnectAction = 'auto_pair' | 'session_handoff' | 'none';

/**
 * What the automatic reconnect should do for a readiness snapshot.
 * Pure so every state transition is unit-testable:
 *   - nothing paired / abandoned device  -> fresh auto-pair;
 *   - paired but not connected / expired link / stale heartbeat /
 *     a different device connected       -> session handoff for the
 *     preferred device (issued AND opened, once per transition);
 *   - connected, still checking, status error or stale cached data
 *     -> nothing (a refetch is already on its way).
 */
export function decideAutoReconnect(input: {
  readiness: DesktopReadiness;
  hasActiveDevice: boolean;
  abandoned: boolean;
}): AutoReconnectAction {
  const { readiness } = input;
  if (readiness.connected) return 'none';
  // Another machine is connected: pairing THIS device revokes that
  // pairing, so it needs the user's explicit Pair click — never an
  // automatic background replace.
  if (readiness.reason === 'another_device') return 'none';
  if (readiness.reason === 'checking' || readiness.reason === 'status_error'
    || readiness.reason === 'stale_data') return 'none';
  if (input.abandoned || !input.hasActiveDevice
    || readiness.state === 'not_registered' || readiness.state === 'not_paired') {
    return 'auto_pair';
  }
  return 'session_handoff';
}

/** Latch key for one auto-reconnect attempt per state transition. */
export function autoReconnectKey(input: {
  userId: number;
  workspaceId?: number | null;
  action: AutoReconnectAction;
  state?: string;
  reason: DesktopReadinessReason;
  deviceId?: number | null;
}): string {
  return [
    input.userId,
    input.workspaceId ?? 0,
    input.action,
    input.state ?? input.reason,
    input.deviceId ?? 0,
  ].join(':');
}

export const DESKTOP_READINESS_QUERY_KEY = ['desktop-readiness-status'] as const;

export async function fetchDesktopStatus(): Promise<{ data?: DesktopStatusData }> {
  return api<{ data?: DesktopStatusData }>('/api/v1/desktop/status');
}

/**
 * The shared readiness hook. Every surface (App banner/topbar,
 * EmployeeWorkspace, TaskTimer) reads the same react-query cache entry
 * through this hook, so they cannot disagree. Polling continues in
 * background tabs, returning to the tab invalidates immediately, and a
 * 5s client tick re-resolves against the clock so Connected expires
 * even if no refetch lands.
 */
export function useDesktopReadiness(options: { enabled?: boolean; boundDeviceId?: number | null } = {}) {
  const queryClient = useQueryClient();
  const [nowMs, setNowMs] = useState(() => Date.now());
  const query = useQuery({
    queryKey: DESKTOP_READINESS_QUERY_KEY,
    queryFn: fetchDesktopStatus,
    enabled: options.enabled ?? true,
    staleTime: 5_000,
    refetchInterval: (q) => (q.state.data?.data?.connected === true ? 15_000 : 15_000),
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
    retry: false,
  });

  useEffect(() => {
    const tick = window.setInterval(() => setNowMs(Date.now()), 5_000);
    const onVisibility = () => {
      if (document.visibilityState === 'visible') {
        setNowMs(Date.now());
        void queryClient.invalidateQueries({ queryKey: DESKTOP_READINESS_QUERY_KEY });
      }
    };
    document.addEventListener('visibilitychange', onVisibility);
    return () => {
      window.clearInterval(tick);
      document.removeEventListener('visibilitychange', onVisibility);
    };
  }, [queryClient]);

  const boundDeviceId = options.boundDeviceId !== undefined
    ? options.boundDeviceId
    : rememberedDesktopDeviceId();
  const readiness = resolveDesktopReadiness({
    data: query.data?.data ?? null,
    isError: query.isError,
    dataUpdatedAt: query.dataUpdatedAt,
    nowMs,
    boundDeviceId,
  });

  /** Fresh server check (clock-in gate): refetch, then resolve anew. */
  const refetchReadiness = async (): Promise<DesktopReadiness> => {
    const result = await query.refetch();
    return resolveDesktopReadiness({
      data: result.data?.data ?? null,
      isError: result.isError,
      dataUpdatedAt: result.dataUpdatedAt,
      nowMs: Date.now(),
      boundDeviceId: options.boundDeviceId !== undefined
        ? options.boundDeviceId
        : rememberedDesktopDeviceId(),
    });
  };

  return { query, readiness, refetchReadiness };
}
