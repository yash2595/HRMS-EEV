// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { DesktopHandoffNotice } from './App';
import { useDesktopConnect } from './desktopConnect';
import type { DesktopHandoff } from './api';

const PAIRING_CODE = 'a'.repeat(64);
const DEVICE_UUID = '123e4567-e89b-42d3-a456-426614174000';
const LAUNCH_URL = `eevworkforce://device/pair?pairing_code=${PAIRING_CODE}&client_device_uuid=${DEVICE_UUID}`;

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function installFetchMock(handlers: {
  autoPair?: () => Response;
  statusSequence?: boolean[];
}) {
  let statusCalls = 0;
  const statusSequence = handlers.statusSequence ?? [true];
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
    const url = typeof input === 'string' ? input : input.toString();
    if (url.includes('/api/v1/desktop/enrollments/auto-pair')) {
      return handlers.autoPair ? handlers.autoPair() : jsonResponse({ data: { launch_url: LAUNCH_URL } }, 201);
    }
    if (url.includes('/api/v1/desktop/status')) {
      const connected = statusSequence[Math.min(statusCalls, statusSequence.length - 1)];
      statusCalls += 1;
      return jsonResponse({ data: { connected, state: connected ? 'connected' : 'not_connected', device_id: 24, max_age_seconds: 90, last_heartbeat_at_utc: new Date().toISOString() } });
    }
    return jsonResponse({ data: [] });
  });
}

// The copy fallback writes the one-time link to the clipboard and
// never prints it on screen (shoulder-surfing / screenshot leak), so
// tests observe the clipboard write itself, not the page body.
function installClipboardMock(writeText: (value: string) => Promise<void>) {
  Object.defineProperty(window.navigator, 'clipboard', {
    value: { writeText },
    configurable: true,
  });
}

function Harness({ navigate, handoff, canPair = true, readinessState }: {
  navigate: (url: string) => void;
  handoff?: DesktopHandoff | null;
  canPair?: boolean;
  readinessState?: string;
}) {
  const connect = useDesktopConnect({ pollIntervalMs: 10, navigate });
  return (
    <DesktopHandoffNotice
      handoff={handoff ?? { status: 'not_paired' }}
      availableDevices={[]}
      canPair={canPair}
      desktopHeartbeatFresh={connect.status === 'connected'}
      readinessState={readinessState ?? 'not_paired'}
      connectStatus={connect.status}
      connectError={connect.error}
      connectLaunchUrl={connect.launchUrl}
      onConnect={() => void connect.connect()}
    />
  );
}

describe('DesktopHandoffNotice one-click connect', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('connects with one click: auto-pair, navigation, polling until Desktop connected', async () => {
    installFetchMock({ statusSequence: [false, true] });
    const navigate = vi.fn();
    render(<Harness navigate={navigate} />);

    const button = screen.getByRole('button', { name: 'Connect E2V Desktop' });
    expect(button.className).toContain('primary-button');
    // Copy is only a secondary fallback: nothing to copy before connecting.
    expect(screen.queryByRole('button', { name: /Link not opening\? Copy it/i })).toBeNull();
    // No competing copy-session / copy-pairing actions.
    expect(screen.queryByRole('button', { name: /Copy (session|pairing) link/i })).toBeNull();

    fireEvent.click(button);

    await waitFor(() => expect(navigate).toHaveBeenCalledWith(LAUNCH_URL));
    expect(screen.getByRole('button', { name: 'Connecting…' })).toBeTruthy();
    expect(screen.getByText(/Connecting E2V Desktop/i)).toBeTruthy();
    // The copy fallback appears only once a link exists, as a small secondary action.
    const copyButton = screen.getByRole('button', { name: /Link not opening\? Copy it/i });
    expect(copyButton.className).not.toContain('primary-button');

    await waitFor(() => expect(screen.getByText('Desktop connected')).toBeTruthy());
    expect(screen.queryByRole('button', { name: 'Connect E2V Desktop' })).toBeNull();
  });

  it('shows another-device banner with Pair this device, never Connected', () => {
    installFetchMock({});
    const navigate = vi.fn();
    render(<Harness navigate={navigate} handoff={{ status: 'device_selection_required', devices: [{ id: 24, name: 'Other PC (Device 24)' }] }} readinessState="another_device_connected" />);
    expect(screen.getByText(/Another device is connected to this account\. This computer is not paired/)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Pair this device' })).toBeTruthy();
    expect(screen.queryByText('Desktop connected')).toBeNull();
  });

  it('copy fallback shows Copy failed and never prints the link when the clipboard is blocked', async () => {
    installFetchMock({ statusSequence: [false] });
    // Browser blocks clipboard access (and jsdom has no legacy
    // execCommand copy either): the user gets a clean retry message,
    // and the one-time link itself must not appear on screen.
    installClipboardMock(vi.fn(async () => { throw new Error('clipboard blocked'); }));
    const navigate = vi.fn();
    render(<Harness navigate={navigate} />);

    fireEvent.click(screen.getByRole('button', { name: 'Connect E2V Desktop' }));
    await waitFor(() => expect(navigate).toHaveBeenCalledWith(LAUNCH_URL));

    fireEvent.click(screen.getByRole('button', { name: /Link not opening\? Copy it/i }));
    await waitFor(() => expect(screen.getByText(/Copy failed/i)).toBeTruthy());
    expect(document.body.textContent).not.toContain(LAUNCH_URL);
    expect(document.body.textContent).not.toContain(PAIRING_CODE);
  });

  it('copy fallback copies the CURRENT session link, not the first attempt (stale links are rejected)', async () => {
    const freshCode = 'b'.repeat(64);
    const staleCode = 'c'.repeat(64);
    const freshUrl = `eevworkforce://session/start?handoff=${freshCode}`;
    const staleUrl = `eevworkforce://session/start?handoff=${staleCode}`;
    const copied: string[] = [];
    installClipboardMock(vi.fn(async (value: string) => { copied.push(value); }));
    render(
      <DesktopHandoffNotice
        handoff={{
          status: 'launch_ready',
          launch_url: freshUrl,
          expires_at_utc: new Date(Date.now() + 10 * 60_000).toISOString(),
        }}
        availableDevices={[{ id: 25, name: 'E2V Workforce Windows Desktop (Device 25)' }]}
        canPair
        desktopHeartbeatFresh={false}
        readinessState="not_connected"
        connectStatus="launched"
        connectError=""
        connectLaunchUrl={staleUrl}
        onConnect={() => undefined}
      />,
    );

    fireEvent.click(screen.getByRole('button', { name: /Link not opening\? Copy it/i }));
    await waitFor(() => expect(screen.getByText(/copied — paste into the E2V Desktop Companion/i)).toBeTruthy());
    // The clipboard must receive the fresh link: every re-issue
    // invalidates the previous code server-side, so the stale first
    // link always fails. Neither link is printed on screen.
    expect(copied).toEqual([freshUrl]);
    expect(document.body.textContent).not.toContain(freshUrl);
    expect(document.body.textContent).not.toContain(staleUrl);
  });

  it('shows the server message and does not navigate when auto-pair 409s', async () => {
    installFetchMock({
      autoPair: () => jsonResponse({ message: 'Your account or this computer is already connected or connecting. Wait a few seconds and click Connect again; if it keeps happening, disconnect the old computer in Sessions & devices or ask Admin/HR for help.' }, 409),
    });
    const navigate = vi.fn();
    render(<Harness navigate={navigate} />);

    fireEvent.click(screen.getByRole('button', { name: 'Connect E2V Desktop' }));

    await waitFor(() => expect(screen.getByText(/already connected or connecting/i)).toBeTruthy());
    expect(navigate).not.toHaveBeenCalled();
    // The button stays available for a retry after the failure.
    expect(screen.getByRole('button', { name: 'Connect E2V Desktop' })).toBeTruthy();
  });

  it('lets an abandoned stale device connect without picking it from the device list', () => {
    const devices = [{ id: 24, name: 'E2V Workforce Windows Desktop (Device 24)' }];
    render(
      <DesktopHandoffNotice
        handoff={{ status: 'device_selection_required', devices }}
        availableDevices={devices}
        canPair
        desktopHeartbeatFresh={false}
        readinessState="stale"
        connectStatus="idle"
        connectError=""
        connectLaunchUrl={null}
        allowConnectWithoutDevice
        onConnect={() => undefined}
      />,
    );

    // No device picker: the stale device is replaced, not selected.
    expect(screen.queryByLabelText('Paired desktop device')).toBeNull();
    const button = screen.getByRole('button', { name: 'Connect E2V Desktop' });
    expect((button as HTMLButtonElement).disabled).toBe(false);
  });

  it('defaults to the preferred device instead of disabling Connect for multi-device accounts', () => {
    const devices = [
      { id: 24, name: 'E2V Workforce Windows Desktop (Device 24)' },
      { id: 25, name: 'E2V Workforce Windows Desktop (Device 25)' },
    ];
    const onConnect = vi.fn();
    render(
      <DesktopHandoffNotice
        handoff={{ status: 'device_selection_required', devices }}
        availableDevices={devices}
        canPair
        desktopHeartbeatFresh={false}
        readinessState="not_connected"
        connectStatus="idle"
        connectError=""
        connectLaunchUrl={null}
        preferredDeviceId={25}
        onConnect={onConnect}
      />,
    );

    const picker = screen.getByLabelText('Paired desktop device') as HTMLSelectElement;
    expect(picker.value).toBe('25');
    const button = screen.getByRole('button', { name: 'Connect E2V Desktop' }) as HTMLButtonElement;
    expect(button.disabled).toBe(false);
    fireEvent.click(button);
    expect(onConnect).toHaveBeenCalledWith(25);
  });

  it('shows the connected state with no connect action when the heartbeat is fresh', () => {
    render(
      <DesktopHandoffNotice
        handoff={{ status: 'connected' }}
        availableDevices={[]}
        canPair
        desktopHeartbeatFresh
        readinessState="connected"
        connectStatus="connected"
        connectError=""
        connectLaunchUrl={null}
        onConnect={() => undefined}
      />,
    );

    expect(screen.getByText('Desktop connected')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Connect E2V Desktop' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Copy/i })).toBeNull();
  });

  it('hides the connect action when the workspace cannot manage its own devices', () => {
    installFetchMock({});
    render(<Harness navigate={vi.fn()} canPair={false} />);

    expect(screen.queryByRole('button', { name: 'Connect E2V Desktop' })).toBeNull();
    expect(screen.getByText(/does not have permission to connect E2V Desktop/i)).toBeTruthy();
  });

  it('shows the exact outdated prompt + same-origin download when connected on an older version', () => {
    render(
      <DesktopHandoffNotice
        handoff={{ status: 'connected' }}
        availableDevices={[]}
        canPair
        desktopHeartbeatFresh
        desktopAppVersion="0.1.23"
        readinessState="connected"
        connectStatus="connected"
        connectError=""
        connectLaunchUrl={null}
        onConnect={() => undefined}
      />,
    );
    expect(screen.getByText('Desktop connected')).toBeTruthy();
    expect(screen.getByText(
      'Your E2V Desktop is an older version. Download the latest (0.1.29) and install it over the old one — your pairing and saved time stay.',
    )).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Download latest E2V Desktop (0.1.29)' })
      .getAttribute('href')).toBe('/downloads/E2V-Workforce-Setup.exe');
  });

  it('shows no outdated prompt when connected on the current or an unknown version', () => {
    for (const desktopAppVersion of ['0.1.29', '0.2.0', null, undefined, 'test']) {
      const { unmount } = render(
        <DesktopHandoffNotice
          handoff={{ status: 'connected' }}
          availableDevices={[]}
          canPair
          desktopHeartbeatFresh
          desktopAppVersion={desktopAppVersion}
          readinessState="connected"
          connectStatus="connected"
          connectError=""
          connectLaunchUrl={null}
          onConnect={() => undefined}
        />,
      );
      expect(screen.getByText('Desktop connected')).toBeTruthy();
      expect(screen.queryByText(/older version/i)).toBeNull();
      expect(screen.queryByRole('link', { name: /Download latest E2V Desktop/i })).toBeNull();
      unmount();
    }
  });
});
