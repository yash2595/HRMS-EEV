// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { DesktopOutdatedNotice } from './DesktopOutdatedNotice';

const EXACT_PROMPT =
  'Your EEV Desktop is an older version. Download the latest (0.1.24) and install it over the old one — your pairing and saved time stay.';

describe('DesktopOutdatedNotice', () => {
  afterEach(() => cleanup());

  it('shows the exact plain prompt + same-origin download for a connected older companion', () => {
    render(<DesktopOutdatedNotice appVersion="0.1.23" connected />);
    expect(screen.getByText(EXACT_PROMPT)).toBeTruthy();
    const link = screen.getByRole('link', { name: 'Download latest EEV Desktop (0.1.24)' });
    expect(link.getAttribute('href')).toBe('/downloads/EEV-Workforce-Setup.exe');
    expect(link.getAttribute('download')).toBe('EEV-Workforce-Setup.exe');
  });

  it('shows nothing for current or newer versions', () => {
    for (const appVersion of ['0.1.24', '0.1.25', '0.2.0', '1.0.0']) {
      const { container, unmount } = render(
        <DesktopOutdatedNotice appVersion={appVersion} connected />,
      );
      expect(container.textContent).toBe('');
      unmount();
    }
  });

  it('never false-prompts when the version is missing or unparseable', () => {
    for (const appVersion of [undefined, null, '', '  ', 'test', '0.1', 'latest', '0.1.x']) {
      const { container, unmount } = render(
        <DesktopOutdatedNotice appVersion={appVersion} connected />,
      );
      expect(container.textContent).toBe('');
      unmount();
    }
  });

  it('shows nothing while disconnected (connect prompts own that state)', () => {
    const { container } = render(<DesktopOutdatedNotice appVersion="0.1.1" connected={false} />);
    expect(container.textContent).toBe('');
  });

  it('honours a configurable current version', () => {
    render(<DesktopOutdatedNotice appVersion="0.1.24" connected currentVersion="0.2.0" />);
    expect(screen.getByText(/Download the latest \(0\.2\.0\)/)).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Download latest EEV Desktop (0.2.0)' })
      .getAttribute('href')).toBe('/downloads/EEV-Workforce-Setup.exe');
  });
});
