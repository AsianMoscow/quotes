# Передача проекта
Этап проектирования. Начни с 01 в TASKS.md. Серверный код и доступы не входят в архив. Ниже требования к будущей реализации на Linux VPS.

1. Проверь ОС, свободный диск, действующие сайты, сокеты PHP-FPM и конфликты server_name. Подготовь Nginx, поддерживаемую версию PHP с FPM и CLI, расширения pdo_sqlite, mbstring, session и утилиту sqlite3. Сверь расширения CLI и FPM отдельно.
2. Создай отдельный пул FPM от пользователя quotes. Код в /srv/quotes/current доступен пулу только для чтения. Файл базы /var/lib/quotes/quotes.sqlite и каталог для WAL и SHM доступны на запись только quotes. Секреты APP_KEY и GUEST_HASH_KEY сгенерируй отдельно, храни в /etc/quotes/ вне сайта и Git. Настройки production должны отключать вывод ошибок в ответ.
3. Реализуй CLI-команды ниже. Мигратор хранит применённые номера в schema_migrations, повторный запуск безопасен. Создание администратора запрашивает пароль интерактивно без эха. Запуск из каталога релиза от пользователя quotes.

    php bin/migrate.php
    php bin/create-admin.php

4. Создай отдельный виртуальный хост quotes.blackcamel.ru. Корень /srv/quotes/current/public. Пример внутри server, путь сокета согласуй с конфигурацией пула.

    location / { try_files $uri /index.php$is_args$args; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param HTTPS $https if_not_empty;
        fastcgi_pass unix:/run/php/quotes.sock;
    }
    location ~* \.php { return 404; }
    location ~ /\. { return 404; }

5. После разрешения на публикацию проверь DNS, настрой сертификат, HTTPS и редирект HTTP. Проверь конфигурацию FPM и nginx -t перед перезагрузкой конфигурации. Проверь /healthz/, статику, вход, CSRF, поиск и невозможность получить базу, конфиг или резервную копию по HTTP.

## Резервирование и откат
Перед обновлением сохрани предыдущий релиз и создай согласованный снимок через SQLite Backup API или CLI. Используй новый путь в закрытом каталоге с ограниченными правами.

    sqlite3 /var/lib/quotes/quotes.sqlite ".backup '/var/backups/quotes/pre-release.sqlite'"
    sqlite3 /var/backups/quotes/pre-release.sqlite 'PRAGMA integrity_check; PRAGMA foreign_key_check;'

Ожидается ok и отсутствие строк нарушений внешних ключей. Проверь восстановление в отдельном каталоге. При сбое останови запись, верни предыдущий релиз при совместимой схеме. Если требуется откат базы, останови пул, сохрани текущий каталог со всеми вспомогательными файлами, восстанови снимок в чистый каталог, проверь владельца и права. До переключения согласуй возможную потерю новых записей. Запусти пул и повтори проверки.

## После каждого этапа
Дата / ветка / коммит / что сделано / команды и результаты / риски / следующий шаг.
