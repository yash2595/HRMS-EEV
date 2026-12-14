#!/bin/sh
set -eu

# Do not let a production deploy silently use local SQLite or debug mode.
: "${APP_KEY:?Set APP_KEY in the Render environment.}"
: "${APP_URL:?Set APP_URL to the deployed HTTPS URL.}"
: "${SANCTUM_STATEFUL_DOMAINS:?Set the deployed host for Sanctum SPA authentication.}"
[ "${APP_ENV:-}" = "production" ] || {
    echo "APP_ENV must be production." >&2
    exit 1
}
[ "${APP_DEBUG:-}" = "false" ] || {
    echo "APP_DEBUG must be false." >&2
    exit 1
}
case "$APP_URL" in
    https://*) ;;
    *)
        echo "APP_URL must use HTTPS in production." >&2
        exit 1
        ;;
esac
[ "${DB_CONNECTION:-}" = "mysql" ] || {
    echo "DB_CONNECTION must be mysql; SQLite is not enabled for this service." >&2
    exit 1
}
case "${SESSION_DRIVER:-}" in
    database|file) ;;
    *)
        echo "SESSION_DRIVER must be database or file." >&2
        exit 1
        ;;
esac
# Loud warning, not a hard fail: SESSION_DRIVER=file on an ephemeral /
# multi-instance production host loses every login session on each
# redeploy/restart (employees logged out mid-shift). The production
# default is database (Dockerfile / render.yaml); file is only a
# deliberate single-host choice with a persistent disk.
if [ "${SESSION_DRIVER:-}" = "file" ]; then
    echo "======================================================================" >&2
    echo "[eev] WARNING: SESSION_DRIVER=file in production." >&2
    echo "[eev] Login sessions live on local disk and are LOST on every" >&2
    echo "[eev] redeploy/restart unless storage/framework/sessions is on a" >&2
    echo "[eev] persistent disk. Set SESSION_DRIVER=database (and" >&2
    echo "[eev] CACHE_STORE=database) in the service environment." >&2
    echo "======================================================================" >&2
fi
case "${CACHE_STORE:-}" in
    database|file) ;;
    *)
        echo "CACHE_STORE must be database or file." >&2
        exit 1
        ;;
esac
# Same class of warning for the cache: file cache is per-instance and
# lost on redeploy, and the scheduler's withoutOverlapping() locks and
# versioned notification caches assume a shared store.
if [ "${CACHE_STORE:-}" = "file" ]; then
    echo "======================================================================" >&2
    echo "[eev] WARNING: CACHE_STORE=file in production." >&2
    echo "[eev] Cache is local-disk only: lost on redeploy and NOT shared" >&2
    echo "[eev] between web/worker/cron, so scheduler overlap locks and" >&2
    echo "[eev] versioned caches diverge. Set CACHE_STORE=database." >&2
    echo "======================================================================" >&2
fi
# Session policy (Yash, 2026-12-14): 480-minute idle lifetime, session
# survives browser close. Warn (not fail) on drift so a dashboard edit
# cannot silently reintroduce mid-shift logouts.
if [ "${SESSION_EXPIRE_ON_CLOSE:-false}" = "true" ]; then
    echo "[eev] WARNING: SESSION_EXPIRE_ON_CLOSE=true — logins end when the" >&2
    echo "[eev] browser closes. Production policy is false (480-min idle)." >&2
fi
case "${SESSION_LIFETIME:-480}" in
    480) ;;
    *)
        echo "[eev] WARNING: SESSION_LIFETIME=${SESSION_LIFETIME} (production" >&2
        echo "[eev] policy is 480 minutes idle). Confirm this is deliberate." >&2
        ;;
esac
[ "${QUEUE_CONNECTION:-}" = "database" ] || {
    echo "QUEUE_CONNECTION must use the database queue configured for this project." >&2
    exit 1
}
[ "${MAIL_MAILER:-log}" != "log" ] || {
    echo "Configure an approved production mailer; log mail can expose message contents." >&2
    exit 1
}
# Warn (not fail — a mail misconfig must not take the whole portal
# down) when the chosen mailer cannot possibly deliver: invitation,
# activation OTP and password-recovery mail would fail silently from
# the operator's point of view until an employee complains.
if [ "${MAIL_MAILER:-}" = "hostinger" ] && [ -z "${HOSTINGER_MAIL_API_TOKEN:-}" ]; then
    echo "======================================================================" >&2
    echo "[eev] WARNING: MAIL_MAILER=hostinger but HOSTINGER_MAIL_API_TOKEN" >&2
    echo "[eev] is not set — NO mail will be delivered (invitations, OTP," >&2
    echo "[eev] password recovery). Create the token in Hostinger hPanel" >&2
    echo "[eev] and set it (plus HOSTINGER_MAILBOX_RESOURCE_ID if the token" >&2
    echo "[eev] manages several mailboxes) in the service environment." >&2
    echo "======================================================================" >&2
fi
if [ "${MAIL_MAILER:-}" = "smtp" ] && { [ -z "${MAIL_USERNAME:-}" ] || [ -z "${MAIL_PASSWORD:-}" ]; }; then
    echo "[eev] WARNING: MAIL_MAILER=smtp but MAIL_USERNAME/MAIL_PASSWORD" >&2
    echo "[eev] is not set — NO mail will be delivered." >&2
fi

: "${DB_HOST:?Set DB_HOST in the Render environment.}"
: "${DB_PORT:?Set DB_PORT in the Render environment.}"
: "${DB_DATABASE:?Set DB_DATABASE in the Render environment.}"
: "${DB_USERNAME:?Set DB_USERNAME in the Render environment.}"
: "${DB_PASSWORD:?Set DB_PASSWORD in the Render environment.}"
: "${MYSQL_ATTR_SSL_CA:?Mount the approved MySQL CA certificate and set MYSQL_ATTR_SSL_CA.}"

case "$MYSQL_ATTR_SSL_CA" in
    /*) ;;
    *)
        echo "MYSQL_ATTR_SSL_CA must be an absolute file path." >&2
        exit 1
        ;;
esac
[ -r "$MYSQL_ATTR_SSL_CA" ] || {
    echo "The configured MySQL CA certificate is not readable." >&2
    exit 1
}

mkdir -p storage/app/employee-documents
chown www-data:www-data storage/app/employee-documents

# The same image can run as a Render web service, worker, or cron job.
if [ "${1:-}" = "apache2-foreground" ]; then
    case "${PORT:-}" in
        ''|*[!0-9]*)
            echo "PORT must be numeric for the web service." >&2
            exit 1
            ;;
    esac

    sed "s/__PORT__/${PORT}/g" /usr/local/share/eev/ports.conf.template > /etc/apache2/ports.conf
    sed "s/__PORT__/${PORT}/g" /usr/local/share/eev/apache.conf.template > /etc/apache2/sites-available/000-default.conf
    apache2ctl configtest

    if [ "${EEV_RUN_MIGRATIONS:-true}" = "true" ]; then
        php artisan migrate --force --no-interaction
        php artisan eev:bootstrap-admin --no-interaction
    fi

    php artisan config:cache --no-interaction
    php artisan route:cache --no-interaction
    chown -R www-data:www-data bootstrap/cache storage/framework
    echo "[eev] Starting Apache on port ${PORT}..."
fi

exec "$@"
