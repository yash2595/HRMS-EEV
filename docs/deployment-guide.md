# Deployment guide — E2V Workforce (HRMS)

How to deploy this repo: a Laravel 13 API + React 19 SPA (same origin in
production) + an Electron desktop companion for Windows. Every command below
is either copied from this repo's own `Dockerfile` / `docker/entrypoint.sh`
or was run during the Aiven rehearsal verification (see "Evidence" notes).
Nothing here is a guess about the hosting.

## 1. What you are deploying

| Part | Code | Serves |
|---|---|---|
| Laravel API + Blade | `app/`, `routes/api.php`, `routes/web.php` | `POST /login`, `/api/v1/*` (ADMS/iclock removed 2026-12-17). `GET /activate-invitation` is served by the SPA in deployed topology (Blade view only when Laravel serves directly) |
| React SPA | `frontend/` (Vite build output copied to `public/`) | The 5 role portals (Admin, Manager, Team Leader, HR, Employee) |
| Electron desktop | `desktop/` | Windows companion: idle detection, heartbeat, activity batches, auto-pair |
| Database | Aiven MySQL 8, database `eev_workforce` (rehearsal) | 124 migration files at HEAD (2026-12-18) — verify schema with `php artisan migrate:status`, not a hard-coded table count |
| Mail | Hostinger SMTP (`smtp.hostinger.com:465`, SMTPS) or Hostinger Mail API | Invitations, password recovery, notifications |

**Final production hosting is the Hostinger VPS** — see
`HOSTINGER-DEPLOY-NOTES.md` (repo root) for the production runbook.
Render (`https://hrms-eev.onrender.com`, service `hrms-eev`) is
**temporary testing only**: one Apache service runs Laravel and serves the
SPA from the same origin, so Fortify/Sanctum session cookies work without
CORS workarounds. `render.yaml` is the declarative blueprint target; until
it is applied/synced, the Render dashboard Environment tab is the source of
truth for what is actually live.

## 2. Temporary testing deploy (Render)

### 2.1 Prerequisites

- PHP 8.3, Node 22, Composer 2 (all pinned by `Dockerfile`).
- An Aiven MySQL service and its Project CA certificate.
- A Hostinger mailbox (SMTP) or a Hostinger Mail API token.
- The Render service builds the image from `Dockerfile`:
  - Frontend stage: `npm ci`, then `npm run build` (Vite). Build args
    `VITE_EEV_DESKTOP_DOWNLOAD_URL` (installer URL),
    `VITE_EEV_DESKTOP_CURRENT_VERSION` (outdated-companion prompt) and
    optional `VITE_REALTIME_WS_URL` (unset = SSE fallback) embed into
    the SPA at build time; all three are declared `ARG`s in the
    Dockerfile. On Hostinger export them in the build command itself —
    Vite does not load the repo-root `.env`.
  - Application stage: `DB_CONNECTION=sqlite composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts`, then `php artisan package:discover --ansi --no-interaction`.
  - The built SPA is copied to `public/` (`COPY --from=frontend-build ... /var/www/html/public/`).

### 2.2 Required environment (enforced by `docker/entrypoint.sh`)

The entrypoint **refuses to start** unless all of these are set, so a bad
deploy fails loudly instead of serving a broken app:

| Variable | Value / notes |
|---|---|
| `APP_KEY` | Laravel app key (generate once, keep secret) |
| `APP_URL` | The deployed HTTPS URL (must start with `https://`) |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `SANCTUM_STATEFUL_DOMAINS` | The deployed host (SPA auth) |
| `DB_CONNECTION` | `mysql` (SQLite is rejected in production) |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Aiven MySQL. Rehearsal database is `eev_workforce`. **`defaultdb` holds LIVE data — never migrate or write there.** |
| `MYSQL_ATTR_SSL_CA` | Absolute path to the Aiven CA certificate (Render secret file, e.g. `/etc/secrets/aiven-ca.pem`). Must be readable. |
| `SESSION_DRIVER` | `database` (Yash decision 2026-12-14). `file` loses every login on redeploy/restart on ephemeral hosts — the entrypoint warns loudly if it is set in production. |
| `SESSION_LIFETIME` | `480` (minutes idle; also the `config/session.php` default, blank = unset) |
| `SESSION_EXPIRE_ON_CLOSE` | `false` — login survives browser close (same decision; also the code default in every environment). Opt-out: `true`. Blank = unset = `false`. |
| `SESSION_SECURE_COOKIE` | `true` forces HTTPS-only session cookies in any env (production already forces it). Never `true` on plain HTTP — the browser would refuse to send the cookie. |
| `CACHE_STORE` | `database` (same reasoning as sessions) |
| `QUEUE_CONNECTION` | `database` |
| `MAIL_MAILER` | Anything except `log` (production refuses `log` — it can expose message contents). Render free (SMTP 465/587 blocked): `MAIL_MAILER=hostinger` + `HOSTINGER_MAIL_API_TOKEN` (the `render.yaml` default; token created in Hostinger hPanel). Paid Render / Hostinger VPS: `MAIL_MAILER=smtp`, `MAIL_HOST=smtp.hostinger.com`, `MAIL_PORT=465`, `MAIL_SCHEME=smtps`. See `docs/render-hostinger-mail.md`. |
| `INVITATION_URL` / `PASSWORD_RECOVERY_URL` | **Optional** — blank derives from `APP_URL` (`/activate-invitation`, `/reset-password`). Set only for a different trusted HTTPS origin; non-HTTPS/non-loopback HTTP URLs are rejected. |
| `TRUSTED_PROXIES` | Never `*`. Loopback (`127.0.0.1,::1`) unless a real proxy topology needs its IPs/CIDRs listed. |
| `VITE_EEV_DESKTOP_DOWNLOAD_URL` | Build-time only (Vite embeds the installer URL); changing it needs a rebuild/redeploy. |
| `PORT` | Numeric; Render sets it. Apache listens on it. |

See `.env.example` for the full variable list and defaults.

### 2.3 Queue worker, scheduler, persistent disk, backups (REQUIRED wherever this runs for real)

These four were the production blockers in the Dec 2026 readiness
review (Worker D): the code is ready, but none of these processes
exists on the free Render testing service. The repo ships a
`render.yaml` blueprint (web + worker + cron + disk, paid `starter`
plans) so Yash can create all three Render services in one apply
instead of three manual setups — but **applying it is a Yash-must-do
dashboard step** (no agent has applied it), and backups still need
the Aiven console. On the Hostinger VPS the equivalents are a
systemd/supervisor queue worker + the scheduler crontab — see
`HOSTINGER-DEPLOY-NOTES.md` §6–§7. Every step below is also
checkable with `php artisan hrms:production-check` (see §5).

#### 2.3.1 Background Worker — drains the database queue

Without it, queued workflow-notification emails are never delivered:
4 `PublishWorkflowNotification` jobs sat unprocessed (attempts=0) in
the Aiven `jobs` table.

- **Via blueprint:** apply `render.yaml` (Render Dashboard -> New ->
  Blueprint -> connect this repo). It creates service
  `hrms-eev-queue` (same Docker image + env as the web service)
  with start command:
  ```sh
  php artisan queue:work --sleep=3 --tries=3
  ```
- **Manual (if not using the blueprint):** Render Dashboard -> New ->
  Background Worker -> same repo/image -> start command above -> copy
  every env var from the web service (same values, including secrets).
- **Verify:** `php artisan hrms:production-check` — `queue-jobs` goes
  PASS when the pending count is 0; or query the Aiven `jobs` table —
  `attempts` must rise above 0 and rows must disappear as they are
  processed.

#### 2.3.2 Cron Job — the Laravel scheduler, every minute

Without it, the every-minute jobs in `routes/console.php` never fire:
`attendance:reconcile-expired-work-modes`,
`attendance:close-stale-system-work`, `task-time:reconcile-expired`,
`notifications:dispatch`, `automation:run`, `notices:dispatch`
(plus `leave:accrue` monthly, `notifications:evaluate` every 5 min).

- **Via blueprint:** `render.yaml` creates `hrms-eev-scheduler`
  with schedule `* * * * *` and command:
  ```sh
  php artisan schedule:run
  ```
- **Manual:** Render Dashboard -> New -> Cron Job -> schedule
  `* * * * *` -> command above -> same env vars as the web service.
- **Verify:** stale work sessions start closing on their own; the
  `notifications` table's `pending` rows get dispatched. There is no
  in-app "last scheduler run" timestamp — confirm the Cron Job's run
  history in the Render dashboard.

#### 2.3.3 Persistent disk — uploaded files must survive deploys

Policy documents (`storage/app/policy-documents/`) and employee
documents (`storage/app/employee-documents/`) live on the container's
local disk. Render's filesystem is ephemeral: files are lost on every
redeploy/restart without a disk.

- **Via blueprint:** `render.yaml` attaches disk
  `hrms-eev-storage` (10 GB) mounted at
  `/var/www/html/storage/app` to the web service. (The worker/cron do
  not need the disk — they never serve uploads.)
- **Manual:** Render Dashboard -> web service -> Disks -> Add Disk ->
  mount path `/var/www/html/storage/app`, size 10 GB.
- **No S3 shortcut:** setting `FILESYSTEM_DISK=s3` does **not** move
  employee/policy documents — they use the `private` local disk
  (`storage/app/employee-documents`, see `config/filesystems.php`).
  A persistent disk (Render) or backed-up `storage/app` (Hostinger)
  is required; moving documents to object storage would be a code +
  config change that must be verified end to end first.
- **Verify:** `php artisan hrms:production-check` — the
  `storage-persistence` check reads `/proc/mounts` and reports whether
  `storage/app` sits on a real mount or on the ephemeral overlay disk.
  Upload a policy document, redeploy, and confirm it is still there.

#### 2.3.4 Backups — Aiven retention + a manual dump procedure

A backup procedure was documented but no backup had been taken or
restore-tested.

- **Yash, in the Aiven console:** open the `hrms01` service ->
  Backups -> confirm automated backup retention and point-in-time
  recovery (PITR) are on, and take a backup/snapshot **before the
  Sunday demo** (and before any go-live).
- **Manual dump (anytime):** `scripts/backup-database.sh` — it runs
  `mysqldump --single-transaction --routines --triggers --hex-blob`
  using only environment credentials (`DB_HOST`, `DB_PORT`,
  `DB_DATABASE`, `DB_USERNAME`, `MYSQL_PWD` — never on the command
  line):
  ```sh
  DB_HOST=... DB_PORT=... DB_DATABASE=... DB_USERNAME=... \
  MYSQL_PWD='<password>' ./scripts/backup-database.sh ./backups
  ```
- **Restore (verify once):** restore into an **isolated** database
  first (never test a restore over the only production copy), then
  run `php artisan migrate:status` against it and log in once (table
  counts change as migrations land — do not hard-code one). See the
  script header for the exact `mysql` restore command.

#### 2.3.5 Render plan + SMTP (paid plan required)

Render blocks SMTP ports 465/587 on the **free** tier. Confirm the
web service is a **paid** plan (the blueprint uses `starter`, the
cheapest paid tier). If it is free: either upgrade, or switch to the
Hostinger Mail API — set `MAIL_MAILER=hostinger` +
`HOSTINGER_MAIL_API_TOKEN` (from Hostinger) and redeploy. Until one
of these is true, invitation mail can fail. `hrms:production-check`
does a TCP reachability check on the configured SMTP host:port
(presence only — no auth, no secrets).

### 2.4 What the entrypoint runs on start

From `docker/entrypoint.sh` (web service only):

```sh
php artisan migrate --force --no-interaction
php artisan eev:bootstrap-admin --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
```

Then Apache starts (`apache2-foreground`). The same image can run as a
worker/cron job — those paths skip the web-server block.

### 2.5 Aiven CA certificate

- Download the Project CA (`ca.pem`) from the Aiven console.
- Rehearsal/local path: `database/certs/aiven-ca.pem`, referenced as
  `MYSQL_ATTR_SSL_CA=database/certs/aiven-ca.pem` (relative path works for
  local runs; production requires an absolute path — see §2.2).
- The rehearsal CA was verified as a valid Project CA certificate
  (27 Nov 2026 – 24 Nov 2036).

## 3. Local rehearsal / demo run (the proven path)

This is the exact shape used for the Aiven live verification: Laravel on
`http://127.0.0.1:8000`, Vite proxying to it, Aiven MySQL `eev_workforce`.

```sh
# 1. Backend dependencies (vendor/ is not committed)
composer install

# 2. Environment — copy and fill from the Render .env / Aiven console
cp .env.example .env
# Set: APP_ENV=local, APP_DEBUG=false, APP_URL=http://127.0.0.1:8000
#      DB_CONNECTION=mysql, DB_HOST / DB_PORT / DB_DATABASE=eev_workforce
#      DB_USERNAME / DB_PASSWORD (Aiven), MYSQL_ATTR_SSL_CA=database/certs/aiven-ca.pem
#      MAIL_* (Hostinger SMTP), INVITATION_URL=http://127.0.0.1:8000/activate-invitation
#      (loopback HTTP invitation URLs are trusted only when APP_ENV=local)
# APP_DEBUG stays false even for the rehearsal/demo run: a 500 during
# the demo must not render a stack trace (M9), and the desktop TLS
# bypass must stay off (H2):
#      EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=false
php artisan key:generate   # only if APP_KEY is empty

# 3. Database — rehearsal DB ONLY. Never run this against defaultdb.
php artisan migrate --force
# migrate:fresh was proven on eev_workforce. Use it only when you intend
# to wipe the rehearsal database:
# php artisan migrate:fresh --force

# 4. Frontend
cd frontend && npm ci && npm run build && cd ..
# ...or for development (Vite dev server on :5173, proxies /api to Laravel):
# cd frontend && npm run dev
# If the backend is not on the default proxy target, set:
# EEV_LARAVEL_PROXY_URL=http://127.0.0.1:8000 npm run dev

# 5. Backend server (own port; never 8000 if another server already uses it)
php artisan serve --host=127.0.0.1 --port=8000
```

Smoke-check after start (all proven live on Aiven):

```sh
curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8000/up   # 200
```

Then log in through the SPA, clock in from a paired desktop, and check
`GET /api/v1/attendance/me/days/<today>/work-mode-summary` (live evidence:
active 1860s, idle 361s, productivity 84%).

## 4. Electron desktop (Windows)

```sh
cd desktop
npm ci
npm start            # run the companion locally (Electron)
npm run dist:win     # build the Windows installer (NSIS, x64)
```

`npm run dist:win` runs `node src/release-config.cjs --check`, `npm audit`,
then `electron-builder --config electron-builder.config.cjs --win nsis --x64`
(product name "EEV Workforce", appId `com.eev.workforce.companion`).
It is Windows-only and was **not** run in this Linux VM — build it on a
Windows machine or Windows CI. The installer auto-pairs with the employee
portal on login (`POST /api/v1/desktop/enrollments/auto-pair`); there is no
manual pairing step.

## 5. Verification before you call it done

- `php artisan test` runs PHPUnit (Unit + Feature, scratch SQLite
  `:memory:`). Known pre-existing state at merge time: 11
  `AuthenticationApiTest` failures tied to the Saturday/weekend exemption,
  310 MySQL-gated skips.
- `php artisan hrms:production-check` — the go-live checklist as a
  command (Worker J, Dec 2026): env (`APP_ENV`/`APP_DEBUG`/`APP_URL`,
  desktop loopback-HTTP flag), DB connection, queue connection +
  pending/failed job counts, storage writability + persistence mount,
  SMTP reachability (TCP connect only, no auth, no secrets), Aiven CA
  readability, and the audit hash-chain. Exit 0 only when nothing
  FAILs. WARNs that need a human in a console (queue-worker process,
  Render Cron Job, Aiven backup retention) are printed with the exact
  step every run. Run it on the deployed server after every deploy.
- `php artisan audit:verify-hash-chain` — verifies the tamper-evident
  audit trail (M7). Exit 1 if any chained row was edited/deleted/
  reordered. Run with `--backfill` once right after the hash-chain
  migration to chain legacy rows.
- Frontend: `cd frontend && npm run typecheck && npm run build && npm test`
  (vitest).
- Desktop: `cd desktop && npm test` (Node test runner).
- Live smoke on Aiven (rehearsal DB only): login 200, clock-in 201 via a
  paired desktop, work-mode summary numbers, TCR 405-minute rule, leave
  balance decrement, overtime approve/reject, easy TimePro Excel/CSV attendance import.
- Demo traps (proven, see the rehearsal runbook): the geofence block cannot
  be shown live on a Sunday (weekend login is exempt by design — show the
  captured 422 login-gate test evidence instead); Sunday overtime needs a
  published weekly-schedule version with Sunday as a working day
  (`day_of_week=0`, `is_weekly_off=false`) assigned to the demo employee
  before the first Sunday clock-in.

## 6. What NOT to do

- **Never migrate, seed, or write to `defaultdb`** — it holds live data
  (17 users at last count). Rehearsal work uses `eev_workforce` only.
- **Never use SQLite for rehearsal/demo** — the app is MySQL-only in
  production (the entrypoint rejects anything else), and several features
  use MySQL-only SQL.
- **Never commit secrets** — mail/SMTP passwords live only in `.env`
  (or Render environment), never in the repo or docs.
- Workflow files (`.github/workflows/*`) may not be pushable by the
  GitHub App (no `workflows` permission) — that push needs Yash's own
  git credentials. `.env` and secrets are never committed, ever.
