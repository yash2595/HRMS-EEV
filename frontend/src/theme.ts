export const backgrounds = [
  { name: 'Deep Teal', base: '#04161d', wash: '#0b4a52', glow: '#0f7f86', accent: '#1fb89a', sidebar: 'rgba(6,28,36,.74)', light: false },
  { name: 'Pine', base: '#0a2a1f', wash: '#1f5240', glow: '#7a6a2e', accent: '#2f9e6f', sidebar: 'rgba(12,46,34,.55)', light: false },
  { name: 'Midnight', base: '#0b1633', wash: '#1d3f7a', glow: '#b9822f', accent: '#3b82f6', sidebar: 'rgba(10,24,56,.55)', light: false },
  { name: 'Graphite', base: '#15161a', wash: '#3c3e47', glow: '#a8643a', accent: '#e08a4a', sidebar: 'rgba(24,24,28,.6)', light: false },
  { name: 'Sandstone', base: '#ecd9b8', wash: '#f7ecd6', glow: '#e0b078', accent: '#b9772f', sidebar: 'rgba(88,58,28,.64)', light: true },
  { name: 'Mist', base: '#cfe3dc', wash: '#ecf4f0', glow: '#9fcfc2', accent: '#2f8f7a', sidebar: 'rgba(22,70,62,.62)', light: true },
] as const;

export const glass = [
  { name: 'Clear', card: 'rgba(255,255,255,.12)', panel: 'rgba(255,255,255,.1)', ink: '#f4f8f6', muted: 'rgba(244,248,246,.72)', line: 'rgba(255,255,255,.26)', chip: 'rgba(255,255,255,.12)', track: 'rgba(255,255,255,.22)' },
  { name: 'Frost', card: 'rgba(255,255,255,.45)', panel: 'rgba(224,236,230,.5)', ink: '#14231d', muted: '#55685f', line: 'rgba(255,255,255,.62)', chip: 'rgba(255,255,255,.5)', track: 'rgba(255,255,255,.7)' },
  { name: 'Linen', card: 'rgba(255,247,232,.62)', panel: 'rgba(250,238,218,.56)', ink: '#2b2216', muted: '#75654f', line: 'rgba(255,250,240,.7)', chip: 'rgba(255,248,235,.55)', track: 'rgba(255,250,240,.75)' },
  { name: 'Sage', card: 'rgba(222,240,226,.56)', panel: 'rgba(208,230,214,.5)', ink: '#14281b', muted: '#50685a', line: 'rgba(240,255,244,.6)', chip: 'rgba(230,247,234,.5)', track: 'rgba(240,255,244,.72)' },
  { name: 'Stone', card: 'rgba(232,232,228,.56)', panel: 'rgba(220,220,216,.5)', ink: '#1e1f1c', muted: '#63645e', line: 'rgba(255,255,252,.6)', chip: 'rgba(240,240,236,.5)', track: 'rgba(250,250,246,.72)' },
  { name: 'Slate', card: 'rgba(205,219,238,.5)', panel: 'rgba(188,205,228,.48)', ink: '#101c2e', muted: '#4a5d78', line: 'rgba(235,243,255,.6)', chip: 'rgba(225,235,250,.5)', track: 'rgba(235,243,255,.7)' },
  { name: 'Onyx', card: 'rgba(10,12,14,.55)', panel: 'rgba(8,10,12,.5)', ink: '#eef2f1', muted: 'rgba(238,242,241,.68)', line: 'rgba(255,255,255,.16)', chip: 'rgba(255,255,255,.08)', track: 'rgba(255,255,255,.16)' },
] as const;

export type ThemeChoice = { background: number; glass: number };
const storageKey = 'eev-portal-theme-v1';
export const defaultTheme: ThemeChoice = { background: 0, glass: 0 };

export function isFlatDarkTheme(theme: ThemeChoice): boolean {
  const b = backgrounds[theme.background] ?? backgrounds[defaultTheme.background];
  const g = glass[theme.glass] ?? glass[defaultTheme.glass];
  return g.name === 'Clear' && !b.light;
}

export function validTheme(value: unknown): value is ThemeChoice {
  if (!value || typeof value !== 'object') return false;
  const candidate = value as Record<string, unknown>;
  return Number.isInteger(candidate.background) && Number.isInteger(candidate.glass)
    && Number(candidate.background) >= 0 && Number(candidate.background) < backgrounds.length
    && Number(candidate.glass) >= 0 && Number(candidate.glass) < glass.length;
}

export function loadTheme(): ThemeChoice {
  try {
    const stored = JSON.parse(localStorage.getItem(storageKey) ?? 'null');
    return validTheme(stored) ? stored : defaultTheme;
  } catch { return defaultTheme; }
}

export function saveTheme(theme: ThemeChoice): void {
  try { localStorage.setItem(storageKey, JSON.stringify(theme)); } catch { /* Browser storage may be unavailable. */ }
}

/**
 * Binary light/dark override (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
 *
 * ADDITIVE and demo-safe: null (the default) leaves the chosen
 * background/glass theme exactly as it was. 'light'/'dark' force a fixed
 * light or dark pairing on top of it, persisted per user in localStorage.
 * The customiser keeps working underneath — clearing the override restores
 * the customised theme unchanged.
 */
export type ColorMode = 'light' | 'dark';
const colorModeKey = 'eev-portal-color-mode-v1';
export const darkThemeOverride: ThemeChoice = { background: 2, glass: 6 };
export const lightThemeOverride: ThemeChoice = { background: 5, glass: 1 };

export function loadColorMode(): ColorMode | null {
  try {
    const stored = localStorage.getItem(colorModeKey);
    return stored === 'light' || stored === 'dark' ? stored : null;
  } catch { return null; }
}

export function saveColorMode(mode: ColorMode | null): void {
  try {
    if (mode === null) localStorage.removeItem(colorModeKey);
    else localStorage.setItem(colorModeKey, mode);
  } catch { /* Browser storage may be unavailable. */ }
}

export function effectiveTheme(theme: ThemeChoice, mode: ColorMode | null): ThemeChoice {
  if (mode === 'dark') return darkThemeOverride;
  if (mode === 'light') return lightThemeOverride;
  return theme;
}

export function themeIsLight(theme: ThemeChoice): boolean {
  const b = backgrounds[theme.background] ?? backgrounds[defaultTheme.background];
  return Boolean(b.light);
}

export function nextColorMode(theme: ThemeChoice, mode: ColorMode | null): ColorMode {
  return themeIsLight(effectiveTheme(theme, mode)) ? 'dark' : 'light';
}

/**
 * The CSS custom properties the app shell sets from a theme (same map
 * App.tsx previously built inline). Exported so tests can prove a
 * light/dark flip really changes the variables the whole app reads.
 */
export function themeCssVariables(theme: ThemeChoice): Record<string, string> {
  const b = backgrounds[theme.background] ?? backgrounds[defaultTheme.background];
  const g = glass[theme.glass] ?? glass[defaultTheme.glass];
  const lightClear = Boolean(b.light && g.name === 'Clear');
  return {
    '--b1': b.base, '--b2': b.wash, '--gl': b.glow, '--a': b.accent, '--sb': b.sidebar,
    '--cd': g.card, '--pn': g.panel,
    '--ink': lightClear ? '#1c2a25' : g.ink,
    '--mu': lightClear ? 'rgba(28,42,37,.66)' : g.muted,
    '--ln': g.line, '--ch': g.chip, '--tk': g.track,
  };
}
