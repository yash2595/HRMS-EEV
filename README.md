# EEV Workforce — HRMS / Employee Workflow Tracking

Employee workflow tracking for Employment Express Verband LLP: attendance,
idle/productivity tracking, projects and TCR, leave, overtime, WFH, roles,
finance, and biometric import — Laravel API + React SPA + Electron desktop
companion.

> **Demo:** Sunday 2026-12-13, full end-to-end walkthrough on Google Meet.
> Rehearsal database is Aiven MySQL `eev_workforce`. **`defaultdb` holds live
> data — read-only, never migrate or write there.** KPI/payroll rules are
> pending Director Sir's reply and are excluded from the demo.

## Stack

- **Backend:** Laravel 11, PHP 8.3, Sanctum + Fortify auth, Spatie permissions
- **Frontend:** React 19 + TypeScript + Vite, React Query, React Router
- **Desktop:** Electron (Windows) — idle detection, heartbeats, activity batches
- **Database:** MySQL 8 on Aiven (TLS, Project CA). No SQLite for rehearsal/demo.
- **Mail:** Hostinger SMTP (`smtp.hostinger.com:465`) or Hostinger Mail API
- **Hosting:** Render (Docker, Apache + PHP 8.3, SPA served same-origin)

## Quickstart (local rehearsal)

```sh
composer install
cp .env.example .env        # fill Aiven + Hostinger values (see docs/deployment-guide.md)
php artisan key:generate    # only if APP_KEY is empty
php artisan migrate --force # rehearsal DB eev_workforce ONLY — never defaultdb
cd frontend && npm ci && npm run build && cd ..
php artisan serve --host=127.0.0.1 --port=8000
# Frontend dev: cd frontend && EEV_LARAVEL_PROXY_URL=http://127.0.0.1:8000 npm run dev
```

Full deployment instructions (Render + Aiven + cert + SMTP): see
[`docs/deployment-guide.md`](docs/deployment-guide.md).

Desktop companion (Windows):

```sh
cd desktop && npm ci && npm start        # run
npm run dist:win                          # build the installer (Windows only)
```

## What the product does

- **Five role portals** — Admin, Manager, Team Leader, HR, Employee — with
  server-enforced role switching (Manager → TL/Employee; TL → TL/Employee;
  Admin/HR never switch down).
- **Login geofence** — inside office hours (default 09:00–18:00 Asia/Kolkata)
  employees log in only inside the office geofence; outside it login is
  blocked (422). After hours, login from anywhere. HR exemptions available.
- **Clock-in needs a connected desktop** — blocked with a visible reason
  otherwise. Tracking is tied to clock-in/clock-out only.
- **Retroactive idle** — 301s with no keyboard/mouse input counts as a full
  301s idle. Productive Hours = Login − Idle − Break. No screenshot tracker.
- **After-hours overtime** — logout report goes to the Team Lead for
  approve/reject. Caps: 180 min/day, 900 min/week.
- **TCR** — daily report, minimum 405 minutes, TL review.
- **Leave, WFH, shifts & weekly schedules, projects, finance, notices,
  meetings, onboarding, ADMS biometric import.**
- **Login activity audit** — every login/logout in the `login_activity`
  table (user, IP, client, location result); Admin → Attendance → Login
  Activity tab, `GET /api/v1/admin/login-activity`.

## Repository layout

```
app/                  Laravel app (Controllers, Models, Services)
routes/api.php        All /api/v1 routes (463 documented — docs/api-reference.md)
routes/web.php        /login, /logout, /activate-invitation, /iclock/* (ADMS)
database/migrations/  99 migrations, 154 tables
frontend/             React SPA (Vite) — src/styles.css is plain CSS (no Tailwind yet)
desktop/              Electron companion
docs/                 deployment-guide.md, admin-manual.md, api-reference.md,
                      diagrams/ (ER, flowcharts, architecture, table mapping),
                      tailwind-framer-migration-plan.md (POST-DEMO)
scripts/              g7-*.py/mjs — generators + audits for the docs above
```

## Tests

```sh
php artisan test                    # PHPUnit (scratch SQLite :memory:)
cd frontend && npm run typecheck && npm run build && npm test   # tsc + vite + vitest
cd desktop && npm test              # Node test runner
```

Worktree note: this repo copy has no `vendor/` or `frontend/node_modules/`
of its own. Tests run with the shared vendor/node_modules via
`bootstrap-g7.php` (sets `APP_BASE_PATH` to this worktree so routes/config
come from here, and re-prepends the worktree `App\`/`Tests\` loader) and a
`frontend/node_modules` symlink — see `~/workspace/spec-gaps/g7/`.

## Documentation

- [Deployment guide](docs/deployment-guide.md) — Render, Aiven, SMTP, rehearsal run
- [Admin manual](docs/admin-manual.md) — office hours, geofence, WFH, policies, idle, overtime, roles
- [API reference](docs/api-reference.md) — all 463 routes, generated from `routes/`
- [Diagrams](docs/diagrams/) — ER diagram, database flowchart, API flow, architecture, table–relationship mapping (all generated from the real migrations/routes)
- [Tailwind/Framer migration plan](docs/tailwind-framer-migration-plan.md) — **post-demo**, not done

## Scope notes (do not assume otherwise)

- **No screenshot/screen tracker** — CPU/mouse idle only, 5-minute threshold.
- **No invented KPI/payroll rules** — pending Director Sir's reply.
- **No GitHub push** without separate explicit approval.
- **Finance KPI is out of the demo scope.**
