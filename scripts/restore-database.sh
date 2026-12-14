#!/bin/sh
# Restore a backup made by scripts/backup-database.sh.
#
# This script NEVER creates or drops a database and refuses to run
# without an explicit typed confirmation, because a restore overwrites
# the target's tables. Restore into an ISOLATED database first, verify
# (php artisan migrate:status against it, log in once, open one
# document), and only then plan a production cutover. Restoring over
# the only production copy without a second backup is forbidden
# (HOSTINGER-DEPLOY-NOTES.md §7).
#
# Usage:
#   # 1. Pre-create the isolated target database + user grants yourself.
#   # 2. Run with credentials in the environment only:
#   DB_HOST=... DB_PORT=... DB_USERNAME=... MYSQL_PWD='<password>' \
#   RESTORE_CONFIRM=<target-database-name> \
#   ./scripts/restore-database.sh <backup.sql.gz|backup.sql> <target-database>
#
# Optional env:
#   MYSQL_ATTR_SSL_CA        Aiven CA cert path (enables VERIFY_CA)
#   DB_DATABASE              the production database name; restoring
#                            INTO it additionally requires
#                            RESTORE_ALLOW_PRODUCTION=1
set -eu

BACKUP_FILE="${1:?Usage: restore-database.sh <backup.sql[.gz]> <target-database>}"
TARGET_DB="${2:?Usage: restore-database.sh <backup.sql[.gz]> <target-database>}"

DB_HOST="${DB_HOST:?Set DB_HOST}"
DB_PORT="${DB_PORT:?Set DB_PORT}"
DB_USERNAME="${DB_USERNAME:?Set DB_USERNAME}"
: "${MYSQL_PWD:?Set MYSQL_PWD in the environment (never on the command line)}"

[ -r "$BACKUP_FILE" ] || {
    echo "Backup file not readable: $BACKUP_FILE" >&2
    exit 1
}
command -v mysql >/dev/null 2>&1 || {
    echo "mysql client not found — install the MySQL/MariaDB client first." >&2
    exit 1
}

# Typed confirmation: the operator must name the exact target.
if [ "${RESTORE_CONFIRM:-}" != "$TARGET_DB" ]; then
    echo "Refusing: set RESTORE_CONFIRM=$TARGET_DB to confirm the restore target." >&2
    exit 1
fi
# Extra guard against restoring over production by accident.
if [ -n "${DB_DATABASE:-}" ] && [ "$TARGET_DB" = "$DB_DATABASE" ] \
    && [ "${RESTORE_ALLOW_PRODUCTION:-}" != "1" ]; then
    echo "Refusing: $TARGET_DB is DB_DATABASE (production)." >&2
    echo "Restore into an isolated database first; for a deliberate" >&2
    echo "production restore set RESTORE_ALLOW_PRODUCTION=1 as well." >&2
    exit 1
fi

# Verify integrity when the sidecar from backup-database.sh is present.
if [ -r "$BACKUP_FILE.sha256" ] && command -v sha256sum >/dev/null 2>&1; then
    (cd "$(dirname "$BACKUP_FILE")" && sha256sum -c "$(basename "$BACKUP_FILE").sha256")
fi

MYSQL_ARGS="--host=$DB_HOST --port=$DB_PORT --user=$DB_USERNAME --protocol=TCP"
if [ -n "${MYSQL_ATTR_SSL_CA:-}" ]; then
    MYSQL_ARGS="$MYSQL_ARGS --ssl-mode=VERIFY_CA --ssl-ca=$MYSQL_ATTR_SSL_CA"
fi

echo "Restoring $BACKUP_FILE into database '$TARGET_DB' on $DB_HOST:$DB_PORT ..."
case "$BACKUP_FILE" in
    *.gz)
        # shellcheck disable=SC2086
        gzip -dc "$BACKUP_FILE" | mysql $MYSQL_ARGS "$TARGET_DB"
        ;;
    *)
        # shellcheck disable=SC2086
        mysql $MYSQL_ARGS "$TARGET_DB" < "$BACKUP_FILE"
        ;;
esac

echo "Restore finished. Verify before trusting it:"
echo "  php artisan migrate:status   (pointed at $TARGET_DB)"
echo "  log in once, open one employee document"
