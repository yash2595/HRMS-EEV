const pairingSection = document.querySelector('#pairing');
const deviceControls = document.querySelector('#device-controls');
const linkSection = document.querySelector('#link-section');
const errorBox = document.querySelector('#error');
const portalLinkInput = document.querySelector('#portal-link-input');
const applyLinkButton = document.querySelector('#apply-link-btn');
const apiUrlInput = document.querySelector('#api-base-url');
const apiUrlWrap = document.querySelector('#api-url-wrap');
let currentStatus;
let locationWatchId = null;
let locationWatchEnabled = false;

function formatLocalTime(value) {
  if (typeof value !== 'string' || !value.trim()) return null;
  const parsed = new Date(value);
  if (!Number.isFinite(parsed.getTime())) return value;
  return new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short' }).format(parsed);
}

function formatDuration(seconds) {
  const safe = Math.max(0, Math.floor(Number(seconds) || 0));
  const h = Math.floor(safe / 3600);
  const m = Math.floor((safe % 3600) / 60);
  const s = safe % 60;
  if (h > 0) return `${h}h ${String(m).padStart(2, '0')}m`;
  return `${m}m ${String(s).padStart(2, '0')}s`;
}

function render(status) {
  currentStatus = status;
  const presentation = connectionPresentation(status);
  document.querySelector('#status-heading').textContent = presentation.heading;
  document.querySelector('#status-detail').textContent = presentation.detail;

  document.querySelector('#status-message').textContent = status.lastMessage ?? '';
  document.querySelector('#device-uuid').textContent = status.deviceUuid ?? 'Unavailable';
  document.querySelector('#paired-device-id').textContent = status.deviceId ?? '';
  if (document.activeElement !== document.querySelector('#sample-interval')) {
    document.querySelector('#sample-interval').value = status.sampleIntervalSeconds;
  }
  if (apiUrlWrap && apiUrlInput) {
    apiUrlWrap.hidden = Boolean(status.isPackaged);
    if (document.activeElement !== apiUrlInput && status.apiBaseUrl) {
      apiUrlInput.value = status.apiBaseUrl;
    }
  }

  document.querySelector('#encryption-warning').hidden = status.credentialEncryptionAvailable;
  pairingSection.hidden = status.paired;
  deviceControls.hidden = !status.paired;
  if (linkSection) linkSection.hidden = Boolean(status.paired);
  document.querySelector('#open-portal').hidden = !status.paired || status.sessionBound || !status.portalUrl;
  // Unpaired devices get the portal button too: pairing starts in the
  // portal, so hiding it until paired left employees with no next step.
  const openPortalPair = document.querySelector('#open-portal-pair');
  if (openPortalPair) openPortalPair.hidden = Boolean(status.paired) || !status.portalUrl;
  const unpairedReasonEl = document.querySelector('#unpaired-reason');
  if (unpairedReasonEl) unpairedReasonEl.textContent = status.paired ? '' : (status.unpairedReason ?? '');
  const buildProfileEl = document.querySelector('#build-profile');
  if (buildProfileEl) {
    buildProfileEl.textContent = [
      status.buildMode ? `Build: ${status.buildMode}` : null,
      status.profileDirectory ? `Profile: ${status.profileDirectory}` : null,
      status.appVersion ? `v${status.appVersion}` : null,
    ].filter(Boolean).join(' · ');
  }
  document.querySelector('#pause-collection').textContent = status.collectionPaused ? 'Resume collection' : 'Pause collection';
  const locationControls = document.querySelector('#location-controls');
  const locationConsent = document.querySelector('#share-office-location');
  const locationStatus = document.querySelector('#location-status');
  locationControls.hidden = status.locationSampleRequired !== true;
  if (document.activeElement !== locationConsent) locationConsent.checked = status.locationSharingEnabled === true;
  const locationMessages = {
    not_requested: 'Location has not been requested.',
    consent_required: 'Turn on “Allow location checks” below so E2V can confirm you are in the office area.',
    waiting_for_location: 'Waiting for a fresh location from Windows.',
    sample_ready: 'Location received. Checking it now…',
    checking: 'Checking your office location…',
    verified: 'Office location verified.',
    outside_geofence: 'You appear to be outside the office area, so Office tracking is paused. Move inside the office area, or clock in as Remote/WFH if your WFH is approved for today.',
    outside_pending_confirmation: 'Location is being re-checked. Stay in the office area for a few seconds.',
    inaccurate: 'Your location is not clear enough yet. Turn on Windows Location, keep Wi-Fi on, and wait a few seconds.',
    unavailable: 'Location could not be found. Turn on Windows Location and allow location for E2V, then wait a few seconds.',
    not_provided: 'Office tracking needs your current location first. Turn on “Allow location checks” below.',
    not_required: 'Location checks are not needed for this work mode.',
    disabled: 'Location sharing is off, so Office tracking stays paused. Turn it on below to continue.',
  };
  locationStatus.textContent = locationMessages[status.locationCaptureStatus] ?? 'Office location verification is pending.';
  ensureLocationWatch(status.locationSampleRequired === true && status.locationSharingEnabled === true);

  // Live idle timer + productivity metrics
  const idleThreshold = Number(status.idleThresholdSeconds);
  const idlePolicy = document.querySelector('#idle-threshold-value');
  idlePolicy.textContent = status.idleThresholdConfirmed && Number.isInteger(idleThreshold) && idleThreshold > 0
    ? `${formatDuration(idleThreshold)} (${idleThreshold}s)`
    : 'Waiting for HRMS policy…';
  const idleEl = document.querySelector('#idle-counter');
  const idleTelemetry = idleTelemetryPresentation(status.currentIdleSeconds, idleThreshold);
  idleEl.textContent = idleTelemetry.label;
  idleEl.style.color = idleTelemetry.color;
  const portalState = !status.paired ? 'not paired'
    : status.collectionPaused ? 'paused by you'
      : status.networkState === 'offline' ? 'reconnecting'
        : !status.sessionBound ? 'waiting for portal'
          : status.serverWorkState === 'system_work' ? (status.tracking ? 'System Work · tracking' : 'System Work · waiting for permission')
            : status.serverWorkState === 'non_system_work' ? 'Non-System Work · tracking off'
              : status.serverWorkState === 'break' ? 'on break · tracking paused'
                : 'not clocked in';
  document.querySelector('#server-work-state').textContent = `Portal: ${portalState}`;
  const versionEl = document.querySelector('#app-version');
  if (versionEl) versionEl.textContent = status.appVersion ? `E2V Companion v${status.appVersion}` : '';

  const stats = status.stats ?? {};
  // KPI cards show the server today-summary exactly (same numbers as
  // the dashboard Activity Breakdown); unsynced local time is a
  // separate labeled pending line, never merged into the totals.
  // Before the first server fetch they fall back to local totals,
  // labeled local-only. See kpiPresentation in companion-display.cjs.
  const kpi = kpiPresentation(status);
  const setCard = (valueSelector, subSelector, cardValue) => {
    document.querySelector(valueSelector).textContent = cardValue.text;
    document.querySelector(subSelector).textContent = cardValue.sub;
  };
  setCard('#stat-active', '#stat-active-sub', kpi.cards.systemActive);
  setCard('#stat-non-system', '#stat-non-system-sub', kpi.cards.nonSystem);
  setCard('#stat-break', '#stat-break-sub', kpi.cards.break);
  setCard('#stat-unverified', '#stat-unverified-sub', kpi.cards.offlineUnverified);
  setCard('#stat-productive', '#stat-productive-sub', kpi.cards.productive);
  setCard('#stat-verified', '#stat-verified-sub', kpi.cards.verifiedProductive);
  document.querySelector('#stat-idle').textContent = kpi.cards.idle.text;
  // Exact idle truth: while collection is paused, no-input time over
  // the threshold is shown as not counted with the paused reason
  // instead of a bare Idle 0m 00s contradiction (2026-12-14 video).
  document.querySelector('#stat-idle-sub').textContent = presentation.idleHint
    ?? (status.sessionBound ? 'No input over the configured threshold' : 'Starts after session authorization');
  const prod = kpi.cards.productivity.percent;
  document.querySelector('#stat-productivity').textContent = kpi.cards.productivity.text;
  document.querySelector('#stat-productivity-sub').textContent = kpi.cards.productivity.sub;
  document.querySelector('#stat-productivity-bar').style.width = prod === null || prod === undefined
    ? '0%' : `${Math.max(0, Math.min(100, Number(prod) || 0))}%`;
  document.querySelector('#kpi-source').textContent = kpi.sourceLabel;
  const pendingLineEl = document.querySelector('#kpi-pending');
  pendingLineEl.textContent = kpi.pendingLine ?? '';
  pendingLineEl.hidden = !kpi.pendingLine;
  const paused = status.paused ?? null;
  const pausedEl = document.querySelector('#stat-paused');
  const pausedSubEl = document.querySelector('#stat-paused-sub');
  if (pausedEl && pausedSubEl) {
    pausedEl.textContent = formatDuration(paused?.totalPausedSeconds ?? 0);
    const dash = paused?.dashboardBuckets ?? {};
    const breakdown = [
      dash.break_seconds ? `Break ${formatDuration(dash.break_seconds)}` : null,
      dash.declared_non_system_seconds ? `Non-System ${formatDuration(dash.declared_non_system_seconds)}` : null,
      dash.unknown_or_unverified_seconds ? `Unknown/Unverified ${formatDuration(dash.unknown_or_unverified_seconds)}` : null,
      paused?.notCountedSeconds ? `Not counted (no session) ${formatDuration(paused.notCountedSeconds)}` : null,
    ].filter(Boolean).join(' · ');
    pausedSubEl.textContent = paused?.current
      ? `Now: ${paused.current.label} for ${formatDuration(paused.current.elapsedSeconds)} — ${paused.current.reason} Next: ${paused.current.nextAction}${breakdown ? ` Today: ${breakdown}.` : ''}`
      : breakdown
        ? `Tracking now. Today paused: ${breakdown}.`
        : 'Tracking now; no paused time today.';
  }
  document.querySelector('#stat-sync').textContent = `${stats.syncedCount ?? 0} synced · ${stats.pendingCount ?? 0} pending · ${stats.rejectedCount ?? 0} rejected`;
  document.querySelector('#stat-sync-sub').textContent = presentation.syncHint;

  const update = status.update ?? { status: 'unavailable' };
  const updateStatus = document.querySelector('#update-status');
  const downloadUpdate = document.querySelector('#download-update');
  const installUpdate = document.querySelector('#install-update');
  updateStatus.textContent = update.status === 'available' ? `A new E2V version ${update.version ?? ''} is available. Download it now and install after clock-out.`
    : update.status === 'downloading' ? `Downloading the new version (${Math.round(update.percent ?? 0)}%).`
      : update.status === 'downloaded' ? `New version ${update.version ?? ''} is ready. Clock out first, then install it.`
        : update.status === 'current' ? 'This desktop has the latest available version.'
          : update.status === 'checking' ? 'Checking for a new version…'
            : update.status === 'cloud-review' || update.status === 'review' ? 'This is a test build, so it does not update itself. When Admin/HR asks, download the latest E2V installer from the portal and install it over this one — your pairing and saved time stay on this computer.'
              : 'Update check is not available right now. You can keep working; download the latest installer from the portal when Admin/HR asks.';
  document.querySelector('#check-updates').hidden = update.status === 'review' || update.status === 'cloud-review';
  downloadUpdate.hidden = update.status !== 'available';
  downloadUpdate.disabled = update.status !== 'available';
  installUpdate.hidden = update.status !== 'downloaded';
  installUpdate.disabled = update.status !== 'downloaded' || status.sessionBound || status.tracking;

  const pill = document.querySelector('#state-pill');
  pill.textContent = presentation.pill;
  pill.className = status.tracking ? (status.state === 'idle' ? 'pill idle' : 'pill active') : 'pill';

  const tbody = document.querySelector('#intervals');
  const intervalsSignature = JSON.stringify(status.recentIntervals);
  if (render._intervalsSignature === intervalsSignature) return;
  render._intervalsSignature = intervalsSignature;
  tbody.replaceChildren();
  if (status.recentIntervals.length === 0) {
    const row = tbody.insertRow();
    const cell = row.insertCell(); cell.colSpan = 4; cell.textContent = 'No local intervals recorded.';
    return;
  }
  for (const item of status.recentIntervals) {
    const row = tbody.insertRow();
    const state = item.state === 'active' ? 'Active (Input)' : 'Idle (No input)';
    const duration = item.duration_seconds === null ? 'In progress' : `${item.duration_seconds}s`;
    const startedLabel = formatLocalTime(item.started_at_utc) ?? item.started_at_utc;
    const syncLabel = item.sync_state === 'synced' ? 'Synced'
      : item.sync_rejection ? `Not accepted · kept on this computer (support code: ${item.sync_rejection})`
        : 'Pending';
    for (const value of [state, startedLabel, duration, syncLabel]) {
      row.insertCell().textContent = String(value);
    }
  }
}

function ensureLocationWatch(enabled) {
  if (enabled === locationWatchEnabled) return;
  locationWatchEnabled = enabled;
  if (!enabled) {
    if (locationWatchId !== null && navigator.geolocation) navigator.geolocation.clearWatch(locationWatchId);
    locationWatchId = null;
    return;
  }
  if (!navigator.geolocation) {
    void window.workModeDesktop.submitLocationSample({}).catch(() => {});
    return;
  }
  locationWatchId = navigator.geolocation.watchPosition(
    (position) => {
      void window.workModeDesktop.submitLocationSample({
        latitude: position.coords.latitude,
        longitude: position.coords.longitude,
        accuracy_meters: position.coords.accuracy,
        captured_at_utc: new Date(position.timestamp).toISOString(),
      }).catch(() => {});
    },
    () => {
      document.querySelector('#location-status').textContent = 'Location is blocked. Turn on Windows Location and allow location for E2V to continue Office tracking.';
    },
    { enableHighAccuracy: false, maximumAge: 60_000, timeout: 15_000 },
  );
}

async function run(action) {
  errorBox.hidden = true;
  try { render(await action()); }
  catch (error) {
    errorBox.textContent = error instanceof Error ? error.message : 'That did not work. Please try again. If it repeats, inform Admin/HR.';
    errorBox.hidden = false;
  }
}

applyLinkButton.disabled = portalLinkInput.value.trim() === '';
portalLinkInput.addEventListener('input', () => { applyLinkButton.disabled = portalLinkInput.value.trim() === ''; });
applyLinkButton.addEventListener('click', async () => {
  await run(async () => {
    const next = await window.workModeDesktop.applyLink(portalLinkInput.value);
    portalLinkInput.value = '';
    applyLinkButton.disabled = true;
    return next;
  });
});
document.querySelector('#open-portal').addEventListener('click', () => run(() => window.workModeDesktop.openPortal()));
document.querySelector('#open-portal-pair')?.addEventListener('click', () => run(() => window.workModeDesktop.openPortal()));
document.querySelector('#sync-now').addEventListener('click', () => run(() => window.workModeDesktop.syncNow()));
document.querySelector('#pause-collection').addEventListener('click', () => run(() => window.workModeDesktop.setPaused(!currentStatus?.collectionPaused)));
document.querySelector('#share-office-location').addEventListener('change', (event) => {
  void run(() => window.workModeDesktop.setLocationSharing(event.currentTarget.checked));
});
document.querySelector('#revoke-device').addEventListener('click', () => {
  if (window.confirm('Disconnect E2V on this computer? You will need to pair again from the portal before clock-in. Your saved activity on this computer will not be deleted.')) run(() => window.workModeDesktop.revoke());
});
document.querySelector('#save-settings').addEventListener('click', () => run(() => window.workModeDesktop.setSettings({
  sampleIntervalSeconds: document.querySelector('#sample-interval').value,
  ...(apiUrlInput ? { apiBaseUrl: apiUrlInput.value } : {}),
})));
document.querySelector('#check-updates').addEventListener('click', () => run(() => window.workModeDesktop.checkForUpdates()));
document.querySelector('#download-update').addEventListener('click', () => run(() => window.workModeDesktop.downloadUpdate()));
document.querySelector('#install-update').addEventListener('click', () => run(() => window.workModeDesktop.installUpdate()));
window.workModeDesktop.subscribe(render);
window.workModeDesktop.getStatus().then(render).catch(() => {});
