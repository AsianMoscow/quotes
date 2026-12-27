#!/usr/bin/env bash
# Запуск всех тестов на изолированной временной БД.
# Требуется PHP CLI с pdo_sqlite, mbstring, session, pcntl/posix (для http-тестов) и curl.
set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="${QUOTES_TEST_TMP:-/tmp/quotes-test-$$}"
rm -rf "$TMP"
mkdir -p "$TMP/sessions"

PORT="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0", $e, $m); $n=stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1); fclose($s);')"
ENVFILE="$TMP/test.env"
BASE="http://127.0.0.1:$PORT"

php -r 'require $argv[1]."/tests/support.php"; test_env_file($argv[2], $argv[3], $argv[4], $argv[5]);' \
    "$ROOT" "$ENVFILE" "$BASE" "$TMP/quotes.sqlite" "$TMP/sessions"

QUOTES_ENV_FILE="$ENVFILE" php "$ROOT/bin/migrate.php" >"$TMP/migrate.log" 2>&1 || {
    echo "Не удалось применить миграции:"
    cat "$TMP/migrate.log"
    exit 1
}

QUOTES_ENV_FILE="$ENVFILE" PHP_CLI_SERVER_WORKERS=8 php -S "127.0.0.1:$PORT" -t "$ROOT/public" "$ROOT/public/router.php" >"$TMP/server.log" 2>&1 &
SERVER_PID=$!
cleanup() {
    pkill -P "$SERVER_PID" 2>/dev/null || true
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
    if [ "${KEEP_TEST_TMP:-0}" != "1" ]; then
        rm -rf "$TMP"
    else
        echo "Временные файлы тестов сохранены: $TMP"
    fi
}
trap cleanup EXIT

READY=0
for _ in $(seq 1 60); do
    if curl -fsS --max-time 1 "$BASE/healthz/" >/dev/null 2>&1; then
        READY=1
        break
    fi
    sleep 0.1
done
if [ "$READY" != "1" ]; then
    echo "Тестовый сервер не поднялся. Лог:"
    cat "$TMP/server.log"
    exit 1
fi

SVC_CODE=0
HTTP_CODE=0
QUOTES_ENV_FILE="$ENVFILE" php "$ROOT/tests/service_test.php" || SVC_CODE=$?
echo
QUOTES_ENV_FILE="$ENVFILE" QUOTES_TEST_BASE="$BASE" QUOTES_TEST_TMP="$TMP" php "$ROOT/tests/http_test.php" || HTTP_CODE=$?

echo
echo "service_exit=$SVC_CODE http_exit=$HTTP_CODE"
if [ "$SVC_CODE" != "0" ] || [ "$HTTP_CODE" != "0" ]; then
    echo "--- server.log (последние строки) ---"
    tail -n 40 "$TMP/server.log" || true
    exit 1
fi
exit 0
