# EEV Workforce — HRMS / Employee Workflow Tracking

Employee workflow tracking for Employment Express Verband LLP: attendance,
idle/productivity tracking, projects and TCR, leave, overtime, WFH, roles,
finance, and biometric import — Laravel API + React SPA + Electron desktop
companion.

> **Production:** Hostinger VPS at https://hrms.e2vllp.com (own MySQL;
> deploy runbook: `HOSTINGER-DEPLOY-NOTES.md`). Render
> (https://hrms-eev.onrender.com) is **temporary testing only**.
> Rehearsal database is Aiven MySQL `eev_workforce`. **`defaultdb` holds live
> data — read-only, never migrate or write there.** KPI/payroll rules are
> pending Director Sir's reply.

## Stack

- **Backend:** Laravel 13, PHP 8.3, Sanctum + Fortify auth, Spatie permissions
- **Frontend:** React 19 + TypeScript + Vite, React Query, React Router
- **Desktop:** Electron (Windows) — idle detection, heartbeats, activity batches
- **Database:** MySQL 8 (Hostinger VPS in production; Aiven `eev_workforce` for rehearsal). No SQLite for rehearsal/demo.
- **Mail:** Hostinger SMTP (`smtp.hostinger.com:465`) or Hostinger Mail API
- **Hosting:** Hostinger VPS (production, hrms.e2vllp.com); Render Docker is temporary testing only. SPA served same-origin in both.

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

Production deployment: [`HOSTINGER-DEPLOY-NOTES.md`](HOSTINGER-DEPLOY-NOTES.md).
Testing/rehearsal deployment (Render + Aiven + cert + SMTP): see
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
routes/api.php        All /api/v1 routes (546 documented — docs/api-reference.md;
                      561 rows in the full route table incl. package/health routes)
routes/web.php        /login, /logout, /activate-invitation, /iclock/* (ADMS)
database/migrations/  122 migrations (verify with php artisan migrate:status)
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

Dependencies are installed in-tree (`composer install`, `cd frontend &&
npm ci`); `vendor/` and `node_modules/` are gitignored and never shipped
in the senior ZIP (`scripts/build-senior-zip.sh`).

## Documentation

- [Deployment guide](docs/deployment-guide.md) — Render, Aiven, SMTP, rehearsal run
- [Admin manual](docs/admin-manual.md) — office hours, geofence, WFH, policies, idle, overtime, roles
- [API reference](docs/api-reference.md) — 546 documented routes, generated from `routes/`
- [Diagrams](docs/diagrams/) — ER diagram, database flowchart, API flow, architecture, table–relationship mapping (all generated from the real migrations/routes)
- [Tailwind/Framer migration plan](docs/tailwind-framer-migration-plan.md) — **post-demo**, not done

## Scope notes (do not assume otherwise)

- **No screenshot/screen tracker** — CPU/mouse idle only, 5-minute threshold.
- **No invented KPI/payroll rules** — pending Director Sir's reply.
- **No GitHub push** without separate explicit approval.
- **Finance KPI is out of scope until Director Sir replies.**
