#!/bin/sh
# Backup the Aiven MySQL database (manual procedure — Worker D blocker 4).
#
# Usage (from a machine with mysql client + network access to Aiven):
#   DB_HOST=... DB_PORT=... DB_DATABASE=... DB_USERNAME=... \
#   MYSQL_PWD='<password>' ./scripts/backup-database.sh [output-dir]
#
# Reads credentials ONLY from the environment — never put a password in
# this file or on the command line (it would land in shell history and
# `ps` output). MYSQL_PWD is the mysql-client convention for passing
# the password via environment.
#
# What it does:
#   mysqldump --single-transaction --routines --triggers --hex-blob
#   (consistent snapshot without locking the live database).
#
# Restore (into an ISOLATED database first — never restore over the
# only production copy without a second backup):
#   mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USERNAME" \
#     --ssl-ca="$MYSQL_ATTR_SSL_CA" <new-database> < backup-file.sql
#
# Verify a restore once before relying on it: after restoring into the
# isolated database, run `php artisan migrate:status` against it and
# log in once. (Table counts change as migrations land — never
# hard-code an expected count.)
set -eu

DB_HOST="${DB_HOST:?Set DB_HOST}"
DB_PORT="${DB_PORT:?Set DB_PORT}"
DB_DATABASE="${DB_DATABASE:?Set DB_DATABASE}"
DB_USERNAME="${DB_USERNAME:?Set DB_USERNAME}"
: "${MYSQL_PWD:?Set MYSQL_PWD in the environment (never on the command line)}"

OUT_DIR="${1:-./backups}"
mkdir -p "$OUT_DIR"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT_FILE="$OUT_DIR/${DB_DATABASE}-${STAMP}.sql"

MYSQL_ARGS="--host=$DB_HOST --port=$DB_PORT --user=$DB_USERNAME --protocol=TCP"
if [ -n "${MYSQL_ATTR_SSL_CA:-}" ]; then
    MYSQL_ARGS="$MYSQL_ARGS --ssl-mode=VERIFY_CA --ssl-ca=$MYSQL_ATTR_SSL_CA"
fi

# shellcheck disable=SC2086
mysqldump $MYSQL_ARGS \
    --single-transaction --routines --triggers --hex-blob \
    "$DB_DATABASE" > "$OUT_FILE"

echo "Backup written: $OUT_FILE ($(wc -c < "$OUT_FILE") bytes)"
echo "Tables in backup: $(grep -c '^CREATE TABLE' "$OUT_FILE" || true)"
