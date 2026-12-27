#!/usr/bin/env bash
# Откат на предыдущий (или указанный) релиз без потери данных.
# Использование: deploy/rollback.sh [путь_к_релизу_или_метка]
# По умолчанию берётся релиз из /srv/quotes/.previous (куда смотрел current до последнего деплоя).
set -euo pipefail

APP_DIR="/srv/quotes"
RELEASES="$APP_DIR/releases"
HEALTH_URL="${QUOTES_HEALTH_URL:-http://127.0.0.1:8080/healthz/}"

if [ "$(id -u)" != "0" ]; then
    echo "Запустите от root" >&2
    exit 1
fi

CUR="$(readlink -f "$APP_DIR/current" 2>/dev/null || true)"
if [ -n "${1:-}" ]; then
    if [ -d "$1" ]; then
        TARGET="$(readlink -f "$1")"
    elif [ -d "$RELEASES/$1" ]; then
        TARGET="$(readlink -f "$RELEASES/$1")"
    else
        echo "Релиз не найден: $1" >&2
        exit 1
    fi
else
    TARGET="$(cat "$APP_DIR/.previous" 2>/dev/null || true)"
fi
[ -n "$TARGET" ] && [ -d "$TARGET" ] || { echo "Не найден предыдущий релиз" >&2; exit 1; }
if [ "$TARGET" = "$CUR" ]; then
    echo "Целевой релиз уже активен: $TARGET" >&2
    exit 1
fi

ln -sfn "$TARGET" "$APP_DIR/current.new"
mv -Tf "$APP_DIR/current.new" "$APP_DIR/current"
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
    echo "Health-check не прошёл после отката; возвращаю $CUR" >&2
    if [ -n "$CUR" ] && [ -d "$CUR" ]; then
        ln -sfn "$CUR" "$APP_DIR/current.new"
        mv -Tf "$APP_DIR/current.new" "$APP_DIR/current"
        systemctl reload php8.4-fpm
    fi
    exit 1
fi

# Схема БД только расширяется, поэтому откат кода не требует отката БД.
# Если релиз уже применял миграции, они остаются — старый код с ними совместим.
if [ -n "$CUR" ]; then
    printf '%s\n' "$CUR" > "$APP_DIR/.previous"
fi
echo "Активен релиз: $TARGET (откат с ${CUR:-неизвестно})"
