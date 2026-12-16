<?php

/*
|--------------------------------------------------------------------------
| Employee Google Drive folder sync (Yash spec 2026-12-16)
|--------------------------------------------------------------------------
| Every employee gets one folder inside a single master Drive folder:
|   "<EmployeeCode> - <Full Name>"/{Documents,Attendance,TCR,Orientation,Tasks}
| Documents, an employee-details snapshot, monthly TCR Excel/PDF and the
| orientation acknowledgement are copied there by queued jobs. The HRMS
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
    'subfolders' => ['Documents', 'Attendance', 'TCR', 'Orientation', 'Tasks'],
    'http_timeout_seconds' => max(5, (int) env('GOOGLE_DRIVE_HTTP_TIMEOUT_SECONDS', 60)),
    'max_attempts' => max(1, (int) env('GOOGLE_DRIVE_SYNC_MAX_ATTEMPTS', 5)),
];
