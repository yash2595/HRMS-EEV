// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  DESKTOP_ONBOARDING_SKIPPED_KEY,
  DesktopOnboardingWizard,
} from './DesktopOnboardingWizard';
import type { DesktopConnectStatus } from './desktopConnect';

const DOWNLOAD_URL = 'https://example.com/E2V-Workforce-Setup.exe';

function renderWizard(overrides: {
  downloadUrl?: string | null;
  hasPairedDevice?: boolean;
  abandoned?: boolean;
  connected?: boolean;
  onConnect?: () => void;
  connectStatus?: DesktopConnectStatus;
  connectError?: string;
  connectLaunchUrl?: string | null;
} = {}) {
  const onRequestDownload = vi.fn();
  const onClose = vi.fn();
  const onConnect = overrides.onConnect ?? vi.fn();
  const utils = render(
    <DesktopOnboardingWizard
      downloadUrl={'downloadUrl' in overrides ? (overrides.downloadUrl ?? null) : DOWNLOAD_URL}
      hasPairedDevice={overrides.hasPairedDevice ?? false}
      abandoned={overrides.abandoned ?? false}
      connected={overrides.connected ?? false}
      onRequestDownload={onRequestDownload}
      onClose={onClose}
      onConnect={onConnect}
      connectStatus={overrides.connectStatus ?? 'idle'}
      connectError={overrides.connectError ?? ''}
      connectLaunchUrl={overrides.connectLaunchUrl ?? null}
    />,
  );
  return { ...utils, onRequestDownload, onClose, onConnect };
}

describe('DesktopOnboardingWizard', () => {
  beforeEach(() => {
    window.localStorage.clear();
  });

  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('fires the once-only auto-download exactly once on mount', () => {
    const { onRequestDownload, rerender } = renderWizard();
    expect(onRequestDownload).toHaveBeenCalledTimes(1);

    // A re-render must not fire it again.
    rerender(
      <DesktopOnboardingWizard
        downloadUrl={DOWNLOAD_URL}
        hasPairedDevice={false}
        connected={false}
        onRequestDownload={onRequestDownload}
        onClose={vi.fn()}
      />,
    );
    expect(onRequestDownload).toHaveBeenCalledTimes(1);
  });

  it('connects through the shared one-click action and shows the connected state', () => {
    const { onConnect, onClose, rerender } = renderWizard();

    expect(screen.getByRole('heading', { name: 'Download E2V Tracker' })).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: /I've downloaded it/i }));
    expect(screen.getByText(/SmartScreen/i)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Connect E2V Desktop' }));
    expect(onConnect).toHaveBeenCalledTimes(1);

    rerender(
      <DesktopOnboardingWizard
        downloadUrl={DOWNLOAD_URL}
        hasPairedDevice={false}
        connected={false}
        onRequestDownload={vi.fn()}
        onClose={onClose}
        onConnect={onConnect}
        connectStatus="connected"
      />,
    );
    expect(screen.getByRole('heading', { name: 'Desktop connected' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Continue to dashboard' })).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Continue to dashboard' }));
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('offers a direct-click Open E2V Desktop link while waiting (browser gesture)', () => {
    const launchUrl = `eevworkforce://device/pair?pairing_code=${'a'.repeat(64)}&client_device_uuid=123e4567-e89b-42d3-a456-426614174000`;
    renderWizard({ connectStatus: 'launched', connectLaunchUrl: launchUrl });
    fireEvent.click(screen.getByRole('button', { name: /I've downloaded it/i }));
    fireEvent.click(screen.getByRole('button', { name: 'Connect E2V Desktop' }));
    const open = screen.getByRole('link', { name: 'Open E2V Desktop' });
    expect(open.getAttribute('href')).toBe(launchUrl);
  });

  it('Skip hides the wizard and sets the skip flag', () => {
    const onClose = vi.fn();
    const { unmount } = render(
      <DesktopOnboardingWizard
        downloadUrl={DOWNLOAD_URL}
        hasPairedDevice={false}
        connected={false}
        onRequestDownload={vi.fn()}
        onClose={onClose}
      />,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Skip for now' }));
    expect(window.localStorage.getItem(DESKTOP_ONBOARDING_SKIPPED_KEY)).toBe('1');
    expect(onClose).toHaveBeenCalledTimes(1);
    unmount();
  });

  it('does not render when a device is already paired', () => {
    const { onRequestDownload } = renderWizard({ hasPairedDevice: true });
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.queryByRole('heading', { name: 'Download E2V Tracker' })).toBeNull();
    expect(onRequestDownload).not.toHaveBeenCalled();
  });

  it('does not render when the desktop is already connected', () => {
    const { onRequestDownload } = renderWizard({ connected: true });
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(onRequestDownload).not.toHaveBeenCalled();
  });

  it('shows the Admin/HR fallback on step 1 when no download URL is configured', () => {
    renderWizard({ downloadUrl: null });

    expect(screen.queryByRole('link', { name: /Download installer/i })).toBeNull();
    expect(screen.getByText(/Ask Admin\/HR/)).toBeTruthy();
    expect(screen.getByText(/E2V-Workforce-Setup.exe/)).toBeTruthy();
    expect(screen.getByText(/0\.1\.29/)).toBeTruthy();
    // No download button exists in the fallback, so the "use the button
    // above" hint must not appear either.
    expect(screen.queryByText(/use the button above/i)).toBeNull();
  });

  it('shows the download hint on step 1 when a download URL is configured', () => {
    renderWizard({ downloadUrl: DOWNLOAD_URL });
    expect(screen.getByRole('link', { name: /Download installer/i })).toBeTruthy();
    expect(screen.getByText(/use the button above/i)).toBeTruthy();
  });

  it('keeps waiting on step 3 while the shared connect flow is still launching', () => {
    renderWizard({ connectStatus: 'launched' });

    fireEvent.click(screen.getByRole('button', { name: /I've downloaded it/i }));
    fireEvent.click(screen.getByRole('button', { name: 'Connect E2V Desktop' }));

    expect(screen.getByText(/Connecting E2V Desktop/i)).toBeTruthy();
    expect(screen.queryByRole('heading', { name: 'Desktop connected' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Continue to dashboard' })).toBeNull();
  });

  it('shows the shared connect failure on step 3 with a way back to retry', () => {
    renderWizard({ connectStatus: 'failed', connectError: 'A desktop is already paired to this account.' });

    fireEvent.click(screen.getByRole('button', { name: /I've downloaded it/i }));
    fireEvent.click(screen.getByRole('button', { name: 'Connect E2V Desktop' }));

    expect(screen.getByText(/A desktop is already paired to this account/i)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(screen.getByText(/SmartScreen/i)).toBeTruthy();
  });
  it('shows the wizard for an abandoned paired device instead of returning null', () => {
    // Regression: App mounted the wizard for abandoned users while
    // hasPairedDevice=true made the wizard render nothing at all.
    const { onRequestDownload } = renderWizard({ hasPairedDevice: true, abandoned: true });
    expect(screen.getByRole('dialog')).toBeTruthy();
    expect(screen.getByText(/Download E2V Tracker/i)).toBeTruthy();
    expect(onRequestDownload).toHaveBeenCalledTimes(1);
  });

  it('still hides for a usable paired device', () => {
    renderWizard({ hasPairedDevice: true, abandoned: false });
    expect(screen.queryByRole('dialog')).toBeNull();
  });
});
