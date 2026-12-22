<?php

/*
|--------------------------------------------------------------------------
| Employee Google Drive folder sync (Yash spec 2026-12-16)
|--------------------------------------------------------------------------
| Every employee gets one folder inside a single master Drive folder:
|   "<EmployeeCode> - <Full Name>"/  (files directly inside, no subfolders)
| ONLY employee documents and the accepted-policy acknowledgement are
| copied there by queued jobs (Yash 2026-12-21). No details snapshot,
| no TCR, no attendance/tasks/orientation, no empty folders. The HRMS
| database/private storage stays the source of truth; Drive is a copy.
|
| The feature is OFF by default and stays off until an operator configures
| the master folder + credentials and flips GOOGLE_DRIVE_SYNC_ENABLED=true.
| Env fallbacks below; Admin settings override master mail/folder/toggle.
| Secrets live in .env or encrypted DB (OAuth token), never in git:
|
|   GOOGLE_DRIVE_SYNC_ENABLED=false        master feature flag
|   GOOGLE_DRIVE_DRIVER=google             google|fake (fake = tests/local)
|   GOOGLE_DRIVE_MASTER_FOLDER_ID=         id from the master folder URL
|   GOOGLE_DRIVE_MASTER_FOLDER_LINK=       optional human link (Admin UI)
|   GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON_PATH=  path to service-account key JSON
|                                          (outside web root, e.g. storage/app/private/...)
|   GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON=     OR the key JSON inline (single line)
|   GOOGLE_DRIVE_OAUTH_CLIENT_ID=          OAuth alternative (refresh-token flow)
|   GOOGLE_DRIVE_OAUTH_CLIENT_SECRET=
|   GOOGLE_DRIVE_OAUTH_REFRESH_TOKEN=
|   GOOGLE_DRIVE_MASTER_ADMIN_EMAIL=       master Drive admin mail (fallback;
|                                          Admin can set it in Admin settings)
|   GOOGLE_DRIVE_OAUTH_REDIRECT_URI=       OAuth callback URL (Admin connect)
|   GOOGLE_DRIVE_HTTP_TIMEOUT_SECONDS=30   per-request Drive HTTP timeout,
|                                          clamped to 5..30 (see below)
|   GOOGLE_DRIVE_SYNC_MAX_ATTEMPTS=5       queue attempts per sync item
|
| Admin settings (Master Drive section) override the env fallbacks for
| the master admin email, master folder and the enable toggle. OAuth
| connect (preferred) stores an encrypted refresh token in the DB.
|
| ACCESS: Admin ONLY. HR/Manager/TL/Employee never see the master link,
| master mail, folder links or sync status in UI or API.
| APPEND-ONLY: HRMS only adds Drive files. It never deletes, trashes,
| moves or overwrites; re-uploads are new versioned files.
|
| Privacy: folders are never made public ("anyone with the link" is never
| set by this code). New employee folders are shared only with the Master
| Drive admin email. The master link/mail are shown to Admin only.
*/

return [
    'enabled' => filter_var(env('GOOGLE_DRIVE_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'driver' => env('GOOGLE_DRIVE_DRIVER', 'google'),
    'master_folder_id' => env('GOOGLE_DRIVE_MASTER_FOLDER_ID'),
    'master_folder_link' => env('GOOGLE_DRIVE_MASTER_FOLDER_LINK'),
    'service_account_json_path' => env('GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON_PATH'),
    'service_account_json' => env('GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON'),
    'oauth_client_id' => env('GOOGLE_DRIVE_OAUTH_CLIENT_ID'),
    'oauth_client_secret' => env('GOOGLE_DRIVE_OAUTH_CLIENT_SECRET'),
    'oauth_refresh_token' => env('GOOGLE_DRIVE_OAUTH_REFRESH_TOKEN'),
    'master_admin_email' => env('GOOGLE_DRIVE_MASTER_ADMIN_EMAIL'),
    'oauth_redirect_uri' => env('GOOGLE_DRIVE_OAUTH_REDIRECT_URI'),
    'subfolders' => [], // none: documents + accepted-policy acknowledgement sit directly in the employee folder
    // Per-request HTTP timeout, clamped to 5..30s. The upper bound is a
    // hard boundary, not a default: SyncEmployeeDriveItem::$timeout is
    // 75s (itself below the queue retry_after of 90s) and one item makes
    // several Drive calls, so a single call must never be allowed to
    // eat the whole job budget — an env value above 30 is capped, not
    // honoured. Raising this requires raising the job timeout AND
    // DB_QUEUE_RETRY_AFTER together, keeping http < job < retry_after.
    'http_timeout_seconds' => min(30, max(5, (int) env('GOOGLE_DRIVE_HTTP_TIMEOUT_SECONDS', 30))),
    'max_attempts' => max(1, (int) env('GOOGLE_DRIVE_SYNC_MAX_ATTEMPTS', 5)),
];
