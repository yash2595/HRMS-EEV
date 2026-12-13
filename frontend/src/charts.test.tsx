// @vitest-environment jsdom
import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { DonutChart, TrendLineChart, VerticalGradientBarChart } from './charts';

describe('animated dashboard charts', () => {
  afterEach(() => {
    cleanup();
  });

  it('grows vertical bars from the baseline on mount', () => {
    const { container } = render(
      <VerticalGradientBarChart bars={[{ label: 'Mon', value: 5 }, { label: 'Tue', value: 8 }]} unit="h" />,
    );
    const bars = container.querySelectorAll('.chart-bar-anim');
    expect(bars).toHaveLength(2);
    // Effects have run: bars rest at full height.
    bars.forEach((bar) => {
      expect((bar as SVGRectElement).style.transform).toBe('scaleY(1)');
    });
  });

  it('draws trend lines in and fades points in after the line', () => {
    const { container } = render(
      <TrendLineChart
        points={[
          { label: 'Mon', value: 80 },
          { label: 'Tue', value: 90 },
        ]}
        unit="%"
      />,
    );
    expect(container.querySelector('.chart-line-draw')).toBeTruthy();
    expect(container.querySelectorAll('.chart-fade-in-delay')).toHaveLength(2);
  });

  it('grows the donut in on mount', () => {
    const { container } = render(
      <DonutChart
        totalLabel="3"
        subtitle="Employee records"
        segments={[
          { label: 'Engineering', value: 2, color: '#1f9d63' },
          { label: 'Operations', value: 1, color: '#2f80c4' },
        ]}
      />,
    );
    expect(container.querySelector('.chart-grow-in')).toBeTruthy();
    expect(container.querySelector('.dn')).toBeTruthy();
  });

  it('renders the empty states without animation hooks', () => {
    const { container } = render(<VerticalGradientBarChart bars={[]} unit="h" />);
    expect(container.querySelector('.chart-bar-anim')).toBeNull();
    expect(container.textContent).toContain('No recorded metric data yet.');
  });
});
