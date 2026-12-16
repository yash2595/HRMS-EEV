# Hostinger production deploy runbook — EEV Workforce (HRMS)

Final production target: **Hostinger VPS** (deployed by the senior from the
code ZIP). Render (`https://hrms-eev.onrender.com`) is **temporary testing
only** — do not treat it as production, and do not copy its live dashboard
env blindly (it ran `SESSION_DRIVER=file` / `CACHE_STORE=file`, which wiped
login sessions on every deploy; the fixed values are below).

Stack: Laravel 11 API + React 19 SPA served from the **same origin**
(Fortify/Sanctum session cookies + CSRF depend on it) + Electron Windows
desktop companion + MySQL 8. PHP 8.3, Node 22 (build only), Composer 2.

> Secrets rule: no secret value ever goes in this file, the repo, the ZIP,
> or chat. Secrets live only in the server `.env` (chmod 600) / host panel.

---

## 1. Server prerequisites

- PHP 8.3 with extensions (mirrors `Dockerfile`): `bcmath gd mbstring
  opcache pdo_mysql xml zip` (+ the usual `curl dom fileinfo json openssl
  tokenizer ctype`). `gd` + `zip` are required by phpspreadsheet — do not
  drop them.
- Composer 2, Node 22 + npm (frontend build; can build elsewhere and upload
  `frontend/dist` instead).
- MySQL 8 database + user (Aiven or Hostinger MySQL). If Aiven: download the
  Project CA (`ca.pem`) and reference it with an **absolute** path.
- A real TLS certificate for the production domain (Let's Encrypt via
  Hostinger/hPanel or certbot). Production requires HTTPS everywhere:
  session cookies are secure-only in production and desktop pairing rejects
  plain HTTP off loopback.
- ClamAV installed with current signatures for employee-document scanning
  (upload fails closed without it — see `EEV_SKIP_CLAMAV_SCAN` warning in
  `.env.example`; never set it permanently in production).

## 2. Environment (`.env` on the server)

Copy `.env.example` to `.env`, then set at minimum:

| Variable | Production value / notes |
|---|---|
| `APP_NAME` | `EEV Workforce` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` (never true in production — stack traces leak) |
| `APP_KEY` | Generate once: `php artisan key:generate`. Keep secret; rotating it invalidates encrypted session data and (if `JWT_SECRET` is blank) issued JWTs. |
| `APP_URL` | `https://<production-domain>` — exact public origin, no trailing path |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stack` / `warning` (or `stderr` under Docker) |
| `DB_CONNECTION` | `mysql` (SQLite is rejected for production) |
| `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | Production MySQL. **Never** point a rehearsal/demo run at the live database, and never migrate/seed a live DB by hand without a backup first (§7). |
| `MYSQL_ATTR_SSL_CA` | Absolute path to the Aiven CA cert when using Aiven (e.g. `/etc/eev/aiven-ca.pem`), readable by the PHP user. Omit only for a local Hostinger MySQL that does not require TLS. |
| `SESSION_DRIVER` | **`database`** — `file` loses every login on redeploy/restart on ephemeral/multi-instance hosts (the entrypoint now warns loudly). `file` is only acceptable on a single host with a persistent disk. |
| `SESSION_LIFETIME` | **`480`** (minutes idle). Yash production decision 2026-12-14; also the `config/session.php` default. Blank = unset = 480. |
| `SESSION_EXPIRE_ON_CLOSE` | **`false`** — login survives browser close (same decision). Opt-out is `true`. Blank = unset = `false`. |
| `SESSION_ENCRYPT` | `true` |
| `SESSION_SECURE_COOKIE` | blank (production already forces secure cookies) or `true`. Never `true` on a plain-HTTP rehearsal run. |
| `SESSION_PATH` / `SESSION_DOMAIN` / `SESSION_SAME_SITE` | `/` / blank (host-only) / `lax`. There is **no** `SESSION_HTTP_ONLY` knob — `http_only=true` is hard-coded. |
| `CACHE_STORE` | **`database`** (same reason as sessions; `file` cache is lost per deploy and not shared) |
| `QUEUE_CONNECTION` | `database` — requires the queue worker in §6, otherwise queued mail/jobs never run |
| `MAIL_MAILER` | See §2.1: `smtp` on the Hostinger VPS, `hostinger` (Mail API) where SMTP ports are blocked (Render free) |
| `MAIL_HOST` `MAIL_PORT` `MAIL_SCHEME` | SMTP only: `smtp.hostinger.com` / `465` / `smtps` |
| `MAIL_USERNAME` `MAIL_PASSWORD` | SMTP only: full mailbox address + mailbox password (secret) |
| `HOSTINGER_MAIL_API_TOKEN` | Mail-API only: token created in Hostinger hPanel (secret). Required when `MAIL_MAILER=hostinger`. |
| `HOSTINGER_MAILBOX_RESOURCE_ID` | Mail-API only, optional: set when the token manages several mailboxes; blank = match by `MAIL_FROM_ADDRESS` |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | The managed mailbox address / `EEV Workforce` |
| `INVITATION_URL` / `PASSWORD_RECOVERY_URL` | **Optional.** Blank derives from `APP_URL` (`/activate-invitation`, `/reset-password`). Set only for a different trusted HTTPS origin. |
| `SANCTUM_STATEFUL_DOMAINS` | Production host only, e.g. `<production-domain>` (add `,<production-domain>:443` only if needed). No localhost entries in production. |
| `CORS_ALLOWED_ORIGINS` | `https://<production-domain>` (same origin; no `*`, no localhost in production) |
| `TRUSTED_PROXIES` | **Never `*`** — that makes `X-Forwarded-For` client-controlled and resets login throttling per spoofed IP. Blank/loopback (`127.0.0.1,::1`) when PHP is reached directly or via a same-host reverse proxy; otherwise list only the real proxy IPs/CIDRs. Loopback is always merged in by `bootstrap/app.php`. |
| `VITE_EEV_DESKTOP_DOWNLOAD_URL` | **Build-time only.** Vite embeds the Windows installer URL into the SPA bundle; changing it needs a frontend rebuild + redeploy (§4), not just an env edit. Blank = built-in default in `frontend/src/App.tsx`. Update + rebuild when the installer is re-hosted, and publish the new SHA-256 (§5). |
| `EEV_DESKTOP_ALLOW_LOOPBACK_HTTP` | `false` in production (plain-HTTP desktop pairing is a local-rehearsal allowance only) |
| `JWT_SECRET` | Optional dedicated JWT signing key. Blank = HMAC-derived from `APP_KEY` (rotating `APP_KEY` then invalidates JWTs). Changing either invalidates existing JWTs. |
| `AUTH_MFA_ENFORCE` / `AUTH_MFA_REQUIRED_ROLES` | Start `false` / `Admin,HR`; enrol-then-enforce per §9. |
| `EEV_BOOTSTRAP_ADMIN_EMAIL` / `_NAME` / `_PASSWORD` | First-admin bootstrap (§3). Blank email/password = no admin created. Remove/rotate the password after first login. |
| `EMPLOYEE_DOCUMENT_SCANNER_BINARY` / `_DATABASE` | Absolute paths to ClamAV binary + definitions. |
| `EEV_SKIP_CLAMAV_SCAN` | Leave unset/`false`. `true` disables malware scanning of uploads — temporary recorded degraded mode only, never permanent. |
| `WORKFORCE_BUSINESS_TIMEZONE` | `Asia/Kolkata` |

### 2.1 Mail: Hostinger SMTP vs Hostinger Mail API

- **Hostinger VPS (final production):** `MAIL_MAILER=smtp`,
  `smtp.hostinger.com:465`, `MAIL_SCHEME=smtps`, mailbox username/password.
  Outbound 465 is available on the VPS.
- **Render free (temporary testing):** outbound SMTP 465/587 is blocked, so
  use `MAIL_MAILER=hostinger` + `HOSTINGER_MAIL_API_TOKEN` (create the token
  in Hostinger hPanel; `HOSTINGER_MAILBOX_RESOURCE_ID` only if the token
  manages several mailboxes). This is the `render.yaml` default.
- `MAIL_MAILER=log`/`array` never delivers and password recovery stays
  unavailable — never in production. A successful provider response only
  proves acceptance; verify in the recipient inbox (§8).
- Changing SMTP/mail settings later is config-only: edit `.env`, then
  `php artisan config:cache` + `php artisan queue:restart` (§6).

## 3. Fresh database: migrate → seed → bootstrap admin

On a **fresh, empty** production database, in this order:

```sh
php artisan migrate --force          # schema (111 migration files at HEAD)
php artisan db:seed --force          # roles + permissions (DatabaseSeeder)
php artisan eev:bootstrap-admin      # first Admin from EEV_BOOTSTRAP_ADMIN_*
php artisan audit:verify-hash-chain --backfill   # once, chains legacy audit rows
```

- `eev:bootstrap-admin` with blank email/password only verifies roles and
  creates nobody — set the three `EEV_BOOTSTRAP_ADMIN_*` values for the
  first deploy, log in, change the password, then blank the password in
  `.env` and re-cache config.
- Never run `migrate:fresh` / `db:wipe` against a database with real data.
- On an **existing** database, take a backup **before** `migrate` (§7) —
  every time, no exceptions.

## 4. Build and publish the frontend

```sh
cd frontend
npm ci
VITE_EEV_DESKTOP_DOWNLOAD_URL='https://<installer-host>/EEV-Workforce-Setup.exe' npm run build
cd ..
```

`npm run build` typechecks (`tsc --noEmit`) then emits `frontend/dist/`.
Copy the **contents** of `frontend/dist/` into `public/`, **preserving**
Laravel's `public/index.php` and `public/.htaccess` (Vite does not emit
those; a blind `rsync --delete dist/ public/` would delete them and break
the API):

```sh
cp -a frontend/dist/. public/        # index.html + assets/ land beside index.php
ls public/index.php public/.htaccess public/index.html   # all three must exist
```

Backend dependencies (production):

```sh
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

Re-run the three `*:cache` commands after **every** `.env` or code change,
and `php artisan queue:restart` so workers pick up new code/config.

## 5. Web server

- **Document root must be `public/`** — never the repo root (`.env`,
  `storage/`, `vendor/` must not be web-reachable).
- **SPA fallback + API routing:** the shipped `docker/apache-hrms.conf` is
  the reference behaviour — `/api/*`, `/sanctum/*`, `/up`, `/iclock/*` and
  POST `login|logout|two-factor-challenge|forgot-password|reset-password`
  go to `index.php`; `/assets/*` served directly with long immutable
  caching; `index.html` served `no-cache`; everything else falls back to
  `index.html` (React Router). On Apache with `AllowOverride` enabled,
  `public/.htaccess` covers the Laravel front-controller part — verify the
  SPA fallback explicitly after deploy (deep-link refresh must not 404).
  On Nginx, replicate with `try_files` + a `location` split for the API
  prefixes above; do not send API POSTs to `index.html`.
- **php.ini limits** (mirrors `Dockerfile`): `upload_max_filesize=100M`,
  `post_max_size=110M`, `max_execution_time=120`, `max_input_time=120`,
  opcache enabled. Also raise the web-server body limit to match
  (Nginx `client_max_body_size 110m;`).
- **TLS:** valid certificate for the exact `APP_URL` host, HTTP→HTTPS
  redirect, HSTS once HTTPS is proven. Desktop pairing and secure session
  cookies require it.
- Writable by the PHP user: `storage/` (incl. `storage/app/employee-documents`,
  `storage/app/private`, `storage/framework/*`, `storage/logs`) and
  `bootstrap/cache/`. Everything else read-only where possible.

### Desktop installer (baked API origin)

The Windows companion has its API origin **baked in at build time**
(`EEV_API_BASE_URL` / `desktop/src/release-config.cjs`). The currently
hosted installer points at the Render testing origin. For Hostinger
production you must:

1. Rebuild the installer with `EEV_API_BASE_URL=https://<production-domain>`
   (production mode also requires the signing certificate + publisher name;
   see `.github/workflows/desktop-windows-release.yml`, which now targets
   `https://hrms-eev.onrender.com` + repo `yash2595/HRMS-EEV` for testing
   builds — change the origin again for the Hostinger build).
2. Re-host the new installer at a stable public HTTPS URL.
3. Set `VITE_EEV_DESKTOP_DOWNLOAD_URL` to that URL and **rebuild the
   frontend** (§4) so the portal offers the new installer.
4. Publish the installer's **SHA-256** next to the download link so
   employees/IT can verify the file.
5. **SmartScreen / signing:** an unsigned installer triggers Windows
   SmartScreen ("Windows protected your PC" → More info → Run anyway) and
   some antivirus warnings. That is expected for the current unsigned
   review builds, not a virus verdict — but production should ship a
   code-signed installer (OV/EV certificate; the release workflow refuses
   unsigned production builds) to remove the warning and enable trusted
   updates.
6. **Auto-update:** `electron-updater` is wired only for signed production
   builds publishing `latest.yml` + blockmap to the update feed
   (`EEV_DESKTOP_UPDATE_URL`). Unsigned/review installs have **no working
   auto-update** — every fix means employees manually download and install
   the new build. Plan communications accordingly until signed releases +
   a hosted update feed exist.

## 6. Queue worker + scheduler (both mandatory)

Without the worker, queued notification jobs sit in the `jobs` table
forever. Without the scheduler, attendance reconciliation, notification
dispatch/evaluate, automations, notices and monthly leave accrual never
fire. (On the current Render **free** service neither runs at all — see
the free-plan limitation at the top of `render.yaml`.)

Ready-to-install config lives in `deploy/` (see `deploy/README.md`):

- **Queue worker:** `deploy/eev-queue.service` (systemd) **or**
  `deploy/eev-queue.supervisor.conf` (Supervisor) — one, not both.
  Both run `queue:work --sleep=3 --tries=3 --timeout=60 --max-time=3600`.
  `--timeout=60` must stay **below** the queue `retry_after` (90s,
  `DB_QUEUE_RETRY_AFTER`); timeout ≥ retry_after lets a still-running
  job be picked up and executed twice.
- **Scheduler + daily backup cron:** `deploy/eev-scheduler.cron`
  (every-minute `schedule:run` logging to `storage/logs/scheduler.log`
  — never `/dev/null`, a silently failing scheduler must be visible —
  plus the 01:30 backup line reading credentials from a root-only
  `/etc/eev/backup.env`).

Adjust user/paths to the real install. Enable + start the worker, verify
the cron daemon is running and the scheduler log advances, and run
`php artisan queue:restart` after every deploy/config change so the
worker reloads code. Monitor `failed_jobs` — a growing count is an
incident, not noise (`php artisan hrms:production-check` reports it).

## 7. Backups, restore, rollback

### Backup regime

- **Database:** automated daily backup minimum (hourly/PITR preferred).
  If the DB is on Aiven, confirm automated backups + PITR retention in the
  Aiven console — **owner: Yash** (console access); the senior confirms the
  setting is on and records the retention window here before go-live.
  Aiven PITR note: point-in-time restore on Aiven forks/restores to a
  **new service** (it does not rewind the live service in place), and the
  retention window depends on the Aiven plan — read the actual window in
  the console, do not assume a number. After a PITR fork, the app must be
  repointed (new host/port/credentials/CA) and verified before cutover.
  PITR does not replace the scripted dumps below: they are the portable,
  provider-independent copy.
  Scripted dump: `scripts/backup-database.sh` (env-only credentials,
  `mysqldump --single-transaction --routines --triggers --events
  --hex-blob --no-tablespaces`, atomic temp-file publish, gzip +
  SHA-256 sidecar, `BACKUP_RETENTION_DAYS` prune, default 14). Scheduled
  daily by the backup line in `deploy/eev-scheduler.cron`.
- **Restore:** `scripts/restore-database.sh <backup.sql.gz> <target-db>`
  — guarded (typed `RESTORE_CONFIRM`, refuses the production
  `DB_DATABASE` without `RESTORE_ALLOW_PRODUCTION=1`, verifies the
  SHA-256 sidecar, never creates/drops databases; pre-create the
  isolated target yourself).
- **`storage/app`:** back up on the same schedule (employee/policy
  documents live there — a DB-only backup cannot restore documents).
- **Retention:** keep at least 7 daily + 4 weekly copies, with at least one
  copy **offsite** (different provider/account than the VPS). Encrypt
  backups at rest; they contain employee PII and documents.
- **Restore test:** before go-live and quarterly, restore into an
  **isolated** database/host first, run `php artisan migrate:status`,
  log in once, open one document. An untested backup is not a backup.
  (Table counts change as migrations land — verify against
  `migrate:status`, not a hard-coded number.)

### Deploy / rollback procedure

1. **Before** deploying: DB + `storage/app` backup (§7), note current code
   version (git SHA / ZIP name + SHA-256) and current installer version.
2. Deploy new code, `composer install --no-dev`, frontend build (§4),
   `php artisan migrate --force`, `*:cache`, `queue:restart`, verify (§8).
3. **Rollback = redeploy the previous code version** (previous ZIP/SHA),
   re-cache config, `queue:restart`, verify (§8). Keep the previous
   release directory/ZIP on the server for exactly this.
4. **Never blind `migrate:rollback`** in production: down-migrations can
   drop columns/tables with live data. If a migration itself is the
   problem, restore the pre-deploy DB backup into an **isolated** database
   first, verify, and only then plan the cutover — a restore over the only
   production copy without a second backup is forbidden.
5. **Installer rollback:** re-host the previous installer, point
   `VITE_EEV_DESKTOP_DOWNLOAD_URL` back (frontend rebuild), republish its
   SHA-256, and tell employees to reinstall. Unsigned installs cannot be
   force-downgraded remotely.

## 8. Post-deploy verification

Run all of these on the production host after every deploy:

```sh
php artisan hrms:production-check     # exit 0 = no FAIL; read every WARN
php artisan audit:verify-hash-chain   # tamper-evident audit trail intact
curl -s -o /dev/null -w '%{http_code}\n' https://<production-domain>/up   # 200
```

Then by hand, with a real browser + a real Windows laptop:

- **Mail test to your own inbox:** forgot-password + a fresh invitation to
  an address you control; confirm arrival (inbox + spam) and that links
  open on the production domain.
- **Login** (Admin + one Employee), refresh, close/reopen the browser —
  session must survive (480 min / `expire_on_close=false`).
- **Clock-in** with the paired desktop companion connected (blocked with a
  clear reason when not connected), companion shows Active/tracking.
- **Idle:** stay inactive past 5 minutes; the full idle duration counts
  retroactively in the work-mode summary.
- **TCR clock-out:** submit the work summary at clock-out; TL sees and can
  approve it.
- Deep-link refresh on a portal route (SPA fallback), one document upload
  + download, queue worker + scheduler confirmed running (§6).

## 9. MFA: enrol first, then enforce

`AUTH_MFA_ENFORCE=false` (grace mode) until **every** Admin/HR user
(`AUTH_MFA_REQUIRED_ROLES=Admin,HR`) has enrolled via the `/security` page
(or the logged-out enrolment flow). Only then flip `AUTH_MFA_ENFORCE=true`,
re-cache config, and test one Admin + one HR login. Flipping it early locks
unenrolled Admin/HR out with `403 mfa_required`.

## 10. Go-live checklist

Code/config done in repo (verify, don't redo):

- [ ] Session defaults 480 / `expire_on_close=false`, database session+cache
      in `Dockerfile` + `render.yaml`; entrypoint warns on `file` sessions/cache, session-policy drift and missing mail credentials.
- [ ] `render.yaml` targets `hrms-eev.onrender.com`, mail default
      `hostinger` with token `sync: false`, no hard-coded DB host/name.
- [ ] Desktop release workflow targets `hrms-eev` + `yash2595/HRMS-EEV`
      (note: pushing workflow-file changes may need Yash's own git push —
      the GitHub App lacks `workflows` permission).
- [ ] Senior ZIP built with `scripts/build-senior-zip.sh` (tracked files
      only + this file, secret-scanned, SHA-256 printed).

Yash / senior actions (cannot be done from the repo):

- [ ] Hostinger VPS provisioned, domain + TLS, docroot `public/`, php.ini (§5).
- [ ] Production `.env` filled per §2 (secrets in panel/server only).
- [ ] Fresh DB migrate → seed → bootstrap-admin (§3), or backup-then-migrate.
- [ ] Queue worker + scheduler running (§6); `queue:restart` after deploy.
- [ ] Backups on (DB + `storage/app`, offsite, retention) + restore tested;
      Aiven PITR confirmed by Yash if Aiven is the DB (§7).
- [ ] Installer rebuilt against the production domain, re-hosted,
      `VITE_EEV_DESKTOP_DOWNLOAD_URL` updated + frontend rebuilt, SHA-256
      published; signing/SmartScreen decision made (§5).
- [ ] Mail proven to own inbox; post-deploy verification (§8) all green.
- [ ] MFA enrolled for all Admin/HR, then enforced (§9).
- [ ] Previous release kept for rollback; rollback owner named (§7).

See also: `docs/deployment-guide.md` (Render testing + rehearsal),
`docs/render-hostinger-mail.md` (mail options in detail).

## 11. Load sizing (go-live audit 2026-12-16 — read before choosing the VPS/DB plan)

Measured facts, not estimates:

- One clocked-in employee generates **~45.5 requests/min** (companion
  heartbeat 15s + sync 30s + today-summary, portal polling ~37.5/min)
  and **~1,920 tracking-interval rows + 1,920 policy-decision rows per
  8h day** (15s slices). At 100 employees that is ~76 req/s steady and
  ~5 GB/month of interval+decision rows; at 200, ~152 req/s and
  ~10 GB/month. Plan disk and DB size for this growth; intervals are
  never auto-pruned (retention is a management decision).
- **App and DB must be co-located (same VPS or same region, RTT < ~5ms).**
  A heartbeat runs ~30-60 SQL queries; at 300ms app↔DB RTT a single
  heartbeat took 43-61s in the 2026-12-16 rehearsal load test and the
  system ceiling collapsed to ~0.25 req/s. With local MySQL the same
  queries are ~12ms total. Do NOT point the Hostinger app at a distant
  managed DB without measuring RTT first.
- **Worker/connection arithmetic:** `DB_PERSISTENT=true`, so every PHP
  worker pins one MySQL connection. Keep
  `MaxRequestWorkers (Apache) / pm.max_children (php-fpm) + queue
  workers + scheduler + admin headroom < MySQL max_connections`.
  The Docker image caps Apache at 16 workers for the 512MB Render
  instance; on the VPS raise it with RAM (~30-60MB per PHP child) and
  set MySQL `max_connections` and `innodb_buffer_pool_size`
  accordingly (buffer pool should hold the hot working set; the
  32MiB pool on the current small Aiven plan is exceeded within a day
  at ~15 employees).
- Morning burst: login throttles are office-NAT sized in code
  (per-email 5/min is the credential brake). Still stagger first-day
  onboarding (Manager/TL/HR first, then employees in batches).
- Backup dumps from Aiven: its `ANSI_QUOTES` sql_mode makes naive
  dumps unrestorable — use the provided backup scripts, which force
  backtick identifiers and exclude generated columns, and test a
  restore into a scratch database before go-live (done 2026-12-16:
  174 tables, row counts exact, scratch dropped).
- Scheduler cron (every minute) + queue worker (§6) are not optional:
  without them leave accrual, reminders, idle evaluation, pruning and
  queued mail silently never run.
