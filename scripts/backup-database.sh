#!/bin/sh
# Backup the production MySQL database (Aiven or Hostinger MySQL).
#
# Usage (from a machine with the mysql client + network access to the DB;
# on the VPS this runs daily from cron — see deploy/eev-scheduler.cron):
#   DB_HOST=... DB_PORT=... DB_DATABASE=... DB_USERNAME=... \
#   MYSQL_PWD='<password>' ./scripts/backup-database.sh [output-dir]
#
# Credentials come ONLY from the environment — never put a password in
# this file, in crontab, or on the command line (shell history + `ps`).
# MYSQL_PWD is the mysql-client convention for env-passed passwords.
# Optional env:
#   MYSQL_ATTR_SSL_CA       Aiven CA cert path (enables VERIFY_CA)
#   BACKUP_RETENTION_DAYS   prune dumps older than this (default 14;
#                           0 = keep forever). Only files matching
#                           "<db>-*.sql.gz" in the output dir are pruned.
#
# What it does:
#   mysqldump --single-transaction --routines --triggers --events
#             --hex-blob --no-tablespaces
#   (--no-tablespaces: restricted DB users, e.g. Aiven's, lack the
#   PROCESS privilege mysqldump otherwise needs and the dump fails.)
#   The dump is written to a temp file first and only moved into place
#   after mysqldump succeeds and the result looks like a real dump, so
#   a failed run never leaves a truncated file that looks like a backup.
#   Output is gzipped with a .sha256 sidecar; files are 0600 (PII).
#
# Restore: scripts/restore-database.sh (guarded; restore into an
# ISOLATED database first and verify — never over the only production
# copy without a second backup). Procedure: HOSTINGER-DEPLOY-NOTES.md §7.
set -eu
umask 077

DB_HOST="${DB_HOST:?Set DB_HOST}"
DB_PORT="${DB_PORT:?Set DB_PORT}"
DB_DATABASE="${DB_DATABASE:?Set DB_DATABASE}"
DB_USERNAME="${DB_USERNAME:?Set DB_USERNAME}"
: "${MYSQL_PWD:?Set MYSQL_PWD in the environment (never on the command line)}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"

command -v mysqldump >/dev/null 2>&1 || {
    echo "mysqldump not found — install the MySQL/MariaDB client first." >&2
    exit 1
}

OUT_DIR="${1:-./backups}"
mkdir -p "$OUT_DIR"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT_FILE="$OUT_DIR/${DB_DATABASE}-${STAMP}.sql.gz"
TMP_FILE="$OUT_DIR/.${DB_DATABASE}-${STAMP}.sql.tmp"
trap 'rm -f "$TMP_FILE"' EXIT INT TERM

MYSQL_ARGS="--host=$DB_HOST --port=$DB_PORT --user=$DB_USERNAME --protocol=TCP"
if [ -n "${MYSQL_ATTR_SSL_CA:-}" ]; then
    MYSQL_ARGS="$MYSQL_ARGS --ssl-mode=VERIFY_CA --ssl-ca=$MYSQL_ATTR_SSL_CA"
fi

# Aiven dumps can embed GTID_PURGED, which makes the restore fail on a
# target that already has GTID history. Suppress it when the client
# supports the flag (MariaDB's mysqldump does not).
GTID_ARG=""
if mysqldump --verbose --help 2>/dev/null | grep -q -- '--set-gtid-purged'; then
    GTID_ARG="--set-gtid-purged=OFF"
fi

# shellcheck disable=SC2086
mysqldump $MYSQL_ARGS $GTID_ARG \
    --single-transaction --routines --triggers --events \
    --hex-blob --no-tablespaces \
    "$DB_DATABASE" > "$TMP_FILE"

# Refuse to publish an empty/non-dump result as a "backup".
if [ ! -s "$TMP_FILE" ] || ! grep -q '^CREATE TABLE' "$TMP_FILE"; then
    echo "Backup FAILED: dump is empty or contains no CREATE TABLE." >&2
    exit 1
fi
TABLES="$(grep -c '^CREATE TABLE' "$TMP_FILE")"

gzip -c "$TMP_FILE" > "$OUT_FILE.tmp"
mv "$OUT_FILE.tmp" "$OUT_FILE"
rm -f "$TMP_FILE"
trap - EXIT INT TERM

if command -v sha256sum >/dev/null 2>&1; then
    (cd "$OUT_DIR" && sha256sum "$(basename "$OUT_FILE")" > "$(basename "$OUT_FILE").sha256")
fi

echo "Backup written: $OUT_FILE ($(wc -c < "$OUT_FILE") bytes, $TABLES tables)"

# Retention: prune only this database's dumps (+ sidecars) past the window.
case "$RETENTION_DAYS" in
    ''|*[!0-9]*)
        echo "BACKUP_RETENTION_DAYS must be a non-negative integer; skipping prune." >&2
        ;;
    0)
        echo "Retention disabled (BACKUP_RETENTION_DAYS=0); keeping all dumps."
        ;;
    *)
        find "$OUT_DIR" -maxdepth 1 -name "${DB_DATABASE}-*.sql.gz" \
            -mtime "+$RETENTION_DAYS" -print -delete
        find "$OUT_DIR" -maxdepth 1 -name "${DB_DATABASE}-*.sql.gz.sha256" \
            -mtime "+$RETENTION_DAYS" -delete
        echo "Pruned dumps older than $RETENTION_DAYS day(s) from $OUT_DIR."
        ;;
esac
