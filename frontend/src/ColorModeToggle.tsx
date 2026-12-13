import { PortalIcon } from './charts';
import { effectiveTheme, nextColorMode, themeIsLight, type ColorMode, type ThemeChoice } from './theme';

/**
 * Binary light/dark theme toggle (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
 *
 * Sits next to the theme customiser in the top bar. The override is
 * persisted per user (localStorage, see theme.ts); with no override the
 * customised background/glass theme applies unchanged.
 */
export function ColorModeToggle({ theme, mode, onToggle }: {
  theme: ThemeChoice;
  mode: ColorMode | null;
  onToggle: (mode: ColorMode) => void;
}) {
  const light = themeIsLight(effectiveTheme(theme, mode));
  const next = nextColorMode(theme, mode);
  return (
    <button
      className="ib"
      type="button"
      aria-label={light ? 'Switch to dark theme' : 'Switch to light theme'}
      aria-pressed={!light}
      title={light ? 'Switch to dark theme' : 'Switch to light theme'}
      onClick={() => onToggle(next)}
    >
      <PortalIcon name={light ? 'moon' : 'sun'} size={18} />
    </button>
  );
}
