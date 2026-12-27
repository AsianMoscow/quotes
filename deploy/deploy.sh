#!/usr/bin/env bash
# Деплой релиза Quotes на сервере.
# Использование: deploy/deploy.sh /path/to/quotes-release.tar.gz
# Требует root (запуск от root). Код распаковывается в /srv/quotes/releases/<UTC>,
# симлинк current переключается атомарно, миграции идут от пользователя quotes.
set -euo pipefail

TARBALL="${1:?Использование: deploy.sh <release.tar.gz>}"
APP_DIR="/srv/quotes"
RELEASES="$APP_DIR/releases"
ENV_FILE="${QUOTES_ENV_FILE:-/etc/quotes/app.env}"
HEALTH_URL="${QUOTES_HEALTH_URL:-http://127.0.0.1:8080/healthz/}"
KEEP_RELEASES="${QUOTES_KEEP_RELEASES:-5}"

if [ "$(id -u)" != "0" ]; then
    echo "Запустите от root" >&2
    exit 1
fi
[ -f "$TARBALL" ] || { echo "Архив не найден: $TARBALL" >&2; exit 1; }
[ -f "$ENV_FILE" ] || { echo "Env-файл не найден: $ENV_FILE" >&2; exit 1; }
[ -d "$RELEASES" ] || { echo "Каталог релизов не найден: $RELEASES" >&2; exit 1; }

STAMP="$(date -u +%Y%m%d%H%M%S)"
REL="$RELEASES/$STAMP"
if [ -e "$REL" ]; then
    echo "Релиз $REL уже существует" >&2
    exit 1
fi
PREV="$(readlink -f "$APP_DIR/current" 2>/dev/null || true)"

mkdir -p "$REL"
tar xzf "$TARBALL" -C "$REL"
chown -R root:root "$REL"
find "$REL" -type d -exec chmod 755 {} +
find "$REL" -type f -exec chmod 644 {} +
if [ -d "$REL/bin" ]; then
    chmod 755 "$REL"/bin/*.php 2>/dev/null || true
fi
if [ -f "$REL/tests/run.sh" ]; then
    chmod 755 "$REL/tests/run.sh"
fi

ln -sfn "$REL" "$APP_DIR/current.new"
mv -Tf "$APP_DIR/current.new" "$APP_DIR/current"

if ! runuser -u quotes -- env QUOTES_ENV_FILE="$ENV_FILE" php "$REL/bin/migrate.php"; then
    echo "Миграция не удалась — возвращаю предыдущий релиз" >&2
    if [ -n "$PREV" ] && [ -d "$PREV" ]; then
        ln -sfn "$PREV" "$APP_DIR/current.new"
        mv -Tf "$APP_DIR/current.new" "$APP_DIR/current"
    fi
    exit 1
fi

systemctl reload php8.4-fpm
systemctl reload nginx

OK=0
for _ in $(seq 1 30); do
    if curl -fsS --max-time 2 -H 'Host: quotes.blackcamel.ru' "$HEALTH_URL" | grep -q '"status":"ok"'; then
        OK=1
        break
    fi
    sleep 0.2
done

if [ "$OK" != "1" ]; then
    echo "Health-check не прошёл — откат на предыдущий релиз" >&2
    if [ -n "$PREV" ] && [ -d "$PREV" ]; then
        ln -sfn "$PREV" "$APP_DIR/current.new"
        mv -Tf "$APP_DIR/current.new" "$APP_DIR/current"
        systemctl reload php8.4-fpm
        systemctl reload nginx
    fi
    exit 1
fi

if [ -n "$PREV" ] && [ -d "$PREV" ]; then
    printf '%s\n' "$PREV" > "$APP_DIR/.previous"
    chmod 600 "$APP_DIR/.previous"
fi
echo "Выпущен релиз: $REL (предыдущий: ${PREV:-нет})"

# Чистим старые релизы, оставляя последние KEEP_RELEASES.
mapfile -t OLD < <(ls -1dt "$RELEASES"/* 2>/dev/null | tail -n +"$((KEEP_RELEASES + 1))" || true)
CURRENT_REAL="$(readlink -f "$APP_DIR/current" 2>/dev/null || true)"
PREV_REAL="$(cat "$APP_DIR/.previous" 2>/dev/null || true)"
for dir in "${OLD[@]:-}"; do
    [ -n "$dir" ] || continue
    [ "$dir" = "$CURRENT_REAL" ] && continue
    [ "$dir" = "$PREV_REAL" ] && continue
    rm -rf -- "$dir"
done
