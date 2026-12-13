// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';
import { backgrounds, darkThemeOverride, defaultTheme, effectiveTheme, glass, lightThemeOverride, loadColorMode, loadTheme, nextColorMode, saveColorMode, saveTheme, themeCssVariables, themeIsLight, validTheme } from './theme';

describe('workspace theme', () => {
  it('preserves the reference palette combinations', () => {
    expect(backgrounds).toHaveLength(6);
    expect(glass).toHaveLength(7);
    expect(backgrounds.length * glass.length).toBe(42);
  });

  it('rejects tampered or unsupported stored values', () => {
    expect(validTheme({ background: -1, glass: 0 })).toBe(false);
    expect(validTheme({ background: 0, glass: 7 })).toBe(false);
    expect(validTheme({ background: '1', glass: 1 })).toBe(false);
  });

  it('recovers safely when browser storage is unavailable', () => {
    vi.stubGlobal('localStorage', { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); } });
    expect(loadTheme()).toEqual(defaultTheme);
    expect(() => saveTheme(defaultTheme)).not.toThrow();
    vi.unstubAllGlobals();
  });
});

describe('light/dark color mode override', () => {
  it('persists the mode and ignores invalid stored values', () => {
    saveColorMode('dark');
    expect(loadColorMode()).toBe('dark');
    saveColorMode('light');
    expect(loadColorMode()).toBe('light');
    saveColorMode(null);
    expect(loadColorMode()).toBeNull();
    localStorage.setItem('eev-portal-color-mode-v1', 'sepia');
    expect(loadColorMode()).toBeNull();
    localStorage.removeItem('eev-portal-color-mode-v1');
  });

  it('recovers safely when browser storage is unavailable', () => {
    vi.stubGlobal('localStorage', { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); }, removeItem: () => { throw new Error('blocked'); } });
    expect(loadColorMode()).toBeNull();
    expect(() => saveColorMode('dark')).not.toThrow();
    vi.unstubAllGlobals();
  });

  it('leaves the customised theme untouched with no override', () => {
    expect(effectiveTheme({ background: 3, glass: 2 }, null)).toEqual({ background: 3, glass: 2 });
    expect(effectiveTheme(defaultTheme, 'dark')).toEqual(darkThemeOverride);
    expect(effectiveTheme(defaultTheme, 'light')).toEqual(lightThemeOverride);
  });

  it('flips the actual theme variables between light and dark', () => {
    const darkVars = themeCssVariables(effectiveTheme(defaultTheme, 'dark'));
    const lightVars = themeCssVariables(effectiveTheme(defaultTheme, 'light'));
    // Midnight base + Onyx ink vs Mist base + Frost ink: the whole app
    // reads these variables, so a flip here is a whole-app theme flip.
    expect(darkVars['--b1']).toBe('#0b1633');
    expect(lightVars['--b1']).toBe('#cfe3dc');
    expect(darkVars['--ink']).toBe('#eef2f1');
    expect(lightVars['--ink']).toBe('#14231d');
    expect(darkVars['--a']).not.toBe(lightVars['--a']);
    expect(themeIsLight(effectiveTheme(defaultTheme, 'dark'))).toBe(false);
    expect(themeIsLight(effectiveTheme(defaultTheme, 'light'))).toBe(true);
  });

  it('toggles to the opposite of the effective theme', () => {
    expect(nextColorMode(defaultTheme, null)).toBe('light');
    expect(nextColorMode(defaultTheme, 'dark')).toBe('light');
    expect(nextColorMode(defaultTheme, 'light')).toBe('dark');
    expect(nextColorMode({ background: 5, glass: 1 }, null)).toBe('dark');
  });
});
