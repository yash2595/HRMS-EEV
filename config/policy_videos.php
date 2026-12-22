<?php

return [
    /*
    |--------------------------------------------------------------------------
    | E2V Policy Videos storage
    |--------------------------------------------------------------------------
    |
    | Uploaded chapter videos live on the same private disk as the
    | orientation video (config/filesystems.php "private" disk:
    | storage/app/employee-documents), under policy-videos/{slug}/.
    | They are never web-accessible directly; employees stream the
    | latest version through the authenticated content route.
    |
    | max_upload_mb is the application cap (default 500 MB). The
    | effective cap is the LOWER of this and the server limits:
    | PHP upload_max_filesize / post_max_size and the web-server body
    | limit. The shipped Dockerfile/nginx config currently sets
    | upload_max_filesize=100M, post_max_size=110M,
    | client_max_body_size=110m — raise all three (e.g. 500M/510M/510m)
    | on the server before expecting uploads above 100 MB to succeed.
    |
    */

    'disk' => env('POLICY_VIDEO_DISK', 'private'),

    'directory' => env('POLICY_VIDEO_DIRECTORY', 'policy-videos'),

    'max_upload_mb' => (int) env('POLICY_VIDEO_MAX_MB', 500),
];
