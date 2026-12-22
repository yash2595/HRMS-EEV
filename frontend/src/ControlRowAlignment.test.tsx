// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { MonthPicker } from './TcrMonthlyPage';

// Regression (2026-12-19 screenshot): the TCR Monthly month picker showed
// Previous month / Month label+input / Next month / "December 2026" on
// different vertical lines. Cause: .role-inline centered its children while
// labels stack a caption above a 40px control, so buttons/text floated half
// a caption above the input. Control rows must align on the control line.
// jsdom rewrites import.meta.url to http:, so read via the package root.
const styles = readFileSync('src/styles.css', 'utf8');

/** Body of the first rule whose selector list contains `selector` exactly. */
function ruleBody(selector: string): string {
  const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const match = new RegExp(`(^|[\\n,])\\s*${escaped}\\s*(,[^{]*)?\\{([^}]*)\\}`).exec(styles);
  if (!match) throw new Error(`No CSS rule found for ${selector}`);
  return match[3];
}

afterEach(cleanup);

describe('control/filter row alignment', () => {
  it('aligns .role-inline on the control line (flex-end), wrapping cleanly', () => {
    const body = ruleBody('.role-inline');
    expect(body).toContain('align-items: flex-end');
    expect(body).toContain('flex-wrap: wrap');
    expect(body).not.toContain('align-items: center');
  });

  it('gives plain text in .role-inline the same 40px band as inputs/buttons', () => {
    for (const selector of ['.role-inline > span', '.role-inline > strong']) {
      const body = ruleBody(selector);
      expect(body).toContain('min-height: 40px');
      expect(body).toContain('align-items: center');
    }
  });

  it('centers button/status rows instead of stretch', () => {
    for (const selector of ['.role-action-row', '.employee-actions', '.range-switcher',
      '.desktop-actions', '.auth-choice', '.employee-cal-nav']) {
      expect(ruleBody(selector), selector).toContain('align-items: center');
    }
    expect(ruleBody('.status-action-row')).toContain('flex-wrap: wrap');
  });

  it('normalizes primary buttons inside rows to the 40px control height', () => {
    for (const selector of ['.employee-actions .primary-button',
      '.att-controls-row .primary-button', '.role-inline .primary-button']) {
      const body = ruleBody(selector);
      expect(body, selector).toContain('min-height: 40px');
      expect(body, selector).toContain('margin-top: 0');
    }
  });

  it('keeps grid filter bars bottom-aligned with their controls', () => {
    expect(ruleBody('.att-controls-row')).toContain('align-items: flex-end');
    expect(ruleBody('.role-form.role-filter-bar')).toContain('align-items: end');
    expect(ruleBody('.admin-attendance-filters')).toContain('align-items: end');
  });

  it('renders the month picker as one control row: prev, label+input, next, label', () => {
    const { container } = render(<MonthPicker month="2026-12" onChange={() => {}} />);
    const row = container.querySelector('.role-inline');
    expect(row).not.toBeNull();
    const children = [...(row?.children ?? [])];
    expect(children.map((child) => child.tagName)).toEqual(['BUTTON', 'LABEL', 'BUTTON', 'STRONG']);
    expect(children[0].textContent).toBe('Previous month');
    expect(children[2].textContent).toBe('Next month');
    expect(children[3].textContent).toBe('December 2026');
    const input = children[1].querySelector('input');
    expect(input?.getAttribute('type')).toBe('month');
    expect(children[1].textContent).toContain('Month');
  });
});
