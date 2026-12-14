// Browser-local desktop/session flags (Dec 2026 audit).
//
// These flags used to be write-only: once set they were never cleared, so
// a browser that had EVER paired (or downloaded the installer, or skipped
// the wizard) hid the download/connect paths forever — even after the
// companion was unpaired, replaced, or a different user signed in. That
// is how the portal could show "Desktop connected" while the companion
// said "Not paired" with no way back.
//
// Rules now:
//   * values are bound to the signed-in user (`u:<id>`); a flag recorded
//     for another user never counts for the current one;
//   * all three flags are cleared together when the server reports the
//     desktop is NOT connected, on logout, and on user change;
//   * legacy unbound `'1'` values still read as set (so an already-paired
//     browser is not nagged) but are cleared by the same paths above.
export const DESKTOP_PAIRED_ON_THIS_BROWSER_KEY = 'eev.desktop.companion.paired.v1';
export const DESKTOP_INSTALLER_REQUESTED_ON_THIS_BROWSER_KEY = 'eev.desktop.installer.requested.v1';
export const DESKTOP_ONBOARDING_SKIPPED_KEY = 'eev.desktop.onboarding.skipped.v1';
export const WAS_SIGNED_IN_KEY = 'eev.session.was-signed-in.v1';

const DESKTOP_FLAG_KEYS = [
  DESKTOP_PAIRED_ON_THIS_BROWSER_KEY,
  DESKTOP_INSTALLER_REQUESTED_ON_THIS_BROWSER_KEY,
  DESKTOP_ONBOARDING_SKIPPED_KEY,
] as const;

function readFlag(key: string, userId?: number | null): boolean {
  try {
    const value = window.localStorage.getItem(key);
    if (value === '1') return true;
    if (!value?.startsWith('u:')) return false;
    // A user-bound flag only counts for that user. When the caller does
    // not know the user yet (public login page) it still counts as "this
    // browser has done this before" — the login download button is
    // re-shown by the readiness-driven clear once a user signs in and
    // the server says the desktop is not connected.
    if (userId === undefined || userId === null) return true;
    return value === `u:${userId}`;
  } catch {
    return false;
  }
}

function writeFlag(key: string, userId?: number | null): void {
  try {
    window.localStorage.setItem(key, userId ? `u:${userId}` : '1');
  } catch {
    /* The flow still succeeds when browser storage is unavailable. */
  }
}

export function isDesktopPairedOnThisBrowser(userId?: number | null): boolean {
  return readFlag(DESKTOP_PAIRED_ON_THIS_BROWSER_KEY, userId);
}

export function rememberDesktopPairedOnThisBrowser(userId?: number | null): void {
  writeFlag(DESKTOP_PAIRED_ON_THIS_BROWSER_KEY, userId);
}

export function hasDesktopInstallerBeenRequested(userId?: number | null): boolean {
  return readFlag(DESKTOP_INSTALLER_REQUESTED_ON_THIS_BROWSER_KEY, userId);
}

export function rememberDesktopInstallerRequested(userId?: number | null): void {
  writeFlag(DESKTOP_INSTALLER_REQUESTED_ON_THIS_BROWSER_KEY, userId);
}

export function isDesktopOnboardingSkipped(userId?: number | null): boolean {
  return readFlag(DESKTOP_ONBOARDING_SKIPPED_KEY, userId);
}

export function rememberDesktopOnboardingSkipped(userId?: number | null): void {
  writeFlag(DESKTOP_ONBOARDING_SKIPPED_KEY, userId);
}

/** Clear paired + installer-requested + wizard-skip together. */
export function clearDesktopBrowserFlags(): void {
  try {
    for (const key of DESKTOP_FLAG_KEYS) window.localStorage.removeItem(key);
  } catch {
    /* Storage unavailable: nothing persisted to clear. */
  }
}

/**
 * A different user signing in on this browser must not inherit the
 * previous user's desktop flags. Returns true when flags were cleared.
 */
export function clearDesktopFlagsOnUserChange(
  previousUserId: number | null | undefined,
  nextUserId: number | null | undefined,
): boolean {
  if (!previousUserId || !nextUserId || previousUserId === nextUserId) return false;
  clearDesktopBrowserFlags();
  return true;
}

// --- Was-signed-in marker (sessionStorage, per tab) ---------------------
// Set whenever /me or a login succeeds, cleared on explicit logout. On a
// fresh page load whose first /me answers 401, the marker distinguishes
// "your session ended / was replaced" (show the notice) from a plain
// first visit (show a plain login form).
export function markWasSignedIn(): void {
  try { window.sessionStorage.setItem(WAS_SIGNED_IN_KEY, '1'); } catch { /* ignore */ }
}

export function clearWasSignedIn(): void {
  try { window.sessionStorage.removeItem(WAS_SIGNED_IN_KEY); } catch { /* ignore */ }
}

export function wasSignedIn(): boolean {
  try { return window.sessionStorage.getItem(WAS_SIGNED_IN_KEY) === '1'; } catch { return false; }
}
