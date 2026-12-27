# Quotes

Сайт **https://quotes.blackcamel.ru** — короткие цитаты, истории и высказывания на русском языке.
Стек: Nginx → PHP-FPM 8.4 → SQLite (PDO), серверные PHP-шаблоны, обычный JS без сборки и внешних зависимостей. Публичных аккаунтов нет: читать и ставить отметки может любой гость, модерирует только персонал через `/admin/`.

## Возможности

- Лента «Новые», «Лучшие», «Случайная», поиск по тексту и источнику (кириллица, без учёта регистра, буквальные `%` и `_`).
- Категории с необязательным свободным вводом (до 40 символов, регистр и лишние пробелы не создают дублей), чипсы-фильтры на всех вкладках и в поиске.
- Карточка: стабильный номер, дата по Москве, текст с сохранением переносов, источник, категория, лайк, «Поделиться», жалоба, копирование абсолютной ссылки `/q/<id>/`.
- Гость получает подписанную cookie на 180 дней; в БД хранится только HMAC идентификатора. Лимиты на браузер и IP настраиваются через env.
- 5 уникальных жалоб в одном раунде переводят цитату в `review`; админка с фильтрами, историей решений и оптимистичной проверкой `status`/`round` (конфликт двух модераторов → 409).
- API `/api/v1/` с JSON и CSRF; `/healthz/` проверяет БД.
- Миграции с нуля и с предыдущего релиза, WAL, `foreign_keys=ON`, `busy_timeout=3000`, `BEGIN IMMEDIATE` на записи.

## Структура

```
app/          PHP-классы (Kernel, сервисы, БД, конфиг)
bin/          CLI: migrate.php, create-admin.php, import-quotes.php
data/import/  JSON-наборы для CLI-импорта (например, guberman-inpearls.json)
migrations/   SQL-миграции 001–004
public/       единственная веб-точка входа и статика (assets/)
templates/    серверные шаблоны и партиалы
tests/        самодельный раннер: сервисные и HTTP/QA-тесты
deploy/       конфиги Nginx/FPM/Caddy и скрипты deploy/rollback/backup/restore
```

## Локальный запуск без Nginx

Нужны PHP ≥ 8.3 с `pdo_sqlite`, `mbstring`, `session` и `sqlite3`:

```bash
cp .env.example .env    # впишите APP_KEY и GUEST_HASH_KEY: openssl rand -base64 32
php bin/migrate.php
php -S 127.0.0.1:8080 -t public public/router.php
# открыть http://127.0.0.1:8080/
```

`public/router.php` — только для встроенного сервера PHP; в production используется Nginx (см. `deploy/nginx-quotes.conf`).

## Тесты

```bash
bash tests/run.sh          # поднимает php -S на свободном порту и временной БД в /tmp
```

- `tests/service_test.php` — миграции, валидация, идемпотентность, лайки, жалобы, модерация, лимиты, админы, лента/поиск, гостевая подпись, backup/restore, внешние ключи.
- `tests/http_test.php` — реальные HTTP-запросы через curl: Q01–Q18, CSRF, экранирование, админка, заголовки. Параллельные сценарии (Q03, Q14, Q16) выполняются конкурентными запросами к серверу с 8 воркерами.
- Результаты приёмки: `QA.md`.

## Production на aruba-deb13-01

Домен `quotes.blackcamel.ru` → `185.33.146.228`. Снаружи 80/443 держит Caddy (TLS), он проксирует сайт на Nginx `127.0.0.1:8080`, Nginx отдаёт статику и передаёт PHP в FPM-пул `quotes` (сокет `/run/php/quotes.sock`). Раскладка:

| Что | Где | Права |
|---|---|---|
| Код | `/srv/quotes/releases/<UTC>`, симлинк `/srv/quotes/current` | root:root, 755/644 |
| БД и WAL | `/var/lib/quotes/quotes.sqlite` | quotes:quotes, 640/750 |
| Сессии | `/var/lib/quotes/sessions` | quotes:quotes, 700 |
| Секреты | `/etc/quotes/app.env` | root:quotes, 640 |
| Лог PHP | `/var/log/quotes/php-fpm.log` | quotes:quotes |
| Резервные копии | `/var/backups/quotes` | root:root, 700 |
| FPM-пул | `/etc/php/8.4/fpm/pool.d/quotes.conf` | root:root |
| Nginx vhost | `/etc/nginx/sites-available/quotes` | root:root |
| Caddy-блок | `/etc/caddy/Caddyfile` (после бэкапа) | root:root |

Скрипты установлены в `/usr/local/sbin/`: `quotes-deploy`, `quotes-rollback`, `quotes-backup`, `quotes-restore`.

### Администратор

Пароль задаётся только из CLI (в браузере регистрации нет):

```bash
runuser -u quotes -- env QUOTES_ENV_FILE=/etc/quotes/app.env php /srv/quotes/current/bin/create-admin.php admin
# пароль вводится дважды без эха; повторный запуск меняет пароль и активирует доступ
```

Вход — https://quotes.blackcamel.ru/admin/.

### Импорт цитат из JSON

`bin/import-quotes.php` добавляет подготовленный список цитат от имени административного CLI-сценария: без гостевых лимитов, с явной датой публикации и идемпотентно по `submission_key` (UUID вычисляется детерминированно, повторный запуск не создаёт дублей и не перепубликует скрытые записи). Порядок в ленте «Новые» совпадает с порядком элементов в файле.

```bash
runuser -u quotes -- env QUOTES_ENV_FILE=/etc/quotes/app.env \
  php /srv/quotes/current/bin/import-quotes.php /srv/quotes/current/data/import/guberman-inpearls.json
```

Формат элемента: `submission_key` (например, `inpearls:983353`), `body`, `source`, `category`, необязательный `source_url` для трассировки. Перед импортом на проде сделайте `quotes-backup`.

### Выпуск нового релиза

```bash
# локально: собрать чистый архив из git
git archive --format=tar.gz --prefix= -o /tmp/quotes-release.tar.gz main
scp /tmp/quotes-release.tar.gz root@185.33.146.228:/tmp/
ssh root@185.33.146.228 'quotes-deploy /tmp/quotes-release.tar.gz'
```

`quotes-deploy` распаковывает релиз в новый каталог, атомарно переключает `current`, запускает миграции от `quotes`, перезагружает FPM/Nginx и проверяет `/healthz/`; при сбое возвращает предыдущий симлинк. Хранятся 5 последних релизов.

### Откат

```bash
ssh root@185.33.146.228 'quotes-rollback'                 # на предыдущий релиз
ssh root@185.33.146.228 'quotes-rollback <метка-релиза>'  # на конкретный релиз
```

Схема БД только расширяется, поэтому откат кода не требует отката базы.

### Резервные копии и восстановление

```bash
ssh root@185.33.146.228 'quotes-backup'                         # .backup + integrity_check + gzip, хранение 14 дней
ssh root@185.33.146.228 'quotes-restore --check /var/backups/quotes/quotes-<время>.sqlite.gz'
ssh root@185.33.146.228 'quotes-restore --apply /var/backups/quotes/quotes-<время>.sqlite.gz --yes'
```

`--apply` останавливает PHP-FPM, удаляет `-wal`/`-shm`, подменяет файл БД копией с проверкой `integrity_check`, запускает FPM и проверяет `/healthz/`. Новые записи, сделанные после снимка, при этом теряются — используйте только при аварии. Рекомендуется ежедневный cron: `15 3 * * * /usr/local/sbin/quotes-backup`.

### Установка с чистой машины (Debian 13)

```bash
apt-get update
apt-get install -y nginx php8.4-cli php8.4-fpm php8.4-sqlite3 php8.4-mbstring sqlite3
useradd --system --user-group --home-dir /srv/quotes --shell /usr/sbin/nologin quotes
install -d -m 755 /srv/quotes /srv/quotes/releases
install -d -m 750 -o quotes -g quotes /var/lib/quotes
install -d -m 700 -o quotes -g quotes /var/lib/quotes/sessions
install -d -m 750 -o root -g quotes /etc/quotes /var/log/quotes
install -d -m 700 /var/backups/quotes
install -m 644 deploy/quotes-fpm.conf /etc/php/8.4/fpm/pool.d/quotes.conf
install -m 644 deploy/nginx-quotes.conf /etc/nginx/sites-available/quotes
ln -s ../sites-available/quotes /etc/nginx/sites-enabled/quotes
rm -f /etc/nginx/sites-enabled/default
# /etc/quotes/app.env по .env.example, два разных ключа: openssl rand -base64 32
# Caddy: добавить deploy/caddy-quotes.caddy в /etc/caddy/Caddyfile (после бэкапа), caddy validate, systemctl reload caddy
nginx -t && php-fpm8.4 -t && systemctl enable --now php8.4-fpm nginx
install -m 755 /srv/quotes/current/deploy/*.sh /usr/local/sbin/  # или из каталога релиза
/srv/quotes/current/deploy/deploy.sh /tmp/quotes-release.tar.gz
```

## Ограничения

- Гостевая защита от накрутки привязана к cookie: очистка cookie позволяет голосовать снова. Это сознательный компромисс без публичных аккаунтов; дополнительно действуют лимиты на IP.
- IP-лимиты работают только при корректном `X-Forwarded-For` от доверенного прокси (`TRUSTED_PROXIES`).
- Файл `index.html` из исходного архива оставлен как интерактивный прототип и в production не используется.
