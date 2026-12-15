import { markWasSignedIn } from './desktopBrowserState';

export type Workspace = { id: number; name: string; permissions: string[] };
export type CurrentUser = {
  id: number;
  name: string;
  email: string;
  workspaces: Workspace[];
  active_workspace: Workspace | null;
  initial_setup_required?: boolean;
  onboarding_stage?: string;
  employee: { id: number; employee_number: string; designation: string | null; department: string | null; office_id: number | null; office: string | null } | null;
};

export type LoginLocation = {
  latitude: number;
  longitude: number;
  accuracy_meters: number;
  captured_at: string;
};

export type DesktopHandoff = {
  status: string;
  launch_url?: string;
  shutdown_url?: string;
  expires_at_utc?: string;
  devices?: Array<{ id: number; name: string }>;
};

export type DesktopEnrollment = {
  device_id: number;
  pairing_code: string;
  expires_at_utc: string;
};

export type DesktopDevice = {
  id: number;
  client_device_uuid: string;
  device_name: string;
  status: string;
  last_heartbeat_at_utc?: string | null;
};

export type AuthenticationResponse = {
  message: string;
  code?: string;
  challenge_id?: string;
  expires_at?: string;
  desktop_companion?: DesktopHandoff;
  // MFA grace mode (Admin/HR without MFA enrolled): login still succeeds,
  // the portal must nag visibly to enrol — never block on these fields.
  mfa_required?: boolean;
  mfa_enrol_url?: string;
};

export type LoginRequirements = {
  location_required: boolean;
  max_accuracy_meters: number | null;
  reason_code: string;
  window_state: string;
  message: string;
  server_now_utc: string;
};

export type OnboardingStatus = {
  stage: string;
  review_notes: string | null;
};

export type ApiValidationErrors = Record<string, string[]>;

// Share identical concurrent reads across components without retaining private API responses.
const inFlightGetRequests = new Map<string, Promise<unknown>>();
let sessionExpiryCheck: Promise<void> | null = null;

export type SessionExpiredDetail = { code?: string; message?: string };

/**
 * One-time-secret display hold: MFA enrolment confirm logs the
 * session out server-side and returns the initial recovery codes in
 * that same response. Background polling (desktop status every
 * 2.5-15s) would 401, confirm the dead session and flip the portal
 * to the login screen within seconds — before the user can save the
 * codes, which are never shown again. While a component displays
 * one-time secrets it sets this hold; App defers the session-expired
 * notice until the hold is released (dismiss button / unmount).
 */
const SESSION_EXPIRY_HOLD_KEY = 'eev:hold-session-expiry-notice';
export const SESSION_EXPIRY_RELEASE_EVENT = 'eev:session-expiry-hold-released';

export function setSessionExpiryHold(held: boolean): void {
  try {
    if (held) window.sessionStorage.setItem(SESSION_EXPIRY_HOLD_KEY, '1');
    else {
      window.sessionStorage.removeItem(SESSION_EXPIRY_HOLD_KEY);
      window.dispatchEvent(new Event(SESSION_EXPIRY_RELEASE_EVENT));
    }
  } catch { /* Storage unavailable: the notice simply is not deferred. */ }
}

export function sessionExpiryHeld(): boolean {
  try { return window.sessionStorage.getItem(SESSION_EXPIRY_HOLD_KEY) === '1'; }
  catch { return false; }
}

function clearInFlightGetRequests(): void {
  inFlightGetRequests.clear();
}

function confirmSessionExpiry(): void {
  if (sessionExpiryCheck) return;

  sessionExpiryCheck = fetch('/api/v1/me', {
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  }).then(async (response) => {
    if (response.status !== 401) return;
    // The 401 body distinguishes WHY: code 'session_replaced' means the
    // account signed in on another device (one-login rule) and the UI
    // must say exactly that, not a generic expiry line.
    const payload: unknown = await response.json().catch(() => null);
    const detail: SessionExpiredDetail = {};
    if (payload && typeof payload === 'object') {
      if ('code' in payload && typeof payload.code === 'string') detail.code = payload.code;
      if ('message' in payload && typeof payload.message === 'string') detail.message = payload.message;
    }
    window.dispatchEvent(new CustomEvent<SessionExpiredDetail>('eev:session-expired', { detail }));
  }).catch(() => undefined).finally(() => {
    sessionExpiryCheck = null;
  });
}

function fallbackApiErrorMessage(status: number, errors?: ApiValidationErrors): string {
  const validationMessage = Object.values(errors ?? {}).flat().find((message) => message.trim().length > 0);
  if (validationMessage) return validationMessage;

  if (status === 401) return 'Your session has expired. Sign in again.';
  if (status === 403) return 'You do not have permission to perform this action.';
  if (status === 404) return 'The requested information could not be found. Refresh and try again.';
  if (status === 409) return 'This action conflicts with the latest saved data. Refresh and try again.';
  if (status === 422) return 'Some details need attention. Review the form and try again.';
  if (status === 429) return 'Too many requests. Wait a moment, then try again.';
  if (status >= 500) return 'The server could not complete this request. Try again later.';
  return `The request could not be completed (HTTP ${status}). Check the details and try again.`;
}

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public code?: string,
    public errors?: ApiValidationErrors,
    public data?: Record<string, unknown>,
    public retryAfterSeconds?: number,
  ) {
    super(typeof message === 'string' && message.trim() ? message.trim() : fallbackApiErrorMessage(status, errors));
  }
}

function readValidationErrors(payload: unknown): ApiValidationErrors | undefined {
  if (!payload || typeof payload !== 'object' || !('errors' in payload) || !payload.errors || typeof payload.errors !== 'object') return undefined;
  const errors = Object.fromEntries(Object.entries(payload.errors).flatMap(([field, messages]) => {
    const list = Array.isArray(messages) ? messages : [messages];
    const strings = list
      .filter((message): message is string => typeof message === 'string' && message.trim().length > 0)
      .map((message) => message.trim());
    return strings.length > 0 ? [[field, strings]] : [];
  }));
  return Object.keys(errors).length > 0 ? errors : undefined;
}

function xsrfToken(): string | undefined {
  const value = document.cookie.split('; ').find((item) => item.startsWith('XSRF-TOKEN='))?.slice(11);
  return value ? decodeURIComponent(value) : undefined;
}

async function requestApi<T>(path: string, init: RequestInit): Promise<T> {
  const method = (init.method ?? 'GET').toUpperCase();
  const response = await fetch(path, {
    ...init,
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(init.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
      ...(xsrfToken() && init.method && init.method !== 'GET' ? { 'X-XSRF-TOKEN': xsrfToken()! } : {}),
      ...init.headers,
    },
  });
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    if (response.status === 401 && path.startsWith('/api/v1/') && path !== '/api/v1/invitations/activate') {
      clearInFlightGetRequests();
      confirmSessionExpiry();
    }
    const message = payload && typeof payload === 'object' && 'message' in payload && typeof payload.message === 'string'
      ? payload.message : `Request failed (${response.status}).`;
    const code = payload && typeof payload === 'object' && 'code' in payload && typeof payload.code === 'string'
      ? payload.code : undefined;
    const errorData = payload && typeof payload === 'object' && 'data' in payload && payload.data && typeof payload.data === 'object' && !Array.isArray(payload.data)
      ? payload.data as Record<string, unknown> : undefined;
    const retryAfter = response.headers?.get('Retry-After');
    const retryAfterSeconds = retryAfter && /^\d+$/.test(retryAfter) ? Number(retryAfter) : undefined;
    throw new ApiError(response.status, message, code, readValidationErrors(payload), errorData, retryAfterSeconds);
  }
  if (method !== 'GET') clearInFlightGetRequests();
  return payload as T;
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  if (!path.startsWith('/') || path.startsWith('//')) throw new Error('Invalid API path.');
  const method = (init.method ?? 'GET').toUpperCase();
  if (method !== 'GET' || init.signal) return requestApi<T>(path, init);

  const headers = [...new Headers(init.headers).entries()].sort(([left], [right]) => left.localeCompare(right));
  const requestKey = `${path}:${JSON.stringify(headers)}`;
  let request = inFlightGetRequests.get(requestKey);
  if (!request) {
    request = requestApi<unknown>(path, init);
    inFlightGetRequests.set(requestKey, request);
  }

  try {
    return await request as T;
  } finally {
    if (inFlightGetRequests.get(requestKey) === request) inFlightGetRequests.delete(requestKey);
  }
}

export function pauseCurrentTaskTimerOnTabExit(): void {
  if (typeof document === 'undefined' || typeof crypto === 'undefined') return;
  const eventId = typeof crypto.randomUUID === 'function'
    ? crypto.randomUUID()
    : (() => {
        if (typeof crypto.getRandomValues !== 'function') return null;
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = [...bytes].map((value) => value.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
      })();
  if (!eventId) return;
  void api('/api/v1/attendance/me/task-time/pause-on-tab-close', {
    method: 'POST',
    keepalive: true,
    body: JSON.stringify({ event_id: eventId }),
  }).catch(() => {});
}

export async function apiBlob(path: string): Promise<Blob> {
  if (!path.startsWith('/api/v1/') || path.startsWith('//')) throw new Error('Invalid protected content path.');
  const response = await fetch(path, {
    credentials: 'same-origin',
    headers: { Accept: 'application/pdf, video/*, application/octet-stream', 'X-Requested-With': 'XMLHttpRequest' },
  });
  if (!response.ok) {
    if (response.status === 401) confirmSessionExpiry();
    const payload: unknown = await response.json().catch(() => null);
    const message = payload && typeof payload === 'object' && 'message' in payload && typeof payload.message === 'string'
      ? payload.message : `Request failed (${response.status}).`;
    const code = payload && typeof payload === 'object' && 'code' in payload && typeof payload.code === 'string'
      ? payload.code : undefined;
    const errorData = payload && typeof payload === 'object' && 'data' in payload && payload.data && typeof payload.data === 'object' && !Array.isArray(payload.data)
      ? payload.data as Record<string, unknown> : undefined;
    throw new ApiError(response.status, message, code, readValidationErrors(payload), errorData);
  }
  return response.blob();
}

let preparedCsrf: { promise: Promise<void>; createdAt: number } | null = null;

// Start the database-backed CSRF round trip while the sign-in form is displayed.
// A prepared result is consumed only once, so later auth actions still refresh it.
export function prepareSignInCsrf(): void {
  if (preparedCsrf) return;
  const promise = api('/sanctum/csrf-cookie').then(() => undefined);
  preparedCsrf = { promise, createdAt: Date.now() };
  void promise.catch(() => { if (preparedCsrf?.promise === promise) preparedCsrf = null; });
}

export async function csrfCookie(signal?: AbortSignal): Promise<void> {
  if (signal) {
    preparedCsrf = null;
    await api('/sanctum/csrf-cookie', { signal });
    return;
  }
  const prepared = preparedCsrf;
  preparedCsrf = null;
  if (prepared && Date.now() - prepared.createdAt < 120_000) {
    try { await prepared.promise; return; } catch { /* Retry the request on submit. */ }
  }
  await api('/sanctum/csrf-cookie');
}

export async function signIn(identity: string, password: string, location?: LoginLocation): Promise<AuthenticationResponse> {
  clearInFlightGetRequests();
  await csrfCookie();
  const response = await api<AuthenticationResponse>('/login', {
    method: 'POST',
    body: JSON.stringify({ email: identity, password, ...(location ? { location } : {}) }),
  });
  // An MFA challenge is not a signed-in session yet.
  if (response.code !== 'mfa_required') markWasSignedIn();
  return response;
}

export async function checkLoginRequirements(requirementsToken: string): Promise<LoginRequirements> {
  await csrfCookie();
  const response = await api<{ data: LoginRequirements }>('/auth/login-requirements', {
    method: 'POST', body: JSON.stringify({ requirements_token: requirementsToken }),
  });
  if (!response || typeof response !== 'object' || !response.data
    || typeof response.data.location_required !== 'boolean') {
    throw new ApiError(503, 'The sign-in location check could not be completed. Reload the page and try again.', 'location_check_unavailable');
  }
  return response.data;
}

export async function verifyMfa(challengeId: string, proof: { code: string } | { recovery_code: string }): Promise<AuthenticationResponse> {
  clearInFlightGetRequests();
  await csrfCookie();
  const response = await api<AuthenticationResponse>('/two-factor-challenge', {
    method: 'POST',
    body: JSON.stringify({ challenge_id: challengeId, ...proof }),
  });
  markWasSignedIn();
  return response;
}

export async function onboardingStatus(): Promise<OnboardingStatus> {
  return (await api<{ data: OnboardingStatus }>('/api/v1/onboarding')).data;
}

export async function activateInvitation(token: string, password: string, passwordConfirmation: string, email?: string, otp?: string): Promise<void> {
  await csrfCookie();
  await api('/api/v1/invitations/activate', {
    method: 'POST',
    body: JSON.stringify({ token, ...(email ? { email } : {}), ...(otp ? { otp } : {}), password, password_confirmation: passwordConfirmation }),
  });
}

export async function invitationActivationConfig(): Promise<{ otp_required: boolean }> {
  return api('/api/v1/invitations/activation-config');
}

export async function requestFirstLoginOtp(token: string): Promise<{ message: string; expires_in_seconds: number; expires_at_utc: string }> {
  await csrfCookie();
  return api('/api/v1/invitations/otp/request', {
    method: 'POST',
    body: JSON.stringify({ token }),
  });
}

export async function requestPasswordReset(email: string): Promise<void> {
  await csrfCookie();
  await api('/forgot-password', { method: 'POST', body: JSON.stringify({ email }) });
}

export async function resetPassword(email: string, token: string, password: string, passwordConfirmation: string): Promise<void> {
  await csrfCookie();
  await api('/reset-password', {
    method: 'POST',
    body: JSON.stringify({ email, token, password, password_confirmation: passwordConfirmation }),
  });
}

export async function issueDesktopHandoff(deviceId?: number): Promise<DesktopHandoff> {
  return (await api<{ data: DesktopHandoff }>('/api/v1/desktop/session-handoffs', {
    method: 'POST', body: JSON.stringify(deviceId ? { device_id: deviceId } : {}),
  })).data;
}

export async function createDesktopEnrollment(clientDeviceUuid: string): Promise<DesktopEnrollment> {
  return (await api<{ data: DesktopEnrollment }>('/api/v1/desktop/enrollments', {
    method: 'POST',
    body: JSON.stringify({
      client_device_uuid: clientDeviceUuid,
      device_name: 'EEV Workforce Windows Desktop',
      platform: 'windows',
      app_version: import.meta.env.VITE_EEV_DESKTOP_VERSION || '0.1.6',
    }),
  })).data;
}

export async function ownDesktopDevices(): Promise<DesktopDevice[]> {
  return (await api<{ data: DesktopDevice[] }>('/api/v1/desktop/devices')).data;
}

export type MyWebSession = {
  id: number; type: 'web'; status: string; logged_in_at_utc: string; logged_out_at_utc?: string | null;
  ip_address?: string | null; browser_information?: string | null; device_information?: string | null; is_current: boolean;
  closure_reason?: string | null;
};

export type MyApiToken = {
  id: number; type: 'api_token'; name: string; abilities: string[]; created_at?: string | null;
  last_used_at?: string | null; expires_at?: string | null; is_current: boolean;
};

export type MySessions = { web_sessions: MyWebSession[]; api_tokens: MyApiToken[]; desktop_devices: DesktopDevice[] };

export async function mySessions(): Promise<MySessions> {
  return (await api<{ data: MySessions }>('/api/v1/me/sessions')).data;
}

export async function revokeMyWebSession(id: number): Promise<void> {
  await api(`/api/v1/me/sessions/${id}/revoke`, { method: 'POST' });
}

/** Sign out every OTHER web session ("log out everywhere else"). */
export async function revokeAllMySessions(): Promise<void> {
  await api('/api/v1/me/sessions/revoke-all', { method: 'POST' });
}

export async function revokeMyApiToken(id: number): Promise<void> {
  await api(`/api/v1/me/api-tokens/${id}/revoke`, { method: 'POST' });
}

export async function revokeDesktopDevice(id: number): Promise<void> {
  await api(`/api/v1/desktop/devices/${id}/revoke`, { method: 'POST' });
}

export function safeDesktopPairUrl(value: string | undefined): string | null {
  if (!value) return null;
  try {
    const url = new URL(value);
    const entries = [...url.searchParams.entries()];
    const uuid = entries.find(([key]) => key === 'client_device_uuid')?.[1] ?? '';
    const pairingCode = entries.find(([key]) => key === 'pairing_code')?.[1] ?? '';
    if (url.protocol !== 'eevworkforce:' || url.hostname !== 'device' || url.pathname !== '/pair'
      || url.username || url.password || url.port || url.hash || entries.length !== 2
      || !/^[a-f0-9]{64}$/i.test(pairingCode)
      || !/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(uuid)) return null;
    return url.toString();
  } catch { return null; }
}

export function safeDesktopDownloadUrl(value: string | undefined): string | null {
  if (!value) return null;
  if (value.startsWith('/')) {
    if (value.startsWith('//') || value.includes('\\') || value.includes('?') || value.includes('#')) return null;
    return /^\/downloads\/EEV-Workforce-Setup\.exe$/.test(value) ? value : null;
  }
  try {
    const url = new URL(value);
    if (url.protocol !== 'https:' || !url.hostname || url.username || url.password || url.hash) return null;
    // Google Drive direct-download links (Yash published installer v8 on
    // Drive, anyone-with-link, 2026-12-14). Strict shape only: exact host,
    // exact path, exactly id + export=download, Drive file-id charset.
    const isDriveHost = (url.hostname === 'drive.google.com' && url.pathname === '/uc')
      || (url.hostname === 'drive.usercontent.google.com' && url.pathname === '/download');
    if (isDriveHost) {
      const entries = [...url.searchParams.entries()];
      const id = entries.find(([key]) => key === 'id')?.[1] ?? '';
      const exportMode = entries.find(([key]) => key === 'export')?.[1] ?? '';
      if (url.port || entries.length !== 2 || exportMode !== 'download'
        || !/^[A-Za-z0-9_-]{10,128}$/.test(id)) return null;
      return url.toString();
    }
    if (!/(?:^|\/)EEV-Workforce-Setup\.exe$/i.test(url.pathname)) return null;
    return url.toString();
  } catch { return null; }
}

export function safeDesktopLaunchUrl(value: string | undefined): string | null {
  return safeDesktopProtocolUrl(value, '/start', 'handoff');
}

export function safeDesktopShutdownUrl(value: string | undefined): string | null {
  return safeDesktopProtocolUrl(value, '/end', 'session_ref');
}

function safeDesktopProtocolUrl(value: string | undefined, path: string, parameter: string): string | null {
  if (!value) return null;
  try {
    const url = new URL(value);
    const entries = [...url.searchParams.entries()];
    if (url.protocol !== 'eevworkforce:' || url.hostname !== 'session' || url.pathname !== path
      || url.username || url.password || url.port || url.hash || entries.length !== 1
      || entries[0][0] !== parameter || !/^[a-f0-9]{64}$/i.test(entries[0][1])) return null;
    return url.toString();
  } catch { return null; }
}

export async function currentUser(): Promise<CurrentUser> {
  const user = (await api<{ data: CurrentUser }>('/api/v1/me')).data;
  markWasSignedIn();
  return user;
}

export async function switchWorkspace(workspaceId: number): Promise<Workspace> {
  clearInFlightGetRequests();
  return (await api<{ data: { active_workspace: Workspace } }>('/api/v1/me/workspace', {
    method: 'PUT', body: JSON.stringify({ workspace_id: workspaceId }),
  })).data.active_workspace;
}

export async function logout(): Promise<DesktopHandoff | null> {
  clearInFlightGetRequests();
  const controller = new AbortController();
  const timeout = window.setTimeout(() => controller.abort(), 15_000);
  try {
    await csrfCookie(controller.signal);
    try {
      const result = await api<{ desktop_companion?: DesktopHandoff }>('/logout', { method: 'POST', signal: controller.signal });
      return result.desktop_companion ?? null;
    } catch (failure) {
      if (!(failure instanceof ApiError) || failure.status !== 419) throw failure;
      await csrfCookie(controller.signal);
      const result = await api<{ desktop_companion?: DesktopHandoff }>('/logout', { method: 'POST', signal: controller.signal });
      return result.desktop_companion ?? null;
    }
  } finally {
    window.clearTimeout(timeout);
  }
}
