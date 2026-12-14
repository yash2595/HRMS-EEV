// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
  DESKTOP_INSTALLER_REQUESTED_ON_THIS_BROWSER_KEY,
  DESKTOP_ONBOARDING_SKIPPED_KEY,
  DESKTOP_PAIRED_ON_THIS_BROWSER_KEY,
  clearDesktopBrowserFlags,
  clearDesktopFlagsOnUserChange,
  clearWasSignedIn,
  hasDesktopInstallerBeenRequested,
  isDesktopOnboardingSkipped,
  isDesktopPairedOnThisBrowser,
  markWasSignedIn,
  rememberDesktopInstallerRequested,
  rememberDesktopOnboardingSkipped,
  rememberDesktopPairedOnThisBrowser,
  wasSignedIn,
} from './desktopBrowserState';

describe('desktop browser flags', () => {
  beforeEach(() => {
    window.localStorage.clear();
    window.sessionStorage.clear();
  });
  afterEach(() => {
    window.localStorage.clear();
    window.sessionStorage.clear();
  });

  it('binds flags to the user: another user does not inherit them', () => {
    rememberDesktopPairedOnThisBrowser(7);
    rememberDesktopInstallerRequested(7);
    rememberDesktopOnboardingSkipped(7);
    expect(isDesktopPairedOnThisBrowser(7)).toBe(true);
    expect(hasDesktopInstallerBeenRequested(7)).toBe(true);
    expect(isDesktopOnboardingSkipped(7)).toBe(true);
    expect(isDesktopPairedOnThisBrowser(8)).toBe(false);
    expect(hasDesktopInstallerBeenRequested(8)).toBe(false);
    expect(isDesktopOnboardingSkipped(8)).toBe(false);
  });

  it('clearDesktopBrowserFlags removes paired + installer + wizard-skip together', () => {
    rememberDesktopPairedOnThisBrowser(7);
    rememberDesktopInstallerRequested(7);
    rememberDesktopOnboardingSkipped(7);
    clearDesktopBrowserFlags();
    expect(window.localStorage.getItem(DESKTOP_PAIRED_ON_THIS_BROWSER_KEY)).toBeNull();
    expect(window.localStorage.getItem(DESKTOP_INSTALLER_REQUESTED_ON_THIS_BROWSER_KEY)).toBeNull();
    expect(window.localStorage.getItem(DESKTOP_ONBOARDING_SKIPPED_KEY)).toBeNull();
    expect(isDesktopPairedOnThisBrowser(7)).toBe(false);
    expect(hasDesktopInstallerBeenRequested(7)).toBe(false);
    expect(isDesktopOnboardingSkipped(7)).toBe(false);
  });

  it('clears flags on user change, not on same-user re-login', () => {
    rememberDesktopPairedOnThisBrowser(7);
    expect(clearDesktopFlagsOnUserChange(7, 7)).toBe(false);
    expect(isDesktopPairedOnThisBrowser(7)).toBe(true);
    expect(clearDesktopFlagsOnUserChange(7, 8)).toBe(true);
    expect(isDesktopPairedOnThisBrowser(7)).toBe(false);
    expect(clearDesktopFlagsOnUserChange(null, 8)).toBe(false);
  });

  it('still reads legacy unbound flags until a clear path removes them', () => {
    window.localStorage.setItem(DESKTOP_PAIRED_ON_THIS_BROWSER_KEY, '1');
    expect(isDesktopPairedOnThisBrowser(7)).toBe(true);
    clearDesktopBrowserFlags();
    expect(isDesktopPairedOnThisBrowser(7)).toBe(false);
  });

  it('was-signed-in marker distinguishes a dead session from a first visit', () => {
    expect(wasSignedIn()).toBe(false);
    markWasSignedIn();
    expect(wasSignedIn()).toBe(true);
    clearWasSignedIn();
    expect(wasSignedIn()).toBe(false);
  });
});
