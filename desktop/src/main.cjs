const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { app, BrowserWindow, ipcMain, Menu, nativeImage, net, powerMonitor, safeStorage, session, shell, Tray } = require('electron');
const { autoUpdater } = require('electron-updater');
const { ActivityEngine } = require('./activity-engine.cjs');
const { ActivityStore } = require('./activity-store.cjs');
const { DEFAULT_BUSINESS_TIME_ZONE, businessDayBounds } = require('./business-day.cjs');
const { DEFAULT_IDLE_THRESHOLD_SECONDS, normalizeIdleThresholdSeconds, classifyInactivity, estimateClassificationTransitionMs } = require('./activity-classifier.cjs');
const { CredentialStore } = require('./credential-store.cjs');
const { DesktopApiClient } = require('./desktop-api-client.cjs');
const { DEVICE_UUID, loadOrCreateDeviceUuid, saveDeviceUuid } = require('./device-identity.cjs');
const { parseDeepLink, registerProtocolHandling } = require('./deep-link.cjs');
const { resolvePortalUrl } = require('./portal-url.cjs');
const { DesktopPairingLifecycle } = require('./pairing-lifecycle.cjs');
const { tryConsumePendingHandoff } = require('./pending-handoff.cjs');
const { isRetryableRequestFailure, requestFailureReason } = require('./request-failure.cjs');
const { runManualSync } = require('./manual-sync.cjs');
const { nextHeartbeatDelayMs, shouldClearBoundSession, sessionIdToAdopt } = require('./heartbeat-policy.cjs');
const { heartbeatWithAuthRecovery } = require('./heartbeat-auth-recovery.cjs');
const { nextBackoffCap, jitteredBackoff } = require('./retry-backoff.cjs');
const { SyncGate, retryDelayMs } = require('./sync-gate.cjs');
const { applySyncConfirmation } = require('./sync-confirmation.cjs');
const { SamplerController } = require('./sampler-controller.cjs');
const { DesktopSessionLifecycle, startupAuthorizationIntent } = require('./session-lifecycle.cjs');
const { shouldContinueForNewSession } = require('./session-shutdown.cjs');
const { updateInstallBlockReason } = require('./update-install-gate.cjs');
const { enableSignInStartup } = require('./windows-startup.cjs');
const { configureUserDataPath } = require('./user-data-path.cjs');
const { migrateSiblingProfile, importSiblingForRelaunch } = require('./profile-migration.cjs');
const { rotateCredentialAtomic } = require('./credential-rotation.cjs');
const { resolvePausedState, PausedAccounting } = require('./paused-accounting.cjs');
const { ConnectionHealth } = require('./connection-health.cjs');
const {
  sanitizeServerSummary,
  serverSummaryIsForToday,
  serverSummaryIsStale,
  shouldFetchServerSummary,
} = require('./server-summary.cjs');

const packagedMetadata = app.isPackaged
  ? JSON.parse(fs.readFileSync(path.join(app.getAppPath(), 'package.json'), 'utf8'))
  : null;
let preReadyProfileMigration = null;
if (packagedMetadata) {
  const configuredUserDataPath = configureUserDataPath(app, packagedMetadata.eevBuildMode);
  // Import a sibling profile's pairing BEFORE app-ready: safeStorage is
  // Chromium OSCrypt whose key lives in the profile "Local State" file,
  // so the sibling Local State + credential must be in place before
  // Chromium initialises OSCrypt, or the imported credential can never
  // decrypt ("Not paired — could not be decrypted", live 2026-12-14).
  try {
    preReadyProfileMigration = migrateSiblingProfile({ userDataPath: configuredUserDataPath });
  } catch { preReadyProfileMigration = null; }
}

const OFFLINE_WINDOW_MS = 5 * 60 * 1000;
const configuredHeartbeatSeconds = Number(process.env.EEV_DESKTOP_HEARTBEAT_SECONDS || 15);
const heartbeatIntervalMs = Math.max(10, Math.min(60,
  Number.isFinite(configuredHeartbeatSeconds) && configuredHeartbeatSeconds > 0 ? configuredHeartbeatSeconds : 15)) * 1000;
const WAITING_FOR_WORK_HEARTBEAT_MS = 15000;
const INITIAL_HEARTBEAT_RETRY_MS = 15000;
const MAX_HEARTBEAT_RETRY_MS = 300000;
const INITIAL_SYNC_RETRY_MS = 60000;
const MAX_SYNC_RETRY_MS = 600000;
// Keep batches comfortably below the server's 50-interval limit while reducing
// remote round-trips when several short intervals are waiting to sync.
const MAX_LEASE_BATCH_SIZE = 10;
const MAX_BATCHES_PER_SYNC = 10;
const ACTIVITY_SYNC_TIMEOUT_MS = 75000;
let windowRef;
let trayRef;
let store;
let engine;
let apiClient;
let credentialStore;
let credentials;
let sessionLifecycle;
let pairingLifecycle;
let deviceUuid;
let deviceUuidPath;
let heartbeatTimer;
let syncTimer;
// D6: one shared gate for every automatic activity flush (heartbeat,
// sync chain, state-flip) so backoff / 429 Retry-After cannot be
// bypassed by the 15s heartbeat.
const syncGate = new SyncGate({ initialMs: INITIAL_SYNC_RETRY_MS, maxMs: MAX_SYNC_RETRY_MS });
// D6: cap POSTs per flush well under the route throttle (30/min) so
// singleton decomposition of bad batches cannot 429-storm.
const MAX_SYNC_REQUESTS_PER_FLUSH = 25;
let heartbeatInFlight = false;
const connectionHealth = new ConnectionHealth();
let syncInFlight;
let heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
let syncRetryCapMs = INITIAL_SYNC_RETRY_MS;
let collectionPaused = false;
let networkState = 'offline';
// Connectivity label is fixed at interval start; checkpoint on every
// online/offline transition so the first slice of an outage is not
// mislabelled 'connected' (and vice versa after reconnect).
function setNetworkState(next) {
  if (networkState === next) return;
  engine?.checkpoint('network_checkpoint');
  networkState = next;
}

let handoffRetrying = false;
let lastMessage = '';
let idleThresholdSeconds = DEFAULT_IDLE_THRESHOLD_SECONDS;
let idleThresholdConfirmed = false;
// Default to the company business timezone until the server supplies its
// configured zone on heartbeat — never the laptop's system timezone.
let businessTimeZone = DEFAULT_BUSINESS_TIME_ZONE;
let businessTimeZoneConfirmed = false;
let currentBusinessDayBounds = businessDayBounds(new Date(), businessTimeZone);
let sampleIntervalSeconds = 2;
let configuredApiBaseUrl = '';
let lastIdleSeconds = null;
let lastServerWorkState = 'unknown';
// Exact lease decision from the last heartbeat. These used to be
// discarded (only work_state was kept), so the companion could not
// tell not-clocked-in from WFH/location/clock-skew refusals and
// paused time had no named bucket (2026-12-14 paused-idle video).
let lastAuthorizationReasonCode = null;
let lastAuthorizationMessage = null;
let lastAuthorizationNextAction = null;
let lastAttendanceSessionId = null;
let lastWorkStateSinceUtc = null;
let pausedTracker = null;
let locationSampleRequired = false;
let locationSharingEnabled = false;
let latestLocationSample = null;
let locationCaptureStatus = 'not_requested';
let settingsPath;
let shutdownPromise;
let allowQuit = false;
let pendingUpdateInstall = false;
let updateState = { status: 'unavailable', version: null, percent: null };
let reviewBuild = false;
let buildMode = 'development';
let profileDirectoryName = null;
let credentialLoadStatus = null;
let unpairedReason = null;
let profileMigration = null;
let reviewBuildStatus = 'review';
let leaseExpiryTimer;
// Server today-summary (dashboard Activity Breakdown) — the single
// source of truth for companion KPI cards. Local todaySummary stats
// remain only as a labeled fallback + sync counts. Persisted in the
// settings file so a restart shows server totals immediately; a
// summary whose work_date is not the current business day, or that
// belongs to a different paired device, is discarded on load.
let serverSummary = null;
let serverSummaryFetchedAtUtc = null;
let serverSummaryFetchFailed = false;
let serverSummaryFetchInFlight = false;
let lastServerSummaryFetchAttemptMs = 0;
let sessionGeneration = 0;
let lastPublishAtMs = 0;
let publishTimer = null;
let lastTraySignature = '';
let lastRevokedWindowAtMs = 0;
const pendingDeepLinks = [];

function queueDeepLink(url) {
  if (!parseDeepLink(url)) return;
  if (!sessionLifecycle) {
    if (pendingDeepLinks.length < 5) pendingDeepLinks.push(url);
    return;
  }
  void handleDeepLink(url);
}

function showWindow() {
  if (!windowRef) return buildWindow();
  if (windowRef.isMinimized()) windowRef.restore();
  windowRef.show();
  windowRef.focus();
}

const protocolRegistration = registerProtocolHandling(app, {
  onDeepLink: queueDeepLink,
  onActivate: showWindow,
});
if (!protocolRegistration.primary) app.quit();
if (protocolRegistration.initialLink) queueDeepLink(protocolRegistration.initialLink);

function isTrustedRenderer(event) {
  return windowRef !== undefined && event.sender === windowRef.webContents
    && event.senderFrame?.url === windowRef.webContents.getURL();
}

function utcMicros(value) {
  return new Date(value).toISOString().replace(/\.(\d{3})Z$/, (_match, millis) => `.${millis}000Z`);
}

function resolveApiBaseUrl() {
  let baseUrl = process.env.EEV_API_BASE_URL;
  if (app.isPackaged) {
    baseUrl = packagedMetadata?.eevApiBaseUrl;
  } else {
    baseUrl = baseUrl || configuredApiBaseUrl || 'http://127.0.0.1:8000';
  }
  return baseUrl;
}

function resolveEmployeePortalUrl() {
  return resolvePortalUrl(resolveApiBaseUrl(), { packaged: app.isPackaged });
}

function api() {
  if (!apiClient) {
    let baseUrl = resolveApiBaseUrl();
    let allowLoopbackHttp = !app.isPackaged || process.env.EEV_ALLOW_LOOPBACK_HTTP === '1' || process.env.EEV_DESKTOP_ALLOW_LOOPBACK_HTTP === 'true';
    if (app.isPackaged) {
      baseUrl = packagedMetadata?.eevApiBaseUrl;
      allowLoopbackHttp = packagedMetadata?.eevBuildMode === 'review';
    }
    // Use Chromium's network stack so desktop API requests honor Windows
    // system proxy/PAC settings just like the signed-in portal browser.
    apiClient = new DesktopApiClient(baseUrl, {
      allowLoopbackHttp,
      fetchImpl: (input, init) => net.fetch(input, init),
    });
  }
  return apiClient;
}

function refreshBusinessDayBounds(now = new Date()) {
  const currentStartMs = Date.parse(currentBusinessDayBounds.startUtc);
  const currentEndMs = Date.parse(currentBusinessDayBounds.endUtc);
  if (!Number.isFinite(currentStartMs) || !Number.isFinite(currentEndMs)
    || currentEndMs <= currentStartMs || now.getTime() >= currentEndMs) {
    currentBusinessDayBounds = businessDayBounds(now, businessTimeZone);
  }
}

function credentialLoadReason(load, migration) {
  const backupNote = load?.backupPath
    ? ' Your saved activity on this computer is safe.'
    : '';
  const migrationNote = migration?.migrated
    ? ' An older E2V setup was found on this computer but could not be used.'
    : '';
  switch (load?.status) {
    case 'corrupt':
      return `The saved E2V setup on this computer is damaged, so this computer shows Not paired.${backupNote} Next step: click “Open portal to pair”, sign in, and click Connect E2V Desktop in the portal.`;
    case 'decrypt_failed':
      return `E2V was set up under a different Windows user on this computer, so it shows Not paired here.${backupNote} Sign in to Windows with that user, or click “Open portal to pair” and connect again from the portal.`;
    case 'version_mismatch':
      return `The saved E2V setup is from an older version and cannot be used, so this computer shows Not paired.${backupNote} Next step: click “Open portal to pair”, sign in, and click Connect E2V Desktop in the portal.`;
    case 'encryption_unavailable':
      return 'Windows could not protect the saved E2V setup, so this computer shows Not paired. Restart E2V and try once; if it repeats, inform Admin/HR.';
    default:
      return `This computer is not set up yet, so it shows Not paired.${migrationNote} Next step: click “Open portal to pair”, sign in to the portal, and click Connect E2V Desktop there. This is a one-time setup.`;
  }
}

function snapshot() {
  refreshBusinessDayBounds();
  // Midnight rollover while running: yesterday's server totals must
  // never be shown as today's. Drop them; the next heartbeat fetch
  // (throttled) repopulates today's, and cards show the labeled
  // local-only fallback until then.
  if (serverSummary && !serverSummaryIsForToday(serverSummary, new Date(), businessTimeZone)) {
    serverSummary = null;
    serverSummaryFetchedAtUtc = null;
  }
  const status = engine?.status() ?? { tracking: false, eligible: false, suspended: false, screenLocked: false, state: null };
  let resolvedUrl = '';
  try { resolvedUrl = resolveApiBaseUrl() || ''; } catch { resolvedUrl = ''; }
  return {
    ...status,
    // Always show the installed companion version in the UI: without it an
    // employee (or support) cannot tell an old installer from the current
    // one when totals/status look stale (2026-12-14 v6-vs-v7 confusion).
    appVersion: typeof app.getVersion === 'function' ? app.getVersion() : null,
    // Build mode + profile folder NAME only (never the full user path), so
    // support can tell production from a review profile at a glance.
    buildMode,
    profileDirectory: profileDirectoryName,
    credentialLoadStatus,
    unpairedReason: credentials?.accessToken ? null : unpairedReason,
    profileMigration: profileMigration
      ? { migrated: profileMigration.migrated, sourceProfile: profileMigration.sourceProfile, copiedFiles: profileMigration.copiedFiles }
      : null,
    paired: Boolean(credentials?.accessToken),
    credentialEncryptionAvailable: credentialStore?.available() === true,
    deviceUuid,
    deviceId: credentials?.deviceId ?? null,
    sessionBound: Number.isInteger(credentials?.systemAccessSessionId),
    handoffRetrying,
    networkState,
    ...connectionHealth.snapshot(),
    collectionPaused,
    idleThresholdSeconds,
    idleThresholdConfirmed,
    sampleIntervalSeconds,
    currentIdleSeconds: lastIdleSeconds,
    inputState: classifyInactivity(lastIdleSeconds, idleThresholdSeconds, {
      screenLocked: status.screenLocked,
      suspended: status.suspended,
    }),
    serverWorkState: lastServerWorkState,
    authorizationReasonCode: lastAuthorizationReasonCode,
    authorizationMessage: lastAuthorizationMessage,
    authorizationNextAction: lastAuthorizationNextAction,
    attendanceSessionId: lastAttendanceSessionId,
    workStateSinceUtc: lastWorkStateSinceUtc,
    // Named paused buckets for today (IST business day) with the
    // current paused state, exact reason and next action. Dashboard
    // bucket names match the server summary (break / non-system /
    // unknown-or-unverified); outside a session paused time is
    // explicitly not counted, with the reason.
    paused: pausedTracker
      ? pausedTracker.summary(
        Date.parse(currentBusinessDayBounds.startUtc),
        Date.parse(currentBusinessDayBounds.endUtc),
        Date.now(),
      )
      : null,
    locationSampleRequired,
    locationSharingEnabled,
    locationCaptureStatus,
    apiBaseUrl: resolvedUrl,
    portalUrl: resolveEmployeePortalUrl(),
    isPackaged: app.isPackaged,
    stats: store?.todaySummary(currentBusinessDayBounds.startUtc, currentBusinessDayBounds.endUtc, idleThresholdSeconds, sampleIntervalSeconds) ?? {
      activeSeconds: 0,
      idleSeconds: 0,
      unverifiedSeconds: 0,
      pendingCount: 0,
      syncedCount: 0,
      rejectedCount: 0,
      rejectedSeconds: 0,
      productivityPercent: null,
    },
    // Dashboard-identical KPI totals from the server (null until the
    // first successful fetch, or when unpaired — another employee's
    // totals must never show on this computer). pendingDelta is the
    // locally recorded, not-yet-synced time shown as a separate
    // labeled line, never merged into the server numbers.
    serverSummary: credentials?.accessToken ? serverSummary : null,
    serverSummaryFetchedAtUtc: credentials?.accessToken ? serverSummaryFetchedAtUtc : null,
    serverSummaryStale: serverSummaryIsStale({
      fetchedAtUtc: serverSummaryFetchedAtUtc,
      fetchFailed: serverSummaryFetchFailed,
    }),
    pendingDelta: store?.pendingSummary(currentBusinessDayBounds.startUtc, currentBusinessDayBounds.endUtc)
      ?? { activeSeconds: 0, idleSeconds: 0, unverifiedSeconds: 0, count: 0 },
    lastMessage,
    update: { ...updateState },
    recentIntervals: store?.recent(20) ?? [],
  };
}

function resetAuthorizationState() {
  lastServerWorkState = 'unknown';
  lastAuthorizationReasonCode = null;
  lastAuthorizationMessage = null;
  lastAuthorizationNextAction = null;
  lastAttendanceSessionId = null;
  lastWorkStateSinceUtc = null;
}

function observePaused(nowMs = Date.now()) {
  if (!pausedTracker) return;
  const status = engine?.status() ?? { eligible: false, suspended: false, screenLocked: false };
  const state = resolvePausedState({
    paired: Boolean(credentials?.accessToken),
    sessionBound: Number.isInteger(credentials?.systemAccessSessionId),
    eligible: status.eligible === true,
    collectionPaused,
    networkState,
    serverWorkState: lastServerWorkState,
    authorizationReasonCode: lastAuthorizationReasonCode,
    authorizationMessage: lastAuthorizationMessage,
    authorizationNextAction: lastAuthorizationNextAction,
    attendanceSessionId: lastAttendanceSessionId,
    screenLocked: status.screenLocked === true,
    suspended: status.suspended === true,
  });
  // Only server-derived session buckets may backdate to the state
  // start the heartbeat reports (break/mode start); a local pause or
  // a disconnect starts when it actually happened on this computer.
  const sinceMs = state && ['break', 'non_system_work', 'lease_not_issued'].includes(state.bucket)
    && typeof lastWorkStateSinceUtc === 'string'
    ? Date.parse(lastWorkStateSinceUtc)
    : null;
  pausedTracker.observe(state, nowMs, { sinceMs: Number.isFinite(sinceMs) ? sinceMs : null });
}

function publish({ force = false } = {}) {
  // Heating fix (2026-12-16 seniors report): sample() runs every 2s for
  // idle accuracy, but a full snapshot (SQLite day scan + IPC + renderer
  // DOM rebuild + tray menu rebuild) every 2s kept CPU/GPU busy all day,
  // even hidden/unpaired. Coalesce publishes: at most every 5s visible,
  // every 30s hidden. Paused-state observation still runs on every call
  // (its DB touch is throttled inside PausedAccounting).
  observePaused();
  const now = Date.now();
  const visible = windowRef && !windowRef.isDestroyed() && windowRef.isVisible();
  const minGapMs = visible ? 5000 : 30000;
  if (!force && now - lastPublishAtMs < minGapMs) {
    if (!publishTimer) {
      publishTimer = setTimeout(() => { publishTimer = null; publish({ force: true }); },
        Math.max(250, minGapMs - (now - lastPublishAtMs)));
      publishTimer.unref?.();
    }
    return;
  }
  if (publishTimer) { clearTimeout(publishTimer); publishTimer = null; }
  lastPublishAtMs = now;
  if (windowRef && !windowRef.isDestroyed()) windowRef.webContents.send('desktop:status', snapshot());
  updateTray();
}

function saveCredentials(value = credentials) {
  if (value) credentialStore.save(value);
}

let lastSettingsJson = null;
function saveSettings() {
  if (!settingsPath) return;
  const serialized = JSON.stringify({
    sampleIntervalSeconds,
    // Persist the business timezone only once the server has supplied it;
    // saving the startup default would freeze a guess as if confirmed.
    ...(businessTimeZoneConfirmed ? { businessTimeZone, businessTimeZoneConfirmed: true } : {}),
    ...(configuredApiBaseUrl ? { apiBaseUrl: configuredApiBaseUrl } : {}),
    // Last server today-summary, bound to the paired device so a
    // different employee pairing this computer later never inherits
    // these totals. No credential material is stored here.
    ...(serverSummary ? {
      serverSummary,
      serverSummaryFetchedAtUtc,
      serverSummaryDeviceId: credentials?.deviceId ?? null,
    } : {}),
  });
  // D2: the summary fetch called this every ~30s even when nothing
  // changed; skip the disk write when the content is identical.
  if (serialized === lastSettingsJson) return;
  lastSettingsJson = serialized;
  fs.writeFileSync(settingsPath, serialized, { mode: 0o600 });
}

function clearServerSummary() {
  serverSummary = null;
  serverSummaryFetchedAtUtc = null;
  serverSummaryFetchFailed = false;
  lastServerSummaryFetchAttemptMs = 0;
  saveSettings();
}

/**
 * Refresh the server today-summary. Called after a successful
 * heartbeat (throttled to at most every 30s) and forced after a
 * successful pending-sync flush so companion and dashboard converge
 * immediately after sync. A fetch failure NEVER affects heartbeat
 * health or connection state: it is caught silently, the last good
 * summary stays on the cards, and snapshot() marks it stale.
 */
async function fetchServerSummary({ force = false } = {}) {
  if (!credentials?.accessToken || serverSummaryFetchInFlight) return;
  if (!shouldFetchServerSummary({ lastAttemptMs: lastServerSummaryFetchAttemptMs, force })) return;
  serverSummaryFetchInFlight = true;
  lastServerSummaryFetchAttemptMs = Date.now();
  const accessToken = credentials.accessToken;
  const deviceId = credentials.deviceId;
  try {
    const summary = sanitizeServerSummary(await api().todaySummary(accessToken));
    // Revoked/re-paired while the request was in flight: these totals
    // belong to the previous pairing and must not be shown or saved.
    if (credentials?.accessToken !== accessToken || credentials?.deviceId !== deviceId) return;
    if (!summary || !serverSummaryIsForToday(summary, new Date(), businessTimeZone)) {
      serverSummaryFetchFailed = true;
      return;
    }
    serverSummary = summary;
    serverSummaryFetchedAtUtc = new Date().toISOString();
    serverSummaryFetchFailed = false;
    saveSettings();
    publish();
  } catch {
    if (credentials?.accessToken === accessToken) serverSummaryFetchFailed = true;
  } finally {
    serverSummaryFetchInFlight = false;
  }
}

function validLease(lease, deviceId, { allowExpired = false } = {}) {
  if (!lease || Number(lease.device_id) !== Number(deviceId)
    || !Number.isInteger(Number(lease.employee_id))
    || !Number.isInteger(Number(lease.system_access_session_id))
    || !Number.isInteger(Number(lease.attendance_session_id))
    || !Number.isInteger(Number(lease.attendance_day_id))
    || !Number.isInteger(Number(lease.work_mode_interval_id))
    || typeof lease.lease_id !== 'string' || typeof lease.signature !== 'string') return false;
  const issued = Date.parse(lease.issued_at_utc);
  const expires = Date.parse(lease.expires_at_utc);
  const now = Date.now();
  // An expired stored lease may still identify the last server-authorized
  // System Work session for offline continuation after a restart, bounded
  // by the server's 24h sync-age limit. A fresh lease from the server
  // must always be unexpired.
  const expiryUsable = expires > now
    || (allowExpired && issued >= now - 24 * 60 * 60 * 1000);
  return Number.isFinite(issued) && Number.isFinite(expires)
    && issued <= now + 30_000
    && expiryUsable
    && expires > issued
    && expires - issued <= OFFLINE_WINDOW_MS;
}

function applyLease(lease, { allowExpiredLease = false } = {}) {
  if (!credentials || !validLease(lease, credentials.deviceId, { allowExpired: allowExpiredLease })
    || Number(lease.system_access_session_id) !== Number(credentials.systemAccessSessionId)
    || Number(lease.employee_id) !== Number(credentials.employeeId)) {
    // D2: only rewrite the credential file when a stored lease is
    // actually being cleared, not on every invalid heartbeat.
    if (credentials?.offlineAuthorization) {
      credentials.offlineAuthorization = null;
      saveCredentials();
    }
    engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
    return false;
  }
  // D1/D2: the server now returns a stable lease until near expiry,
  // and even a renewed lease only needs persisting when its identity
  // changed — never encrypt+write+rename on every heartbeat.
  if (credentials.offlineAuthorization?.lease_id !== lease.lease_id
    || credentials.offlineAuthorization?.signature !== lease.signature) {
    credentials.offlineAuthorization = lease;
    saveCredentials();
  }
  engine.setEligibility({
    authorized: !collectionPaused,
    connected: true,
    workMode: 'SYSTEM_WORK',
    sessionId: String(lease.attendance_session_id),
    authorization: {
      serverSessionId: String(lease.attendance_session_id),
      attendanceDayId: String(lease.attendance_day_id),
      workModeIntervalId: String(lease.work_mode_interval_id),
      offlineLease: lease,
    },
    allowExpiredLease,
  });
  scheduleLeaseExpiry(lease);
  return !collectionPaused;
}

function applyStoredLease() {
  const lease = credentials?.offlineAuthorization;
  // Restart during an outage: resume local collection under the last
  // server authorization (even if its 5-minute window lapsed while the
  // app was closed) instead of waiting for the server to return.
  if (validLease(lease, credentials?.deviceId, { allowExpired: true })) {
    return applyLease(lease, { allowExpiredLease: true });
  }
  if (credentials && lease) {
    credentials.offlineAuthorization = null;
    saveCredentials();
  }
  engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
  return false;
}

function sample() {
  if (!engine) return;
  let state = 'unknown';
  lastIdleSeconds = null;
  try {
    const idleTimeSeconds = powerMonitor.getSystemIdleTime();
    lastIdleSeconds = Number.isFinite(idleTimeSeconds) && idleTimeSeconds >= 0
      ? Math.floor(idleTimeSeconds) : null;
    const lockCheck = powerMonitor.getSystemIdleState(idleThresholdSeconds);
    // Reconcile lock state from the poll, not only lock/unlock events: a
    // missed unlock event — or a screensaver, which getSystemIdleState
    // reports as 'locked' but whose exit fires no unlock event — used to
    // leave screenLocked stuck true and idle at 0 while the screen was
    // ON and untouched for 5+ minutes. While locked, classify by OS idle
    // age so no-input time still becomes retroactive idle.
    engine.setScreenLocked(lockCheck === 'locked');
    // Same trap for suspend: this sample executing with a finite OS idle
    // age proves the machine is awake, so a missed resume event must not
    // keep classifyInactivity returning 'unknown' (idle 0) forever.
    if (engine.suspended && lastIdleSeconds !== null) engine.resume();
    state = classifyInactivity(lastIdleSeconds, idleThresholdSeconds, {
      screenLocked: engine.screenLocked,
      suspended: engine.suspended,
    });
  } catch {
    state = 'unknown';
  }
  if (collectionPaused || !engine.eligibility) {
    publish();
    return;
  }
  const wall = new Date();
  const monotonicMs = Number(process.hrtime.bigint() / 1_000_000n);
  // A heartbeat checkpoint may have closed the open interval just before
  // this sample; lastState still holds the classified state, and the
  // retroactive-idle transition depends on it (overnight audit 2026-12-14:
  // without this, a crossing sample right after a checkpoint counted the
  // full ~301s idle window as active).
  const previousState = engine.activeInterval?.state ?? engine.lastState ?? null;
  const transitionAtMs = estimateClassificationTransitionMs({
    previousState,
    nextState: state,
    sampledAtMs: wall.getTime(),
    idleSeconds: lastIdleSeconds,
    thresholdSeconds: idleThresholdSeconds,
    previousSampleAtMs: engine.lastSample?.wall?.getTime(),
  });
  const nextStatus = engine.sample(state, wall, monotonicMs, new Date(transitionAtMs ?? wall.getTime()));
  if (previousState && previousState !== nextStatus.state && credentials?.accessToken) {
    setTimeout(() => { void flushPending().then(publish).catch(() => {}); }, 250);
  }
  publish();
}

const sampler = new SamplerController({ sample });
function resetSampler() {
  // Heating fix: heartbeat success used to reset the sampler (clear +
  // recreate + immediate sample/publish) every 15s. Only rebuild when
  // the interval actually changed or no timer is running. The
  // controller nulls its handle on stop (D5), so ensure() after an
  // aborted quit genuinely restarts sampling.
  sampler.ensure(sampleIntervalSeconds);
}

function buildWindow() {
  windowRef = new BrowserWindow({
    width: 900,
    height: 760,
    minWidth: 720,
    minHeight: 620,
    show: false,
    backgroundColor: '#f4f6f8',
    webPreferences: {
      preload: path.join(__dirname, 'preload.js'),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      backgroundThrottling: true,
      webviewTag: false,
    },
  });
  windowRef.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
  session.defaultSession.setPermissionRequestHandler((webContents, permission, callback) => {
    const trusted = windowRef !== undefined && webContents === windowRef.webContents
      && webContents.getURL() === windowRef.webContents.getURL();
    callback(permission === 'geolocation' && trusted && locationSampleRequired && locationSharingEnabled);
  });
  session.defaultSession.setPermissionCheckHandler((webContents, permission) => {
    if (permission !== 'geolocation') return false;
    return windowRef !== undefined && webContents === windowRef.webContents
      && locationSampleRequired && locationSharingEnabled;
  });
  windowRef.webContents.on('will-navigate', (event, url) => {
    if (url !== windowRef.webContents.getURL()) event.preventDefault();
  });
  windowRef.webContents.on('will-redirect', (event) => event.preventDefault());
  windowRef.once('ready-to-show', () => windowRef.show());
  windowRef.on('close', (event) => {
    if (!allowQuit) {
      event.preventDefault();
      windowRef.hide();
    }
  });
  windowRef.on('closed', () => { windowRef = undefined; });
  windowRef.loadFile(path.join(__dirname, 'index.html'));
}

function trayStatus() {
  const status = engine?.status();
  if (status?.tracking) return status.state === 'idle' ? 'Tracking: no input observed' : 'Tracking: input observed';
  if (status?.suspended) return 'Paused: system suspended';
  if (status?.screenLocked) return 'Screen locked: idle tracking continues';
  return credentials?.accessToken ? 'Paused: awaiting server authorization' : 'Not paired';
}

function updateTray() {
  if (!trayRef) return;
  const label = trayStatus();
  const signature = `${label}|${collectionPaused}|${Boolean(credentials?.accessToken)}`;
  if (signature === lastTraySignature) return;
  lastTraySignature = signature;
  trayRef.setToolTip(`E2V Workforce — ${label}`);
  trayRef.setContextMenu(Menu.buildFromTemplate([
    { label, enabled: false },
    { type: 'separator' },
    { label: 'Open companion', click: showWindow },
    {
      label: collectionPaused ? 'Resume collection' : 'Pause collection',
      enabled: Boolean(credentials?.accessToken),
      click: () => {
        collectionPaused = !collectionPaused;
        if (collectionPaused) engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
        else scheduleHeartbeat(0);
        lastMessage = collectionPaused ? 'Collection paused by the employee.' : 'Checking current server authorization.';
        publish();
      },
    },
    { type: 'separator' },
    { label: 'Quit', click: () => { void requestQuit('user_quit'); } },
  ]));
}

function buildTray() {
  if (trayRef) return;
  trayRef = new Tray(nativeImage.createFromPath(path.join(__dirname, 'tray-icon.png')));
  trayRef.on('click', showWindow);
  updateTray();
}

function requestQuit(reason = 'application_exit', { clearSession = false } = {}) {
  if (shutdownPromise) return shutdownPromise;
  const closingGeneration = sessionGeneration;
  shutdownPromise = (async () => {
    sampler.stop();
    if (heartbeatTimer) clearTimeout(heartbeatTimer);
    if (syncTimer) clearTimeout(syncTimer);
    if (leaseExpiryTimer) clearTimeout(leaseExpiryTimer);

    if (engine?.activeInterval && engine.lastSample?.wall) {
      engine.stop(engine.lastSample.wall, reason);
    }
    pausedTracker?.closeCurrent(Date.now());
    if (engine) {
      engine.eligibility = null;
      engine.lastSample = null;
    }

    if (clearSession && credentials) {
      credentials.employeeId = null;
      credentials.systemAccessSessionId = null;
      credentials.sessionRef = null;
      credentials.offlineAuthorization = null;
      try { saveCredentials(); } catch {}
    }

    try { await flushPending({ maxBatches: 1, timeoutMs: 8000, force: true }); } catch {}
    if (shouldContinueForNewSession(closingGeneration, sessionGeneration, Number.isInteger(credentials?.systemAccessSessionId))) {
      pendingUpdateInstall = false;
      shutdownPromise = undefined;
      // D5: the quit was aborted by a new portal session — restart
      // EVERYTHING the quit path stopped, sampler first. Without this
      // sampling never resumed (silent tracking stop).
      resetSampler();
      if (credentials?.offlineAuthorization) scheduleLeaseExpiry(credentials.offlineAuthorization);
      scheduleSync();
      scheduleHeartbeat(0);
      publish({ force: true });
      return;
    }
    if (store && store.pendingBatches(MAX_LEASE_BATCH_SIZE).length > 0) {
      lastMessage = 'Some activity remains safely stored on this computer and will retry after the next authorized session.';
    }
    try { store?.close(); } catch {}
    store = undefined;
    if (trayRef) {
      trayRef.destroy();
      trayRef = undefined;
    }
    allowQuit = true;
    if (pendingUpdateInstall) {
      pendingUpdateInstall = false;
      autoUpdater.quitAndInstall(false, true);
    } else app.quit();
  })();

  return shutdownPromise;
}

function clearLocalAuthorization(reason) {
  engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
  resetAuthorizationState();
  locationSharingEnabled = false;
  locationSampleRequired = false;
  latestLocationSample = null;
  locationCaptureStatus = 'not_requested';
  credentials = null;
  // The previous employee's server totals must not survive an
  // unpair/revoke, in memory or in the persisted settings file.
  clearServerSummary();
  credentialStore.clear();
  credentialLoadStatus = 'missing';
  unpairedReason = reason
    || 'E2V was disconnected on this computer, so it shows Not paired. Your saved activity here is safe. Next step: click “Open portal to pair”, sign in, and click Connect E2V Desktop in the portal.';
  lastMessage = unpairedReason;
  publish();
}

// Revoked/rejected authorization (2026-12-14): NEVER quit the app. The
// window stays open showing Not paired with the exact reason and the
// re-pair next step, so the employee can pair again immediately instead
// of the companion silently disappearing.
function handleAuthorizationRevoked() {
  clearLocalAuthorization('This computer was disconnected from your account (for example, E2V was connected on another computer, or Admin removed it), so it now shows Not paired. Your saved activity stays on this computer. Next step: click “Open portal to pair”, sign in, and click Connect E2V Desktop in the portal to use this computer again.');
  // Heating/flap fix: do not pop the window on every revocation retry;
  // at most once an hour. Tray + status still show the exact reason.
  if (Date.now() - lastRevokedWindowAtMs > 60 * 60 * 1000) {
    lastRevokedWindowAtMs = Date.now();
    showWindow();
  }
  publish({ force: true });
}

function clearBoundSession() {
  engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
  resetAuthorizationState();
  locationSharingEnabled = false;
  locationSampleRequired = false;
  latestLocationSample = null;
  locationCaptureStatus = 'not_requested';
  if (!credentials) return;
  credentials.employeeId = null;
  credentials.systemAccessSessionId = null;
  credentials.sessionRef = null;
  credentials.offlineAuthorization = null;
  saveCredentials();
}

function scheduleLeaseExpiry(lease) {
  if (leaseExpiryTimer) clearTimeout(leaseExpiryTimer);
  const expiresAt = Date.parse(lease?.expires_at_utc ?? '');
  if (!Number.isFinite(expiresAt)) return;
  const leaseId = lease.lease_id;
  leaseExpiryTimer = setTimeout(() => {
    if (credentials?.offlineAuthorization?.lease_id !== leaseId || Date.now() < expiresAt) return;
    // Tracking continuity (2026-12-13): lease expiry NEVER quits the app
    // or stops local collection. The engine keeps recording under the
    // last server authorization; records are durable locally and sync
    // when the heartbeat reconnects. The stored lease is kept as the
    // identity evidence for those buffered intervals.
    setNetworkState('offline');
    lastMessage = 'Connection to the HRMS is interrupted. E2V keeps recording locally and will sync automatically when the connection returns.';
    publish();
    scheduleHeartbeat(0);
  }, Math.max(0, expiresAt - Date.now() + 25));
}

async function handleDeepLink(url) {
  const intent = parseDeepLink(url);
  if (!intent || !sessionLifecycle) return;
  if (intent.type !== 'end') showWindow();
  if (intent.type === 'pair') {
    return pairFromDeepLink(intent);
  }
  try {
    const result = await sessionLifecycle.handle(url);
    if (result.status === 'started') {
      handoffRetrying = false;
      setNetworkState('online');
      lastMessage = 'Connected to your portal account. Clock in and select System Work to start tracking.';
      publish();
      try {
        await heartbeatNow();
        heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
        scheduleHeartbeat(nextHeartbeatDelay());
      } catch {
        heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
        scheduleHeartbeat(jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS));
      }
      return;
    }
    if (result.status === 'retrying') {
      handoffRetrying = true;
      lastMessage = 'The portal link could not be confirmed yet. E2V is keeping this device paired and will retry automatically; keep the portal and companion open.';
      scheduleHeartbeat(INITIAL_HEARTBEAT_RETRY_MS);
    }
    if (result.status === 'not_paired') lastMessage = 'This computer is not set up yet. In the portal, click Connect E2V Desktop to set it up (one time).';
    else if (result.status === 'session_mismatch') lastMessage = 'That sign-out was for a different browser, so nothing changed here.';
    else if (result.status === 'ended') lastMessage = 'You signed out of the portal. Any unsynced activity stays saved on this computer.';
    else if (result.status === 'duplicate') lastMessage = 'Already connected — nothing more to do.';
    else if (result.status !== 'retrying') lastMessage = 'That connect link has expired or was already used. Keep the portal open and click Connect E2V Desktop again.';
    publish();
  } catch (error) {
    handoffRetrying = isRetryableRequestFailure(error);
    lastMessage = handoffRetrying
      ? `The portal link could not be confirmed because ${requestFailureReason(error)}. E2V will retry automatically; keep the portal and companion open.`
      : 'That connect link has expired or was already used. Keep the signed-in portal open and click Connect E2V Desktop again.';
    scheduleHeartbeat(INITIAL_HEARTBEAT_RETRY_MS);
    publish();
  }
}

function pairingFailureMessage(result = {}) {
  switch (result.reason) {
    case 'link_expired_or_used':
      return 'This connect link has expired or was already used. Go back to the portal and click Connect E2V Desktop again — a fresh link is created automatically.';
    case 'enrollment_rejected':
      return 'Setup was not accepted for this account. Check you are signed in to the portal with your own employee account, then click Connect E2V Desktop again. If it repeats, inform Admin/HR.';
    case 'api_endpoint_missing':
      return 'E2V could not reach the setup service. Check your internet and click Connect E2V Desktop in the portal again. If it repeats, inform Admin/HR — this is not something you can fix on this computer.';
    case 'pairing_conflict':
      return 'E2V is already set up for this account or computer. If you want to use this computer, click Connect E2V Desktop in the portal and choose Pair this device. If it repeats, inform Admin/HR.';
    case 'https_required': {
      let localLoopback = false;
      try { localLoopback = ['localhost', '127.0.0.1', '[::1]'].includes(new URL(resolveApiBaseUrl()).hostname); } catch {}
      return localLoopback
        ? 'Local API blocked pairing over HTTP. Set APP_ENV=local and EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true in the Laravel .env, run php artisan config:clear, and restart Laravel.'
        : 'Pairing requires an HTTPS HRMS API URL. Set the HRMS Server URL to the secure https:// address.';
    }
    case 'rate_limited':
      return `Too many setup tries in a short time. Wait ${Math.max(1, Number(result.retryAfterSeconds) || 60)} seconds, then click Connect E2V Desktop in the portal once.`;
    case 'server_error':
      return 'Setup could not finish because of a server problem. Wait a minute and click Connect E2V Desktop in the portal again. If it repeats, inform Admin/HR.';
    case 'invalid_server_response':
      return 'Setup could not finish because of a server problem. Wait a minute and click Connect E2V Desktop in the portal again. If it repeats, inform Admin/HR.';
    case 'credential_storage_failed':
      return 'Windows could not save the E2V setup on this computer. Restart E2V, then click Connect E2V Desktop in the portal again. If it repeats, inform Admin/HR.';
    case 'network_timeout':
      return 'The portal did not respond in time. Check your internet, then click Connect E2V Desktop in the portal again.';
    case 'network_error': {
      let apiUrl = 'the configured HRMS Server URL';
      try { apiUrl = resolveApiBaseUrl(); } catch {}
      return 'E2V cannot reach the portal right now. Check your internet connection, then click Connect E2V Desktop in the portal again. If the portal website also does not open, inform Admin/HR.';
    }
    case 'invalid_link':
      return 'That link is incomplete or copied wrongly. Normally you do not need to paste anything — go to the portal and click Connect E2V Desktop. Only if the app does not open, use “Link not opening? Copy it” in the portal and paste the full link here.';
    case 'already_pairing':
      return 'Setup is already in progress. Please wait a few seconds for it to finish.';
    default:
      return 'Setup could not finish. Go to the portal and click Connect E2V Desktop again. If it repeats, inform Admin/HR.';
  }
}

async function pairFromDeepLink(intent) {
  const result = await pairingLifecycle.pair(intent.pairingCode, intent.clientDeviceUuid);
  if (result.status === 'paired') {
    // Fresh pairing: drop any totals cached for a previous device;
    // the heartbeat scheduled below fetches this employee's summary.
    clearServerSummary();
    unpairedReason = null;
    credentialLoadStatus = 'loaded';
    deviceUuid = intent.clientDeviceUuid;
    setNetworkState('online');
    lastMessage = 'This computer is now set up. Sign in to the portal with the same account, keep E2V open, then clock in and select System Work.';
    scheduleHeartbeat(0);
  } else if (result.status === 'already_paired') lastMessage = 'This computer is already set up for an account. To use a different account here, first click “Disconnect this computer” below, then connect from the portal.';
  else if (result.status === 'verification_unavailable') lastMessage = 'E2V could not confirm this computer right now. Check your internet and try Connect again from the portal. Your existing setup was kept safe.';
  else if (result.status === 'encryption_unavailable') lastMessage = 'Windows could not protect the E2V setup on this computer, so setup did not finish. Restart E2V and try once; if it repeats, inform Admin/HR.';
  else {
    lastMessage = pairingFailureMessage(result);
    if (!credentials?.accessToken) unpairedReason = lastMessage;
  }
  publish();
  return result;
}

function normalizeServerState(state) {
  if (state === 'active') return 'system_active';
  if (state === 'idle') return 'system_idle';
  return 'unknown';
}

async function flushPending({ maxBatches = MAX_BATCHES_PER_SYNC, timeoutMs = ACTIVITY_SYNC_TIMEOUT_MS, force = false } = {}) {
  if (!credentials?.accessToken) return 0;
  if (syncInFlight) return syncInFlight;
  // D6: automatic flushes (heartbeat q15s, sync chain, state-flip)
  // respect the shared backoff / Retry-After gate. Only explicit user
  // sync and the quit flush force past it.
  if (!syncGate.canFlush(Date.now(), { force })) return 0;
  syncInFlight = (async () => {
    let acknowledged = 0;
    let requestsUsed = 0;
    // Any server-confirmed row (fresh sync or retroactive-idle
    // reclassification) changes the dashboard totals, so the KPI
    // summary is force-refreshed once the flush finishes.
    let serverTotalsChanged = false;
    const batches = store.pendingBatches(MAX_LEASE_BATCH_SIZE).slice(0, maxBatches);
    // One bad interval must not permanently reject its whole batch
    // (overnight audit 2026-12-14): a 404/409/422 on a multi-row batch
    // retries every row as a singleton, and only rows the server rejects
    // individually are marked rejected. Legitimate records still sync.
    const sendBatch = async (rows) => {
      // D6 request budget: decomposition of bad batches must not emit
      // ~100 POSTs against the 30/min route throttle. Rows not sent
      // stay pending for the next flush — never marked rejected.
      if (requestsUsed >= MAX_SYNC_REQUESTS_PER_FLUSH) {
        const budgetError = new Error('Sync request budget reached for this flush.');
        budgetError.syncBudgetExhausted = true;
        throw budgetError;
      }
      requestsUsed += 1;
      const lease = JSON.parse(rows[0].offline_lease_json);
      // Retroactive idle (Dec 2026): already-synced rows flagged for
      // reclassify travel under the explicit `reclassifications` key — the
      // server only flips activity_state for flagged rows. An unflagged
      // flip in `intervals` is still a tampered replay (409). A batch
      // carries only one kind, but both keys are built so a mixed batch
      // stays correct; an empty list is omitted (the server requires at
      // least one of the two).
      const mapInterval = (row) => ({
        client_event_uuid: row.sync_id,
        activity_state: row.state === 'idle' ? 'system_idle' : 'system_active',
        connection_state: row.connectivity_state,
        started_at_utc: utcMicros(row.started_at_utc),
        ended_at_utc: utcMicros(row.ended_at_utc),
        ...(row.end_reason ? { end_reason: row.end_reason } : {}),
      });
      const pendingRows = rows.filter((row) => row.reclassify_pending !== 1);
      const reclassifyRows = rows.filter((row) => row.reclassify_pending === 1);
      let result;
      try {
        // Same auth recovery as heartbeat: one rotate + one retry before
        // a 401/403 is treated as revocation, so a transient token
        // problem cannot quit the companion and stop tracking.
        result = await heartbeatWithAuthRecovery({
          send: () => api().syncBatch(credentials.accessToken, {
            attendance_session_id: Number(rows[0].server_session_id),
            offline_lease: lease,
            ...(pendingRows.length > 0 ? { intervals: pendingRows.map(mapInterval) } : {}),
            ...(reclassifyRows.length > 0 ? { reclassifications: reclassifyRows.map(mapInterval) } : {}),
          }, timeoutMs),
          rotate: rotateCredential,
          onRevoked: async () => {
            handleAuthorizationRevoked();
          },
        });
      } catch (error) {
        if (error?.status === 404 || error?.status === 409 || error?.status === 422) {
          if (rows.length > 1) {
            let recovered = 0;
            for (const row of rows) recovered += await sendBatch([row]);
            return recovered;
          }
          store.markRejected(rows.map((row) => row.sync_id), error.code ? `[${error.code}] ${error.message}` : error.message);
          lastMessage = `${rows.length} activity record(s) were not accepted and are kept safely on this computer. Please inform your Team Lead/Admin so they can check — you do not need to re-enter anything.`;
          publish();
          // A definitively rejected row is progress (it leaves the
          // pending queue), so later batches are not starved (D4).
          return rows.length;
        }
        throw error;
      }
      // D4: clear the reclassify flag for EVERY confirmed id (a lost
      // reclassify response resends as duplicate) and count every
      // confirmed row as progress, not only newly-synced ones.
      const confirmation = applySyncConfirmation(store, rows, result);
      if (confirmation.progress > 0) serverTotalsChanged = true;
      return confirmation.progress;
    };
    let budgetExhausted = false;
    try {
      for (const [index, rows] of batches.entries()) {
        if (index > 0) await new Promise((resolve) => setTimeout(resolve, 2200));
        const progress = await sendBatch(rows);
        acknowledged += progress;
        if (progress === 0) break; // no progress: stop until next flush
      }
    } catch (error) {
      if (error?.syncBudgetExhausted) {
        budgetExhausted = true;
        // Budget spent decomposing bad batches: pause automatic
        // flushes briefly; remaining rows stay pending.
        syncGate.recordFailure({ retryAfterSeconds: 60 });
      } else {
        // D6: any flush failure (incl. 429) arms the shared gate with
        // backoff / Retry-After before the error propagates.
        syncGate.recordFailure(error);
        throw error;
      }
    }
    if (!budgetExhausted) syncGate.recordSuccess();
    if (serverTotalsChanged) void fetchServerSummary({ force: true });
    return acknowledged;
  })();
  try { return await syncInFlight; } finally { syncInFlight = undefined; }
}

async function rotateCredential() {
  if (!credentialStore.available()) throw new Error('Operating-system credential encryption is unavailable.');
  // Atomic: the new token enters memory only after the encrypted save
  // succeeds; a save failure keeps the old token and the caller's retry
  // state tries again on the next heartbeat cycle.
  await rotateCredentialAtomic({
    rotate: (token) => api().rotate(token),
    getCredentials: () => credentials,
    setCredentials: (value) => { credentials = value; },
    saveCredentials,
  });
}

async function rotateIfRequired() {
  const expiresAt = Date.parse(credentials?.credentialExpiresAtUtc ?? '');
  // Rotate only when under 24h remains. The credential lives 7 days, so
  // the old 7-day threshold rotated on EVERY heartbeat cycle (constant
  // token churn); a single failed rotation then wiped the credentials and
  // quit the app (2026-12-13).
  if (!Number.isFinite(expiresAt) || expiresAt - Date.now() > 24 * 60 * 60 * 1000) return;
  await rotateCredential();
}

async function heartbeatNow() {
  if (heartbeatInFlight || !credentials?.accessToken) return;
  heartbeatInFlight = true;
  try {
    const activityState = engine.activeInterval?.state ?? 'unknown';
    engine.checkpoint('heartbeat_checkpoint');
    try {
      await rotateIfRequired();
    } catch (error) {
      // A failed rotation must never kill the heartbeat or the app: the
      // current credential is still valid, and the next cycle retries the
      // rotation. A rotate 401 used to reach the catch below, which wiped
      // the device credentials and quit the app mid-session (2026-12-13).
      lastMessage = 'Desktop credential rotation failed; will retry. Heartbeat continues with the current credential.';
    }
    // Activity records are durable locally; their upload must not hold up the
    // lease/heartbeat that keeps the current System Work session authorized.
    const pendingSync = flushPending().catch(() => null);
    const sampleTime = Date.parse(latestLocationSample?.captured_at_utc ?? '');
    const locationSample = locationSharingEnabled && locationSampleRequired
      && Number.isFinite(sampleTime) && Date.now() - sampleTime <= 120_000
      ? latestLocationSample : null;
    const sentSessionId = credentials.systemAccessSessionId;
    // One rotate + one retry before any credential wipe: a transient
    // 401/403 must not quit the companion mid-session. Only a rejected
    // rotation or a still-rejected retry is genuine revocation.
    const response = await heartbeatWithAuthRecovery({
      send: () => api().heartbeat(
        credentials.accessToken,
        normalizeServerState(activityState),
        new Date().toISOString(),
        sentSessionId,
        { locationSharingEnabled, locationSample, appVersion: typeof app.getVersion === 'function' ? app.getVersion() : null },
      ),
      rotate: rotateCredential,
      onRevoked: async () => {
        handleAuthorizationRevoked();
      },
    });
    // Heartbeat succeeded: refresh the dashboard-identical KPI
    // totals (throttled inside; failure is silent and never affects
    // connection health — see fetchServerSummary).
    void fetchServerSummary();
    let handoffResult;
    try {
      handoffResult = await sessionLifecycle.retryPendingHandoff();
    } catch (error) {
      handoffResult = { status: 'failed', error };
    }
    if (handoffResult.status === 'none') {
      const pending = await tryConsumePendingHandoff(response, sessionLifecycle);
      handoffResult = pending.consumed ? { status: 'started' }
        : pending.retrying || (pending.error && isRetryableRequestFailure(pending.error))
          ? { status: 'retrying', error: pending.error }
          : pending.error ? { status: 'failed', error: pending.error } : { status: 'none' };
    }
    if (handoffResult.status === 'started') {
        handoffRetrying = false;
        connectionHealth.recordSuccess();
        setNetworkState('online');
        lastMessage = 'Desktop connected to the signed-in portal. Clock in and select System Work to start activity tracking.';
        publish();
        scheduleHeartbeat(0);
        return;
    }
    handoffRetrying = handoffResult.status === 'retrying'
      || (handoffResult.status === 'failed' && isRetryableRequestFailure(handoffResult.error));
    const handoffLinkFailed = handoffResult.status === 'failed';
    if (typeof response?.business_timezone === 'string') {
      try {
        const calculatedBounds = businessDayBounds(new Date(), response.business_timezone);
        const startMs = Date.parse(response.business_day_start_utc);
        const endMs = Date.parse(response.business_day_end_utc);
        if (!Number.isFinite(startMs) || !Number.isFinite(endMs) || endMs <= startMs
          || endMs - startMs < 20 * 60 * 60 * 1000 || endMs - startMs > 28 * 60 * 60 * 1000) {
          throw new Error('Invalid business-day bounds.');
        }
        const timezoneChanged = businessTimeZone !== response.business_timezone || !businessTimeZoneConfirmed;
        businessTimeZone = response.business_timezone;
        businessTimeZoneConfirmed = true;
        currentBusinessDayBounds = { startUtc: new Date(startMs).toISOString(), endUtc: new Date(endMs).toISOString() };
        if (timezoneChanged) saveSettings();
        if (Date.now() >= Date.parse(currentBusinessDayBounds.endUtc)) currentBusinessDayBounds = calculatedBounds;
      } catch {
        // Keep the last trusted business-day boundary if a server config is malformed.
      }
    }
    const serverIdleThreshold = Number(response?.idle_threshold_seconds);
    // Only the server policy range (60..3600s) may set the threshold; an
    // out-of-range value (e.g. milliseconds) would pin Idle at 0 for
    // hours. Keep the last trusted threshold in that case.
    const normalizedIdleThreshold = normalizeIdleThresholdSeconds(serverIdleThreshold, idleThresholdSeconds);
    if (normalizedIdleThreshold === serverIdleThreshold) idleThresholdConfirmed = true;
    if (normalizedIdleThreshold !== idleThresholdSeconds) {
      idleThresholdSeconds = normalizedIdleThreshold;
      resetSampler();
    }
    connectionHealth.recordSuccess();
    setNetworkState(response?.connection_state === 'online' ? 'online' : 'unknown');
    lastServerWorkState = response?.work_state ?? 'unknown';
    lastAuthorizationReasonCode = typeof response?.authorization_reason_code === 'string'
      ? response.authorization_reason_code : null;
    lastAuthorizationMessage = typeof response?.authorization_message === 'string'
      ? response.authorization_message : null;
    lastAuthorizationNextAction = typeof response?.authorization_next_action === 'string'
      ? response.authorization_next_action : null;
    lastAttendanceSessionId = Number.isInteger(response?.attendance_session_id)
      ? response.attendance_session_id : null;
    lastWorkStateSinceUtc = typeof response?.work_state_since_utc === 'string'
      ? response.work_state_since_utc : null;
    locationSampleRequired = response?.location_sample_required === true;
    if (!locationSampleRequired) {
      locationSharingEnabled = false;
      latestLocationSample = null;
      locationCaptureStatus = 'not_required';
    } else if (!locationSharingEnabled) {
      locationCaptureStatus = response?.location_status === 'not_provided' ? 'consent_required' : 'not_requested';
    } else {
      locationCaptureStatus = response?.location_status ?? (locationSample ? 'checking' : 'waiting_for_location');
      if (!locationSample) latestLocationSample = null;
    }
    const adoptedSessionId = sessionIdToAdopt(response?.system_access_session_id, credentials.systemAccessSessionId);
    if (adoptedSessionId !== null) {
      credentials.systemAccessSessionId = adoptedSessionId;
      saveCredentials();
    }
    if (shouldClearBoundSession({
      browserSessionActive: response?.browser_session_active,
      sentSessionId,
      currentSessionId: credentials.systemAccessSessionId,
      handoffRetrying,
      handoffLinkFailed,
    })) {
      clearBoundSession();
      lastMessage = 'The previous browser session ended or expired. This desktop stays paired and will reconnect when you sign in to the portal again; local records are preserved.';
      publish();
      return;
    }
    if (response?.authorized_for_collection === true && response.offline_authorization) {
      engine.checkpoint('authorization_renewal_checkpoint');
      applyLease(response.offline_authorization);
      heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
      lastMessage = 'Connected to the HRMS. Collection is limited to server-authorized System Work.';
      resetSampler();
    } else {
      engine.setEligibility({ authorized: false, connected: true, workMode: response?.work_state ?? 'unknown' });
      if (credentials.offlineAuthorization) {
        credentials.offlineAuthorization = null;
        saveCredentials();
      }
      lastMessage = (!handoffRetrying && !handoffLinkFailed && !collectionPaused
          && typeof response?.authorization_message === 'string' && response.authorization_message)
        ? `${response.authorization_message} ${response.authorization_next_action ?? ''}`.trim()
        : handoffRetrying
        ? `The HRMS is reachable, but the secure portal link is still retrying (${requestFailureReason(handoffResult.error)}). Keep the portal and companion open; no work time is recorded until the session is confirmed.`
        : handoffLinkFailed
          ? 'The secure portal link expired or was rejected. Keep the signed-in portal open so it can create a fresh link; activity remains paused until the session is confirmed.'
        : collectionPaused
          ? 'Collection is paused by you on this computer. Click “Resume collection” to restart tracking (you must also be clocked in to System Work in the portal).'
        : response?.work_state === 'break'
        ? 'On break in the portal — tracking is paused. Click “End Break” in the portal and tracking resumes automatically.'
        : response?.work_state === 'non_system_work'
          ? 'Portal session is in Non-System Work mode — E2V tracking is off by that mode choice. Switch Work Activity Mode to “System Work” in the portal to start tracking.'
        : response?.work_state === 'system_work'
          ? (locationSampleRequired
            ? 'Clocked in to System Work (Office), but office location is not verified yet — enable location sharing below and stay inside the office geofence; tracking starts once location verifies.'
            : 'Clocked in to System Work, but the server has not issued tracking permission yet; E2V retries every 15 seconds. If this stays over a minute, check your WFH approval covers right now (Remote/WFH) and that this computer’s clock is correct.')
        : !Number.isInteger(credentials.systemAccessSessionId)
          ? 'E2V is online. Sign in to the portal with the same employee account; it will connect automatically. Clock in and select System Work to start tracking.'
          : 'Portal linked, but not clocked in to System Work — select System Work (and Office or Remote/WFH) in the portal and click “Clock in”; tracking starts within about 15 seconds.';
    }
    publish();
    void pendingSync.then(() => publish());
  } catch (error) {
    setNetworkState('offline');
    const failure = Number.isInteger(error?.status)
      ? `HTTP ${error.status}`
      : error?.name === 'TimeoutError' ? 'request timed out' : 'network request failed';
    // One timeout is degraded (quiet retry), not connection lost.
    // Only sustained failure (>=3 and >=90s, or >=180s outage) may
    // raise the lost alarm — see connection-health.cjs.
    const health = connectionHealth.recordFailure(failure);
    // If auth recovery just revoked this device, keep the exact
    // Not-paired reason instead of overwriting it with a generic failure.
    lastMessage = !credentials?.accessToken && unpairedReason
      ? unpairedReason
      : health.connectionHealth !== 'lost'
        ? 'One server check did not finish. E2V is retrying automatically; recording continues locally and data stays saved on this computer. No action needed.'
        : engine?.eligibility
          ? `HRMS heartbeat failed (${failure}). E2V keeps recording locally and will sync automatically when the connection returns.`
          : `HRMS heartbeat failed (${failure}). E2V will retry automatically; unsynced activity remains saved on this computer.`;
    // Auth revocation is handled inside heartbeatWithAuthRecovery (one
    // rotate + one retry first); reaching here with 401/403 means that
    // recovery already ran, so do not wipe/quit a second time.
    publish();
    throw error;
  } finally {
    heartbeatInFlight = false;
  }
}

function nextHeartbeatDelay() {
  return nextHeartbeatDelayMs({
    hasPortalSession: Number.isInteger(credentials?.systemAccessSessionId),
    hasWorkAuthorization: Boolean(engine?.eligibility),
    heartbeatIntervalMs,
    pendingSessionPollMs: WAITING_FOR_WORK_HEARTBEAT_MS,
  });
}

function scheduleHeartbeat(delayMs = 0) {
  if (heartbeatTimer) clearTimeout(heartbeatTimer);
  heartbeatTimer = setTimeout(async () => {
    try {
      await heartbeatNow();
      heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
      if (credentials?.accessToken) scheduleHeartbeat(nextHeartbeatDelay());
    } catch (error) {
      if (credentials?.accessToken) {
        const delay = retryDelayMs(error, jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS));
        heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
        scheduleHeartbeat(delay);
      }
    }
  }, delayMs);
}

function scheduleSync(delayMs = INITIAL_SYNC_RETRY_MS) {
  if (syncTimer) clearTimeout(syncTimer);
  syncTimer = setTimeout(async () => {
    try {
      if (credentials?.accessToken) await flushPending();
      syncRetryCapMs = INITIAL_SYNC_RETRY_MS;
      publish();
      scheduleSync(INITIAL_SYNC_RETRY_MS);
    } catch (error) {
      if (error?.status === 401 || error?.status === 403) {
        handleAuthorizationRevoked();
        return;
      }
      const delay = Math.max(
        retryDelayMs(error, jitteredBackoff(syncRetryCapMs, INITIAL_SYNC_RETRY_MS, MAX_SYNC_RETRY_MS)),
        syncGate.waitMs(),
      );
      syncRetryCapMs = nextBackoffCap(syncRetryCapMs, INITIAL_SYNC_RETRY_MS, MAX_SYNC_RETRY_MS);
      publish();
      scheduleSync(delay);
    }
  }, delayMs);
}

function registerIpc() {
  ipcMain.handle('desktop:get-status', (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    return snapshot();
  });
  ipcMain.handle('desktop:open-portal', async (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    const portalUrl = resolveEmployeePortalUrl();
    if (!portalUrl) throw new Error('A secure E2V portal URL is not configured.');
    await shell.openExternal(portalUrl);
    return snapshot();
  });
  ipcMain.handle('desktop:update-check', async (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (reviewBuild) throw new Error('Signed updates are disabled in this unsigned review build.');
    if (!app.isPackaged) throw new Error('Signed updates are available in the installed desktop application.');
    try {
      updateState = { status: 'checking', version: null, percent: null };
      publish();
      await autoUpdater.checkForUpdates();
      return snapshot();
    } catch {
      updateState = { status: 'unavailable', version: null, percent: null };
      publish();
      throw new Error('The signed update service is unavailable.');
    }
  });
  ipcMain.handle('desktop:update-download', async (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (reviewBuild) throw new Error('Signed updates are disabled in this unsigned review build.');
    if (!app.isPackaged || updateState.status !== 'available') throw new Error('No verified update is available to download.');
    try {
      updateState = { ...updateState, status: 'downloading', percent: 0 };
      publish();
      await autoUpdater.downloadUpdate();
      return snapshot();
    } catch {
      updateState = { status: 'available', version: updateState.version, percent: null };
      publish();
      throw new Error('The signed update could not be downloaded.');
    }
  });
  ipcMain.handle('desktop:update-install', (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (reviewBuild) throw new Error('Signed updates are disabled in this unsigned review build.');
    const blocked = updateInstallBlockReason({
      isPackaged: app.isPackaged,
      downloaded: updateState.status === 'downloaded',
      tracking: engine?.status().tracking === true,
      sessionBound: Number.isInteger(credentials?.systemAccessSessionId),
    });
    if (blocked) throw new Error(blocked);
    pendingUpdateInstall = true;
    void requestQuit('signed_update_install');
    return snapshot();
  });
  ipcMain.handle('desktop:revoke', async (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (!credentials?.accessToken) return snapshot();
    try {
      engine.checkpoint('employee_revoked_tracking');
      await flushPending();
      await api().revoke(credentials.accessToken);
      clearLocalAuthorization('You revoked this desktop device, so this computer is now Not paired. Local activity history is preserved. Next step to use it again: click “Open portal to pair”, sign in, and pair this desktop.');
      return snapshot();
    } catch (error) {
      if (error?.status === 401 || error?.status === 403) handleAuthorizationRevoked();
      throw new Error('The device could not be revoked right now. Local activity remains preserved.');
    }
  });
  ipcMain.handle('desktop:set-paused', (event, paused) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    collectionPaused = paused === true;
    if (collectionPaused) {
      engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
      locationSharingEnabled = false;
      latestLocationSample = null;
      locationCaptureStatus = 'disabled';
    }
    else scheduleHeartbeat(0);
    lastMessage = collectionPaused ? 'Collection paused by the employee.' : 'Checking current server authorization.';
    publish();
    return snapshot();
  });
  ipcMain.handle('desktop:set-location-sharing', (event, enabled) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (enabled === true && (!locationSampleRequired || !Number.isInteger(credentials?.systemAccessSessionId))) {
      throw new Error('The HRMS has not requested office location verification for this session.');
    }
    locationSharingEnabled = enabled === true;
    latestLocationSample = null;
    locationCaptureStatus = locationSharingEnabled ? 'waiting_for_location' : 'disabled';
    engine?.setEligibility({ authorized: false, connected: true, workMode: 'location_verification' });
    if (credentials?.offlineAuthorization) {
      credentials.offlineAuthorization = null;
      saveCredentials();
    }
    scheduleHeartbeat(0);
    publish();
    return snapshot();
  });
  ipcMain.handle('desktop:submit-location-sample', (event, sample) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (!locationSampleRequired || !locationSharingEnabled || !Number.isInteger(credentials?.systemAccessSessionId)) {
      throw new Error('Office location sharing is not enabled for this session.');
    }
    const latitude = Number(sample?.latitude);
    const longitude = Number(sample?.longitude);
    const accuracy = Number(sample?.accuracy_meters);
    const capturedAt = typeof sample?.captured_at_utc === 'string' ? sample.captured_at_utc : '';
    const capturedTime = Date.parse(capturedAt);
    if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
      || !Number.isFinite(longitude) || longitude < -180 || longitude > 180
      || !Number.isFinite(accuracy) || accuracy <= 0 || accuracy > 10_000
      || !Number.isFinite(capturedTime) || Math.abs(Date.now() - capturedTime) > 120_000) {
      latestLocationSample = null;
      locationCaptureStatus = 'unavailable';
      publish();
      throw new Error('A fresh, accurate office location is unavailable.');
    }
    const hadFreshSample = latestLocationSample
      && Date.now() - Date.parse(latestLocationSample.captured_at_utc) < 60000;
    latestLocationSample = { latitude, longitude, accuracy_meters: accuracy, captured_at_utc: new Date(capturedTime).toISOString() };
    locationCaptureStatus = 'sample_ready';
    // Heating fix: watchPosition can fire many times a minute; each
    // sample used to trigger an immediate heartbeat. Only the first
    // fresh sample expedites; the regular heartbeat carries the rest.
    if (!hadFreshSample) scheduleHeartbeat(0);
    publish();
    return snapshot();
  });
  ipcMain.handle('desktop:apply-link', async (event, rawLink) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    const trimmed = typeof rawLink === 'string' ? rawLink.trim() : '';
    const intent = parseDeepLink(trimmed);
    if (!intent) throw new Error('Enter a valid eevworkforce:// pairing or session link from the web portal.');
    const result = await handleDeepLink(trimmed);
    if (intent.type === 'pair' && result?.status === 'already_paired') {
      throw new Error('This E2V app is already paired to an account. Revoke the existing device in E2V before pairing a different employee.');
    }
    if (intent.type === 'pair' && result?.status === 'verification_unavailable') {
      throw new Error('The HRMS could not verify this desktop right now. Check your connection and retry; saved credentials were kept.');
    }
    if (intent.type === 'pair' && result?.status !== 'paired') {
      throw new Error(result?.status === 'encryption_unavailable'
        ? 'Operating-system credential encryption is unavailable. Pairing was not completed.'
        : pairingFailureMessage(result));
    }
    return snapshot();
  });
  ipcMain.handle('desktop:sync-now', async (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (!credentials?.accessToken) throw new Error('Pair this desktop with the web portal before syncing.');
    const syncResult = await runManualSync({ heartbeat: heartbeatNow, flushPending: () => flushPending({ force: true }) });
    if (syncResult.status === 'complete') {
      const syncedCount = syncResult.syncedCount;
      syncRetryCapMs = INITIAL_SYNC_RETRY_MS;
      if (syncedCount > 0) {
        lastMessage = `Synced ${syncedCount} saved activity record${syncedCount === 1 ? '' : 's'} to the HRMS.`;
      } else if (!Number.isInteger(credentials.systemAccessSessionId)) {
        lastMessage = 'Device is online. Keep the web portal signed in to link its session; activity collection is paused until then.';
      } else if (snapshot().stats.pendingCount === 0) {
        lastMessage = 'Connection checked. No pending activity records need syncing.';
      }
    } else {
      const error = syncResult.error;
      if (error?.status === 401 || error?.status === 403) {
        handleAuthorizationRevoked();
      } else {
        lastMessage = `Sync could not finish because ${requestFailureReason(error)}. Saved activity stays on this computer and will retry automatically.`;
        scheduleHeartbeat(INITIAL_HEARTBEAT_RETRY_MS);
        scheduleSync(INITIAL_SYNC_RETRY_MS);
      }
    }
    publish();
    return snapshot();
  });
  ipcMain.handle('desktop:set-settings', (event, settings) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (settings && (Object.hasOwn(settings, 'idleThresholdSeconds') || Object.hasOwn(settings, 'idle_threshold_seconds'))) {
      throw new Error('The idle threshold is controlled by HRMS and cannot be changed on this device.');
    }
    const sampleInterval = Number(settings?.sampleIntervalSeconds);
    if (!Number.isInteger(sampleInterval) || sampleInterval < 2 || sampleInterval > 5) {
      throw new Error('Choose a sampling interval from 2 to 5 seconds for live activity updates.');
    }
    if (!app.isPackaged && typeof settings?.apiBaseUrl === 'string' && settings.apiBaseUrl.trim()) {
      const nextUrl = settings.apiBaseUrl.trim();
      new DesktopApiClient(nextUrl, { allowLoopbackHttp: true });
      if (nextUrl !== configuredApiBaseUrl) {
        configuredApiBaseUrl = nextUrl;
        apiClient = undefined;
      }
    }
    sampleIntervalSeconds = sampleInterval;
    saveSettings();
    resetSampler();
    return snapshot();
  });
  ipcMain.on('desktop:subscribe', (event) => {
    if (isTrustedRenderer(event)) publish();
  });
}

if (protocolRegistration.primary) {
  app.whenReady().then(() => {
    if (app.isPackaged) {
      buildMode = packagedMetadata?.eevBuildMode || 'production';
      reviewBuild = buildMode === 'review' || buildMode === 'cloud-review';
      reviewBuildStatus = buildMode === 'cloud-review' ? 'cloud-review' : 'review';
      if (reviewBuild) updateState = { status: reviewBuildStatus, version: null, percent: null };
    }
    enableSignInStartup(app);
    const userData = app.getPath('userData');
    profileDirectoryName = path.basename(userData);
    // Sibling-profile pairing import already ran pre-ready (Local State
    // must precede Chromium OSCrypt init). A fresh build-mode profile
    // must not mint a new identity while the old paired profile exists.
    profileMigration = preReadyProfileMigration;
    credentialStore = new CredentialStore({ safeStorage, filePath: path.join(userData, 'desktop-credentials.bin') });
    const credentialLoad = credentialStore.loadWithStatus();
    credentials = credentialLoad.credentials;
    credentialLoadStatus = credentialLoad.status;
    if (!credentials?.accessToken
      && ['corrupt', 'decrypt_failed', 'version_mismatch'].includes(credentialLoad.status)) {
      // This computer WAS paired and the credential became unreadable
      // (preserved as .bak). Self-heal instead of stranding the employee
      // on "Not paired": if a sibling profile holds an importable
      // pairing, import it (with its Local State) and relaunch once so
      // OSCrypt picks up the imported key; otherwise automatically open
      // the portal, whose signed-in auto-pair (replace_existing) revokes
      // the ghost device server-side and deep-links a fresh pairing
      // back to this companion — no manual link paste.
      let relaunchImport = null;
      try { relaunchImport = importSiblingForRelaunch({ userDataPath: userData }); } catch {}
      if (relaunchImport?.imported) {
        lastMessage = `Recovered the pairing from the “${relaunchImport.sourceProfile}” profile on this computer. Restarting E2V to finish recovery…`;
        app.relaunch();
        app.quit();
        return;
      }
      unpairedReason = `${credentialLoadReason(credentialLoad, profileMigration)} E2V is recovering automatically: the portal is opening so this computer can re-pair with your signed-in account.`;
      lastMessage = unpairedReason;
      const portalUrl = resolveEmployeePortalUrl();
      if (portalUrl) {
        setTimeout(() => { shell.openExternal(portalUrl).catch(() => {}); }, 1500);
      }
    } else if (!credentials?.accessToken) {
      unpairedReason = credentialLoadReason(credentialLoad, profileMigration);
      lastMessage = unpairedReason;
    } else if (profileMigration?.migrated) {
      lastMessage = `Imported the existing pairing from the “${profileMigration.sourceProfile}” profile on this computer (copied ${profileMigration.copiedFiles.length} file(s); the original profile was left untouched). Sign in to the portal with the same employee account to connect.`;
    }
    store = new ActivityStore(path.join(userData, 'work-mode-activity.sqlite'));
    // D3 retention: drop synced history older than 35 days at startup
    // so the local DB and day scans stay bounded (pending/rejected
    // rows are never pruned).
    try { store.pruneOldIntervals(new Date(Date.now() - 35 * 24 * 60 * 60 * 1000).toISOString()); } catch {}
    pausedTracker = new PausedAccounting({
      persistence: {
        open: (segment) => store.openPausedSegment(segment),
        touch: (id, seenAtMs) => store.touchPausedSegment(id, seenAtMs),
        close: (id, endedAtMs) => store.closePausedSegment(id, endedAtMs),
      },
    });
    try {
      // Restore recent paused segments so today's paused totals
      // survive a restart; summary() clips to the IST business day.
      const restoreSince = new Date(Date.now() - 48 * 60 * 60 * 1000).toISOString();
      const restoreUntil = new Date(Date.now() + 24 * 60 * 60 * 1000).toISOString();
      pausedTracker.restore(store.pausedSegments(restoreSince, restoreUntil));
    } catch {}
    deviceUuidPath = path.join(userData, 'client-device-id.txt');
    deviceUuid = loadOrCreateDeviceUuid(deviceUuidPath);
    settingsPath = path.join(userData, 'desktop-settings.json');
    try {
      const settings = JSON.parse(fs.readFileSync(settingsPath, 'utf8'));
      if (Number.isInteger(settings.sampleIntervalSeconds) && settings.sampleIntervalSeconds >= 2 && settings.sampleIntervalSeconds <= 60) {
        sampleIntervalSeconds = Math.min(settings.sampleIntervalSeconds, 5);
      }
      if (typeof settings.apiBaseUrl === 'string' && settings.apiBaseUrl.trim()) configuredApiBaseUrl = settings.apiBaseUrl.trim();
      // Only a timezone previously supplied by the server is trusted from
      // settings; older builds saved the laptop's system zone here.
      if (settings.businessTimeZoneConfirmed === true && typeof settings.businessTimeZone === 'string') {
        try {
          currentBusinessDayBounds = businessDayBounds(new Date(), settings.businessTimeZone);
          businessTimeZone = settings.businessTimeZone;
          businessTimeZoneConfirmed = true;
        } catch {}
      }
      // Restore the last server today-summary so KPI cards show
      // dashboard totals immediately after a restart — only when it
      // is still the current business day AND belongs to the paired
      // device on this computer. Anything else is discarded (the
      // saveSettings() below then purges it from the file).
      const persistedSummary = sanitizeServerSummary(settings.serverSummary);
      if (persistedSummary
        && credentials?.accessToken
        && settings.serverSummaryDeviceId != null
        && Number(settings.serverSummaryDeviceId) === Number(credentials.deviceId)
        && serverSummaryIsForToday(persistedSummary, new Date(), businessTimeZone)) {
        serverSummary = persistedSummary;
        serverSummaryFetchedAtUtc = typeof settings.serverSummaryFetchedAtUtc === 'string'
          && Number.isFinite(Date.parse(settings.serverSummaryFetchedAtUtc))
          ? settings.serverSummaryFetchedAtUtc : null;
      }
    } catch {}
    // Drop the idle threshold saved by older review builds. Only the server's
    // heartbeat policy may set idleThresholdSeconds in this process.
    saveSettings();
    engine = new ActivityEngine({
      store,
      connectivityState: () => networkState === 'online' ? 'connected' : networkState,
    });
    if (typeof credentials?.clientDeviceUuid === 'string' && DEVICE_UUID.test(credentials.clientDeviceUuid)) {
      deviceUuid = saveDeviceUuid(deviceUuidPath, credentials.clientDeviceUuid);
    }
    try { if (credentials?.accessToken) api(); } catch { lastMessage = 'Configure the trusted HRMS HTTPS origin before connecting.'; }
    pairingLifecycle = new DesktopPairingLifecycle({
      api: {
        me: (token) => api().me(token),
        consumeEnrollment: (code, uuid) => api().consumeEnrollment(code, uuid),
        revoke: (token) => api().revoke(token),
      },
      getCredentials: () => credentials,
      setCredentials: (value) => { credentials = value; },
      clearCredentials: clearLocalAuthorization,
      credentialStore,
      saveCredentials,
      persistDeviceUuid: (value) => {
        deviceUuid = saveDeviceUuid(deviceUuidPath, value);
        return deviceUuid;
      },
    });
    sessionLifecycle = new DesktopSessionLifecycle({
      api: { consumeSessionHandoff: (accessToken, code) => api().consumeSessionHandoff(accessToken, code) },
      getCredentials: () => credentials,
      setCredentials: (value) => { credentials = value; },
      saveCredentials,
      engine,
      onSessionStarted: () => {
        sessionGeneration += 1;
        locationSharingEnabled = false;
        locationSampleRequired = false;
        latestLocationSample = null;
        locationCaptureStatus = 'not_requested';
      },
      onSessionEnded: () => {
        // Flap fix (2026-12-16): portal logout/session expiry used to
        // quit the companion, then auto-pair/startup relaunched it —
        // seniors saw repeated open/close. Stay resident in the tray,
        // clear the bound session, keep pairing + local records.
        clearBoundSession();
        lastMessage = 'You signed out of the portal. E2V stays paired on this computer and reconnects when you sign in again.';
        publish({ force: true });
      },
    });
    registerIpc();
    buildTray();
    buildWindow();
    powerMonitor.on('lock-screen', () => { engine.setScreenLocked(true); publish(); });
    powerMonitor.on('unlock-screen', () => { engine.setScreenLocked(false); engine.resume(); sample(); });
    powerMonitor.on('suspend', () => { engine.suspend(); publish(); });
    powerMonitor.on('resume', () => { engine.resume(); sample(); });
    configureSignedUpdates();
    resetSampler();
    scheduleSync();
    app.on('activate', showWindow);
    const initialLinks = pendingDeepLinks.splice(0);
    const startupIntent = startupAuthorizationIntent(initialLinks);
    for (const link of initialLinks) queueDeepLink(link);
    if (startupIntent === 'awaiting_start') {
      clearBoundSession();
      lastMessage = 'The desktop is not tracking a work session. Open the HRMS and start a new session to continue.';
      publish();
    } else if (startupIntent === 'resume_if_authorized' && credentials?.accessToken) {
      void restoreSessionAuthorization();
    }
  });

  app.on('before-quit', (event) => {
    if (allowQuit) return;
    event.preventDefault();
    void requestQuit('application_exit');
  });

  app.on('window-all-closed', () => {});
}

function configureSignedUpdates() {
  if (!app.isPackaged) return;
  if (reviewBuild) {
    updateState = { status: reviewBuildStatus, version: null, percent: null };
    publish();
    return;
  }
  autoUpdater.autoDownload = false;
  autoUpdater.autoInstallOnAppQuit = false;
  autoUpdater.allowPrerelease = false;
  autoUpdater.on('checking-for-update', () => { updateState = { status: 'checking', version: null, percent: null }; publish(); });
  autoUpdater.on('update-available', (info) => { updateState = { status: 'available', version: String(info?.version ?? ''), percent: null }; publish(); });
  autoUpdater.on('update-not-available', () => { updateState = { status: 'current', version: null, percent: null }; publish(); });
  autoUpdater.on('download-progress', (progress) => { updateState = { ...updateState, status: 'downloading', percent: Math.max(0, Math.min(100, Number(progress?.percent) || 0)) }; publish(); });
  autoUpdater.on('update-downloaded', (info) => { updateState = { status: 'downloaded', version: String(info?.version ?? updateState.version ?? ''), percent: 100 }; publish(); });
  autoUpdater.on('error', () => { updateState = { status: 'unavailable', version: null, percent: null }; publish(); });
  void autoUpdater.checkForUpdates().catch(() => {
    updateState = { status: 'unavailable', version: null, percent: null };
    publish();
  });
}

async function restoreSessionAuthorization() {
  try {
    await heartbeatNow();
    heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
    if (credentials?.accessToken) scheduleHeartbeat(nextHeartbeatDelay());
  } catch (error) {
    if (error?.status === 401 || error?.status === 403 || !credentials?.accessToken) return;

    if (!Number.isInteger(credentials.systemAccessSessionId)) {
      const delay = jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
      heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
      scheduleHeartbeat(delay);
      publish();
      return;
    }

    if (applyStoredLease()) {
      lastMessage = 'The HRMS is unavailable. E2V keeps recording locally under the last server authorization and will sync when the connection returns.';
    } else {
      engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
      lastMessage = 'The HRMS is unavailable. Activity collection is paused until authorization can be checked.';
    }
    const delay = jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
    heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
    scheduleHeartbeat(delay);
    publish();
  }
}
