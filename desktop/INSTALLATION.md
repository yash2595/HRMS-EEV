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

## Current employee build: unsigned — what employees will see

The installer currently handed to employees (v9, companion header **v0.1.19**) is an **unsigned review build** hosted behind the portal download button. It is functionally the production companion pinned to `https://hrms-eev.onrender.com`, but Windows cannot verify a publisher, so every employee should expect these warnings on first install — they are expected for this build, not a sign of a wrong file:

1. **Browser download warning** ("This file isn't commonly downloaded" / "Keep"): choose **Keep** only when the file came from the HRMS portal download button or the exact company link HR/Admin sent. Google Drive may also show a "couldn't scan for viruses — Download anyway" page for the large installer; that is Drive's size limit, not a detection.
2. **Windows SmartScreen** ("Windows protected your PC", publisher: Unknown): click **More info**, then **Run anyway**. If there is no "Run anyway" option, the machine's policy blocks unsigned apps — stop and contact Admin instead of trying workarounds.
3. **User Account Control** may ask for confirmation even though the install is per-user (no admin rights needed, `perMachine: false`).

Safety rule to give employees verbatim: *install only the file from the HRMS portal / the link Admin sent; if the filename, version in the companion header, or download source differs, do not run it and ask Admin.* Never distribute the unsigned installer through random forwards — with no signature, the download source is the only authenticity check. This whole section becomes unnecessary once a signed production build ships (below); keep the same publisher identity afterwards so SmartScreen reputation accumulates.

## Upgrading an existing install

Running a newer installer over an existing install preserves pairing and local data: NSIS overwrites the app in place, uninstall/upgrade never deletes the profile (`deleteAppDataOnUninstall: false`), and startup profile migration is a strict no-op when the profile already holds its own credential — credential, device identity, settings and the activity database (including unsynced WAL/SHM buffered intervals) stay byte-identical (covered by `desktop/test/profile-migration.test.cjs`). If the new build uses a different build-mode profile folder, the empty profile imports the most recently used sibling profile by copy, buffered activity included. Employees should still fully quit the old companion (tray → Quit) before installing, then confirm the header version and Paired state after upgrade; a one-time Pair/Connect click may be asked when the server cannot confirm this browser is the paired machine — that is deliberate fail-closed behaviour, not data loss.

## Auto-update: current state, recommendation, effort

Auto-update code is **already built in** (`electron-updater` in `desktop/src/main.cjs`): the companion checks on startup, and download/install are manual button actions; install is blocked while tracking or while a work session is bound, so an update can never interrupt a clocked-in session. It is **inactive in the current employee build** because review builds deliberately disable it ("Signed updates are disabled in this unsigned review build") and carry no update feed — an unsigned app must never self-update, since nothing would verify the replacement binary.

Recommendation: **enable it with the first signed production release; do not build a custom updater.** The production build mode already wires everything except the certificate: generic provider feed defaulting to the latest GitHub Release (`EEV_DESKTOP_UPDATE_URL` override), `verifyUpdateCodeSignature: true`, and the build fails closed without `CSC_LINK`/`CSC_NAME` plus a matching `EEV_DESKTOP_PUBLISHER_NAME`. Remaining work, in order:

1. Procure a Windows code-signing identity (OV certificate, EV certificate, or Azure Trusted Signing). This is the long pole — vendor identity verification takes days and pricing/eligibility vary; EV and Azure Trusted Signing generally get SmartScreen reputation immediately, a new OV identity builds reputation over downloads/time. Decision + purchase: company/Admin, not engineering.
2. Build production mode with the certificate env set, publish the GitHub Release including electron-builder's `latest.yml` update metadata (the manual `desktop-windows-release` workflow already verifies the signature before publishing; it still needs pushing from a machine with workflows permission), and point `VITE_EEV_DESKTOP_DOWNLOAD_URL` at the release asset.
3. Prove one real signed upgrade on a clean Windows machine (install vN, pair, clock in/out, publish vN+1, companion offers update, install after clock-out, pairing + buffered data intact, header shows vN+1).

Engineering effort once the certificate exists: roughly **half a day to one day** including the upgrade proof — the updater, feed config, signature verification and install gating are done; what remains is release plumbing and verification. Until then, updates are manual: employees re-download from the portal, so every release must be announced with its exact header version (e.g. "install v9, header must show v0.1.19") and old installers must be replaced at the hosted link, or employees will silently stay on the old build.
