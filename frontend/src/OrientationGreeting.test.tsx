// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { GREETING_NAME_ONLY_TIMEOUT_MS, OrientationGreeting } from './OrientationGreeting';

describe('OrientationGreeting pre-roll', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.spyOn(window.HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
  });

  afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('shows the candidate name and preloads the greeting audio', () => {
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl="/audio/greeting.mp3" onDone={() => {}} />);
    expect(screen.getByRole('heading', { name: 'Welcome, Asha Verma' })).toBeTruthy();
    const audio = document.querySelector('audio');
    expect(audio?.getAttribute('preload')).toBe('auto');
    expect(audio?.getAttribute('src')).toBe('/audio/greeting.mp3');
  });

  it('keeps Continue disabled until the audio ends, then enables it and advances', async () => {
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl="/audio/greeting.mp3" onDone={onDone} />);
    const button = screen.getByRole('button', { name: 'Continue to video' }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    expect(onDone).not.toHaveBeenCalled();

    fireEvent.ended(document.querySelector('audio')!);
    expect(button.disabled).toBe(false);
    await act(async () => { vi.advanceTimersByTime(600); });
    expect(onDone).toHaveBeenCalledTimes(1);

    // The manual button must not double-fire the advance.
    fireEvent.click(button);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('advances after the timeout when there is no audio', async () => {
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl={null} audioMissing onDone={onDone} />);
    expect(screen.getByRole('heading', { name: 'Welcome, Asha Verma' })).toBeTruthy();
    expect(document.querySelector('audio')).toBeNull();
    expect((screen.getByRole('button', { name: 'Continue to video' }) as HTMLButtonElement).disabled).toBe(true);

    await act(async () => { vi.advanceTimersByTime(GREETING_NAME_ONLY_TIMEOUT_MS); });
    expect((screen.getByRole('button', { name: 'Continue to video' }) as HTMLButtonElement).disabled).toBe(false);
    await act(async () => { vi.advanceTimersByTime(600); });
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('advances on timeout when audio is missing, with the name card only and no synthetic voice', async () => {
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Rahul Jain" audioUrl={null} audioMissing onDone={onDone} />);
    expect(screen.getByText('Your orientation video will start shortly.')).toBeTruthy();
    await act(async () => { vi.advanceTimersByTime(GREETING_NAME_ONLY_TIMEOUT_MS); });
    await act(async () => { vi.advanceTimersByTime(600); });
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('shows a non-blocking note and still advances when the audio fails to load or play', async () => {
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl="/audio/broken.mp3" onDone={onDone} />);
    fireEvent.error(document.querySelector('audio')!);
    expect(screen.getByText(/could not be played/i)).toBeTruthy();
    await act(async () => { vi.advanceTimersByTime(GREETING_NAME_ONLY_TIMEOUT_MS); });
    await act(async () => { vi.advanceTimersByTime(600); });
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it('falls back to the timed advance when the browser blocks audio autoplay', async () => {
    vi.mocked(window.HTMLMediaElement.prototype.play).mockRejectedValue(new DOMException('NotAllowedError', 'NotAllowedError'));
    const onDone = vi.fn();
    render(<OrientationGreeting candidateName="Asha Verma" audioUrl="/audio/greeting.mp3" onDone={onDone} />);
    await act(async () => { await Promise.resolve(); });
    expect(screen.getByText(/could not be played/i)).toBeTruthy();
    await act(async () => { vi.advanceTimersByTime(GREETING_NAME_ONLY_TIMEOUT_MS); });
    await act(async () => { vi.advanceTimersByTime(600); });
    expect(onDone).toHaveBeenCalledTimes(1);
  });
});
