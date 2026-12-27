# Передача проекта

## Статус

- **Дата:** 27.12.2026.
- **Ветка:** `main` (релиз `v1.1.3`), интеграция велась в `develop`, задачи — в `feature/copy-quote-text`, `feature/guberman-selected-quotes` и `feature/nevzorov-quotes`.
- **Последний проверенный коммит:** тег `v1.1.3` (см. `git rev-parse v1.1.3`).
- **Сайт:** https://quotes.blackcamel.ru (DNS A → 185.33.146.228, TLS Caddy, HTTP→HTTPS 308).
- **Сервер:** `aruba-deb13-01` (Debian 13, 185.33.146.228).
- **Администратор на проде:** создан владельцем (логин/пароль в репозитории и отчётах не хранятся).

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
| `bash tests/run.sh` (релиз 1.1.0) | `service tests: passed=16 failed=0`, `http/QA tests: passed=20 failed=0`, `TEST_RC=0` |
| `bash tests/run.sh` (релиз 1.1.1, контейнер `php:8.4-cli`) | `service tests: passed=16 failed=0`, `http/QA tests: passed=21 failed=0` |
| `nginx -t`, `php-fpm8.4 -t` | успешно |
| `curl https://quotes.blackcamel.ru/healthz/` | `{"status":"ok","db":"ok"}` |
| `curl https://quotes.blackcamel.ru/` | 200; `quotes_sid` и `quotes_guest` с `Secure; HttpOnly; SameSite=Lax`; `quotes_guest` Max-Age 15552000 |
| Статика и favicon | `/assets/styles.css`, `app.js`, `admin.js`, `favicon.svg/.ico/-16/-32/-192/-512`, `apple-touch-icon.png`, `site.webmanifest` (200, корректные Content-Type) |
| Закрытые пути | `/.env`, `/app/Config.php`, `/deploy/*`, `/tests/*`, `/bin/*` → 404; `/../etc/...` → 400 |
| `quotes-backup` + `quotes-restore --check` | копия создана, `integrity_check = ok` |
| Caddy | `caddy validate` — Valid configuration, сертификат Let's Encrypt выпущен, HTTP→HTTPS 308 |

Детализация по Q01–Q18 — в `QA.md`.

## Импорт цитат Губермана (релиз 1.1.0)

- Перед импортом: `quotes-backup` → `/var/backups/quotes/quotes-20261227T040715Z.sqlite.gz` (снимок до добавления).
- Релиз `1.1.0` развёрнут: активный `/srv/quotes/releases/20261227040715`, предыдущий — `20261227034640`; миграции не требовались (Skipped 1–4).
- Источник данных: `data/import/guberman-inpearls.json` — 9 стихотворных цитат Игоря Губермана с inpearls.ru (публикации #983353, #873149, #1716688, #2232481, #2213774, #517164, #2106596, #732606, #1286063), `source = «Игорь Губерман»`, `category = «Губерман»`. Исключены проза (#1137525, #1254498), пародия Argentum в #2106596, редакционная заметка в #983353 и 6 публикаций других авторов/без автора.
- Импорт на прод: `runuser -u quotes -- env QUOTES_ENV_FILE=/etc/quotes/app.env php /srv/quotes/current/bin/import-quotes.php ...` → создано 9 (#2–#10); повторный запуск → создано 0, пропущено 9. Существовавшая цитата владельца #1 сохранена (всего в БД 10 публичных цитат).
- Прод-проверка: главная — 10 карточек в порядке #2…#10, #1; у #2–#10 источник «— Игорь Губерман» и метка «Губерман»; чипса «Губерман» со счётчиком 9; фильтр `/?category=губерман` — 9 цитат; поиск «Губерман» — 9; `/q/2/` → 200, `/random/` → 302; `/healthz/` → `{"status":"ok","db":"ok"}`.
- Откат импорта (при необходимости): восстановить БД из копии выше через `quotes-restore --apply ... --yes` (потеряются записи, сделанные после снимка) либо удалить строки с `submission_id` импорта; повторный импорт идемпотентен.

## Кнопка «Скопировать» (релиз 1.1.1)

- Коммит `05555e7`: в `templates/partials/quote_card.php` добавлена кнопка `data-copy-text` с исходным текстом цитаты (экранирование `e()`, переносы сохраняются); `public/assets/app.js` — `copyText()` (Clipboard API + fallback `execCommand('copy')`) и toast «Цитата скопирована.», работает и для подгружаемых карточек; `tests/http_test.php` — Q19.
- Проверено локально в контейнере `php:8.4-cli` (на машине разработки нет системного PHP): `php -l templates/partials/quote_card.php tests/http_test.php` — ок; `node --check public/assets/app.js` — ок; `bash tests/run.sh` → `service tests: passed=16 failed=0`, `http/QA tests: passed=21 failed=0`, exit 0.
- Перед деплоем: `quotes-backup` → `/var/backups/quotes/quotes-20261227T170353Z.sqlite.gz`.
- Релиз `1.1.1` развёрнут 27.12.2026: активный `/srv/quotes/releases/20261227170354`, предыдущий — `20261227040715`; миграции не требовались (Skipped 1–4).
- Прод-проверка: `/healthz/` → `{"status":"ok","db":"ok"}`; главная и `/q/1/` (200) содержат `data-copy-text` с текстом цитаты и кнопку «Скопировать»; `/assets/app.js` содержит `copyText`.
- Осталось: ручная проверка клика в браузере (лента, `/q/{id}/`, после «Загрузить ещё»).

## Подборка «гариков» Губермана (релиз 1.1.2)

- Источник данных: `data/import/guberman-selected.json` — 29 четверостиший Игоря Губермана из присланного файла (4 тематических раздела), `source = «Игорь Губерман»`, `category = «Губерман»`, ключи `guberman:selected-001…029`. Дубли с существовавшими 9 цитатами и базой прода проверены (0).
- Перед деплоем: `quotes-backup` → `/var/backups/quotes/quotes-20261227T173739Z.sqlite.gz`.
- Релиз `1.1.2` развёрнут 27.12.2026: активный `/srv/quotes/releases/20261227173750`, предыдущий — `20261227170354`; миграции не требовались. Первый запуск импорта с ключами `guberman-selected:001` отклонён валидатором (дефис в префиксе), ключи исправлены и релиз перевыпущен; записей при ошибке не создано.
- Импорт на прод: создано 29 (#11–#39); повторный запуск → создано 0, пропущено 29. Всего на проде 39 публичных цитат; в категории «Губерман» — 39; `/q/11/` и `/q/39/` → 200; главная начинается с «Бывает — проснешься, как птица»; `/healthz/` ок.

## Подборка цитат Александра Невзорова (релиз 1.1.3)

- Источник данных: `data/import/nevzorov-selected.json` — 17 цитат Александра Невзорова из присланного файла (3 тематических раздела), `source = «Александр Невзоров»`, `category = «Невзоров»`, ключи `nevzorov:selected-001…017`. Дубли с базой прода проверены (0).
- Перед деплоем: `quotes-backup` → `/var/backups/quotes/quotes-20261227T180350Z.sqlite.gz`.
- Релиз `1.1.3` развёрнут 27.12.2026: активный `/srv/quotes/releases/20261227180357`, предыдущий — `/srv/quotes/releases/20261227173750`; миграции не требовались (Skipped 1–4).
- Тесты до деплоя (контейнер `php:8.4-cli`): `bash tests/run.sh` → `service tests: passed=16 failed=0`, `http/QA tests: passed=21 failed=0`, exit 0; импорт набора на временной БД → создано 17, повторно → создано 0, пропущено 17.
- Импорт на прод: создано 17 (#40–#56); повторный запуск → создано 0, пропущено 17. Всего на проде 56 публичных цитат; в категории «Невзоров» — 17; главная начинается с «Мы должны понимать, что жизнь»; фильтр `/?category=невзоров` и поиск «Невзоров» находят подборку; `/q/40/` и `/q/56/` → 200; `/healthz/` → `{"status":"ok","db":"ok"}`.

## Риски и ограничения

- **Не выполнены вручную в браузере:** Q05 (offline-повтор), Q10 (320/390/768/1440 px, 200%, скринридер), визуальная проверка favicon/PWA и поведения формы при 429. Автоматизированные части зелёные; это первый пункт после публикации.
- Гостевая защита привязана к cookie: очистка cookie позволяет голосовать снова; дополнительно действуют IP-лимиты (за Caddy с корректным `X-Forwarded-For`).
- `site.webmanifest` отдаётся Nginx точным location с `application/manifest+json`.
- Откат кода не откатывает схему БД: миграции только расширяющие (совместимы со старым кодом). Восстановление старой БД теряет записи после снимка — только аварийная процедура.
- Автоматического cron для бэкапов пока нет: рекомендуется добавить `15 3 * * * /usr/local/sbin/quotes-backup` (владельцу).
- Встроенный `index.html` из архива — прототип, в прод не входит.
- На проде 56 публичных цитат (#1 — от владельца, #2–#10 и #11–#39 — импорт Губермана, #40–#56 — импорт Невзорова), 1 администратор, 4 миграции, WAL. Резервные копии: `/var/backups/quotes/quotes-20261227T040715Z.sqlite.gz` (до первого импорта), `/var/backups/quotes/quotes-20261227T173739Z.sqlite.gz` (до подборки 29 цитат Губермана), `/var/backups/quotes/quotes-20261227T180350Z.sqlite.gz` (до подборки Невзорова).

## Следующий шаг

1. Проверить кнопку «Скопировать» в браузере (лента, `/q/{id}/`, подгрузка «Загрузить ещё»).
2. Создать администратора командой выше и проверить вход/модерацию на проде.
2. Пройти ручные пункты из `QA.md` на реальном устройстве/в браузере.
3. Настроить ежедневный cron бэкапов и, при желании, внешнее хранение копий.
