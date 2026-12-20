#!/usr/bin/env bash
# Restore a database backup made by deploy-production.sh (storage/app/backups/db-*.sql.gz).
#
#   ./scripts/restore-production.sh                     # lists available backups
#   ./scripts/restore-production.sh db-20261208-1030.sql.gz
#
# Safety: asks you to type the database name to confirm, takes a fresh backup of
# the current database first, and keeps the site in maintenance mode until done.
# Rehearse on staging before relying on it in production (roadmap 06).
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "$0")/.." && pwd)}"
PHP_BIN="${PHP_BIN:-php}"
BACKUP_DIR="${BACKUP_DIR:-$APP_DIR/storage/app/backups}"

cd "$APP_DIR"

env_value() {
  grep -E "^$1=" .env | tail -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'
}

if [[ "$(env_value DB_CONNECTION)" != "mysql" ]]; then
  echo "ERROR: only MySQL backups are supported." >&2
  exit 1
fi
for tool in mysql mysqldump gunzip; do
  command -v "$tool" >/dev/null 2>&1 || { echo "ERROR: $tool is not installed." >&2; exit 1; }
done

if [[ $# -lt 1 ]]; then
  echo "Available backups in $BACKUP_DIR (newest first):"
  ls -1t "$BACKUP_DIR"/db-*.sql.gz 2>/dev/null || echo "  none"
  echo
  echo "Usage: $0 <backup-file-name>"
  exit 0
fi

backup="$1"
[[ -f "$backup" ]] || backup="$BACKUP_DIR/$1"
if [[ ! -f "$backup" ]]; then
  echo "ERROR: backup not found: $1" >&2
  exit 1
fi
gunzip -t "$backup" || { echo "ERROR: $backup is not a valid gzip file." >&2; exit 1; }

DB_NAME="$(env_value DB_DATABASE)"
echo "This REPLACES every table in database '$DB_NAME' with the contents of:"
echo "  $backup"
read -r -p "Type the database name to continue: " answer
if [[ "$answer" != "$DB_NAME" ]]; then
  echo "Cancelled."
  exit 1
fi

export MYSQL_PWD="$(env_value DB_PASSWORD)"
connection=(-h "$(env_value DB_HOST)" -P "$(env_value DB_PORT)" -u "$(env_value DB_USERNAME)")

echo "[1/4] Entering maintenance mode"
$PHP_BIN artisan down --retry=60 || true
trap 'echo "Restore did not finish: the site is still in maintenance mode. Fix the problem, then run: php artisan up" >&2' ERR

echo "[2/4] Backing up the current database first"
mkdir -p "$BACKUP_DIR"
safety="$BACKUP_DIR/db-before-restore-$(date +%Y%m%d-%H%M%S).sql.gz"
mysqldump --single-transaction --quick --routines "${connection[@]}" "$DB_NAME" | gzip > "$safety"
echo "Saved $safety"

echo "[3/4] Restoring $backup"
gunzip -c "$backup" | mysql "${connection[@]}" "$DB_NAME"

echo "[4/4] Clearing caches and leaving maintenance mode"
$PHP_BIN artisan optimize:clear
$PHP_BIN artisan up
trap - ERR

echo "Restore complete. Check: login, a project, a BOQ, and /health."
