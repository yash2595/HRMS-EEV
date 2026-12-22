# Hostinger production deploy runbook — E2V Workforce (HRMS)

> **Current handover package (2026-12-19): code ZIP v47**
> (`HRMS-EEV-code-2026-12-19-v47.zip`, supersedes v46 and earlier — do not
> deploy v46 or earlier). v47 = v46 + four live-defect fixes found on
> hrms.e2vllp.com on 2026-12-19, nothing else: (1) policy PDF reader —
> the pdf.js worker now builds as `.js` instead of `.mjs` (the host
> served `.mjs` as text/plain, so the browser refused the worker and
> policy PDFs never displayed); the reader error message no longer
> wrongly says reupload. Frontend MUST be rebuilt on deploy so the new
> `.js` worker asset is served. (2) PDF upload validator is now
> structure-aware — dangerous action keys in PDF dictionaries still
> reject, but random bytes inside image/compressed streams no longer
> reject valid PDFs. (3) Admin login is always location-exempt in code,
> even when `LOGIN_GEOFENCE_NON_OFFICE_ROLES` is empty; employee
> geofence rules unchanged. (4) Candidate onboarding loads through one
> combined `GET /api/v1/onboarding/snapshot` call instead of 10
> separate API calls (same payloads, same authorization; old endpoints
> kept). No new migration. Domain installer 0.1.29 unchanged.
>
> Previous package (2026-12-18): code ZIP v46
> (`HRMS-EEV-code-2026-12-18-v46.zip`). Use domain installer 0.1.29 only (unchanged;
> desktop untouched; the Render-testing installer is retired and is NOT
> part of this package). v46 = v45 with deploy-notes cleanup only
> (Render-installer references removed; no code change). And everything
> in v45, which was v44 with package-verification corrections only (no
> application code change): stale migration/route counts and ADMS/KPI
> claims in README/docs corrected, API reference + schema diagrams
> regenerated from the current routes/migrations (545 routes, 124
> migrations, 170 tables), and the ZIP rebuilt with
> `scripts/build-senior-zip.sh` so `scripts/*.sh` keep their executable
> bit (v44 lost it — the backup cron would have failed with
> "Permission denied"). And everything in v44, which was v43 with
> deploy-notes correction only (installer artifact size/SHA-256 slot
> below corrected to the actual 0.1.29 files; no code change). And
> everything in v43, which was v42 with Master Drive data-security fixes only
> (2026-12-18 audit): new employee folders are shared with the Master
> Drive admin email as **reader** (view/download only — HRMS writes via
> the service/OAuth account, so that login cannot edit/delete records);
> Google OAuth connect is **rejected and nothing is stored** if the
> signed-in Google account is not exactly the saved Master Drive admin
> email; the master email cannot be changed while Google is connected
> to a different account (disconnect first); Test connection fails on a
> connected-account mismatch. No new migration. And everything in v42,
> which was v41 with release-gate audit fixes: desktop periodic-sync retry-cap defect fixed (installer rebuilt 0.1.29), false malware-scanning UI claim corrected, fresh-deploy office code E2V-HQ, stale ADMS/ClamAV/QA docs marked superseded. No new migration. And everything in v41, which was v40 with end-to-end verification fixes: stale desktop version 0.1.26 corrected to 0.1.28 in env template + render.yaml, dead ADMS iclock CSRF exemption and ClamAV phpunit pin removed, Team Leader can list devices for attendance upload, default easy TimePro device auto-created per active office on seed/bootstrap (employees auto-mapped) so Manager/TL Excel upload works on fresh deploy, office-code prefill E2V-NOIDA-001, and 2 stale backend tests fixed. No new migration. And everything in v40, which was v39 with **readiness probe `/ready`**
> (S2: `/up` is liveness only and returns 200 even with the database
> down; `/ready` returns 200 only when the database answers, else 503
> JSON with no internals — verify BOTH after deploy, §8) + stale
> version references corrected (frontend package 0.1.29, matching the
> installer) + `APP_NAME` default/template is E2V Workforce everywhere
> + user-factory test password is random, never a known default +
> unused employee-KPI tables (`kpi_templates`, `employee_kpi_records`)
> are no longer created on a fresh install (an existing database keeps
> them unused, harmless). No new migration. And everything in v39,
> which was v38 with **easy TimePro "First & Last
> Report" Excel import supported exactly as exported**: title rows above
> the header are detected/skipped (header row 6 in the sample), Employee
> ID is kept as exact text (leading zeros preserved, alphanumeric IDs
> fine), Date DD-MM-YYYY + First Punch / Last Punch HH:MM, name/
> department/weekday/total-time/temperature columns ignored, and a
> single-punch row (First = Last) imports as clock-in only flagged
> missing clock-out in the preview (source rows / employees / punch
> records / single-punch counts shown before confirm). Re-uploading the
> same file dedupes exactly (deterministic per-punch source id), and the
> batch limit is 2000 punch records so a full month imports in one go.
> No new migration. And everything in v38, which was v37 with **easy TimePro ID = HRMS
> Employee ID** (Yash 2026-12-17): invitation form (HR/Admin + bulk
> import `easy_timepro_id` column) captures the easy TimePro ID
> mandatory, format letters/numbers/dot/underscore/hyphen, no spaces,
> max 32, unique case-insensitive with a clear duplicate error; it is
> stored as the Employee ID, shown in the invitation mail and profile
> as "Employee ID (easy TimePro ID)", and the biometric mapping is
> auto-created from it for every active device in the employee's
> office (new device registration auto-maps office employees too).
> Attendance Excel accepts an `easy_timepro_id` column and matches
> case-insensitively. Existing employees are NOT auto-changed — Admin
> changes an old ID deliberately on the Employees page with a reason
> (audited, biometric mappings follow). No new migration. And
> everything in v37, which was v36 with mail sender name E2V Workforce
> everywhere (render.yaml/docs/env templates; activation invite code+link
> verified, OTP OFF) and everything in v36, which was v35 with the **premium orientation
> greeting page** (first screen of the orientation step: candidate name +
> designation auto-fetched from the profile, E2V branding, greeting audio
> when configured, then a **Start Video** button — the common orientation
> video for every employee starts only on that click, never auto-starts,
> and stays non-skippable with server-verified watch progress; the video
> player does not mount before Start Video) and everything in v35: **employee KPI integration and
> salary-KPI removed entirely** per Yash 2026-12-17 (no `/kpi` page, no
> KPI templates/cycles/scoring, no performance-linked salary split, no
> KPI payslip engine; salary records/documents and PIP/performance
> records remain, project KPIs are a separate project feature) +
> **Manager direct attendance Excel upload** (Attendance page, Manager/
> TL/HR/Admin: select the registered device, upload CSV/XLSX, preview,
> confirm; columns `employee_code` + `timestamp` per punch OR
> `date` + `clock_in` + `clock_out`; HRMS employee code resolves
> directly, Excel date cells accepted, punches pair first=in second=out
> with worked time between them, rapid duplicates within
> 120-second duplicate grace ignored,
> re-upload does not double-count, and a missing desktop pairing does
> not swallow manually uploaded attendance) + **ClamAV and ADMS code
> removed** (document uploads gated by type/size/content validation +
> SHA-256 integrity, no scanner to install) + **all onboarding
> fields/documents compulsory** + visible E2V rename, Policy Videos
> page, orientation greeting name+designation
> **+ domain installer 0.1.29 (unchanged)**
> (`E2V-Workforce-Setup-hrms-e2vllp-0.1.29.exe`, separate file, not inside
> the ZIP; copy it to `public/downloads/E2V-Workforce-Setup.exe`).
> Deploying v47 MUST run `php artisan migrate --force` (124 migrations
> total; the four KPI-payroll migrations are gone — an existing database
> that already ran them simply keeps those unused tables, harmless) and
> `php artisan db:seed --force` (idempotent; roles/permissions + Policy
> Videos rows) — see §3.
> Policy-video file uploads need the php.ini limits below
> (`upload_max_filesize=100M`, `post_max_size=110M`); raise both on the
> VPS if Admin will upload videos larger than 100 MB, or use link mode.

Final production target: **Hostinger VPS at https://hrms.e2vllp.com**
(domain decided by Yash 2026-12-16; deployed by the senior from the code
ZIP, with its own MySQL database on the VPS). The domain was **not live
yet** at the 2026-12-16 check (no DNS/TLS yet) — section 12 is the
copy-paste path from zero to `https://hrms.e2vllp.com/up` returning 200.
Render (`https://hrms-eev.onrender.com`) is **temporary testing only** —
do not treat it as production, and do not copy its live dashboard env
blindly (it ran `SESSION_DRIVER=file` / `CACHE_STORE=file`, which wiped
login sessions on every deploy; the fixed values are below).

Stack: Laravel 13 API (`laravel/framework ^13.0`, `php ^8.3` in
`composer.json`) + React 19 SPA served from the **same origin**
(Fortify/Sanctum session cookies + CSRF depend on it) + Electron Windows
desktop companion + MySQL 8. PHP 8.3, Node 22 (build only), Composer 2.

> Secrets rule: no secret value ever goes in this file, the repo, the ZIP,
> or chat. Secrets live only in the server `.env` (chmod 600) / host panel.

---

## 1. Server prerequisites

- PHP 8.3 with extensions (mirrors `Dockerfile`, verified loaded in the
  2026-12-16 fresh-install proof): `bcmath curl ctype dom exif fileinfo gd
  intl json mbstring openssl pdo_mysql tokenizer xml zip` + `opcache`.
  `composer.json` declares only `ext-bcmath`, so do NOT rely on Composer to
  catch the rest: `pdo_mysql` (database), `gd` + `zip` (phpspreadsheet),
  `dom`/`mbstring` (dompdf), `intl` (formatting) must be checked by hand:
  `php -m` on the VPS and compare against this list before migrating.
- **Argon2id password hashing (QA D3, 2026-12-17):** production
  `HASH_DRIVER=argon2id` needs a PHP build with Argon2 support — it is
  NOT an extension `php -m` lists. Verify before migrating:
  `php -r "var_dump(PASSWORD_ARGON2ID);"` must print a string, not error.
  Without it bootstrap/login fail; `eev:bootstrap-admin` and
  `hrms:production-check` now stop with that exact message instead of a
  bare `Argon2 hashing not supported`. Fix = PHP build with Argon2
  (libsodium / `--with-password-argon2`); `HASH_DRIVER=bcrypt` only as a
  deliberate, recorded decision.
- Composer 2, Node 22 + npm (frontend build; can build elsewhere and upload
  `frontend/dist` instead).
- MySQL 8 database + user **on the same VPS** (co-located; section 11 —
  app/DB RTT is the single biggest performance factor). `DB_HOST=127.0.0.1`,
  `MYSQL_ATTR_SSL_CA` blank. Only if the DB ever moves to Aiven: download
  the Project CA (`ca.pem`) and reference it with an **absolute** path.
- A real TLS certificate for the production domain (Let's Encrypt via
  Hostinger/hPanel or certbot). Production requires HTTPS everywhere:
  session cookies are secure-only in production and desktop pairing rejects
  plain HTTP off loopback.
- **No ClamAV / no ADMS (removed 2026-12-17):** do NOT install a
  malware scanner for this app and do not configure any ADMS/iclock
  device push — that code is deleted. Document uploads are gated by
  strict type/size/content validation (PDF/PNG/JPEG/WebP ≤5 MB, active
  PDF content rejected) + SHA-256 integrity on store/download.
  Biometric attendance enters via Admin CSV/XLSX import (or the
  token-authenticated device-ingestion API); punches pair up
  clock-in/clock-out regardless of the device label. Test one document
  upload + download in §8.

## 2. Environment (`.env` on the server)

Copy **`.env.production.example`** (shipped in the ZIP, already wired for
`https://hrms.e2vllp.com`: `APP_URL`, Sanctum stateful domain, CORS origin,
secure session cookie, debug off, loopback pairing off, blank Aiven CA) to
`.env` on the server, fill every blank/`CHANGE_ME`, `chmod 600`. Do **not**
start from `.env.example` — that is the local-dev template
(`APP_DEBUG=true`, loopback pairing on, localhost Sanctum/CORS, log mail).
The table below is the checklist the template already implements:

| Variable | Production value / notes |
|---|---|
| `APP_NAME` | `E2V Workforce` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` (never true in production — stack traces leak) |
| `APP_KEY` | Generate once: `php artisan key:generate`. Keep secret; rotating it invalidates encrypted session data and (if `JWT_SECRET` is blank) issued JWTs. |
| `APP_URL` | `https://hrms.e2vllp.com` — exact public origin, no trailing path |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stack` / `warning` (or `stderr` under Docker) |
| `DB_CONNECTION` | `mysql` (SQLite is rejected for production) |
| `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | Production MySQL. **Never** point a rehearsal/demo run at the live database, and never migrate/seed a live DB by hand without a backup first (§7). |
| `MYSQL_ATTR_SSL_CA` | **Blank** for Hostinger-local MySQL on the VPS (the template default). Absolute path to the Aiven CA cert only when using Aiven (e.g. `/etc/eev/aiven-ca.pem`), readable by the PHP user. A stale relative Aiven path on local MySQL can break PDO. |
| `SESSION_DRIVER` | **`database`** — `file` loses every login on redeploy/restart on ephemeral/multi-instance hosts (the entrypoint now warns loudly). `file` is only acceptable on a single host with a persistent disk. |
| `SESSION_LIFETIME` | **`480`** (minutes idle). Yash production decision 2026-12-14; also the `config/session.php` default. Blank = unset = 480. |
| `SESSION_EXPIRE_ON_CLOSE` | **`false`** — login survives browser close (same decision). Opt-out is `true`. Blank = unset = `false`. |
| `SESSION_ENCRYPT` | `true` |
| `SESSION_SECURE_COOKIE` | blank (production already forces secure cookies) or `true`. Never `true` on a plain-HTTP rehearsal run. |
| `SESSION_PATH` / `SESSION_DOMAIN` / `SESSION_SAME_SITE` | `/` / blank (host-only `hrms.e2vllp.com` — correct for the single-origin SPA; do not set `.e2vllp.com` unless a second subdomain must share the login) / `lax`. There is **no** `SESSION_HTTP_ONLY` knob — `http_only=true` is hard-coded. |
| `CACHE_STORE` | **`database`** (same reason as sessions; `file` cache is lost per deploy and not shared) |
| `QUEUE_CONNECTION` | `database` — requires the queue worker in §6, otherwise queued mail/jobs never run |
| `MAIL_MAILER` | See §2.1: `smtp` on the Hostinger VPS, `hostinger` (Mail API) where SMTP ports are blocked (Render free) |
| `MAIL_HOST` `MAIL_PORT` `MAIL_SCHEME` | SMTP only: `smtp.hostinger.com` / `465` / `smtps` |
| `MAIL_USERNAME` `MAIL_PASSWORD` | SMTP only: full mailbox address + mailbox password (secret) |
| `HOSTINGER_MAIL_API_TOKEN` | Mail-API only: token created in Hostinger hPanel (secret). Required when `MAIL_MAILER=hostinger`. |
| `HOSTINGER_MAILBOX_RESOURCE_ID` | Mail-API only, optional: set when the token manages several mailboxes; blank = match by `MAIL_FROM_ADDRESS` |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | The managed mailbox address / `E2V Workforce` |
| `INVITATION_URL` / `PASSWORD_RECOVERY_URL` | **Optional.** Blank derives from `APP_URL` (`/activate-invitation`, `/reset-password`). Set only for a different trusted HTTPS origin. |
| `SANCTUM_STATEFUL_DOMAINS` | `hrms.e2vllp.com` only. No localhost entries in production. |
| `CORS_ALLOWED_ORIGINS` | `https://hrms.e2vllp.com` (same origin; no `*`, no localhost in production) |
| `TRUSTED_PROXIES` | **Never `*`** — that makes `X-Forwarded-For` client-controlled and resets login throttling per spoofed IP. Blank/loopback (`127.0.0.1,::1`) when PHP is reached directly or via a same-host reverse proxy; otherwise list only the real proxy IPs/CIDRs. Loopback is always merged in by `bootstrap/app.php`. |
| `VITE_EEV_DESKTOP_DOWNLOAD_URL` | **Build-time only.** Production value: `/downloads/E2V-Workforce-Setup.exe` (same-origin; the portal validator only accepts that exact same-origin path or an approved HTTPS/Drive URL). Host the rebuilt installer at `public/downloads/E2V-Workforce-Setup.exe` so it serves from `https://hrms.e2vllp.com/downloads/E2V-Workforce-Setup.exe`. Changing it needs a frontend rebuild + redeploy (§4), not just an env edit. Blank = built-in same-origin default `/downloads/E2V-Workforce-Setup.exe` in `frontend/src/App.tsx`. Publish the new SHA-256 (§5). |
| `VITE_EEV_DESKTOP_CURRENT_VERSION` | **Build-time only** (`0.1.29`). Export it in the §4 build command (Vite does not load the repo-root `.env`); editing `.env` alone does nothing. Blank/invalid = `desktopReadiness.ts` default. Bump with each installer release. |
| `VITE_REALTIME_WS_URL` | Optional build-time WebSocket URL. Leave unset in production = SSE fallback (default). Set only if a WS server is deployed behind TLS. |
| `EEV_DESKTOP_INSTALLER_DOWNLOAD_URL` | Server-side fallback redirect (`https://` only) when `public/downloads/E2V-Workforce-Setup.exe` is absent. Blank on Hostinger (file hosted same-origin). |
| `EEV_DESKTOP_ALLOW_LOOPBACK_HTTP` | `false` in production (plain-HTTP desktop pairing is a local-rehearsal allowance only) |
| `JWT_SECRET` | Optional dedicated JWT signing key. Blank = HMAC-derived from `APP_KEY` (rotating `APP_KEY` then invalidates JWTs). Changing either invalidates existing JWTs. |
| `AUTH_MFA_ENFORCE` / `AUTH_MFA_REQUIRED_ROLES` | Start `false` / `Admin,HR`; enrol-then-enforce per §9. |
| `EEV_BOOTSTRAP_ADMIN_EMAIL` / `_NAME` / `_PASSWORD` | First-admin bootstrap (§3). Blank email/password = no admin created. Remove/rotate the password after first login. |
| `BIOMETRIC_CREDENTIAL_TTL_DAYS` | `30` — biometric device-ingestion credential lifetime. |
| `WORKFORCE_BUSINESS_TIMEZONE` | `Asia/Kolkata` |
| `HASH_DRIVER` | `argon2id` (template default; PHP build must support Argon2 — §1) |
| `GOOGLE_DRIVE_*` | Master Drive sync — see §13. Off by default; Admin settings override email/folder/toggle. |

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
php artisan migrate --force          # schema (124 migration files, 2026-12-19 v47; includes policy-videos + greeting-identity; KPI/salary-KPI, ClamAV + ADMS removed — MUST run on deploy)
php artisan db:seed --force          # roles + permissions + Policy Videos rows (DatabaseSeeder, idempotent)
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
rm -rf dist   # never reuse an old dist: a stale bundle ships the old portal
VITE_EEV_DESKTOP_DOWNLOAD_URL='/downloads/E2V-Workforce-Setup.exe' \
VITE_EEV_DESKTOP_CURRENT_VERSION='0.1.29' npm run build
cd ..
grep -r '0.1.29' frontend/dist/assets/*.js >/dev/null && echo 'bundle version OK'
```

`npm run build` typechecks (`tsc --noEmit`) then emits a fresh
`frontend/dist/` (Vite empties the output dir, and the `rm -rf` above
removes any stale pre-existing build — on 2026-12-16 a leftover `dist/`
still contained the previous desktop version; never copy a `dist/` you
did not just build, and run the grep check so the bundle provably
carries the current version). The two `VITE_` values must be exported
in the build command itself: Vite's root is `frontend/`, so the
repo-root `.env` is never loaded by the build.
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
- **SPA fallback + API routing (all three shipped configs implement the
  same contract — use exactly one):** `/api/*`, `/sanctum/*`, `/up`, `/ready`
  and POST `login|logout|two-factor-challenge|forgot-password|
  reset-password|auth/login-requirements` go to `index.php`; `/assets/*`
  served directly with long immutable caching; `index.html` served
  `no-cache`; existing files served directly; everything else falls back
  to `index.html` (React Router). POST `/auth/login-requirements` MUST
  reach Laravel and return JSON — sending it to the SPA shell was the
  2026-12-15 login outage; verify it explicitly after deploy (§8).
  - Apache vhost you control: adapt `docker/apache-hrms.conf`
    (`AllowOverride None`, docroot `public/`).
  - Apache without vhost access: the shipped `public/.htaccess` mirrors
    the vhost rules (needs `AllowOverride All`/`FileInfo`, `mod_rewrite`,
    `mod_headers`, `mod_deflate`, `mod_setenvif`, Apache 2.4).
  - Nginx + PHP-FPM: install the shipped `deploy/nginx-eev.conf`
    (`server_name hrms.e2vllp.com`, HTTP→HTTPS redirect, docroot
    `public/`; adjust app root / FPM socket / cert paths marked CHANGE).
  Deep-link refresh on a portal route must not 404, and a missing
  `/assets/*` file must 404 (not return the SPA shell).
  `/activate-invitation` is an SPA route in this topology (the Laravel
  Blade view of the same path is only reached when Laravel serves the
  request directly, e.g. `php artisan serve`) — so `public/index.html`
  from the §4 build MUST exist, or emailed activation links break.
- **php.ini limits** (mirrors `Dockerfile`): `upload_max_filesize=100M`,
  `post_max_size=110M`, `max_execution_time=120`, `max_input_time=120`,
  **`expose_php=Off`** (QA D2: stop `X-Powered-By: PHP/x.y.z` leaking;
  Laravel strips it on app responses and the web-server configs unset /
  hide it, but php.ini is the root switch), opcache enabled.
- **Security headers (QA D2, 2026-12-17):** Laravel `SecurityHeaders`
  middleware sets HSTS (HTTPS only), `X-Frame-Options: DENY`,
  `X-Content-Type-Options: nosniff`, Referrer-Policy, CSP (self +
  Google Fonts + YouTube orientation player), Permissions-Policy
  (geolocation self-only for the geofence; camera/mic off) and
  Cross-Origin-Opener-Policy on every web/api response;
  `deploy/nginx-eev.conf`, `public/.htaccess` and
  `docker/apache-hrms.conf` mirror the same set for static files.
  Verify in §12 step 14 — a missing header means the web-server config
  in use is not the shipped one. Also raise the web-server body limit to match
  (already `client_max_body_size 110m;` in `deploy/nginx-eev.conf`).
- **TLS:** valid certificate for `hrms.e2vllp.com`, HTTP→HTTPS redirect
  (in `deploy/nginx-eev.conf`; on Apache do it at vhost/panel level, not
  blindly in `.htaccess` — behind a TLS-terminating proxy that loops),
  HSTS is shipped in the configs (HTTPS responses only). Desktop pairing and secure session cookies
  require it. Force-HTTPS is therefore: canonical `APP_URL=https://…` +
  web-server redirect + `SESSION_SECURE_COOKIE=true`; `TRUSTED_PROXIES`
  stays blank (loopback only) when Nginx/Apache and PHP-FPM are on the
  same VPS — never `*`.
- Writable by the PHP user: `storage/` (incl. `storage/app/employee-documents`,
  `storage/app/private`, `storage/framework/*`, `storage/logs`) and
  `bootstrap/cache/`. Everything else read-only where possible.

### Desktop installer (baked API origin)

The Windows companion has its API origin **baked in at build time**
(`EEV_API_BASE_URL` / `desktop/src/release-config.cjs`). The domain
installer 0.1.29 handed over with this ZIP is already built for
`https://hrms.e2vllp.com` (artifact slot below) — **do not rebuild it
for this deploy**; just copy it to `public/downloads/` (step 2). The
rebuild instructions in step 1 are only for a future installer release.
Only the domain installer above is part of this package — there is no Render installer to host.

1. (Future releases only) Rebuild the installer on Windows from `desktop/` with the exact origin
   `EEV_API_BASE_URL=https://hrms.e2vllp.com` (verified 2026-12-16 against
   `desktop/src/release-config.cjs`: the override is baked into
   `extraMetadata.eevApiBaseUrl`; the pairing deep-link scheme
   `eevworkforce://device/pair?…` is unchanged — only the API origin the
   companion talks to changes, so existing Render pairings do not carry
   over and every companion must re-pair, §7).
   - **Signed production build (preferred):**
     ```powershell
     cd desktop
     npm ci
     $env:EEV_DESKTOP_BUILD_MODE = 'production'
     $env:EEV_API_BASE_URL = 'https://hrms.e2vllp.com'
     $env:EEV_DESKTOP_PUBLISHER_NAME = '<certificate subject>'
     $env:CSC_LINK = '<path-or-url-to-signing-cert>'  # secret, never in repo
     npm run dist:win
     ```
     Production mode refuses to build unsigned (no publisher/cert = hard
     error). Artifact: `desktop/dist/E2V-Workforce-Setup.exe`.
     Note: `desktop/src/release-config.cjs` defaults
     `PRODUCTION_API_ORIGIN` to `https://hrms.e2vllp.com` and the GitHub
     workflow `.github/workflows/desktop-windows-release.yml` also sets
     `EEV_API_BASE_URL=https://hrms.e2vllp.com`; keep the explicit env
     above anyway so the baked origin is never implicit.
   - **Unsigned interim build (only on Yash's explicit decision, as with
     the current employee installer):**
     ```powershell
     cd desktop
     npm ci
     $env:EEV_DESKTOP_BUILD_MODE = 'review'
     $env:EEV_API_BASE_URL = 'https://hrms.e2vllp.com'
     npm run dist:win
     ```
     Artifact: `desktop/dist/E2V-Workforce-Setup-LOCAL-REVIEW-UNSIGNED.exe`
     with a **separate app identity** (`com.eev.workforce.companion.review`,
     "E2V Workforce Local Review") — employees must uninstall/re-pair;
     pairing credentials do not migrate between identities. SmartScreen
     "More info → Run anyway" applies. (`cloud-review` mode is pinned to
     `https://hrms.e2vllp.com` in code with a separate app identity;
     the shipped 0.1.29 domain artifact below is the `review` build.)
   > **Installer artifact (0.1.29, for hrms.e2vllp.com — desktop
   > periodic-sync retry-cap fix, 2026-12-17; supersedes 0.1.28; visible branding E2V):**
   > file name: `E2V-Workforce-Setup-hrms-e2vllp-0.1.29.exe`, version
   > 0.1.29, **158,529,758 bytes**, SHA-256
   > `8501be6a9f8126c63a3329de0257d6a9943982345b4e755fae1a9ee93dba8021`.
   > Baked API origin verified in packaged app (`app.asar`
   > `eevApiBaseUrl`): `https://hrms.e2vllp.com`.
   > Copy this exact file to `public/downloads/E2V-Workforce-Setup.exe`
   > on the VPS; employees/IT verify SHA-256 against this slot before
   > publishing.
   > Real-laptop install/pair proof for 0.1.29 is still owed — the
   > build is verified, the laptop run is not.
2. Re-host the new installer at
   `https://hrms.e2vllp.com/downloads/E2V-Workforce-Setup.exe`
   (copy the artifact to `public/downloads/E2V-Workforce-Setup.exe` on the
   VPS; that exact same-origin path is what the portal validator accepts).
3. Build the frontend with
   `VITE_EEV_DESKTOP_DOWNLOAD_URL='/downloads/E2V-Workforce-Setup.exe'`
   and `VITE_EEV_DESKTOP_CURRENT_VERSION='0.1.29'` exported in the
   build command (§4) and **rebuild/redeploy** so the portal offers
   the new installer and flags older companions as outdated.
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

### Data decision: import the live dump vs fresh seed

Recommended for the `hrms.e2vllp.com` cutover: **fresh database +
seed + bootstrap-admin (§3)** on the VPS MySQL, then onboard
Manager/TL/HR first. Importing the Render/Aiven live dump is only an
alternative if Yash explicitly chooses it (restore-test into a scratch
database first, then `php artisan migrate --force`). Either way, after import/seed verify before inviting
anyone: Admin login on `https://hrms.e2vllp.com`, office row + 250m
geofence + office hours (Admin settings), activation OTP still OFF
(`GET /api/v1/invitations/activation-config` → `{"otp_required":false}`),
roles/reporting lines intact. Sessions from Render are invalid on the new
origin (everyone logs in again) and **desktop pairings point at the Render
origin — every companion must install the new-domain installer and
re-pair**; clock-in stays blocked with its exact reason until then.
Import with the provided scripts only (Aiven `ANSI_QUOTES` makes naive
dumps unrestorable, §11) and restore-test into a scratch database first.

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
curl -s -o /dev/null -w '%{http_code}\n' https://hrms.e2vllp.com/up   # 200 (liveness: PHP booted)
curl -s https://hrms.e2vllp.com/ready   # {"status":"ready"} (readiness: DB answers; 503 = DB down)
curl -s https://hrms.e2vllp.com/api/v1/invitations/activation-config  # {"otp_required":false}
# POST login-requirements must return JSON (419 without a pending token),
# never the SPA index.html:
curl -s -i -X POST https://hrms.e2vllp.com/auth/login-requirements \
  -H 'Content-Type: application/json' -d '{"requirements_token":"xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"}' | head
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
- [ ] Desktop release workflow targets `https://hrms.e2vllp.com` + `yash2595/HRMS-EEV`
      (note: pushing workflow-file changes may need Yash's own git push —
      the GitHub App lacks `workflows` permission).
- [ ] Senior ZIP built with `scripts/build-senior-zip.sh` (tracked files
      only + this file, secret-scanned, SHA-256 printed).

Yash / senior actions (cannot be done from the repo):

- [ ] Hostinger VPS provisioned; DNS `A` record `hrms` → VPS IP; TLS for
      `hrms.e2vllp.com`; docroot `public/`; php.ini (§5, §12).
- [ ] Production `.env` from `.env.production.example` filled per §2
      (secrets in panel/server only, `chmod 600`).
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
- Starting-point VPS sizing (validate against real PHP child RSS after
  deploy; arithmetic above still governs): **4GB RAM** — Apache/php-fpm
  24-32 workers, queue 2 workers, MySQL `max_connections=100`,
  `innodb_buffer_pool_size=1-1.5GB`; **8GB RAM** — 48-64 workers, queue
  2-4, `max_connections=150`, buffer pool 3-4GB. Disk: budget the
  interval+decision row growth in the table above (~5GB/month at 100
  employees) plus backups (§7) on top of the OS/app.

## 12. Senior copy-paste checklist — hrms.e2vllp.com from zero

Domain: `hrms.e2vllp.com` (decided 2026-12-16; not live yet at that
check). Work top to bottom; do not skip the verification curls.

```text
[ ] 1. DNS: in the e2vllp.com DNS panel add A record  hrms -> <VPS IP>
       (TTL 300 while setting up). Wait until:  dig +short hrms.e2vllp.com
       returns the VPS IP. Do not request the certificate before this.
[ ] 2. VPS: PHP 8.3 + extensions (section 1 list, verify with php -m
       AND php -r "var_dump(PASSWORD_ARGON2ID);" for Argon2id),
       Composer 2, Node 22, MySQL 8, Nginx+php-fpm OR Apache.
       (No ClamAV, no ADMS — removed; see section 1.)
[ ] 3. Unzip the senior ZIP to the app dir (/var/www/html — the one
       placeholder root used by nginx + queue + cron; change it in all
       three together if different). The ZIP preserves executable bits
       (scripts/*.sh are 0755); verify with: ls -l scripts/backup-database.sh
       Verify the ZIP SHA-256 published with it before unzipping.
[ ] 4. MySQL: create database + user for the app (own DB on this VPS).
       Record credentials only in the server .env (next step).
[ ] 5. cp .env.production.example .env ; fill DB_*, MAIL_USERNAME/
       MAIL_PASSWORD (Hostinger mailbox), EEV_BOOTSTRAP_ADMIN_* for a
       fresh DB (skip bootstrap values if importing the live dump, section 7);
       chmod 600 .env. APP_URL/Sanctum/CORS are already hrms.e2vllp.com.
[ ] 6. composer install --no-dev --no-interaction --prefer-dist
       --optimize-autoloader
       php artisan key:generate        (fresh install only; importing
       the live dump: keep the existing APP_KEY or sessions/JWTs break)
[ ] 7. Database, ONE of:
       fresh:  php artisan migrate --force && php artisan db:seed --force
               && php artisan eev:bootstrap-admin
       import: restore the live dump with scripts/restore-database.sh
               into a scratch DB first, verify, then into the app DB;
               php artisan migrate --force
       php artisan audit:verify-hash-chain --backfill   (once)
[ ] 8. Frontend: cd frontend && npm ci && rm -rf dist &&
       VITE_EEV_DESKTOP_DOWNLOAD_URL='/downloads/E2V-Workforce-Setup.exe'
       VITE_EEV_DESKTOP_CURRENT_VERSION='0.1.29' npm run build &&
       cd .. && cp -a frontend/dist/. public/
       (fresh build only — never copy a pre-existing dist/)
       ls public/index.php public/.htaccess public/index.html
[ ] 9. Web server, ONE of:
       Nginx: install deploy/nginx-eev.conf (fix CHANGE paths),
              nginx -t, reload.
       Apache vhost: adapt docker/apache-hrms.conf, docroot public/.
       Apache no vhost: shipped public/.htaccess (AllowOverride on).
       php.ini limits per section 5. Writable: storage/, bootstrap/cache/.
[ ] 10. TLS: certbot --nginx -d hrms.e2vllp.com   (or Hostinger panel
        certificate). HTTP must 301 to https://hrms.e2vllp.com.
[ ] 11. php artisan config:cache && php artisan route:cache &&
        php artisan view:cache ; php artisan storage:link (if used)
[ ] 12. Queue worker (deploy/eev-queue.service OR supervisor conf) +
        scheduler/backup cron (deploy/eev-scheduler.cron) enabled;
        confirm storage/logs/scheduler.log advances every minute.
[ ] 13. Installer: use the actual hrms.e2vllp.com build (name/size/
        SHA-256 in the section 5 slot; rebuild commands there if
        rebuilding), copy to public/downloads/E2V-Workforce-Setup.exe,
        publish its SHA-256 next to the portal download.
[ ] 14. Verify (all must pass before inviting employees):
        curl -s -o /dev/null -w '%{http_code}' https://hrms.e2vllp.com/up
          -> 200 (liveness only)
        curl -s https://hrms.e2vllp.com/ready
          -> {"status":"ready"} (database answers; /up alone proves nothing)
        curl -s https://hrms.e2vllp.com/api/v1/invitations/activation-config
          -> {"otp_required":false}
        POST /auth/login-requirements -> JSON, never index.html (section 8)
        Browser: Admin login (location Allow in office hours), deep-link
        refresh, session survives browser restart.
        Mail: forgot-password + invitation to your own inbox arrive.
        Companion: install new installer, pair, clock in inside office,
        companion == dashboard numbers; clock-out needs no location.
        One document upload + download (type/size/content validation, section 1).
        php artisan hrms:production-check -> exit 0, read every WARN.
        curl -sI https://hrms.e2vllp.com/ | grep -iE 'strict-transport|x-frame|x-content-type|content-security|x-powered-by'
          -> HSTS + DENY + nosniff + CSP present, NO x-powered-by line
             (QA D2; repeat on /up and one /assets/* file).
[ ] 15. Backups on (DB + storage/app, offsite, retention, section 7) and one
        restore test into a scratch database done. Previous release
        ZIP kept on the server; rollback owner named (section 7).
[ ] 16. Onboard in order: Manager/TL/HR + reporting first, then
        employees in small batches. Everyone re-pairs the companion
        with the new-domain installer; Render sessions do not carry over.
```

**Rollback (summary; full procedure §7):** keep the previous release
directory/ZIP + pre-deploy DB and `storage/app` backups. Rollback =
redeploy the previous code version, `*:cache`, `php artisan
queue:restart`, re-run step 14 verification. Never blind
`migrate:rollback`; a bad migration means restore the pre-deploy backup
into an isolated database first, verify, then plan cutover. Installer
rollback = re-host the previous installer at
`/downloads/E2V-Workforce-Setup.exe`, republish its SHA-256, employees
reinstall manually (unsigned installs cannot be force-downgraded).

## 13. Master Drive sync (Admin only, append-only) — setup checklist

Every employee's documents + details auto-save into ONE master Google
Drive folder, one folder per employee (`<EmployeeCode> - <Full Name>` with
`Documents/ Attendance/ TCR/ Orientation/ Tasks/`). Document uploads,
details snapshots (new versioned file on profile change), monthly TCR
Excel/PDF on submit, and orientation acknowledgements are copied by
queued jobs; HRMS DB/private storage stays the source of truth and a
Drive failure never blocks upload/onboarding/submit.

**Hard rules (do not weaken):**

- **Admin ONLY.** Master link/mail, employee folder links and sync
  status are visible to Admin only (UI + API). HR/Manager/TL/Employee
  have no Drive visibility at all.
- **Append-only.** HRMS only adds Drive folders/files. It never deletes,
  trashes, moves or overwrites; a re-upload is a new versioned file and
  the old file remains. Deleting in HRMS never deletes the Drive copy.
  Partial/corrupt uploads are kept, flagged in Admin sync status, and a
  new versioned copy is added — never blindly deleted.
- **Restricted sharing.** Folders are never public ("anyone with the
  link" is never set). New employee folders are shared only with the
  Master Drive admin email as **reader** (view/download only; HRMS
  writes via the service/OAuth account). Folders shared as writer by
  older builds (v42 and earlier) are NOT auto-downgraded (append-only)
  — Admin must downgrade those shares to Viewer manually in Drive.
- **Connected account = master account.** OAuth connect is rejected
  (nothing stored) unless the signed-in Google account is exactly the
  saved Master Drive admin email. The master email cannot be changed
  while Google is connected to a different account — disconnect first,
  then change, then reconnect. Test connection fails on any mismatch.
- Changing the master email/folder affects NEW saves only. Old folders
  stay in the old master, untouched; copy manually in Drive if needed.

**1-minute Admin setup (after deploy + migrate):**

1. In Google Drive (Master Drive admin account), create the master
   folder, e.g. `E2V Employee Records`. Do NOT share it publicly.
2. HRMS → Policy Management → **Master Drive (Admin only)**: enter the
   Master Drive admin email, paste the master folder link, keep
   auto-save Off for now, Save.
3. Connect Google (pick ONE):
   - **Preferred — OAuth sign-in:** developer first creates a Google
     Cloud OAuth client (Web application) with redirect URI
     `https://hrms.e2vllp.com/api/v1/admin/drive-sync/oauth/callback`
     and sets `GOOGLE_DRIVE_OAUTH_CLIENT_ID/SECRET` (+
     `GOOGLE_DRIVE_OAUTH_REDIRECT_URI`) in server `.env`. Then Admin
     clicks **Connect Google Drive** and signs in with the Master Drive
     admin account. No keys in chat; the refresh token is stored
     encrypted in the DB and never shown.
   - **Alternative — service account:** developer creates a Google Cloud
     service account + JSON key, puts the key file OUTSIDE the web root
     on the server, sets `GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON_PATH` in
     `.env`, and shares the master folder with the service-account email
     (shown in the Master Drive section) as **Editor**. Also share the
     master folder with the Master Drive admin email if it is not the
     owner.
4. Click **Test connection** — every check must pass with the exact
   result shown. Fix sharing before enabling.
5. Turn **Auto-save On**, Save. Queue worker MUST be running (section 6)
   or sync items stay `pending`.
6. Existing employees: `php artisan drive-sync:backfill` (idempotent;
   `--employee=<id>` for one). New employees are provisioned on
   onboarding/activation automatically.

**Security checklist for the Master Drive account:**

- [ ] **2-step verification ON** for the Master Drive admin Google
      account (and recovery options set). This account holds every
      employee's documents.
- [ ] **Dedicated account:** use a Google account ONLY for the HRMS
      master folder — no personal/company files in it. Google connect
      grants HRMS full-Drive scope on that account (needed to write
      into the pre-existing master folder), so anything else in that
      Drive is within reach of the HRMS credential. The service-account
      option is narrower: it only reaches folders shared with it.
- [ ] Master folder sharing = restricted: only the Master Drive admin
      (+ service account as Editor if used). Never "anyone with link".
- [ ] Periodically (monthly) Admin reviews: Drive sharing list, trash
      (HRMS never trashes — anything there was manual), version history
      on snapshot/TCR files, and HRMS Admin sync status for
      `failed`/partial notes; use Retry there, never delete in Drive.
- [ ] Optional Google Workspace: retention/Vault rules for the master
      folder, DLP/alerts on external sharing, shared-drive ownership so
      files survive an individual's account closure. If a Shared Drive
      is used, add the service account / master admin as Content
      manager and re-run Test connection.
- [ ] OAuth client secret / service-account key live only in server
      `.env`/key file — never git, ZIP, chat or screenshots. Rotate by
      reconnecting (OAuth) or replacing the key file + `config:cache`.

Env fallbacks (Admin settings override email/folder/toggle):
`GOOGLE_DRIVE_SYNC_ENABLED=false`, `GOOGLE_DRIVE_DRIVER=google`,
`GOOGLE_DRIVE_MASTER_ADMIN_EMAIL`, `GOOGLE_DRIVE_MASTER_FOLDER_ID`,
`GOOGLE_DRIVE_MASTER_FOLDER_LINK`, `GOOGLE_DRIVE_OAUTH_CLIENT_ID`,
`GOOGLE_DRIVE_OAUTH_CLIENT_SECRET`, `GOOGLE_DRIVE_OAUTH_REDIRECT_URI`,
`GOOGLE_DRIVE_OAUTH_REFRESH_TOKEN`,
`GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON_PATH`,
`GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON`. Migration
`2026_12_16_120000_create_employee_drive_sync_tables` is additive and
inert while auto-save is off.
