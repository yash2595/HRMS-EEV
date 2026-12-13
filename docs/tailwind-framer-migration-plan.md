# Tailwind CSS + Framer Motion migration plan — POST-DEMO

**Status: NOT DONE — post-demo step. Do not attempt before the Sunday demo.**
The spec (PDF §11/§13) asks for a Tailwind/Framer, animation-rich UI. A
full migration the night before the demo would break it. What shipped
instead (Group 7, safe part): tasteful animations on the existing CSS setup
— route/page entrances, card hover lift, animated dashboard charts, a
pulsing live-presence dot — see `frontend/src/styles.css` (Group 7 block)
and `frontend/src/animations.test.ts`. This document is the honest, costed
plan for doing the real migration after the demo.

## 1. Starting point (measured 2026-12-12)

| Item | Count | Source |
|---|---|---|
| React frontend source files (`frontend/src/*.tsx`, `*.ts`) | 50 (23 `.tsx` components/pages) | `ls frontend/src/` |
| Custom CSS, single file | 6,490 lines (`frontend/src/styles.css`) | `wc -l` |
| Distinct class selectors defined in that CSS | ~430 | `grep -oE '^\.[a-z-]+' styles.css \| sort -u` |
| Distinct class names used across the `.tsx` files | ~422 | `grep className` across `frontend/src/*.tsx` |
| `className=` usages in the three biggest files | App.tsx 105, RoleDashboards.tsx 193, EmployeeWorkspace.tsx 160 | `grep -c className` |
| Tailwind today | **Already a root dependency** (Tailwind v4, `@tailwindcss/vite`) — but only for the Laravel Blade side: `vite.config.js` + `resources/css/app.css` (`@import 'tailwindcss'`). The React SPA does **not** use Tailwind. | `package.json`, `vite.config.js`, `resources/css/app.css` |
| Framer Motion today | **Not installed** (no `framer-motion` in `frontend/package.json` or root `package.json`). | `grep framer` |
| Existing animation system | Hand-written CSS keyframes/transitions + one global `prefers-reduced-motion` collapse block. Group 7 added 5 keyframes (`g7-*`). | `frontend/src/styles.css` |

Key fact: the migration is mostly **class-name replacement across ~430
custom classes in 23 components**, not a framework install. Tailwind v4 is
already in the repo; the work is the conversion.

## 2. Scope — what changes

1. **Tooling** (1 file + 1 dependency):
   - `frontend/package.json`: add `framer-motion` (motion) as a dependency;
     add `@tailwindcss/vite` (already at root — pin the same major version
     for the frontend).
   - `frontend/vite.config.ts`: add the Tailwind Vite plugin.
   - `frontend/src/styles.css`: replace with a Tailwind entry
     (`@import "tailwindcss";` + `@theme` tokens for the brand palette:
     the greens/teals in `:root` today — `--b1 #04161d`, `--b2 #0b4a52`,
     `--a #1fb89a`, `--gl #0f7f86`, `--ink #f4f8f6`).
2. **Design tokens first**: encode the current palette, radii (cards 24px,
   panels 28–34px), spacing and the glass/blur treatment as Tailwind
   theme tokens, so converted components look identical.
3. **Components, in order** (lowest risk first):
   1. Primitives: `Card`, buttons (`.primary-button`, `.secondary-button`),
      `.status`, `.pill`, inputs/selects.
   2. Shell: `.app-shell` grid, `.sidebar` (+ mobile off-canvas behaviour
      at ≤860px), `.topbar`, `.content-panel`.
   3. Dashboards: `RoleDashboards.tsx`, `EmployeeWorkspace.tsx`,
      `AdminOrganizationDashboard.tsx`, `MonthlyAnalyticsPage.tsx` + charts
      (`charts.tsx` — bars/donut/ring).
   4. Forms & panels: `AdminAttendancePanel.tsx`,
      `AdminPolicyManagementPage.tsx`, onboarding, invitations.
   5. Login: `App.tsx` LoginShell (`.login-page`, `.login-panel`).
4. **Motion**: replace the hand-written entrance/hover CSS with Framer
   Motion (`AnimatePresence` for route transitions, `motion.div` for card
   entrances, `layout` for list changes, `useSpring`/`animate` for the
   chart bars and donut). Keep the existing `prefers-reduced-motion`
   behaviour — Framer Motion has `useReducedMotion()`; wire it to the same
   rule.
5. **Delete** `frontend/src/styles.css` only after the last component is
   converted and the visual diff (below) is clean. Keep it in git history
   either way.

## 3. Order of work (with verification gates)

| Step | Work | Gate before moving on |
|---|---|---|
| 0 | Branch/worktree off the demo tag. No changes to the demo tree. | — |
| 1 | Tooling + tokens. No component changes. | `npm run build` + `typecheck` pass; login page renders identically (screenshot diff). |
| 2 | Primitives (Card/buttons/status/pill/inputs). | Same gates + existing vitest suite passes. |
| 3 | Shell (sidebar/topbar/content-panel). | Mobile (≤860px off-canvas), tablet and desktop widths checked in a real browser — the current responsive audit was CSS-only because no browser was available in the VM. |
| 4 | Dashboards + charts. | Dashboard numbers identical; chart animations smooth; vitest + typecheck pass. |
| 5 | Forms/panels + login. | Full frontend suite + a manual click-through of every tab (Admin attendance tabs, policy settings, onboarding). |
| 6 | Motion pass (Framer Motion). | `prefers-reduced-motion` still collapses motion; no animation replays on re-render (the keyed `.anim-page` remount behaviour must be re-implemented with `AnimatePresence`, not by remounting routes). |
| 7 | Delete `styles.css`; final visual diff. | Side-by-side screenshots of all 5 dashboards + login at 390px / 820px / 1440px. |

## 4. Risk

| Risk | Impact | Mitigation |
|---|---|---|
| Class-name drift: ~430 custom classes, many with subtle states (`:hover`, `.open`, `.on`, media-query variants) | Visual regressions in edge states (sidebar open, modal, error banners) | Convert one component at a time; keep `styles.css` until the end as the fallback; screenshot-diff every step |
| The glass/blur treatment (`backdrop-filter: blur(22px)`) is hard to reproduce exactly in utilities | Look-and-feel change | Encode it as a theme utility/component class first, verify visually before converting call sites |
| Route-transition remount: today's keyed `.anim-page` div remounts page content on navigation | Framer Motion replacement must not re-fetch or reset form state | Use `AnimatePresence mode="wait"` on route elements, not a remounting wrapper |
| Tailwind v4 (root) vs the version installed for the frontend | Version skew between the Blade and React builds | Pin one version in both `package.json` files |
| `charts.tsx` bars/donut are custom divs with inline styles | Re-implementing them as Motion components changes measured widths | Keep the same DOM structure; animate the same `width`/`height` styles |

**Rollback:** every step is a normal commit in the migration branch; the
demo tree is untouched, and `styles.css` stays until step 7, so any step
can be reverted independently.

## 5. Cost estimate (explicitly an estimate, not a commitment)

| Step | Effort |
|---|---|
| 1 Tooling + tokens | 0.5 day |
| 2 Primitives | 1 day |
| 3 Shell | 1 day |
| 4 Dashboards + charts | 2 days |
| 5 Forms/panels + login | 1.5 days |
| 6 Motion pass | 1 day |
| 7 Delete CSS + visual diff + fixes | 1 day |
| **Total** | **~8 working days** for one engineer, including verification |

Assumes the engineer knows the codebase and has a real browser for visual
checks. Add a day if the screenshot-diff baseline has to be built from
scratch.

## 6. What is deliberately out of scope

- No redesign: the migration reproduces the current look, it does not
  invent a new one.
- No dark/light theme toggle (the current UI is a single dark glass theme);
  that is a separate feature, not part of the migration.
- No changes to the Laravel/Blade side — Tailwind there already works.
