// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { GREETING_NAME_ONLY_TIMEOUT_MS, OrientationGreeting } from './OrientationGreeting';

describe('OrientationGreeting premium page (greeting first, then Start Video)', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.spyOn(window.HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
  });

  afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('shows name + designation auto-fetched from profile, E2V branding and steps', () => {
    render(
      <OrientationGreeting
        candidateName="Yash"
        designation="Web Developer Intern"
        audioUrl="/audio/greeting.mp3"
        videoDurationSeconds={3600}
        onDone={() => {}}
      />,
    );
    expect(screen.getByRole('heading', { name: /Welcome, Yash/ })).toBeTruthy();
    expect(screen.getByText('Web Developer Intern')).toBeTruthy();
    expect(screen.getByText('E2V Workforce')).toBeTruthy();
    expect(screen.getByText('Orientation video')).toBeTruthy();
    expect(screen.getByText('About 60 minutes')).toBeTruthy();
    expect(screen.getByText('Same video for everyone')).toBeTruthy();
    expect(screen.getByText(/skipping is off/i)).toBeTruthy();
    const audio = document.querySelector('audio');
    expect(audio?.getAttribute('preload')).toBe('auto');
    expect(audio?.getAttribute('src')).toBe('/audio/greeting.mp3');
  });

  it('Start Video stays disabled during the greeting and the video never auto-starts', async () => {
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl="/audio/greeting.mp3" onDone={onDone} />);
    const button = screen.getByRole('button', { name: 'Start Video' }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    fireEvent.click(button);
    expect(onDone).not.toHaveBeenCalled();

    fireEvent.ended(document.querySelector('audio')!);
    expect(button.disabled).toBe(false);
    // No auto-advance: even long after the greeting, only the click starts it.
    await act(async () => { vi.advanceTimersByTime(60_000); });
    expect(onDone).not.toHaveBeenCalled();

    fireEvent.click(button);
    expect(onDone).toHaveBeenCalledTimes(1);
    fireEvent.click(button);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('unlocks Start Video after the name-only beat when there is no audio', async () => {
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl={null} audioMissing onDone={onDone} />);
    expect(document.querySelector('audio')).toBeNull();
    const button = screen.getByRole('button', { name: 'Start Video' }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);

    await act(async () => { vi.advanceTimersByTime(GREETING_NAME_ONLY_TIMEOUT_MS); });
    expect(button.disabled).toBe(false);
    expect(onDone).not.toHaveBeenCalled();
    fireEvent.click(button);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('shows a non-blocking note with Play greeting and still unlocks when audio fails', async () => {
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl="/audio/broken.mp3" onDone={onDone} />);
    fireEvent.error(document.querySelector('audio')!);
    expect(screen.getByText(/could not be played/i)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Play greeting' })).toBeTruthy();
    await act(async () => { vi.advanceTimersByTime(GREETING_NAME_ONLY_TIMEOUT_MS); });
    const button = screen.getByRole('button', { name: 'Start Video' }) as HTMLButtonElement;
    expect(button.disabled).toBe(false);
    fireEvent.click(button);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('Play greeting after autoplay block re-locks Start until the greeting ends', async () => {
    vi.mocked(window.HTMLMediaElement.prototype.play).mockRejectedValueOnce(
      new DOMException('NotAllowedError', 'NotAllowedError'),
    );
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl="/audio/greeting.mp3" onDone={onDone} />);
    await act(async () => { await Promise.resolve(); });
    expect(screen.getByText(/could not be played/i)).toBeTruthy();

    vi.mocked(window.HTMLMediaElement.prototype.play).mockResolvedValue(undefined);
    fireEvent.click(screen.getByRole('button', { name: 'Play greeting' }));
    const button = screen.getByRole('button', { name: 'Start Video' }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    fireEvent.ended(document.querySelector('audio')!);
    expect(button.disabled).toBe(false);
    fireEvent.click(button);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('works without a designation (name only, no empty pill)', () => {
    render(<OrientationGreeting candidateName="Rahul" designation={null} audioUrl={null} audioMissing onDone={() => {}} />);
    expect(screen.getByRole('heading', { name: /Welcome, Rahul/ })).toBeTruthy();
    expect(document.querySelector('.orientation-greeting-designation')).toBeNull();
  });
});
