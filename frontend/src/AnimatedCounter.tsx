import { useEffect, useRef, useState } from 'react';

/**
 * Animated stat counter (dashboard polish, worker 3): counts from the
 * previous value to the new one with an ease-out curve. CSS/micro-
 * interaction only — no animation library. Honours
 * prefers-reduced-motion by jumping straight to the final value, and
 * always exposes the final formatted value to assistive tech.
 */
export function prefersReducedMotion(): boolean {
  return typeof window !== 'undefined'
    && typeof window.matchMedia === 'function'
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

export function easeOutCubic(progress: number): number {
  const clamped = Math.min(1, Math.max(0, progress));
  return 1 - (1 - clamped) ** 3;
}

export function AnimatedCounter({
  value,
  format = (n: number) => String(Math.round(n)),
  durationMs = 700,
  className,
}: {
  value: number;
  format?: (n: number) => string;
  durationMs?: number;
  className?: string;
}) {
  const [display, setDisplay] = useState(() => (prefersReducedMotion() ? value : 0));
  const fromRef = useRef(0);
  const frameRef = useRef<number | null>(null);

  useEffect(() => {
    if (!Number.isFinite(value) || prefersReducedMotion() || durationMs <= 0) {
      setDisplay(value);
      fromRef.current = value;
      return undefined;
    }
    const from = fromRef.current;
    if (from === value) {
      setDisplay(value);
      return undefined;
    }
    let start: number | null = null;
    const tick = (now: number) => {
      if (start === null) start = now;
      const progress = (now - start) / durationMs;
      const current = from + (value - from) * easeOutCubic(progress);
      setDisplay(current);
      if (progress < 1) {
        frameRef.current = window.requestAnimationFrame(tick);
      } else {
        fromRef.current = value;
        setDisplay(value);
      }
    };
    frameRef.current = window.requestAnimationFrame(tick);
    return () => {
      if (frameRef.current !== null) window.cancelAnimationFrame(frameRef.current);
      fromRef.current = value;
    };
  }, [value, durationMs]);

  return (
    <span className={className ? `animated-counter ${className}` : 'animated-counter'} aria-label={format(value)}>
      <span aria-hidden="true">{format(display)}</span>
    </span>
  );
}
