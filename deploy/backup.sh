#!/usr/bin/env bash
# Согласованная резервная копия SQLite (WAL) + env-файла.
# Использование: deploy/backup.sh
# Копии складываются в /var/backups/quotes (root, 700), хранятся 14 дней.
set -euo pipefail

DB="${QUOTES_DB:-/var/lib/quotes/quotes.sqlite}"
ENV_FILE="${QUOTES_ENV_FILE:-/etc/quotes/app.env}"
BACKUP_DIR="${QUOTES_BACKUP_DIR:-/var/backups/quotes}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
KEEP_DAYS="${QUOTES_BACKUP_DAYS:-14}"

if [ "$(id -u)" != "0" ]; then
    echo "Запустите от root" >&2
    exit 1
fi
[ -f "$DB" ] || { echo "База не найдена: $DB" >&2; exit 1; }
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

TMP="$BACKUP_DIR/.quotes-$STAMP.sqlite.tmp"
FINAL="$BACKUP_DIR/quotes-$STAMP.sqlite.gz"
rm -f "$TMP"

# .backup использует SQLite backup API и корректен при включённом WAL.
sqlite3 "$DB" ".backup '$TMP'"
CHECK="$(sqlite3 "$TMP" 'PRAGMA integrity_check;')"
if [ "$CHECK" != "ok" ]; then
    echo "Проверка целостности копии не прошла: $CHECK" >&2
    rm -f "$TMP"
    exit 1
fi
gzip -9 -c "$TMP" > "$FINAL"
rm -f "$TMP"
chmod 600 "$FINAL"

if [ -f "$ENV_FILE" ]; then
    cp -p "$ENV_FILE" "$BACKUP_DIR/app.env-$STAMP"
    chmod 600 "$BACKUP_DIR/app.env-$STAMP"
fi

find "$BACKUP_DIR" -maxdepth 1 -type f \( -name 'quotes-*.sqlite.gz' -o -name 'app.env-*' \) -mtime +"$KEEP_DAYS" -delete
echo "Копия создана: $FINAL"
