#!/bin/sh
# Daily PostgreSQL backup with retention and an optional off-site copy.
#
#   install (on the server): crontab -e
#   0 2 * * * cd ~/Choronai-backend && sh deploy/backup.sh >> "$HOME/backups/backup.log" 2>&1
#
# Optional settings (export before the cron line):
#   BACKUP_DIR        where the dumps are kept      (default: ~/backups)
#   BACKUP_KEEP_DAYS  how many days to keep them    (default: 14)
#   BACKUP_REMOTE     rclone target, e.g. r2:choronai-backups (rclone must exist)
#   BACKUP_PING_URL   healthchecks.io URL, pinged after every good backup
set -eu
cd "$(dirname "$0")/.."

DIR="${BACKUP_DIR:-$HOME/backups}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
STAMP="$(date +%F-%H%M)"
FILE="$DIR/choronai-$STAMP.dump"

mkdir -p "$DIR"
# The db container already knows the user and database names (compose env).
docker compose -f deploy/compose.prod.yaml --env-file deploy/.env.production \
  exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > "$FILE"

# An empty dump means pg_dump failed (db down, wrong password): keep nothing.
if [ ! -s "$FILE" ]; then
  rm -f "$FILE"
  echo "$(date '+%F %T') BACKUP FAILED (empty dump)" >&2
  exit 1
fi

find "$DIR" -name 'choronai-*.dump' -mtime +"$KEEP_DAYS" -delete

if [ -n "${BACKUP_REMOTE:-}" ]; then
  rclone copy "$FILE" "$BACKUP_REMOTE"
fi

if [ -n "${BACKUP_PING_URL:-}" ]; then
  curl -fsS --max-time 10 "$BACKUP_PING_URL" >/dev/null || true
fi

echo "$(date '+%F %T') backup ok: $FILE ($(du -h "$FILE" | cut -f1))"
