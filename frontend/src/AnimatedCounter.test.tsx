// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { AnimatedCounter, easeOutCubic, prefersReducedMotion } from './AnimatedCounter';

describe('animated counter + dashboard animation polish', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('easeOutCubic is monotonic and clamped', () => {
    expect(easeOutCubic(0)).toBe(0);
    expect(easeOutCubic(1)).toBe(1);
    expect(easeOutCubic(0.5)).toBeGreaterThan(0.5);
    expect(easeOutCubic(-1)).toBe(0);
    expect(easeOutCubic(2)).toBe(1);
  });

  it('exposes the final formatted value immediately to assistive tech', () => {
    render(<AnimatedCounter value={1806} format={(n) => `${Math.round(n)}s`} />);
    expect(screen.getByLabelText('1806s')).toBeTruthy();
  });

  it('jumps straight to the final value with prefers-reduced-motion', () => {
    window.matchMedia = ((query: string) => ({
      matches: query.includes('prefers-reduced-motion'),
      media: query,
      onchange: null,
      addListener: vi.fn(),
      removeListener: vi.fn(),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      dispatchEvent: vi.fn(),
    }) as MediaQueryList) as typeof window.matchMedia;
    expect(prefersReducedMotion()).toBe(true);
    const { container } = render(<AnimatedCounter value={42} />);
    expect(container.textContent).toBe('42');
  });

});
