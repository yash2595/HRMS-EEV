// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ColorModeToggle } from './ColorModeToggle';
import { defaultTheme } from './theme';

describe('ColorModeToggle', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('offers light mode from the dark default theme and calls back with light', () => {
    const onToggle = vi.fn();
    render(<ColorModeToggle theme={defaultTheme} mode={null} onToggle={onToggle} />);
    const button = screen.getByRole('button', { name: 'Switch to light theme' });
    expect(button.getAttribute('aria-pressed')).toBe('true');
    fireEvent.click(button);
    expect(onToggle).toHaveBeenCalledWith('light');
  });

  it('offers dark mode when the light override is active and calls back with dark', () => {
    const onToggle = vi.fn();
    render(<ColorModeToggle theme={defaultTheme} mode="light" onToggle={onToggle} />);
    const button = screen.getByRole('button', { name: 'Switch to dark theme' });
    expect(button.getAttribute('aria-pressed')).toBe('false');
    fireEvent.click(button);
    expect(onToggle).toHaveBeenCalledWith('dark');
  });

  it('keeps the customised theme when no override is set', () => {
    const onToggle = vi.fn();
    // Sandstone is a light background, so the toggle offers dark.
    render(<ColorModeToggle theme={{ background: 4, glass: 2 }} mode={null} onToggle={onToggle} />);
    expect(screen.getByRole('button', { name: 'Switch to dark theme' })).toBeTruthy();
  });
});
