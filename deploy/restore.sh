#!/usr/bin/env bash
# Восстановление БД из резервной копии (или проверка копии на отдельном стенде).
# Использование:
#   deploy/restore.sh --check /var/backups/quotes/quotes-....sqlite.gz [каталог_для_проверки]
#   deploy/restore.sh --apply /var/backups/quotes/quotes-....sqlite.gz --yes
# --check распаковывает копию в отдельный каталог и проверяет целостность, не трогая прод.
# --apply останавливает PHP-FPM, подменяет /var/lib/quotes/quotes.sqlite и запускает сервис.
set -euo pipefail

MODE="${1:-}"
FILE="${2:-}"
DB="${QUOTES_DB:-/var/lib/quotes/quotes.sqlite}"
HEALTH_URL="${QUOTES_HEALTH_URL:-http://127.0.0.1:8080/healthz/}"

if [ "$MODE" != "--check" ] && [ "$MODE" != "--apply" ]; then
    echo "Использование: $0 --check <backup.sqlite.gz> [каталог] | $0 --apply <backup.sqlite.gz> --yes" >&2
    exit 2
fi
[ -f "$FILE" ] || { echo "Файл копии не найден: $FILE" >&2; exit 1; }

if [ "$MODE" = "--check" ]; then
    DIR="${3:-$(mktemp -d /tmp/quotes-restore-check.XXXXXX)}"
    mkdir -p "$DIR"
    OUT="$DIR/quotes.sqlite"
    gzip -dc "$FILE" > "$OUT"
    CHECK="$(sqlite3 "$OUT" 'PRAGMA integrity_check;')"
    [ "$CHECK" = "ok" ] || { echo "integrity_check: $CHECK" >&2; exit 1; }
    echo "Копия корректна: $OUT"
    echo "Цитат: $(sqlite3 "$OUT" 'SELECT COUNT(*) FROM quotes;')"
    echo "Лайков: $(sqlite3 "$OUT" 'SELECT COUNT(*) FROM likes;')"
    echo "Жалоб: $(sqlite3 "$OUT" 'SELECT COUNT(*) FROM reports;')"
    echo "Решений: $(sqlite3 "$OUT" 'SELECT COUNT(*) FROM decisions;')"
    echo "Проверка на отдельном стенде: скопируйте файл в тестовый DB_PATH и запустите приложение с тестовым env."
    exit 0
fi

if [ "${3:-}" != "--yes" ]; then
    echo "Восстановление перезапишет $DB. Добавьте --yes для подтверждения." >&2
    exit 2
fi
if [ "$(id -u)" != "0" ]; then
    echo "Запустите от root" >&2
    exit 1
fi

TMP="$(mktemp /var/lib/quotes/.restore.XXXXXX.sqlite)"
gzip -dc "$FILE" > "$TMP"
CHECK="$(sqlite3 "$TMP" 'PRAGMA integrity_check;')"
if [ "$CHECK" != "ok" ]; then
    rm -f "$TMP"
    echo "integrity_check: $CHECK" >&2
    exit 1
fi
chown quotes:quotes "$TMP"
chmod 640 "$TMP"

systemctl stop php8.4-fpm
rm -f "$DB-wal" "$DB-shm"
mv -f "$TMP" "$DB"
chown quotes:quotes "$DB"
systemctl start php8.4-fpm

OK=0
for _ in $(seq 1 30); do
    if curl -fsS --max-time 2 -H 'Host: quotes.blackcamel.ru' "$HEALTH_URL" | grep -q '"status":"ok"'; then
        OK=1
        break
    fi
    sleep 0.2
done
if [ "$OK" != "1" ]; then
    echo "После восстановления health-check не прошёл" >&2
    exit 1
fi
echo "База восстановлена из $FILE"
