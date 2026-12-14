import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

// Spec-compliance worker 3: dashboard animation polish + timeline/widget
// styles. Guards the classes/keyframes and the reduced-motion escape
// hatch so a later edit cannot silently drop them.
const styles = readFileSync(new URL('./styles.css', import.meta.url), 'utf8');

describe('dashboard animation polish styles (worker 3)', () => {
  it('defines stat-card entrance/hover, timeline segments and widget cards', () => {
    for (const cls of ['.animated-counter', '.anim-card-in', '.stat-card', '.activity-timeline-track',
      '.activity-timeline-segment', '.activity-timeline-legend', '.dashboard-widget-card', '.sparkline-draw']) {
      expect(styles).toContain(cls);
    }
    expect(styles).toContain('@keyframes w3-card-in');
    expect(styles).toContain('@keyframes w3-segment-in');
    expect(styles).toContain('.stat-card:hover');
  });

  it('keeps reduced-motion guards for the new animations', () => {
    expect(styles).toContain('@media (prefers-reduced-motion: reduce)');
    expect(styles).toContain('.activity-timeline-segment, .sparkline-draw polyline');
    expect(styles).toContain('animation: none !important');
  });
});
