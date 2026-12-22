import {
  CURRENT_EEV_DESKTOP_VERSION,
  EEV_DESKTOP_DOWNLOAD_PATH,
  isOutdatedDesktopVersion,
  outdatedDesktopMessage,
} from './desktopReadiness';

/**
 * Plain update prompt for a connected-but-old companion. Shared by the
 * portal banner (App DesktopHandoffNotice) and the clock-in area
 * (EmployeeWorkspace) so both surfaces say the exact same thing.
 * Renders nothing when not connected, or when the reported version is
 * current / newer / missing / unparseable — unknown never prompts.
 * The download is always the same-origin installer path; updating is a
 * prompt only, it never blocks clock-in.
 */
export function DesktopOutdatedNotice({
  appVersion,
  connected,
  currentVersion = CURRENT_EEV_DESKTOP_VERSION,
}: {
  appVersion?: string | null;
  connected: boolean;
  currentVersion?: string;
}) {
  if (!connected || !isOutdatedDesktopVersion(appVersion, currentVersion)) return null;
  return (
    <div className="bn2" role="status" style={{ padding: '12px 18px' }}>
      <span className="f1">{outdatedDesktopMessage(currentVersion)}</span>{' '}
      <a
        className="desktop-launch"
        href={EEV_DESKTOP_DOWNLOAD_PATH}
        download="E2V-Workforce-Setup.exe"
      >
        Download latest E2V Desktop ({currentVersion})
      </a>
    </div>
  );
}
