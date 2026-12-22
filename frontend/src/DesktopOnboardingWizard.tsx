// First-login desktop onboarding wizard.
//
// Shown to a signed-in Employee with no paired desktop device, before the
// dashboard. Step 1 triggers the download through the same once-only helper
// the sign-in flow uses (App.tsx `requestFirstDesktopInstallerDownload`),
// passed in as `onRequestDownload`, so the installer can never be requested
// twice from this browser. A browser page cannot silently install software:
// the copy below says the download starts automatically and the user runs
// the installer themselves.
import { useEffect, useRef, useState } from 'react';
import type { DesktopConnectStatus } from './desktopConnect';
import { CURRENT_EEV_DESKTOP_VERSION } from './desktopReadiness';
import {
  DESKTOP_ONBOARDING_SKIPPED_KEY,
  isDesktopOnboardingSkipped,
  rememberDesktopOnboardingSkipped,
} from './desktopBrowserState';

export { DESKTOP_ONBOARDING_SKIPPED_KEY, isDesktopOnboardingSkipped };

type DesktopOnboardingWizardProps = {
  downloadUrl: string | null;
  hasPairedDevice: boolean;
  /**
   * The paired device is abandoned (stale past the server auto-replace
   * window): the user is effectively unpaired, so the wizard/connect
   * path must show even though an active-device row still exists.
   * (Previously App mounted the wizard for abandoned users and the
   * wizard immediately returned null because hasPairedDevice was true.)
   */
  abandoned?: boolean;
  /** Binds the skip flag to this user; another user is not skipped. */
  userId?: number | null;
  connected: boolean;
  onRequestDownload: () => void;
  onClose: () => void;
  /**
   * One-click connect (shared useDesktopConnect flow from App): auto-pair,
   * open the deep link, poll until connected. When omitted the wizard only
   * advances to the waiting step.
   */
  onConnect?: () => void;
  /** Status of the shared connect flow; drives the waiting/connected steps. */
  connectStatus?: DesktopConnectStatus;
  /** Failure message from the shared connect flow, if any. */
  connectError?: string;
  /** Launch URL issued by the shared connect flow, for the copy fallback. */
  connectLaunchUrl?: string | null;
};

type WizardStep = 1 | 2 | 3;

const STEP_TITLES: Record<WizardStep, string> = {
  1: 'Download E2V Tracker',
  2: 'Install & connect',
  3: 'Waiting for connection',
};

export function DesktopOnboardingWizard({
  downloadUrl,
  hasPairedDevice,
  abandoned = false,
  userId,
  connected,
  onRequestDownload,
  onClose,
  onConnect,
  connectStatus = 'idle',
  connectError = '',
  connectLaunchUrl = null,
}: DesktopOnboardingWizardProps) {
  const [step, setStep] = useState<WizardStep>(1);
  const [copiedLink, setCopiedLink] = useState(false);
  const downloadRequestedRef = useRef(false);
  // Step 3 follows the shared connect flow owned by App (useDesktopConnect
  // polls GET /api/v1/desktop/status); this wizard never polls on its own,
  // so there is exactly one connect flow, not two.
  const desktopConnected = connectStatus === 'connected';

  // Fire the existing once-only download exactly once for this mount. The
  // helper itself is guarded by the `eev.desktop.installer.requested.v1`
  // localStorage flag, so even a double effect invocation cannot double-fire.
  // Never fire when a device is already paired or the desktop is connected.
  const effectivelyUnpaired = !hasPairedDevice || abandoned;
  useEffect(() => {
    if (downloadRequestedRef.current || !effectivelyUnpaired || connected) return;
    downloadRequestedRef.current = true;
    onRequestDownload();
  }, [onRequestDownload, effectivelyUnpaired, connected]);

  // Never render once a usable device is paired or the desktop is
  // already connected. An abandoned device does not count as paired.
  if (!effectivelyUnpaired || connected) return null;

  const handleSkip = () => {
    rememberDesktopOnboardingSkipped(userId);
    onClose();
  };

  const handleCopyLaunchUrl = async () => {
    if (!connectLaunchUrl) return;
    try {
      await navigator.clipboard.writeText(connectLaunchUrl);
      setCopiedLink(true);
    } catch {
      setCopiedLink(false);
    }
  };

  return (
    <div className="modal-backdrop" role="presentation">
      <div className="desktop-onboarding-dialog" role="dialog" aria-modal="true" aria-labelledby="desktop-onboarding-heading">
        <p className="desktop-onboarding-eyebrow">Set up E2V Tracker</p>
        <h2 id="desktop-onboarding-heading">{desktopConnected ? 'Desktop connected' : STEP_TITLES[step]}</h2>
        <p className="desktop-onboarding-step-count" aria-label={`Step ${desktopConnected ? 3 : step} of 3`}>
          Step {desktopConnected ? 3 : step} of 3
        </p>

        {step === 1 && !desktopConnected && (
          <div>
            <p>
              The E2V Tracker installer download has started automatically. Once it finishes,
              run the installer yourself — a web page cannot install software on its own.
            </p>
            {downloadUrl ? (
              <a className="primary-button desktop-onboarding-download" href={downloadUrl} download="E2V-Workforce-Setup.exe">
                Download installer
              </a>
            ) : (
              <p className="desktop-onboarding-fallback" role="note">
                The installer download is not available from this portal yet.
                Ask Admin/HR for the <strong>E2V-Workforce-Setup.exe</strong> (version {CURRENT_EEV_DESKTOP_VERSION})
                installer, install it, then continue below.
              </p>
            )}
            {downloadUrl && <p className="form-note"><small>If the download did not start, use the button above — it downloads the same installer.</small></p>}
            <div className="desktop-onboarding-actions">
              <button className="primary-button" type="button" onClick={() => setStep(2)}>
                I&apos;ve downloaded it — Next
              </button>
              <button className="text-button" type="button" onClick={handleSkip}>Skip for now</button>
            </div>
          </div>
        )}

        {step === 2 && !desktopConnected && (
          <div>
            <ol className="desktop-onboarding-steps">
              <li>Run <strong>E2V-Workforce-Setup.exe</strong> from your Downloads folder.</li>
              <li>Keep the default options and finish the installation.</li>
              <li>Open E2V Workforce. There is no separate sign-in inside the app — it connects to this portal account when you click Connect below. If the browser asks to open E2V Workforce, choose <strong>Open</strong>.</li>
              <li>Keep the companion app open — it must stay running while you work.</li>
            </ol>
            <p className="desktop-onboarding-note" role="note">
              Windows may show a SmartScreen warning because this build is not signed yet.
              Click <strong>“More info”</strong>, then <strong>“Run anyway”</strong> to continue.
            </p>
            <div className="desktop-onboarding-actions">
              <button className="text-button" type="button" onClick={() => setStep(1)}>Back</button>
              <button className="primary-button" type="button" onClick={() => { onConnect?.(); setStep(3); }}>
                Connect E2V Desktop
              </button>
              <button className="text-button" type="button" onClick={handleSkip}>Skip for now</button>
            </div>
          </div>
        )}

        {step === 3 && !desktopConnected && (
          <div>
            {connectStatus === 'failed' ? (
              <>
                <p className="inline-error" role="alert">
                  {connectError || 'Desktop connection failed. Check your connection and try again.'}
                </p>
                <div className="desktop-onboarding-actions">
                  {connectLaunchUrl && (
                    <a className="primary-button" href={connectLaunchUrl}>
                      Open E2V Desktop
                    </a>
                  )}
                  <button className="primary-button" type="button" onClick={() => setStep(2)}>Try again</button>
                </div>
              </>
            ) : (
              <>
                <p role="status" className="form-note">
                  {connectStatus === 'connecting' || connectStatus === 'launched'
                    ? 'Connecting E2V Desktop… The companion should open on its own. Keep it open — this check repeats automatically.'
                    : 'Waiting for E2V Tracker to connect… Keep E2V Workforce open on this computer. This check repeats automatically.'}
                </p>
                {connectLaunchUrl && (
                  <div className="desktop-onboarding-actions">
                    {/* Direct click = user gesture. Browsers silently block
                        opening an app link that fires automatically after
                        the connect request, so this button is the reliable
                        way to launch the companion (2026-12-21). */}
                    <a className="primary-button" href={connectLaunchUrl}>
                      Open E2V Desktop
                    </a>
                    <button className="text-button" type="button" onClick={() => void handleCopyLaunchUrl()}>
                      Link not opening? Copy it
                    </button>
                    {copiedLink && <p role="status" className="success-notice">Desktop link copied — paste it into the E2V Desktop Companion window and choose Connect.</p>}
                  </div>
                )}
                <div className="desktop-onboarding-actions">
                  <button className="text-button" type="button" onClick={() => setStep(2)}>Back</button>
                </div>
              </>
            )}
          </div>
        )}

        {desktopConnected && (
          <div>
            <p role="status" className="success-notice">
              E2V Tracker is connected. Attendance, idle tracking and clock-in are now available
              from this device.
            </p>
            <div className="desktop-onboarding-actions">
              <button className="primary-button" type="button" onClick={onClose}>
                Continue to dashboard
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
