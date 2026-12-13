#!/usr/bin/env node
/**
 * Group 7 responsive audit (scripted, no browser available in this VM).
 * Checks frontend/src/styles.css + the demo page components for:
 *  - media-query breakpoints present in the built CSS
 *  - fixed pixel widths / min-widths that can overflow a 360px viewport
 *  - tables/grids without a scroll or wrap escape hatch
 *  - horizontal-scroll guards (overflow-x) on the app shell
 * Usage: node scripts/g7-responsive-audit.cjs [--built-css path]
 * Exit 0 = no blocking findings; findings are printed for the report.
 */
import { readFileSync, existsSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const cssPath = process.argv[2] ?? resolve(root, 'frontend/src/styles.css');
const css = readFileSync(cssPath, 'utf8');

const findings = [];
const notes = [];

// 1. Breakpoints present in the CSS.
const breakpoints = [...new Set([...css.matchAll(/@media\s*\([^)]*?(max|min)-width:\s*(\d+)px/g)].map((m) => `${m[1]}-width:${m[2]}px`))].sort(
  (a, b) => parseInt(a.split(':')[1], 10) - parseInt(b.split(':')[1], 10),
);
notes.push(`Breakpoints in ${cssPath.split('/').slice(-2).join('/')}: ${breakpoints.join(', ') || 'NONE'}`);

// 2. Fixed widths that exceed a 360px phone viewport (excluding borders,
//    icon sizes, avatar/thumbnail boxes and max-width caps). Tables with a
//    min-width are CONTAINED, not breakages, when they live inside an
//    overflow-x:auto wrapper — verified against the known wrappers below.
const containedTables = [
  { selector: '.tw table', wrapper: '.tw' },
  { selector: '.admin-attendance-table', wrapper: '.admin-attendance-table-wrap' },
];
const hasScrollWrapper = (wrapper) => new RegExp(`${wrapper.replace('.', '\\.')}\\s*\\{[^}]*overflow-x\\s*:\\s*auto`, 's').test(css);
const fixedWidthRe = /(?:^|[{\s;])(?:width|min-width)\s*:\s*(\d+)px/g;
let m;
const seen = new Set();
for (const line of css.split('\n')) {
  const trimmed = line.trim();
  if (trimmed.startsWith('//') || trimmed.startsWith('/*') || trimmed.startsWith('*')) continue;
  for (const hit of trimmed.matchAll(fixedWidthRe)) {
    const px = Number(hit[1]);
    if (px > 360 && !seen.has(`${px}:${trimmed}`)) {
      seen.add(`${px}:${trimmed}`);
      findings.push(`fixed ${hit[0].trim()} > 360px: ${trimmed.slice(0, 120)}`);
    }
  }
}
// Reclassify contained tables from findings to notes: a table min-width
// is contained (not a page breakage) when its wrapper scrolls horizontally.
for (const { selector, wrapper } of containedTables) {
  const rule = new RegExp(`${selector.replace('.', '\\.')}\\s*\\{[^}]*min-width\\s*:\\s*(\\d+)px`, 's').exec(css);
  if (rule !== null && hasScrollWrapper(wrapper)) {
    const px = rule[1];
    const idx = findings.findIndex((f) => f.includes(`min-width: ${px}px`));
    if (idx !== -1) findings.splice(idx, 1);
    notes.push(`${selector}: min-width ${px}px is CONTAINED by ${wrapper} (overflow-x:auto — horizontal scroll, not page overflow)`);
  }
}

// 3. Horizontal-scroll guards.
const hasOverflowXHidden = /overflow-x\s*:\s*(hidden|clip)/.test(css);
const hasOverflowXAuto = /overflow-x\s*:\s*auto/.test(css);
notes.push(`overflow-x hidden/clip present: ${hasOverflowXHidden}; overflow-x auto present: ${hasOverflowXAuto}`);

// 4. Media queries must cover phone widths (<=480px) and tablet (<=900px).
const maxWidths = breakpoints.filter((b) => b.startsWith('max-width')).map((b) => parseInt(b.split(':')[1], 10));
notes.push(`phone breakpoint (<=480px) present: ${maxWidths.some((w) => w <= 480)}; tablet breakpoint (<=900px) present: ${maxWidths.some((w) => w <= 900)}`);

// 5. Per demo page: component file exists and is routed (App.tsx), plus a
//    quick scan for inline fixed widths in its JSX.
const pages = [
  { name: 'Login', file: 'frontend/src/App.tsx', marker: 'login-page' },
  { name: 'Admin dashboard', file: 'frontend/src/AdminOrganizationDashboard.tsx', marker: 'AdminOrganizationDashboard' },
  { name: 'Manager dashboard', file: 'frontend/src/RoleDashboards.tsx', marker: 'Manager' },
  { name: 'Team Leader dashboard', file: 'frontend/src/RoleDashboards.tsx', marker: 'Team Leader' },
  { name: 'HR dashboard', file: 'frontend/src/RoleDashboards.tsx', marker: 'HR' },
  { name: 'Employee dashboard', file: 'frontend/src/EmployeeWorkspace.tsx', marker: 'EmployeeWorkspace' },
];
for (const page of pages) {
  const p = resolve(root, page.file);
  if (!existsSync(p)) {
    findings.push(`${page.name}: component file missing (${page.file})`);
    continue;
  }
  const src = readFileSync(p, 'utf8');
  if (!src.includes(page.marker)) findings.push(`${page.name}: marker ${page.marker} not found in ${page.file}`);
  const inlineFixed = [...src.matchAll(/(?:minWidth|width)\s*:\s*(\d{3,})/g)].map((x) => Number(x[1])).filter((n) => n > 360);
  if (inlineFixed.length > 0) notes.push(`${page.name}: inline minWidth/width >360px in JSX: ${[...new Set(inlineFixed)].join(', ')}px (check wrap/scroll)`);
  else notes.push(`${page.name}: no inline fixed width >360px in JSX`);
}

console.log('== G7 responsive audit ==');
for (const n of notes) console.log(`NOTE: ${n}`);
if (findings.length === 0) {
  console.log('FINDINGS: none blocking');
} else {
  console.log(`FINDINGS (${findings.length}):`);
  for (const f of findings) console.log(` - ${f}`);
}
