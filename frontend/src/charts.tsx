import { type CSSProperties, useEffect, useId, useState } from 'react';

export type PortalIconName =
  | 'home'
  | 'cal'
  | 'calok'
  | 'task'
  | 'users'
  | 'uadd'
  | 'usr'
  | 'plane'
  | 'clock'
  | 'brief'
  | 'bars'
  | 'trend'
  | 'doc'
  | 'bell'
  | 'book'
  | 'building'
  | 'layers'
  | 'mon'
  | 'shield'
  | 'shok'
  | 'gear'
  | 'ok'
  | 'cup'
  | 'bolt'
  | 'mail'
  | 'upload'
  | 'cloud'
  | 'folder'
  | 'hourglass'
  | 'coins'
  | 'umbrella'
  | 'trophy'
  | 'clip'
  | 'vid'
  | 'code'
  | 'box'
  | 'exit'
  | 'mega'
  | 'pin'
  | 'pulse'
  | 'grid'
  | 'sun'
  | 'moon'
  | 'cadd'
  | 'sparkle'
  | 'headset'
  | 'lock';

const ICON_PATHS: Record<PortalIconName, string> = {
  home: 'M3 11l9-8 9 8M5.5 9.5V21h13V9.5',
  cal: 'M8 3v4M16 3v4M3.5 10h17',
  calok: 'M8 3v4M16 3v4M3.5 10h17M9 15.2l2 2 4-4',
  task: 'M8.5 12l2.5 2.5 4.5-5',
  users: 'M2.8 20c.4-3.6 3-5.6 6.2-5.6s5.8 2 6.2 5.6M17.5 14.2c2.2.2 3.8 1.8 4.1 4.3',
  uadd: 'M3.5 20c.5-3.8 3.2-6 6.5-6M18 8v6M15 11h6',
  usr: 'M3 20c.4-3.5 3-5.5 6-5.5M19.2 18.2l2 2',
  plane: 'M21 3 3 10l7 3 3 7zM10 13l11-10',
  clock: 'M12 7v5l3 2',
  brief: 'M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M3 13h18',
  bars: 'M6 20v-8M12 20V5M18 20v-11',
  trend: 'm3 17 6-6 4 4 8-9',
  doc: 'M6 3h8l4 4v14H6zM9 12h6M9 16h6',
  bell: 'M6 16v-5a6 6 0 0 1 12 0v5l2 2H4zM10 21h4',
  book: 'M3 5h7a2 2 0 0 1 2 2v13a2 2 0 0 0-2-2H3zM21 5h-7a2 2 0 0 0-2 2v13a2 2 0 0 1 2-2h7z',
  building: 'M9 7h2M13 7h2M9 11h2M13 11h2M9 15h2M13 15h2M10 21v-3h4v3',
  layers: 'm12 3-9 5 9 5 9-5zM3 12.5l9 5 9-5M3 17l9 5 9-5',
  mon: 'M8 20h8M12 16v4',
  shield: 'M12 3 4.5 6v6c0 4.5 3.2 7.8 7.5 9 4.3-1.2 7.5-4.5 7.5-9V6zM12 8v5M12 16v.5',
  shok: 'M12 3 4.5 6v6c0 4.5 3.2 7.8 7.5 9 4.3-1.2 7.5-4.5 7.5-9V6zM8.8 12l2.2 2.2 4.2-4.4',
  gear: 'M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
  ok: 'm8 12.3 2.8 2.8L16 9.5',
  cup: 'M4 9h13v4a5 5 0 0 1-5 5H9a5 5 0 0 1-5-5zM17 10h2a2 2 0 0 1 0 4h-2M8 3v3M12 3v3',
  bolt: 'M13 2 4 14h7l-1 8 9-12h-7z',
  mail: 'm3 7 9 6 9-6',
  upload: 'M12 16V4M7 9l5-5 5 5M4 20h16',
  cloud: 'M7 18a4.5 4.5 0 0 1-.6-9 6 6 0 0 1 11.5 1.5A4 4 0 0 1 17.5 18M12 12v8M9 15l3-3 3 3',
  folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
  hourglass: 'M6 3h12M6 21h12M7 3c0 5 3 6 5 9-2 3-5 4-5 9M17 3c0 5-3 6-5 9 2 3 5 4 5 9',
  coins: 'M3 7v5c0 1.7 2.7 3 6 3s6-1.3 6-3V7M15.5 10.5c3 .3 5.5 1.4 5.5 2.9v4c0 1.7-2.7 3-6 3-1.6 0-3-.3-4-.8',
  umbrella: 'M3 12a9 9 0 0 1 18 0zM12 12v7a2 2 0 0 0 4 0',
  trophy: 'M8 4h8v5a4 4 0 0 1-8 0zM8 6H4v1a4 4 0 0 0 4 4M16 6h4v1a4 4 0 0 1-4 4M12 13v4M8 21h8M10 17h4',
  clip: 'M9 4V3h6v1M9 10h6M9 14h6',
  vid: 'm16 10 5-3v10l-5-3',
  code: 'm8 8-4 4 4 4M16 8l4 4-4 4M13.5 6l-3 12',
  box: 'm12 3 8 4.5v9L12 21l-8-4.5v-9zM4 7.5 12 12l8-4.5M12 12v9',
  exit: 'M10 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h4m5-12 4 4-4 4m4-4H9',
  mega: 'M4 10h3l8-5v14l-8-5H4zM18.5 9a4 4 0 0 1 0 6M7 14l1.5 6h2.5L10 15',
  pin: 'M12 21s7-5.5 7-11a7 7 0 0 0-14 0c0 5.5 7 11 7 11z',
  pulse: 'M3 12h4l2.5-6 4 12 2.5-6H21',
  grid: '',
  sun: 'M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5M17.5 17.5 19 19M19 5l-1.5 1.5M6.5 17.5 5 19',
  cadd: 'M8 3v4M16 3v4M12 11v6M9 14h6',
  moon: 'M20 13.5A8 8 0 1 1 10.5 4a6.5 6.5 0 0 0 9.5 9.5z',
  sparkle: 'M12 3l1.9 5.6L19.5 10.5l-5.6 1.9L12 18l-1.9-5.6L4.5 10.5l5.6-1.9z',
  headset: 'M4 15v-3a8 8 0 0 1 16 0v3M19 20c0 1-1.5 2-4 2h-2',
  lock: 'M7 11V7a5 5 0 0 1 10 0v4',
};

export function PortalIcon({ name, size = 18 }: { name: PortalIconName; size?: number }) {
  return (
    <svg viewBox="0 0 24 24" width={size} height={size} fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      {name === 'cal' || name === 'calok' || name === 'cadd' ? <rect x="3.5" y="5" width="17" height="16" rx="3" /> : null}
      {name === 'task' ? <rect x="4" y="4" width="16" height="16" rx="3" /> : null}
      {name === 'users' ? <><circle cx="9" cy="8" r="3.2" /><circle cx="17" cy="9" r="2.4" /></> : null}
      {name === 'uadd' ? <circle cx="10" cy="8" r="3.5" /> : null}
      {name === 'usr' ? <><circle cx="9" cy="8" r="3.5" /><circle cx="17" cy="16" r="3" /></> : null}
      {name === 'clock' || name === 'ok' ? <circle cx="12" cy="12" r="9" /> : null}
      {name === 'brief' ? <rect x="3" y="7" width="18" height="13" rx="2" /> : null}
      {name === 'building' ? <rect x="5" y="3" width="14" height="18" rx="1.5" /> : null}
      {name === 'mon' ? <rect x="3" y="4" width="18" height="12" rx="2" /> : null}
      {name === 'gear' ? <circle cx="12" cy="12" r="3" /> : null}
      {name === 'mail' ? <rect x="3" y="5" width="18" height="14" rx="2" /> : null}
      {name === 'coins' ? <ellipse cx="9" cy="7" rx="6" ry="3" /> : null}
      {name === 'clip' ? <rect x="5" y="4" width="14" height="17" rx="2.5" /> : null}
      {name === 'vid' ? <rect x="3" y="6" width="13" height="12" rx="3" /> : null}
      {name === 'pin' || name === 'sun' ? <circle cx="12" cy={name === 'pin' ? 10 : 12} r={name === 'pin' ? 2.5 : 4} /> : null}
      {name === 'headset' ? <><rect x="3" y="14" width="4" height="6" rx="1.5" /><rect x="17" y="14" width="4" height="6" rx="1.5" /></> : null}
      {name === 'lock' ? <rect x="5" y="11" width="14" height="10" rx="2.5" /> : null}
      {name === 'grid' ? <><rect x="4" y="4" width="7" height="7" rx="1.5" /><rect x="13" y="4" width="7" height="7" rx="1.5" /><rect x="4" y="13" width="7" height="7" rx="1.5" /><rect x="13" y="13" width="7" height="7" rx="1.5" /></> : null}
      {ICON_PATHS[name] ? <path d={ICON_PATHS[name]} /> : null}
    </svg>
  );
}

export function BrandLogoSvg({ size = 40 }: { size?: number }) {
  const gradId = useId();
  return (
    <svg viewBox="0 0 40 40" width={size} height={size} fill="none" stroke={`url(#${gradId})`} strokeWidth="3.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <defs>
        <linearGradient id={gradId} x1="0" y1="1" x2="1" y2="0">
          <stop offset="0" stopColor="#2ee6c8" />
          <stop offset="1" stopColor="#7be37a" />
        </linearGradient>
      </defs>
      <path d="M6 30c4 2 12 2 18-4 5-5 7-11 10-16-9 0-17 2-22 8-3 3-4 7-6 12zM12 24c5-1 10-4 14-10" />
    </svg>
  );
}

export function SparklineSvg({ values, color }: { values: number[]; color: string }) {
  if (values.length < 2) return null;
  const max = Math.max(...values);
  const min = Math.min(...values);
  const span = max - min || 1;
  const points = values.map((v, i) => {
    const x = (i / (values.length - 1)) * 100;
    const y = 30 - ((v - min) / span) * 24;
    return `${x.toFixed(1)},${y.toFixed(1)}`;
  });
  return (
    <svg className="sparkline-draw" viewBox="0 0 100 34" preserveAspectRatio="none" aria-hidden="true">
      <path d={`M${points.join('L')}L100,34L0,34Z`} fill={color} opacity=".16" />
      <polyline points={points.join(' ')} fill="none" stroke={color} strokeWidth="1.9" vectorEffect="non-scaling-stroke" />
    </svg>
  );
}

export type DonutSegment = {
  label: string;
  value: number;
  color: string;
  displayValue?: string;
  secondaryValue?: string;
};

export function DonutChart({
  totalLabel,
  subtitle,
  segments,
  compact = false,
  mode = 'compact',
}: {
  totalLabel: string;
  subtitle: string;
  segments: DonutSegment[];
  compact?: boolean;
  mode?: 'compact' | 'lead' | 'hr';
}) {
  const sum = segments.reduce((acc, s) => acc + Math.max(0, s.value), 0);
  const circumference = 276.46;
  let offset = 0;

  const ringWidth = mode === 'hr' ? 168 : mode === 'lead' ? 148 : compact ? 136 : 164;
  const strokeWidth = mode === 'hr' ? 15 : mode === 'lead' ? 13 : 14;

  const ring = (
    <div className="dn chart-grow-in" style={{ margin: compact || mode !== 'compact' ? '0 auto' : '4px auto 10px', flex: 'none', width: ringWidth, height: ringWidth }}>
      <svg viewBox="0 0 120 120" width="100%" height="100%">
        <circle cx="60" cy="60" r="44" fill="none" stroke="var(--tk)" strokeWidth={strokeWidth} />
        {sum > 0 && segments.map((seg) => {
          const val = Math.max(0, seg.value);
          if (val === 0) return null;
          const length = (val / sum) * circumference;
          const gap = segments.filter((x) => x.value > 0).length > 1 ? 1.2 : 0;
          const dashLen = Math.max(0, length - gap);
          const curOffset = offset;
          offset += length;
          const pct = Math.round((val / sum) * 100);
          return (
            <circle
              key={seg.label}
              cx="60"
              cy="60"
              r="44"
              fill="none"
              stroke={seg.color}
              strokeWidth={strokeWidth}
              strokeDasharray={`${dashLen.toFixed(2)} ${(circumference - dashLen).toFixed(2)}`}
              strokeDashoffset={(-curOffset).toFixed(2)}
            >
              <title>{`${seg.label}: ${seg.displayValue ?? seg.value} (${pct}%)`}</title>
            </circle>
          );
        })}
      </svg>
      <div className="dc">
        <b style={mode === 'hr' ? { fontSize: 30, lineHeight: 1 } : mode === 'lead' ? { fontSize: 13.5 } : compact ? { fontSize: 16 } : undefined}>
          {totalLabel}
        </b>
        <small style={{ fontSize: 10.5, lineHeight: 1.2, maxWidth: 84, margin: '2px auto 0' }}>{subtitle}</small>
      </div>
    </div>
  );

  if (mode === 'hr') {
    return (
      <div className="wov">
        {ring}
        <div className="f1" style={{ minWidth: 185 }}>
          {segments.map((seg) => {
            const pct = sum > 0 ? Math.round((Math.max(0, seg.value) / sum) * 200) / 2 : 0;
            return (
              <div className="wol" key={seg.label}>
                <i style={{ background: seg.color }} />
                <span>{seg.label}</span>
                <b>{Number.isInteger(pct) ? pct : pct.toFixed(1)}%</b>
                <b>{seg.displayValue ?? seg.value}</b>
              </div>
            );
          })}
        </div>
      </div>
    );
  }

  if (mode === 'lead') {
    return (
      <div style={{ display: 'flex', gap: 16, alignItems: 'center', flexWrap: 'wrap' }}>
        {ring}
        <div style={{ flex: 1, minWidth: 160 }}>
          {segments.map((seg) => (
            <div key={seg.label} style={{ display: 'grid', gridTemplateColumns: 'auto 1fr auto auto', gap: 8, alignItems: 'center', padding: '7px 0', fontSize: 12.5 }}>
              <i style={{ width: 9, height: 9, borderRadius: '50%', background: seg.color }} />
              <span>{seg.label}</span>
              <b style={{ fontWeight: 600 }}>{seg.displayValue ?? seg.value}</b>
              {seg.secondaryValue ? <small>({seg.secondaryValue})</small> : null}
            </div>
          ))}
        </div>
      </div>
    );
  }

  const legend = (
    <div>
      {segments.map((seg) => (
        <div className="li" key={seg.label} style={{ '--c': seg.color } as CSSProperties}>
          <span className="dot" style={{ width: 22, height: 22 }}><i /></span>
          <b>{seg.label}</b>
          <b>{seg.displayValue ?? seg.value}</b>
        </div>
      ))}
    </div>
  );

  if (compact) {
    return (
      <div style={{ display: 'flex', gap: 14, alignItems: 'center', flexWrap: 'wrap' }}>
        {ring}
        <div style={{ flex: 1, minWidth: 155 }}>{legend}</div>
      </div>
    );
  }

  return <>{ring}{legend}</>;
}

export function TrendLineChart({
  points,
  unit = '%',
  emptyLabel = 'No recorded attendance trend data for this range yet.',
}: {
  points: { label: string; value: number; tooltip?: string }[];
  unit?: string;
  emptyLabel?: string;
}) {
  const gradId = useId();
  if (points.length === 0) {
    return <p className="dashboard-empty">{emptyLabel}</p>;
  }
  const safePoints = points.length === 1 ? [points[0], points[0]] : points;
  const maxVal = Math.max(1, ...safePoints.map((p) => p.value));
  const minVal = Math.min(0, ...safePoints.map((p) => p.value));
  const topVal = unit === '%' ? 100 : Math.ceil(maxVal * 1.15);
  const bottomVal = unit === '%' ? Math.min(80, Math.floor(minVal)) : 0;
  const range = topVal - bottomVal || 1;

  const xPos = (i: number) => (points.length === 1 ? 183 : 44 + (i * 286) / Math.max(1, safePoints.length - 1));
  const yPos = (v: number) => 112 - ((v - bottomVal) / range) * 90;

  const coords = safePoints.map((p, i) => `${(44 + (i * 286) / Math.max(1, safePoints.length - 1)).toFixed(1)},${yPos(p.value).toFixed(1)}`);
  const highlightIdx = points.reduce((best, p, i, arr) => (p.value >= arr[best].value ? i : best), 0);
  const hx = xPos(highlightIdx);
  const hy = yPos(points[highlightIdx].value);
  const rawTicks = [0, 0.25, 0.5, 0.75, 1].map((f) => Math.round(bottomVal + range * f));
  const ticks = Array.from(new Set(rawTicks));

  return (
    <svg viewBox="-6 0 365 150" width="100%">
      <defs>
        <linearGradient id={gradId} x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stopColor="var(--a)" stopOpacity=".45" />
          <stop offset="1" stopColor="var(--a)" stopOpacity="0" />
        </linearGradient>
      </defs>
      {ticks.map((t, idx) => (
        <g key={`${t}-${idx}`}>
          <line x1="44" x2="330" y1={yPos(t)} y2={yPos(t)} stroke="var(--ln)" strokeDasharray="3 5" />
          <text x="38" y={yPos(t) + 4} textAnchor="end" fontSize="10" fill="var(--mu)">{t}{unit}</text>
        </g>
      ))}
      <path d={`M${coords.join('L')}L330,112L44,112Z`} fill={`url(#${gradId})`} />
      <polyline className="chart-line-draw" pathLength={100} points={coords.join(' ')} fill="none" stroke="var(--a)" strokeWidth="2.4" strokeLinejoin="round" />
      <line x1={hx} x2={hx} y1={hy} y2="112" stroke="var(--mu)" strokeDasharray="3 3" />
      <rect x={Math.max(58, Math.min(282, hx - 24))} y={Math.max(4, hy - 28)} width="48" height="20" rx="8" fill="var(--sb)" />
      <text x={Math.max(82, Math.min(306, hx))} y={Math.max(17, hy - 14)} textAnchor="middle" fontSize="10.5" fontWeight="700" fill="#fff">
        {points[highlightIdx].value}{unit}
      </text>
      {points.map((p, i) => (
        <g key={`${p.label}-${i}`} className="chart-fade-in-delay">
          <circle cx={xPos(i)} cy={yPos(p.value)} r="3.8" fill="#fff" stroke="var(--a)" strokeWidth="2">
            <title>{p.tooltip ?? `${p.label}: ${p.value}${unit}`}</title>
          </circle>
          <text x={xPos(i)} y="136" textAnchor="middle" fontSize="9.5" fill="var(--mu)">{p.label}</text>
        </g>
      ))}
    </svg>
  );
}

export function DualAttendanceLeaveChart({
  points,
  emptyLabel = 'No recorded attendance & leave trend yet.',
}: {
  points: { label: string; primary: number; secondary: number }[];
  emptyLabel?: string;
}) {
  const gradId = useId();
  if (points.length === 0) {
    return <p className="dashboard-empty">{emptyLabel}</p>;
  }
  const safe = points.length === 1 ? [points[0], points[0]] : points;
  const maxPrim = Math.max(2, ...safe.map((p) => p.primary));
  const maxSec = Math.max(2, ...safe.map((p) => p.secondary));
  const x = (i: number) => (points.length === 1 ? 210 : 40 + (i * 340) / Math.max(1, safe.length - 1));
  const y1 = (v: number) => 14 + (1 - v / maxPrim) * 130;
  const y2 = (v: number) => 14 + (1 - v / maxSec) * 130;
  const lineX = (i: number) => 40 + (i * 340) / Math.max(1, safe.length - 1);
  const p1 = safe.map((d, i) => `${lineX(i).toFixed(1)},${y1(d.primary).toFixed(1)}`);
  const p2 = safe.map((d, i) => `${lineX(i).toFixed(1)},${y2(d.secondary).toFixed(1)}`);

  const tickSteps = Math.min(4, maxPrim);
  const tickFracs = Array.from({ length: tickSteps + 1 }, (_, i) => i / Math.max(1, tickSteps));

  return (
    <svg viewBox="0 0 420 182" width="100%">
      <defs>
        <linearGradient id={gradId} x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stopColor="var(--a)" stopOpacity=".38" />
          <stop offset="1" stopColor="var(--a)" stopOpacity="0" />
        </linearGradient>
      </defs>
      {tickFracs.map((frac, idx) => {
        const yVal = 14 + (1 - frac) * 130;
        const leftTick = Math.round(maxPrim * frac);
        const rightTick = Math.round(maxSec * frac);
        return (
          <g key={idx}>
            <line x1="40" x2="380" y1={yVal} y2={yVal} stroke="var(--ln)" strokeDasharray="3 5" />
            <text x="33" y={yVal + 4} textAnchor="end" fontSize="10.5" fill="var(--mu)">{leftTick}</text>
            <text x="387" y={yVal + 4} fontSize="10.5" fill="var(--mu)">{rightTick}</text>
          </g>
        );
      })}
      <path d={`M${p1.join('L')}L380,144L40,144Z`} fill={`url(#${gradId})`} />
      <polyline className="chart-line-draw" pathLength={100} points={p1.join(' ')} fill="none" stroke="var(--a)" strokeWidth="2.6" strokeLinejoin="round" strokeLinecap="round" />
      <polyline className="chart-line-draw" pathLength={100} points={p2.join(' ')} fill="none" stroke="#d1578b" strokeWidth="2.4" strokeLinejoin="round" strokeLinecap="round" />
      {points.map((d, i) => (
        <g key={`${d.label}-${i}`}>
          <circle cx={x(i)} cy={y1(d.primary)} r="4" fill="#fff" stroke="var(--a)" strokeWidth="2.2">
            <title>{`${d.label} · Attendance days: ${d.primary}`}</title>
          </circle>
          <circle cx={x(i)} cy={y2(d.secondary)} r="3.6" fill="#fff" stroke="#d1578b" strokeWidth="2.2">
            <title>{`${d.label} · Sessions: ${d.secondary}`}</title>
          </circle>
          <text x={x(i)} y="174" textAnchor="middle" fontSize="10.5" fill="var(--mu)">{d.label}</text>
        </g>
      ))}
    </svg>
  );
}

export function VerticalGradientBarChart({
  bars,
  unit = '',
  emptyLabel = 'No recorded metric data yet.',
}: {
  bars: { label: string; value: number }[];
  unit?: string;
  emptyLabel?: string;
}) {
  const gradId = useId();
  // Bars grow from the baseline on first paint and glide to new values on
  // updates (CSS transition on transform, see .chart-bar-anim). No new
  // framework, no layout change: the final geometry is identical.
  const [mounted, setMounted] = useState(false);
  useEffect(() => { setMounted(true); }, []);
  if (bars.length === 0) return <p className="dashboard-empty">{emptyLabel}</p>;
  const maxVal = unit === '%' ? 100 : Math.max(1, ...bars.map((b) => b.value));
  const widthPerBar = 294 / Math.max(1, bars.length);

  return (
    <svg viewBox="0 0 340 190" width="100%">
      <defs>
        <linearGradient id={gradId} x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stopColor="var(--a)" />
          <stop offset="1" stopColor="var(--b2)" />
        </linearGradient>
      </defs>
      {[0, 0.2, 0.4, 0.6, 0.8, 1].map((frac, idx) => {
        const val = Math.round(maxVal * frac);
        const y = 160 - frac * 135;
        return (
          <g key={idx}>
            <line x1="34" x2="334" y1={y} y2={y} stroke="var(--ln)" strokeDasharray="2 5" />
            <text x="28" y={y + 3} textAnchor="end" fontSize="9" fill="var(--mu)">{val}{unit}</text>
          </g>
        );
      })}
      {bars.map((b, i) => {
        const h = (b.value / maxVal) * 135;
        const xx = 38 + i * widthPerBar + 6;
        const barW = Math.max(10, widthPerBar - 12);
        const cx = xx + barW / 2;
        return (
          <g key={`${b.label}-${i}`}>
            <rect className="chart-bar-anim" x={xx} y={160 - h} width={barW} height={h} rx="4" fill={`url(#${gradId})`} style={{ transform: mounted ? 'scaleY(1)' : 'scaleY(0)' }} />
            <text className="chart-fade-in" x={cx} y={160 - h - 5} textAnchor="middle" fontSize="9.5" fill="var(--ink)">{b.value}{unit}</text>
            <text x={cx} y="176" textAnchor="middle" fontSize="9.5" fill="var(--mu)">{b.label}</text>
          </g>
        );
      })}
    </svg>
  );
}

export function StackedWorkBars({
  days,
  emptyLabel = 'No team daily breakdown recorded yet.',
}: {
  days: { label: string; title: string; primary: number; secondary: number }[];
  emptyLabel?: string;
}) {
  const [hoverIndex, setHoverIndex] = useState<number | null>(null);
  if (days.length === 0) return <p className="dashboard-empty">{emptyLabel}</p>;
  const maxTotal = Math.max(1, ...days.map((d) => d.primary + d.secondary));

  return (
    <>
      <div className="wb">
        {days.map((d, i) => {
          const pH = (d.primary / maxTotal) * 124;
          const sH = (d.secondary / maxTotal) * 124;
          return (
            <div
              key={`${d.label}-${i}`}
              className={`wc ${hoverIndex === i ? 'sh' : ''}`}
              onMouseEnter={() => setHoverIndex(i)}
              onMouseLeave={() => setHoverIndex(null)}
            >
              <div className="tp">
                <b>{d.title}</b>
                <br />Recorded Days: {d.primary}
                <br />Sessions: {d.secondary}
              </div>
              <div className="st">
                <u style={{ height: `${Math.max(2, pH)}px`, background: 'var(--a)' }} />
                {d.secondary > 0 && <u style={{ height: `${sH}px`, background: 'color-mix(in srgb,var(--a) 42%,#fff)' }} />}
              </div>
              <span>{d.label}</span>
            </div>
          );
        })}
      </div>
      <div className="lg">
        <span><i style={{ background: 'var(--a)' }} />Recorded Workdays</span>
        <span><i style={{ background: 'color-mix(in srgb,var(--a) 42%,#fff)' }} />Work Sessions</span>
      </div>
    </>
  );
}

export function WeeklyHoursBars({
  days,
}: {
  days: { label: string; hours: number; caption: string; active?: boolean }[];
}) {
  const maxH = Math.max(10, ...days.map((d) => d.hours));
  const yTicks = [10, 8, 6, 4, 2, 0];
  return (
    <div style={{ display: 'flex', gap: 8 }}>
      <div className="yx">
        {yTicks.map((v) => <span key={v}>{v}h</span>)}
      </div>
      <div className="wb" style={{ flex: 1, height: 'auto', alignItems: 'flex-start' }}>
        {days.map((d, idx) => {
          const barHeight = Math.min(125, Math.max(d.hours > 0 ? 6 : 0, (d.hours / maxH) * 125));
          return (
            <div className="wc" key={`${d.label}-${idx}`}>
              <div className="st" style={{ height: 125 }}>
                <u style={{ height: `${barHeight}px`, background: 'var(--a)', opacity: d.active ? 1 : 0.62 }} />
              </div>
              <span>{d.label}</span>
              <small>{d.caption}</small>
            </div>
          );
        })}
      </div>
    </div>
  );
}

export function SkylineIllustration() {
  return (
    <div className="hil" aria-hidden="true">
      <svg viewBox="0 0 320 120" width="100%" height="120">
        <path d="M0 114c40-26 80-30 120-18s90 10 130-8 58-14 70-10v42H0z" style={{ fill: 'color-mix(in srgb,var(--a) 12%,transparent)' }} />
        <g fill="none" strokeWidth="1.6" style={{ stroke: 'var(--a)' }}>
          <path d="M118 112V34l68-20v98z" style={{ fill: 'color-mix(in srgb,var(--a) 16%,transparent)' }} />
          <path d="M186 14l44 16v82h-44z" style={{ fill: 'color-mix(in srgb,var(--a) 30%,transparent)' }} />
          <path d="M80 112V80l38-6v38z" style={{ fill: 'color-mix(in srgb,var(--a) 10%,transparent)' }} />
          {[1, 2, 3, 4, 5].map((k) => (
            <path key={k} d={`M118 ${34 + k * 14}l68-20M186 ${14 + k * 14}l44 16`} opacity=".7" />
          ))}
          <path d="M135 29v83M152 24v88M169 19v93M201 19.5v92.5M215 24.5v87.5M93 78v34M106 76v36M80 94l38-5" opacity=".7" />
          <path d="M14 112h292" strokeWidth="2" />
        </g>
        <g fill="#1f9d63">
          <circle cx="58" cy="90" r="15" opacity=".55" />
          <circle cx="252" cy="82" r="19" opacity=".55" />
          <circle cx="279" cy="95" r="11" opacity=".5" />
        </g>
        <path d="M58 102v10M252 98v14M279 104v8" stroke="#7a5a3a" strokeWidth="2.4" />
      </svg>
    </div>
  );
}

export function ClipboardIllustration() {
  return (
    <svg viewBox="0 0 124 112" width="124" height="112" aria-hidden="true">
      <g transform="rotate(-8 56 56)">
        <rect x="20" y="14" width="64" height="86" rx="9" strokeWidth="2.4" style={{ fill: 'color-mix(in srgb,var(--a) 20%,transparent)', stroke: 'var(--a)' }} />
        <rect x="37" y="7" width="30" height="13" rx="4" style={{ fill: 'var(--a)' }} />
        {[34, 54, 74].map((v) => (
          <g key={v}>
            <rect x="30" y={v} width="12" height="12" rx="3" fill="none" strokeWidth="2" style={{ stroke: 'var(--a)' }} />
            <path d={`m32.6 ${v + 6} 2.6 2.6 4.6-5.2`} fill="none" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" style={{ stroke: 'var(--a)' }} />
            <path d={`M48 ${v + 3.5}h26M48 ${v + 9}h17`} strokeWidth="2.2" strokeLinecap="round" style={{ stroke: 'var(--mu)' }} />
          </g>
        ))}
      </g>
      <path d="M101 94c-1-14 4-24 11-31M101 94c-5-10-13-15-21-15M101 94c2-8 8-12 15-13" fill="none" stroke="#1f9d63" strokeWidth="3" strokeLinecap="round" />
      <path d="M90 92h22l-3.5 16h-15z" strokeWidth="2" style={{ fill: 'color-mix(in srgb,var(--a) 30%,transparent)', stroke: 'var(--a)' }} />
    </svg>
  );
}
