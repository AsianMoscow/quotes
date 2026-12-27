# Передача проекта

## Статус

- **Дата:** 27.12.2026.
- **Ветка:** `main` (релиз `v1.0.0`), интеграция велась в `develop`.
- **Последний проверенный коммит:** тег `v1.0.0` (см. `git rev-parse v1.0.0`).
- **Сайт:** https://quotes.blackcamel.ru (DNS A → 185.33.146.228, TLS Caddy, HTTP→HTTPS 308).
- **Сервер:** `aruba-deb13-01` (Debian 13, 185.33.146.228).
- **Администратор на проде:** не создавался (владелец задаёт логин/пароль сам командой ниже).

## Как устроен прод

```
Интернет → Caddy :80/:443 (TLS) → Nginx 127.0.0.1:8080 → PHP-FPM пул quotes (unix:/run/php/quotes.sock) → SQLite
```

- Код: `/srv/quotes/releases/<UTC>`, активный — симлинк `/srv/quotes/current` (root:root, 755/644).
- БД: `/var/lib/quotes/quotes.sqlite` (quotes:quotes, WAL), сессии: `/var/lib/quotes/sessions` (700).
- Секреты: `/etc/quotes/app.env` (root:quotes, 640): `APP_KEY` и `GUEST_HASH_KEY` сгенерированы независимо (`openssl rand -base64 32`), в Git и вне `/etc/quotes` не хранятся. **Не выводить файл в чат/логи.**
- Пул: `/etc/php/8.4/fpm/pool.d/quotes.conf`; vhost: `/etc/nginx/sites-available/quotes`; Caddy: блок `quotes.blackcamel.ru` добавлен в `/etc/caddy/Caddyfile`, резервная копия `/etc/caddy/Caddyfile.bak-<UTC>`.
- Установлены: nginx 1.26.3, PHP 8.4.29 (cli/fpm, pdo_sqlite, sqlite3, mbstring, session, pcntl, posix), sqlite3 3.46.1. Чужие сайты Caddy (`mmp`, `mizu`, `ai`, `code`, `deepseek`) не изменялись.
- Скрипты: `/usr/local/sbin/quotes-deploy`, `quotes-rollback`, `quotes-backup`, `quotes-restore`; исходники в `deploy/`.

## Команды

Создать/сбросить администратора (пароль вводится дважды без эха, в отчёт не попадает):

```bash
ssh root@185.33.146.228
runuser -u quotes -- env QUOTES_ENV_FILE=/etc/quotes/app.env php /srv/quotes/current/bin/create-admin.php admin
```

Вход: https://quotes.blackcamel.ru/admin/ (логин `admin` или тот, что выбран).

Выпуск релиза, откат, бэкап и восстановление — см. `README.md` (разделы «Выпуск нового релиза», «Откат», «Резервные копии и восстановление»). Кратко:

```bash
quotes-deploy /tmp/quotes-release.tar.gz      # релиз с проверкой /healthz/ и авто-откатом
quotes-rollback [метка-релиза]                 # откат на предыдущий/указанный релиз
quotes-backup                                  # sqlite .backup + integrity_check + gzip, 14 дней
quotes-restore --check <backup.sqlite.gz>      # проверка копии в отдельном каталоге
quotes-restore --apply <backup.sqlite.gz> --yes  # аварийное восстановление БД (потеря записей после снимка)
```

## Проверки и результаты (27.12.2026)

| Команда | Результат |
|---|---|
| `php -l` всех `app/ bin/ public/ templates/ tests/` | без синтаксических ошибок |
| `bash tests/run.sh` | `service tests: passed=15 failed=0`, `http/QA tests: passed=20 failed=0`, `TEST_RC=0` |
| `nginx -t`, `php-fpm8.4 -t` | успешно |
| `curl https://quotes.blackcamel.ru/healthz/` | `{"status":"ok","db":"ok"}` |
| `curl https://quotes.blackcamel.ru/` | 200; `quotes_sid` и `quotes_guest` с `Secure; HttpOnly; SameSite=Lax`; `quotes_guest` Max-Age 15552000 |
| Статика и favicon | `/assets/styles.css`, `app.js`, `admin.js`, `favicon.svg/.ico/-16/-32/-192/-512`, `apple-touch-icon.png`, `site.webmanifest` (200, корректные Content-Type) |
| Закрытые пути | `/.env`, `/app/Config.php`, `/deploy/*`, `/tests/*`, `/bin/*` → 404; `/../etc/...` → 400 |
| `quotes-backup` + `quotes-restore --check` | копия создана, `integrity_check = ok` |
| Caddy | `caddy validate` — Valid configuration, сертификат Let's Encrypt выпущен, HTTP→HTTPS 308 |

Детализация по Q01–Q18 — в `QA.md`.

## Риски и ограничения

- **Не выполнены вручную в браузере:** Q05 (offline-повтор), Q10 (320/390/768/1440 px, 200%, скринридер), визуальная проверка favicon/PWA и поведения формы при 429. Автоматизированные части зелёные; это первый пункт после публикации.
- Гостевая защита привязана к cookie: очистка cookie позволяет голосовать снова; дополнительно действуют IP-лимиты (за Caddy с корректным `X-Forwarded-For`).
- `site.webmanifest` отдаётся Nginx точным location с `application/manifest+json`.
- Откат кода не откатывает схему БД: миграции только расширяющие (совместимы со старым кодом). Восстановление старой БД теряет записи после снимка — только аварийная процедура.
- Автоматического cron для бэкапов пока нет: рекомендуется добавить `15 3 * * * /usr/local/sbin/quotes-backup` (владельцу).
- Встроенный `index.html` из архива — прототип, в прод не входит.
- На проде нет тестовых цитат и администраторов (БД чистая, 4 миграции, WAL).

## Следующий шаг

1. Создать администратора командой выше и проверить вход/модерацию на проде.
2. Пройти ручные пункты из `QA.md` на реальном устройстве/в браузере.
3. Настроить ежедневный cron бэкапов и, при желании, внешнее хранение копий.
