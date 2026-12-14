# EEV Workforce Desktop installation

## Local review build

The local review installer is named `EEV-Workforce-Setup-LOCAL-REVIEW-UNSIGNED.exe`. It installs per user, registers `eevworkforce://`, and includes the desktop runtime. Review builds use a separate Windows app identity and data profile from production. The review runtime uses `http://127.0.0.1:8001`; rebuild with `EEV_API_BASE_URL` for a different local port. It is unsigned and has no automatic update source. Windows may show its normal publisher or reputation warning; do not bypass Windows security prompts. Use it only for local development review, never for employee distribution.

The local review build accepts HTTP only for `localhost`, `127.0.0.1`, or `[::1]`. The Laravel API also requires `APP_ENV=local` and `EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true`. After changing `.env`, run `php artisan config:clear` and restart the Laravel API so the middleware sees the new local-review setting. Production always requires HTTPS.

## Cloud review build

The unsigned cloud review installer is named `EEV-Workforce-Setup-CLOUD-REVIEW-UNSIGNED.exe`. It uses a separate Windows app identity and credential profile from both local review and production, and is pinned to `https://hrms-eev.onrender.com`. It has no signed update channel and is for internal live-flow verification only, not employee distribution. Build it with `$env:EEV_DESKTOP_BUILD_MODE = 'cloud-review'; npm run dist:win` from PowerShell in `desktop/`. Do not set `EEV_API_BASE_URL` to a different origin for this mode.

Employees download the installer from the HRMS sign-in page, choose the per-user install option, then sign in and use the existing one-time desktop pairing prompt. Later sign-ins can launch the companion using the existing `eevworkforce://` session handoff. Pairing credentials remain in Windows-protected storage.

## Production release requirements

Production builds use versioned releases and the exact `EEV-Workforce-Setup.exe` filename. The Render API origin defaults to `https://hrms-eev.onrender.com`. The update feed defaults to the latest GitHub Release. A trusted Windows code-signing certificate and matching `EEV_DESKTOP_PUBLISHER_NAME` are still required; the build fails closed without them. The installer and updates must be signed by the same publisher. The manual `desktop-windows-release` GitHub Actions workflow verifies the signature before publishing a release. After publication, set Render's `VITE_EEV_DESKTOP_DOWNLOAD_URL` to `https://github.com/yash2595/HRMS-EEV/releases/latest/download/EEV-Workforce-Setup.exe`. The portal already offers the installer: the sign-in page has a “Download EEV Workforce for Windows” button and the first-login wizard starts the download automatically (currently the unsigned review artifact hosted for employee testing, per explicit decision).

Production, cloud review and local review builds use separate Windows data folders (`EEV Workforce`, `EEV Workforce Cloud Review`, `EEV Workforce Local Review` under `%APPDATA%`). If a profile starts with no saved pairing credential, the companion imports the most recently used sibling EEV profile on the same Windows account — credential, device identity, activity database and settings are copied (never moved or deleted, and only into missing/empty slots), so installing a different build mode no longer looks like a brand-new unpaired device. Uninstalling never deletes the profile folder (`deleteAppDataOnUninstall: false`). The companion header shows the build mode, profile folder name and version.

A valid signature identifies the publisher and protects the installer from unnoticed changes; it does not guarantee that a brand-new release will immediately have enough Microsoft SmartScreen reputation to suppress every first-download prompt. Keep the same trusted publisher identity across releases and publish only after signature verification.
