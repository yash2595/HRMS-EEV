import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

// Group 7 (Dec 2026, PDF §11/§13): animation-rich UI on the existing CSS
// setup — no Tailwind/Framer. Guards the animation classes/keyframes and
// their hook-up points so a later edit cannot silently drop them.
const styles = readFileSync(new URL('./styles.css', import.meta.url), 'utf8');
const app = readFileSync(new URL('./App.tsx', import.meta.url), 'utf8');
const presence = readFileSync(new URL('./DesktopPresencePanel.tsx', import.meta.url), 'utf8');

describe('g7 animations (existing CSS setup)', () => {
  it('defines the animation keyframes and classes', () => {
    for (const keyframe of ['g7-fade-up', 'g7-fade-in', 'g7-pop', 'g7-bar-grow', 'g7-live-pulse']) {
      expect(styles).toContain(`@keyframes ${keyframe}`);
    }
    for (const cls of ['.anim-page', '.anim-live-dot', '.login-panel']) {
      expect(styles).toContain(cls);
    }
    expect(styles).toContain('.wb .st');
    expect(styles).toContain('.dn');
  });

  it('keeps the reduced-motion escape hatch that collapses all animations', () => {
    expect(styles).toContain('@media (prefers-reduced-motion: reduce)');
    expect(styles).toContain('animation-duration: .01ms !important');
  });

  it('wraps route content in a keyed .anim-page div so entrances replay on navigation', () => {
    expect(app).toContain('className="anim-page"');
    expect(app).toContain('key={location.pathname}');
  });

  it('pulses the live-presence dot while live updates stream', () => {
    expect(presence).toContain('anim-live-dot');
  });
});
