<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';

use Quotes\App;
use Quotes\Clock;
use Quotes\ConflictException;
use Quotes\Config;
use Quotes\Database;
use Quotes\GuestIdentity;
use Quotes\NotFoundException;
use Quotes\QuoteService;
use Quotes\RateLimitException;
use Quotes\RateLimiter;
use Quotes\ValidationException;

$tmp = test_temp_dir('quotes-svc');
$cases = 0;

// ---------------------------------------------------------------------------
// S01. Миграции: с нуля, повторно, пошагово с предыдущего релиза
// ---------------------------------------------------------------------------
T::test('S01', 'Миграции создаются с нуля, идемпотентны и обновляются пошагово', function () use ($tmp): void {
    $dbPath = $tmp . '/migrations.sqlite';
    $db = new Database($dbPath);
    $first = $db->migrate(QUOTES_ROOT . '/migrations');
    T::eq([1, 2, 3, 4], $first['applied'], 'applied');
    T::eq('wal', $first['wal'], 'journal_mode');
    T::eq([], $first['skipped']);

    $second = $db->migrate(QUOTES_ROOT . '/migrations');
    T::eq([], $second['applied']);
    T::eq([1, 2, 3, 4], $second['skipped']);

    $tables = $db->pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['admins', 'decisions', 'likes', 'quotes', 'rate_limits', 'reports', 'schema_migrations'] as $table) {
        T::ok(in_array($table, $tables, true), 'нет таблицы ' . $table);
    }
    $indexes = $db->pdo->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_COLUMN);
    T::ok(in_array('idx_quotes_status_published', $indexes, true), 'нет индекса quotes(status, published_at)');
    T::ok(in_array('idx_likes_quote', $indexes, true), 'нет индекса likes(quote)');
    $cols = $db->pdo->query('PRAGMA table_info(quotes)')->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($cols, 'name');
    foreach (['body', 'body_fold', 'source', 'source_fold', 'category', 'category_fold', 'published_at', 'status', 'round', 'submission_id'] as $col) {
        T::ok(in_array($col, $names, true), 'нет колонки quotes.' . $col);
    }

    // Обновление с предыдущего релиза (схема версии 3 -> 4).
    $oldPath = $tmp . '/upgrade.sqlite';
    $old = new Database($oldPath);
    $old->migrate(QUOTES_ROOT . '/migrations', 3);
    $old->pdo->exec("INSERT INTO quotes (body, body_fold, source, source_fold, category, category_fold, published_at, status, round, submission_id)
                     VALUES ('Старая', 'старая', '', '', 'Кино', 'кино', '2025-12-01 10:00:00', 'public', 1, '00000000-0000-4000-8000-000000000001')");
    $upgrade = $old->migrate(QUOTES_ROOT . '/migrations');
    T::eq([4], $upgrade['applied']);
    $count = (int) $old->pdo->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn();
    T::eq(0, $count);
    $body = $old->pdo->query('SELECT body FROM quotes')->fetchColumn();
    T::eq('Старая', $body, 'данные пережили миграцию');

    // Для каждого подключения включены foreign_keys и busy_timeout.
    T::eq(1, (int) $db->pdo->query('PRAGMA foreign_keys')->fetchColumn());
    T::eq(3000, (int) $db->pdo->query('PRAGMA busy_timeout')->fetchColumn());
    T::eq('wal', strtolower((string) $db->pdo->query('PRAGMA journal_mode')->fetchColumn()));
});

// ---------------------------------------------------------------------------
// S02. Валидация и нормализация цитаты
// ---------------------------------------------------------------------------
T::test('S02', 'Валидация полей и нормализация категории/поисковых копий', function () use ($tmp): void {
    $app = test_app($tmp . '/validation.sqlite');
    $g = $app->guest->hash('guest-1');
    $ip = '203.0.113.10';

    $bad = T::throws(ValidationException::class, fn () => $app->quotes->createQuote($g, $ip, [
        'body' => "   \n  ", 'submission_id' => test_uuid(1),
    ]));
    T::ok(isset($bad->fields['body']));

    $bad = T::throws(ValidationException::class, fn () => $app->quotes->createQuote($g, $ip, [
        'body' => str_repeat('а', 3001), 'submission_id' => test_uuid(2),
    ]));
    T::ok(isset($bad->fields['body']));

    $bad = T::throws(ValidationException::class, fn () => $app->quotes->createQuote($g, $ip, [
        'body' => 'ok', 'source' => str_repeat('s', 121), 'category' => str_repeat('к', 41), 'submission_id' => 'not-a-uuid',
    ]));
    T::ok(isset($bad->fields['source'], $bad->fields['category'], $bad->fields['submission_id']));

    $bad = T::throws(ValidationException::class, fn () => $app->quotes->createQuote($g, $ip, [
        'body' => ['array'], 'source' => ['array'], 'category' => 42, 'submission_id' => test_uuid(3),
    ]));
    T::ok(isset($bad->fields['body'], $bad->fields['source'], $bad->fields['category']));

    $result = $app->quotes->createQuote($g, $ip, [
        'body' => "  Первая строка\r\nВторая строка  ",
        'source' => '  Александр   Пушкин ',
        'category' => "  Кино   и  Театр ",
        'submission_id' => test_uuid(4),
    ]);
    T::eq(true, $result['created']);
    T::eq('public', $result['status']);
    T::contains('/q/' . $result['id'] . '/', $result['url']);
    $row = $app->quotes->findPublic($result['id']);
    T::eq("Первая строка\nВторая строка", $row['body'], 'body trim + CRLF');
    T::eq('Александр   Пушкин', $row['source'], 'source trim');
    T::eq('Кино и Театр', $row['category'], 'category collapse spaces');
    T::eq('кино и театр', $row['category_fold'], 'category fold lower');
    T::eq('александр   пушкин', $row['source_fold']);
    T::eq(mb_strtolower($row['body']), $row['body_fold']);

    // Максимально допустимые длины.
    $max = $app->quotes->createQuote($g, $ip, [
        'body' => str_repeat('я', 3000), 'source' => str_repeat('и', 120), 'category' => str_repeat('к', 40), 'submission_id' => test_uuid(5),
    ]);
    T::eq(true, $max['created']);
    // Категория без регистра не плодит дубли.
    $result2 = $app->quotes->createQuote($g, $ip, [
        'body' => 'Вторая', 'category' => 'КИНО И ТЕАТР', 'submission_id' => test_uuid(6),
    ]);
    $cats = $app->quotes->categories();
    $folds = array_column($cats, 'fold');
    T::eq(1, count(array_keys($folds, 'кино и театр', true)), 'категория-дубль по регистру не должна появляться');
    $cinema = $cats[array_search('кино и театр', $folds, true)];
    T::eq(2, $cinema['count']);
    T::eq('КИНО И ТЕАТР', $cinema['name'], 'MIN(category) в SQLite выбирает лексикографически первое написание');
    T::ok($result2['created']);
});

// ---------------------------------------------------------------------------
// S03. Идемпотентность публикации
// ---------------------------------------------------------------------------
T::test('S03', 'Повтор submission_id: тот же контент — исходный результат, другой — 409, скрытый не раскрывается', function () use ($tmp): void {
    $app = test_app($tmp . '/idempotency.sqlite');
    $g = $app->guest->hash('guest-1');
    $ip = '203.0.113.11';
    $input = ['body' => 'Цитата', 'source' => 'Автор', 'category' => 'Кино', 'submission_id' => test_uuid(10)];

    $first = $app->quotes->createQuote($g, $ip, $input);
    T::eq(true, $first['created']);
    $second = $app->quotes->createQuote($g, $ip, $input);
    T::eq(false, $second['created']);
    T::eq($first['id'], $second['id']);
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM quotes')->fetchColumn());

    T::throws(ConflictException::class, fn () => $app->quotes->createQuote($g, $ip, array_merge($input, ['body' => 'Другая'])), function (ConflictException $e): void {
        T::eq(409, $e->status);
        T::eq('submission_conflict', $e->errorCode);
    });
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM quotes')->fetchColumn(), 'конфликт не создаёт запись');

    // Скрытая запись не раскрывается даже при точном повторе.
    $app->pdo->exec("UPDATE quotes SET status = 'hidden' WHERE id = " . $first['id']);
    T::throws(ConflictException::class, fn () => $app->quotes->createQuote($g, $ip, $input), function (ConflictException $e): void {
        T::eq('submission_conflict', $e->errorCode);
        T::notContains('Цитата', $e->getMessage());
    });
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM quotes')->fetchColumn());
});

// ---------------------------------------------------------------------------
// S04. Лайки: идемпотентность и строгий boolean
// ---------------------------------------------------------------------------
T::test('S04', 'Лайк идемпотентен, liked строго boolean, скрытая запись недоступна', function () use ($tmp): void {
    $app = test_app($tmp . '/likes.sqlite');
    $a = $app->guest->hash('A');
    $b = $app->guest->hash('B');
    $ip = '203.0.113.20';
    $id = $app->quotes->createQuote($a, $ip, ['body' => 'Лайк', 'submission_id' => test_uuid(20)])['id'];

    T::eq(['liked' => true, 'count' => 1], $app->quotes->setLike($id, $a, $ip, true));
    T::eq(['liked' => true, 'count' => 1], $app->quotes->setLike($id, $a, $ip, true), 'повтор не увеличивает счётчик');
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM likes')->fetchColumn());
    T::eq(['liked' => true, 'count' => 2], $app->quotes->setLike($id, $b, '203.0.113.21', true));
    T::eq(['liked' => false, 'count' => 1], $app->quotes->setLike($id, $a, $ip, false));
    T::eq(['liked' => false, 'count' => 1], $app->quotes->setLike($id, $a, $ip, false), 'двойное снятие');
    $rows = $app->pdo->query('SELECT guest_hash FROM likes')->fetchAll(PDO::FETCH_COLUMN);
    T::eq([$b], $rows, 'остался только голос B');

    T::eq(true, $app->quotes->findPublic($id, $b)['liked']);
    T::eq(false, $app->quotes->findPublic($id, $a)['liked']);

    foreach ([1, 0, 'true', 'false', null, []] as $bad) {
        T::throws(ValidationException::class, fn () => $app->quotes->setLike($id, $a, $ip, $bad));
    }
    T::throws(NotFoundException::class, fn () => $app->quotes->setLike(99999, $a, $ip, true));

    $app->pdo->exec("UPDATE quotes SET status = 'review' WHERE id = " . $id);
    T::throws(NotFoundException::class, fn () => $app->quotes->setLike($id, $a, $ip, true));
    T::throws(NotFoundException::class, fn () => $app->quotes->setLike($id, $a, $ip, false));
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM likes')->fetchColumn(), 'счётчик не изменился');
});

// ---------------------------------------------------------------------------
// S05. Жалобы: один голос браузера за раунд, порог 5
// ---------------------------------------------------------------------------
T::test('S05', 'Жалобы: дубли не считаются, пятый уникальный голос переводит в review, шестой — 404', function () use ($tmp): void {
    $app = test_app($tmp . '/reports.sqlite');
    $id = $app->quotes->createQuote($app->guest->hash('author'), '203.0.113.30', ['body' => 'Спорная', 'submission_id' => test_uuid(30)])['id'];
    $ctx = function (string $who) use ($app): array {
        return [$app->guest->hash($who), '203.0.113.' . (40 + crc32($who) % 100)];
    };

    [$a, $ipa] = $ctx('A');
    for ($i = 0; $i < 5; $i++) {
        $res = $app->quotes->report($id, $a, $ipa, 'spam');
        T::eq(false === $res['hidden'], true, 'один голос не скрывает запись');
        T::eq($i === 0, $res['accepted'], 'принят только первый голос A');
    }
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM reports')->fetchColumn());
    T::eq('public', $app->pdo->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());

    $expected = 1;
    foreach (['B', 'C', 'D'] as $who) {
        [$g, $ip] = $ctx($who);
        $res = $app->quotes->report($id, $g, $ip, 'abuse');
        T::eq(true, $res['accepted']);
        T::eq(false, $res['hidden']);
        $expected++;
        T::eq($expected, (int) $app->pdo->query('SELECT COUNT(DISTINCT guest_hash) FROM reports WHERE quote = ' . $id . ' AND round = 1')->fetchColumn());
    }

    foreach (['spam', 'private', 'abuse', 'other', 'nope', '', null, 1] as $bad) {
        if (in_array($bad, QuoteService::REPORT_REASONS, true)) {
            continue;
        }
        T::throws(ValidationException::class, fn () => $app->quotes->report($id, $a, $ipa, $bad));
    }

    [$e, $ipe] = $ctx('E');
    $fifth = $app->quotes->report($id, $e, $ipe, 'other');
    T::eq(true, $fifth['accepted']);
    T::eq(true, $fifth['hidden'], 'пятый голос скрывает запись');
    T::eq('review', $app->pdo->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());
    T::eq(5, (int) $app->pdo->query('SELECT COUNT(*) FROM reports WHERE quote = ' . $id . ' AND round = 1')->fetchColumn());

    [$f, $ipf] = $ctx('F');
    T::throws(NotFoundException::class, fn () => $app->quotes->report($id, $f, $ipf, 'spam'), fn (NotFoundException $e) => T::eq(404, $e->status));
    T::eq(5, (int) $app->pdo->query('SELECT COUNT(*) FROM reports')->fetchColumn(), 'шестой голос не учтён');
    T::eq(null, $app->quotes->findPublic($id));
    $feed = $app->quotes->feed('new', '', '', 20, 0, $e);
    T::eq([], $feed['items'], 'review не попадает в ленту');
    T::eq(null, $app->quotes->randomPublicId());
});

// ---------------------------------------------------------------------------
// S06. Модерация: переходы, история, конфликт версий
// ---------------------------------------------------------------------------
T::test('S06', 'Модерация: restore/reject/hide, история решений, оптимистичная проверка status/round', function () use ($tmp): void {
    $app = test_app($tmp . '/moderation.sqlite');
    $admin = $app->auth->createOrUpdateAdmin('moderator', 'strong-pass-1');
    $admin2 = $app->auth->createOrUpdateAdmin('moderator2', 'strong-pass-2');
    $id = $app->quotes->createQuote($app->guest->hash('author'), '203.0.113.50', [
        'body' => 'На модерацию', 'source' => 'Источник', 'category' => 'Кино', 'submission_id' => test_uuid(50),
    ])['id'];
    $likeGuest = $app->guest->hash('liker');
    $app->quotes->setLike($id, $likeGuest, '203.0.113.51', true);
    $publishedAt = $app->pdo->query('SELECT published_at FROM quotes WHERE id = ' . $id)->fetchColumn();

    $reporters = [];
    for ($i = 0; $i < 5; $i++) {
        $reporter = $app->guest->hash('rep' . $i);
        $reporters[] = $reporter;
        $app->quotes->report($id, $reporter, '203.0.113.' . (52 + $i), 'spam');
    }
    T::eq('review', $app->pdo->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());
    T::eq(1, $app->moderation->statusCounts()['review']);
    $reviewList = $app->moderation->listForModeration('review');
    T::eq(1, count($reviewList));
    T::eq($id, (int) $reviewList[0]['id']);
    T::eq([], $app->moderation->listForModeration('public'));

    // Валидация заметки и действия.
    T::throws(ValidationException::class, fn () => $app->moderation->decide($admin['id'], $id, 'review', 1, 'restore', '   '));
    T::throws(ValidationException::class, fn () => $app->moderation->decide($admin['id'], $id, 'review', 1, 'restore', str_repeat('а', 501)));
    T::throws(ValidationException::class, fn () => $app->moderation->decide($admin['id'], $id, 'review', 1, 'delete', 'заметка'));
    T::throws(ConflictException::class, fn () => $app->moderation->decide($admin['id'], $id, 'public', 1, 'restore', 'заметка'), fn (ConflictException $e) => T::eq('moderation_conflict', $e->errorCode));
    T::throws(ConflictException::class, fn () => $app->moderation->decide($admin['id'], $id, 'review', 99, 'restore', 'заметка'));
    T::throws(NotFoundException::class, fn () => $app->moderation->decide($admin['id'], 99999, 'review', 1, 'restore', 'заметка'));
    T::eq(0, (int) $app->pdo->query('SELECT COUNT(*) FROM decisions')->fetchColumn(), 'неудачные попытки не создают решений');

    $restore = $app->moderation->decide($admin['id'], $id, 'review', 1, 'restore', 'Проверено, оставляем');
    T::eq('public', $restore['status']);
    T::eq(2, $restore['round']);
    $row = $app->quotes->findPublic($id, $likeGuest);
    T::ok($row !== null);
    T::eq($publishedAt, $row['published_at'], 'исходная дата сохранена');
    T::eq(1, $row['likes_count'], 'лайки сохранены');
    T::eq(true, $row['liked'], 'лайки сохранены');
    T::eq(1, count($app->quotes->feed('new', '', '', 20, 0)) ? 1 : 0);

    // История: одно решение + жалобы старого раунда доступны в деталях.
    $details = $app->moderation->details($id);
    T::ok($details !== null);
    T::eq(1, count($details['decisions']));
    T::eq('review', $details['decisions'][0]['before_status']);
    T::eq('public', $details['decisions'][0]['after_status']);
    T::eq('Проверено, оставляем', $details['decisions'][0]['note']);
    T::eq('moderator', $details['decisions'][0]['actor_login']);
    T::eq(2, $details['round']);
    T::eq(5, count($details['reports']), 'жалобы прошлого раунда не удалены');
    T::ok(!array_key_exists('guest_hash', $details['reports'][0]), 'guest_hash не раскрывается');

    // Устаревшее ожидание (round=1) после восстановления.
    T::throws(ConflictException::class, fn () => $app->moderation->decide($admin2['id'], $id, 'review', 1, 'reject', 'Поздно'));

    // Новый раунд: один голос не скрывает, пятый — скрывает.
    $round2 = 0;
    foreach (['n1', 'n2', 'n3', 'n4', 'n5'] as $i => $who) {
        $res = $app->quotes->report($id, $app->guest->hash($who), '203.0.114.' . $i, 'other');
        T::eq(true, $res['accepted'], 'голос нового раунда ' . $who);
        $round2++;
        if ($round2 < 5) {
            T::eq(false, $res['hidden']);
        } else {
            T::eq(true, $res['hidden']);
        }
    }
    T::eq(2, (int) $app->pdo->query('SELECT round FROM quotes WHERE id = ' . $id)->fetchColumn());
    T::eq(5, (int) $app->pdo->query('SELECT COUNT(*) FROM reports WHERE quote = ' . $id . ' AND round = 2')->fetchColumn());
    // Отклонение review -> hidden не увеличивает раунд.
    $reject = $app->moderation->decide($admin2['id'], $id, 'review', 2, 'reject', 'Оставляем скрытой');
    T::eq('hidden', $reject['status']);
    T::eq(2, $reject['round']);
    // Восстановление hidden -> public увеличивает раунд.
    $restore2 = $app->moderation->decide($admin['id'], $id, 'hidden', 2, 'restore', 'Вернуть');
    T::eq('public', $restore2['status']);
    T::eq(3, $restore2['round']);
    // Ручное скрытие public.
    $hide = $app->moderation->decide($admin2['id'], $id, 'public', 3, 'hide', 'Скрыть вручную');
    T::eq('hidden', $hide['status']);
    T::eq(3, $hide['round']);
    T::throws(ConflictException::class, fn () => $app->moderation->decide($admin['id'], $id, 'hidden', 3, 'hide', 'Ещё раз'));
    T::throws(ConflictException::class, fn () => $app->moderation->decide($admin['id'], $id, 'hidden', 3, 'reject', 'Нельзя отклонить hidden'));
    T::eq(4, (int) $app->pdo->query('SELECT COUNT(*) FROM decisions WHERE quote = ' . $id)->fetchColumn());
    T::eq(1, $app->moderation->statusCounts()['hidden']);
    T::eq(1, $app->moderation->statusCounts()['all']);
    T::eq([], $app->moderation->listForModeration('public'));
    T::eq(1, count($app->moderation->listForModeration('all')));
    T::eq(1, count($app->moderation->listForModeration('hidden')));

    // Сортировка review по времени последней жалобы.
    $early = $app->quotes->createQuote($app->guest->hash('x'), '203.0.115.1', ['body' => 'Ранняя', 'submission_id' => test_uuid(51)])['id'];
    $late = $app->quotes->createQuote($app->guest->hash('x'), '203.0.115.1', ['body' => 'Поздняя', 'submission_id' => test_uuid(52)])['id'];
    for ($i = 0; $i < 5; $i++) {
        $app->quotes->report($early, $app->guest->hash('e' . $i), '203.0.116.' . $i, 'spam');
    }
    for ($i = 0; $i < 3; $i++) {
        $app->quotes->report($late, $app->guest->hash('l' . $i), '203.0.117.' . $i, 'spam');
    }
    // Последняя жалоба на $early должна быть позже — сдвигаем часы.
    // (Отдельный тест с управляемыми часами ниже проверяет порядок.)
    T::ok(count($app->moderation->listForModeration('review')) === 1);
});

T::test('S06b', 'Фильтр review сортируется по времени последней жалобы текущего раунда', function () use ($tmp): void {
    $now = 1767225600;
    $app = test_app($tmp . '/review-order.sqlite', function () use (&$now): int {
        return $now;
    });
    $admin = $app->auth->createOrUpdateAdmin('moderator', 'strong-pass-1');
    $first = $app->quotes->createQuote($app->guest->hash('a1'), '203.0.113.1', ['body' => 'Первая', 'submission_id' => test_uuid(60)])['id'];
    $now += 10;
    $second = $app->quotes->createQuote($app->guest->hash('a2'), '203.0.113.1', ['body' => 'Вторая', 'submission_id' => test_uuid(61)])['id'];

    $now += 10;
    for ($i = 0; $i < 5; $i++) {
        $app->quotes->report($first, $app->guest->hash('f' . $i), '203.0.113.' . (10 + $i), 'spam');
    }
    $now += 100;
    for ($i = 0; $i < 5; $i++) {
        $app->quotes->report($second, $app->guest->hash('s' . $i), '203.0.113.' . (30 + $i), 'spam');
    }
    T::eq([$second, $first], array_map('intval', array_column($app->moderation->listForModeration('review'), 'id')), 'свежая жалоба выше');
    $now += 100;
    // Ещё одна жалоба на первую от нового гостя невозможна: она уже review -> 404.
    T::throws(NotFoundException::class, fn () => $app->quotes->report($first, $app->guest->hash('late'), '203.0.113.99', 'spam'));
    T::eq(2, count($app->moderation->listForModeration('review')));
});

// ---------------------------------------------------------------------------
// S07. Лимиты: гость, IP, окно, откат транзакции при отказе
// ---------------------------------------------------------------------------
T::test('S07', 'Лимиты: 3 публикации/окно на браузер, отдельный IP-лимит, Retry-After и сброс окна', function () use ($tmp): void {
    $now = 1767225600;
    $app = test_app($tmp . '/limits.sqlite', function () use (&$now): int {
        return $now;
    }, ['RATE_PUBLISH' => 3, 'RATE_IP_PUBLISH' => 5, 'RATE_WINDOW' => 600]);
    $g = $app->guest->hash('guest');
    $ip = '203.0.113.70';
    for ($i = 1; $i <= 3; $i++) {
        $res = $app->quotes->createQuote($g, $ip, ['body' => 'Цитата ' . $i, 'submission_id' => test_uuid(70 + $i)]);
        T::eq(true, $res['created']);
    }
    $e = T::throws(RateLimitException::class, fn () => $app->quotes->createQuote($g, $ip, ['body' => 'Четвёртая', 'submission_id' => test_uuid(74)]), function (RateLimitException $e): void {
        T::eq(429, $e->status);
        T::eq('rate_limited', $e->errorCode);
        T::ok($e->retryAfter > 0 && $e->retryAfter <= 600, 'retry_after в пределах окна');
        T::eq((string) $e->retryAfter, $e->headers['Retry-After'] ?? '');
    });
    T::eq(3, (int) $app->pdo->query('SELECT COUNT(*) FROM quotes')->fetchColumn(), 'отказ не создал запись');

    // Через окно тот же submission_id и тот же гость снова могут публиковать.
    $now += 601;
    $ok = $app->quotes->createQuote($g, $ip, ['body' => 'Четвёртая', 'submission_id' => test_uuid(74)]);
    T::eq(true, $ok['created']);

    // IP-лимит: 5 публикаций с IP; гости разные, значит лимит гостя не мешает.
    $ip2 = '203.0.113.71';
    for ($i = 1; $i <= 5; $i++) {
        $res = $app->quotes->createQuote($app->guest->hash('ipguest' . $i), $ip2, ['body' => 'IP ' . $i, 'submission_id' => test_uuid(80 + $i)]);
        T::eq(true, $res['created']);
    }
    T::throws(RateLimitException::class, fn () => $app->quotes->createQuote($app->guest->hash('ipguest6'), $ip2, ['body' => 'IP 6', 'submission_id' => test_uuid(86)]));
    T::eq(0, (int) $app->pdo->query("SELECT COUNT(*) FROM quotes WHERE body = 'IP 6'")->fetchColumn());
    // Другой IP не затронут.
    T::eq(true, $app->quotes->createQuote($app->guest->hash('otherip'), '203.0.113.72', ['body' => 'Другой IP', 'submission_id' => test_uuid(87)])['created']);
});

T::test('S07b', 'Лимиты лайков и жалоб: действия считаются, состояние при отказе не меняется', function () use ($tmp): void {
    $now = 1767225600;
    $app = test_app($tmp . '/limits-actions.sqlite', function () use (&$now): int {
        return $now;
    }, ['RATE_LIKE' => 2, 'RATE_REPORT' => 2, 'RATE_IP_LIKE' => 100, 'RATE_IP_REPORT' => 100]);
    $id = $app->quotes->createQuote($app->guest->hash('author'), '203.0.113.80', ['body' => 'Лимиты', 'submission_id' => test_uuid(90)])['id'];
    $g = $app->guest->hash('guest');
    $ip = '203.0.113.81';
    $app->quotes->setLike($id, $g, $ip, true);
    $app->quotes->setLike($id, $g, $ip, false);
    T::throws(RateLimitException::class, fn () => $app->quotes->setLike($id, $g, $ip, true));
    T::eq(0, (int) $app->pdo->query('SELECT COUNT(*) FROM likes')->fetchColumn(), 'третий запрос отклонён и не поставил лайк');
    $app->quotes->report($id, $g, $ip, 'spam');
    $app->quotes->report($id, $g, $ip, 'abuse'); // дубль в том же раунде, но действие расходует лимит
    T::throws(RateLimitException::class, fn () => $app->quotes->report($id, $g, $ip, 'other'));
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM reports')->fetchColumn());
    $now += 601;
    T::eq(['liked' => true, 'count' => 1], $app->quotes->setLike($id, $g, $ip, true));
});

T::test('S07c', 'RateLimiter: атомарное окно, независимые bucket/action, очистка истёкших', function () use ($tmp): void {
    $db = new Database($tmp . '/limiter.sqlite');
    $db->migrate(QUOTES_ROOT . '/migrations');
    $limiter = new RateLimiter($db->pdo);
    $t = 1000;
    $r = $limiter->consume('g:a', 'like', 2, 600, $t);
    T::eq([true, 600, 1], [$r['allowed'], $r['retry_after'], $r['count']]);
    $r = $limiter->consume('g:a', 'like', 2, 600, $t + 10);
    T::eq([true, 590, 2], [$r['allowed'], $r['retry_after'], $r['count']]);
    $r = $limiter->consume('g:a', 'like', 2, 600, $t + 20);
    T::eq([false, 580, 3], [$r['allowed'], $r['retry_after'], $r['count']]);
    $r = $limiter->consume('g:b', 'like', 2, 600, $t + 20);
    T::eq(true, $r['allowed'], 'другой bucket независим');
    $r = $limiter->consume('g:a', 'report', 2, 600, $t + 20);
    T::eq(true, $r['allowed'], 'другое action независимо');
    $r = $limiter->consume('g:a', 'like', 2, 600, $t + 620);
    T::eq([true, 600, 1], [$r['allowed'], $r['retry_after'], $r['count']], 'окно сброшено');
    T::eq(0, (int) $db->pdo->query("SELECT COUNT(*) FROM rate_limits WHERE action = 'like' AND bucket = 'g:b'")->fetchColumn(), 'истёкшие записи удалены');
});

// ---------------------------------------------------------------------------
// S08. Администраторы и вход
// ---------------------------------------------------------------------------
T::test('S08', 'Администраторы: create/update, проверка пароля, активность, лимит и очистка окна входа', function () use ($tmp): void {
    $now = 1767225600;
    $app = test_app($tmp . '/auth.sqlite', function () use (&$now): int {
        return $now;
    }, ['LOGIN_RATE_LIMIT' => 4, 'LOGIN_RATE_WINDOW' => 900]);

    T::throws(ValidationException::class, fn () => $app->auth->createOrUpdateAdmin('a', 'long-enough'));
    T::throws(ValidationException::class, fn () => $app->auth->createOrUpdateAdmin('плохой логин', 'long-enough'));
    T::throws(ValidationException::class, fn () => $app->auth->createOrUpdateAdmin('admin', 'short'));

    $created = $app->auth->createOrUpdateAdmin('admin', 'correct-password');
    T::eq(true, $created['created']);
    $hash = $app->pdo->query('SELECT password_hash FROM admins WHERE login = \'admin\'')->fetchColumn();
    T::ok(password_verify('correct-password', $hash), 'пароль хранится как password_hash');
    T::notContains('correct-password', $hash);

    $ok = $app->auth->attempt('admin', 'correct-password', '203.0.113.90');
    T::ok($ok !== null);
    T::eq('admin', $ok['login']);
    T::ok(!array_key_exists('password_hash', $ok), 'хеш не возвращается');
    T::eq(null, $app->auth->attempt('admin', 'wrong-password', '203.0.113.90'));
    T::eq(null, $app->auth->attempt('missing', 'correct-password', '203.0.113.90'));

    // Лимит 4 попытки: 1 успех + 2 неудачи + 1 успех исчерпали окно, следующая — отказ.
    T::ok($app->auth->attempt('admin', 'correct-password', '203.0.113.90') !== null);
    T::throws(RateLimitException::class, fn () => $app->auth->attempt('admin', 'correct-password', '203.0.113.90'));
    // Другой IP не заблокирован.
    T::ok($app->auth->attempt('admin', 'correct-password', '203.0.113.91') !== null);
    $now += 901;
    T::ok($app->auth->attempt('admin', 'correct-password', '203.0.113.90') !== null);

    // Деактивация закрывает доступ на каждом запросе.
    $app->pdo->exec('UPDATE admins SET active = 0 WHERE login = \'admin\'');
    T::eq(null, $app->auth->attempt('admin', 'correct-password', '203.0.113.92'));
    T::eq(null, $app->auth->currentAdmin($created['id']));

    // Повторное создание обновляет пароль и активирует.
    $updated = $app->auth->createOrUpdateAdmin('admin', 'new-password-2');
    T::eq(false, $updated['created']);
    T::eq($created['id'], $updated['id']);
    T::ok($app->auth->currentAdmin($created['id']) !== null);
    T::eq(null, $app->auth->attempt('admin', 'correct-password', '203.0.113.93'));
    T::ok($app->auth->attempt('admin', 'new-password-2', '203.0.113.94') !== null);
});

// ---------------------------------------------------------------------------
// S09. Лента, поиск, категории, случайная
// ---------------------------------------------------------------------------
T::test('S09', 'Лента, поиск (кириллица, %, _), категории, Лучшие при равенстве, случайная', function () use ($tmp): void {
    $now = 1767225600;
    $app = test_app($tmp . '/feed.sqlite', function () use (&$now): int {
        return $now;
    }, ['RATE_PUBLISH' => 100, 'RATE_IP_PUBLISH' => 200]);
    $g = $app->guest->hash('publisher');
    $make = function (string $body, string $source, string $category, int $n) use ($app, $g, &$now): int {
        $now += 10;
        return $app->quotes->createQuote($g, '203.0.113.100', [
            'body' => $body, 'source' => $source, 'category' => $category, 'submission_id' => test_uuid(100 + $n),
        ])['id'];
    };
    $q1 = $make('Евгений Онегин — роман в стихах', 'А. С. Пушкин', 'Классика', 1);
    $q2 = $make('Мороз и солнце; день чудесный!', 'ПУШКИН', 'Поэзия', 2);
    $q3 = $make('100% и snake_case', 'Заметки', '', 3);
    $q4 = $make('Просто цитата', 'Другой автор', 'классика', 4);

    // Новые: published_at DESC, id DESC.
    T::eq([$q4, $q3, $q2, $q1], array_map('intval', array_column($app->quotes->feed('new', '', '', 20, 0)['items'], 'id')));

    // Поиск по источнику в другом регистре.
    T::eq([$q2, $q1], array_map('intval', array_column($app->quotes->feed('search', '', $app->quotes->foldSearchQuery('ПУШКИН'), 20, 0)['items'], 'id')));
    T::eq([$q2, $q1], array_map('intval', array_column($app->quotes->feed('search', '', $app->quotes->foldSearchQuery('пУшКиН'), 20, 0)['items'], 'id')));
    T::eq([$q2], array_map('intval', array_column($app->quotes->feed('search', '', $app->quotes->foldSearchQuery('мороз'), 20, 0)['items'], 'id')));
    // Буквальные % и _ не являются шаблонами LIKE.
    T::eq([$q3], array_map('intval', array_column($app->quotes->feed('search', '', $app->quotes->foldSearchQuery('%'), 20, 0)['items'], 'id')));
    T::eq([$q3], array_map('intval', array_column($app->quotes->feed('search', '', $app->quotes->foldSearchQuery('_'), 20, 0)['items'], 'id')));
    T::eq([], $app->quotes->feed('search', '', $app->quotes->foldSearchQuery('нет такого'), 20, 0)['items']);

    // Категории: пустая не попадает, регистр объединён, счётчики публичных.
    $cats = $app->quotes->categories();
    T::eq(2, count($cats));
    $byFold = [];
    foreach ($cats as $cat) {
        $byFold[$cat['fold']] = $cat;
    }
    T::eq(2, $byFold['классика']['count']);
    T::eq(1, $byFold['поэзия']['count']);
    T::eq('Классика', $byFold['классика']['name'], 'первое написание как имя категории');
    T::eq([$q4, $q1], array_map('intval', array_column($app->quotes->feed('new', 'классика', '', 20, 0)['items'], 'id')));
    // Фильтр категории работает и в поиске.
    T::eq([$q1], array_map('intval', array_column($app->quotes->feed('search', 'классика', $app->quotes->foldSearchQuery('пушкин'), 20, 0)['items'], 'id')));

    // Лучшие: лайки DESC, затем новизна и ID.
    $liker1 = $app->guest->hash('liker1');
    $liker2 = $app->guest->hash('liker2');
    $app->quotes->setLike($q1, $liker1, '203.0.113.101', true);
    $app->quotes->setLike($q2, $liker1, '203.0.113.101', true);
    T::eq([$q2, $q1, $q4, $q3], array_map('intval', array_column($app->quotes->feed('best', '', '', 20, 0)['items'], 'id')), 'при равенстве лайков новые выше');
    $app->quotes->setLike($q1, $liker2, '203.0.113.102', true);
    T::eq([$q1, $q2, $q4, $q3], array_map('intval', array_column($app->quotes->feed('best', '', '', 20, 0)['items'], 'id')), 'больше лайков — выше');

    // liked-состояние гостя.
    $feedForLiker1 = $app->quotes->feed('best', '', '', 20, 0, $liker1)['items'];
    $flags = [];
    foreach ($feedForLiker1 as $item) {
        $flags[$item['id']] = $item['liked'];
    }
    T::eq(true, $flags[$q1]);
    T::eq(true, $flags[$q2]);
    T::eq(false, $flags[$q3]);

    // Пагинация: limit+1.
    $page = $app->quotes->feed('new', '', '', 2, 0);
    T::eq(2, count($page['items']));
    T::eq(true, $page['has_more']);
    $secondPage = $app->quotes->feed('new', '', '', 2, 2);
    T::eq([$q2, $q1], array_map('intval', array_column($secondPage['items'], 'id')));
    T::eq(false, $secondPage['has_more'], 'вторая страница забрала остаток');
    $thirdPage = $app->quotes->feed('new', '', '', 2, 4);
    T::eq([], $thirdPage['items']);
    T::eq(false, $thirdPage['has_more']);

    // Случайная: при одной публичной всегда она; после скрытия остальных.
    $app->pdo->exec("UPDATE quotes SET status = 'hidden' WHERE id <> " . $q3);
    T::eq($q3, $app->quotes->randomPublicId());
    T::eq($q3, $app->quotes->randomPublicId(''));
    T::eq(null, $app->quotes->randomPublicId('классика'), 'скрытые не участвуют в случайной');
    $app->pdo->exec("UPDATE quotes SET status = 'hidden'");
    T::eq(null, $app->quotes->randomPublicId());
    T::eq([], $app->quotes->feed('best', '', '', 20, 0)['items'], 'скрытые не попадают в Лучшие');
});

// ---------------------------------------------------------------------------
// S10. Гостевая идентификация
// ---------------------------------------------------------------------------
T::test('S10', 'Гостевая cookie: подпись, срок 180 дней, HMAC в БД, отдельный ключ', function () use ($tmp): void {
    $app = test_app($tmp . '/guest.sqlite');
    $guest = $app->guest;
    T::eq(15552000, GuestIdentity::TTL, '180 дней в секундах');
    $id = $guest->newId();
    T::matches('/^[0-9a-f]{64}$/', $id);
    $cookie = $guest->cookieValue($id);
    T::eq($id, $guest->parse($cookie));
    T::eq(null, $guest->parse(null));
    T::eq(null, $guest->parse(''));
    T::eq(null, $guest->parse($id . '.bad'));
    T::eq(null, $guest->parse($id . '.'));
    T::eq(null, $guest->parse(str_repeat('0', 64) . '.' . explode('.', $cookie)[1]), 'чужой id с подписью не проходит');
    T::eq(2, count(explode('.', $cookie)), 'cookie состоит из id и подписи');
    $hash = $guest->hash($id);
    T::ok($hash !== $id, 'в БД не хранится сырой id');
    T::ok($hash !== hash('sha256', $id), 'используется HMAC-ключ, а не голый SHA-256');
    T::ok($guest->hash($id) !== $guest->ipHash($id), 'домены guest/ip разделены');
    $other = new GuestIdentity(str_repeat('x', 32), str_repeat('y', 32));
    T::ok($other->hash($id) !== $hash, 'другой GUEST_HASH_KEY даёт другой хеш');
    T::eq($guest->hash($id), $guest->hash($id), 'хеш детерминирован');
    T::ok($guest->parse($other->cookieValue($id)) === null, 'cookie другого APP_KEY не принимается');
});

// ---------------------------------------------------------------------------
// S11. Резервная копия и восстановление (SQLite backup API / VACUUM INTO)
// ---------------------------------------------------------------------------
T::test('S11', 'Резервная копия БД восстанавливается на отдельном стенде без потерь', function () use ($tmp): void {
    $sourcePath = $tmp . '/backup-source.sqlite';
    $app = test_app($sourcePath);
    $g = $app->guest->hash('author');
    $id1 = $app->quotes->createQuote($g, '203.0.113.110', ['body' => 'Первая', 'source' => 'Автор', 'category' => 'Кино', 'submission_id' => test_uuid(110)])['id'];
    $id2 = $app->quotes->createQuote($g, '203.0.113.110', ['body' => 'Вторая', 'submission_id' => test_uuid(111)])['id'];
    $app->quotes->setLike($id1, $app->guest->hash('l1'), '203.0.113.111', true);
    $app->quotes->setLike($id1, $app->guest->hash('l2'), '203.0.113.112', true);
    $app->quotes->setLike($id2, $app->guest->hash('l1'), '203.0.113.111', true);
    for ($i = 0; $i < 5; $i++) {
        $app->quotes->report($id2, $app->guest->hash('r' . $i), '203.0.113.' . (120 + $i), 'spam');
    }
    $admin = $app->auth->createOrUpdateAdmin('moderator', 'strong-pass-1');
    $app->moderation->decide($admin['id'], $id2, 'review', 1, 'reject', 'Оставить скрытой');

    $backupPath = $tmp . '/backup-copy.sqlite';
    // Холодная копия через VACUUM INTO — согласованный снимок с учётом WAL.
    $app->pdo->exec("VACUUM INTO " . $app->pdo->quote($backupPath));
    T::ok(is_file($backupPath) && filesize($backupPath) > 0);

    // «Отдельный стенд»: новое приложение поверх восстановленной копии, без WAL исходника.
    $restored = test_app_from_existing($tmp, $backupPath);
    T::eq(
        $app->pdo->query('SELECT id, body, source, category, status, round, published_at FROM quotes ORDER BY id')->fetchAll(),
        $restored->pdo->query('SELECT id, body, source, category, status, round, published_at FROM quotes ORDER BY id')->fetchAll(),
        'тексты, статусы и даты совпадают'
    );
    $likesSql = 'SELECT quote, guest_hash, created_at FROM likes ORDER BY id';
    T::eq($app->pdo->query($likesSql)->fetchAll(), $restored->pdo->query($likesSql)->fetchAll(), 'лайки совпадают');
    T::eq(2, (int) $restored->pdo->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id1)->fetchColumn());
    T::eq(1, (int) $restored->pdo->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id2)->fetchColumn());
    T::eq('hidden', $restored->pdo->query('SELECT status FROM quotes WHERE id = ' . $id2)->fetchColumn());
    T::eq(5, (int) $restored->pdo->query('SELECT COUNT(*) FROM reports WHERE quote = ' . $id2)->fetchColumn());
    T::eq(1, (int) $restored->pdo->query('SELECT COUNT(*) FROM decisions')->fetchColumn());
    T::eq(1, count($restored->quotes->feed('new', '', '', 20, 0)['items']));
    // Восстановленная копия остаётся рабочей: можно писать.
    T::eq(true, $restored->quotes->createQuote($restored->guest->hash('after'), '203.0.113.130', ['body' => 'После восстановления', 'submission_id' => test_uuid(112)])['created']);
});

/**
 * Открывает существующую БД без пересоздания (для проверки восстановления).
 *
 * @param array<string, mixed> $overrides
 */
function test_app_from_existing(string $tmp, string $dbPath, array $overrides = []): \Quotes\App
{
    $config = new Config(array_merge([
        'APP_ENV' => 'testing',
        'APP_URL' => 'https://quotes.example',
        'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        'GUEST_HASH_KEY' => 'base64:' . base64_encode(str_repeat('b', 32)),
        'DB_PATH' => $dbPath,
        'SESSION_PATH' => $tmp . '/restored-sessions',
        'COOKIE_SECURE' => '0',
    ], $overrides));
    return App::boot($config, new Clock(static fn (): int => 1767225900));
}

// ---------------------------------------------------------------------------
// S12. Внешние ключи и каскадное удаление
// ---------------------------------------------------------------------------
T::test('S12', 'PRAGMA foreign_keys и каскадное удаление социальных данных', function () use ($tmp): void {
    $app = test_app($tmp . '/fk.sqlite');
    $admin = $app->auth->createOrUpdateAdmin('moderator', 'strong-pass-1');
    $id = $app->quotes->createQuote($app->guest->hash('a'), '203.0.113.140', ['body' => 'Удалить', 'submission_id' => test_uuid(120)])['id'];
    $app->quotes->setLike($id, $app->guest->hash('b'), '203.0.113.141', true);
    $app->quotes->report($id, $app->guest->hash('c'), '203.0.113.142', 'spam');
    $app->moderation->decide($admin['id'], $id, 'public', 1, 'hide', 'Скрыть');
    T::throws(\PDOException::class, fn () => $app->pdo->exec("INSERT INTO likes (quote, guest_hash, created_at) VALUES (99999, 'x', '2025-01-01 00:00:00')"), function (\PDOException $e): void {
        T::contains('FOREIGN KEY', strtoupper($e->getMessage()));
    });
    $app->pdo->exec('DELETE FROM quotes WHERE id = ' . $id);
    T::eq(0, (int) $app->pdo->query('SELECT COUNT(*) FROM likes')->fetchColumn());
    T::eq(0, (int) $app->pdo->query('SELECT COUNT(*) FROM reports')->fetchColumn());
    T::eq(0, (int) $app->pdo->query('SELECT COUNT(*) FROM decisions')->fetchColumn());
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn(), 'администратор не удалён');
});

// ---------------------------------------------------------------------------
// S13. Импорт цитат (CLI-сценарий)
// ---------------------------------------------------------------------------
T::test('S13', 'Импорт цитат идемпотентен, сохраняет дату/порядок и не расходует гостевые лимиты', function () use ($tmp): void {
    $app = test_app($tmp . '/import.sqlite', null, ['RATE_PUBLISH' => '1', 'RATE_IP_PUBLISH' => '1', 'RATE_WINDOW' => '600']);
    $service = $app->quotes;

    $uuid1 = QuoteService::importSubmissionId('inpearls:983353');
    T::matches('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid1);
    T::eq($uuid1, QuoteService::importSubmissionId('inpearls:983353'), 'UUID импорта детерминирован');
    T::ok($uuid1 !== QuoteService::importSubmissionId('inpearls:873149'), 'разные ключи дают разные UUID');
    $badKey = T::throws(ValidationException::class, fn () => QuoteService::importSubmissionId('   '));
    T::ok(isset($badKey->fields['submission_key']));

    $first = [
        'body' => "Прочел у некоего грека\n(не то Эвклид, не то Страбон),",
        'source' => 'Игорь Губерман',
        'category' => 'Губерман',
        'submission_id' => $uuid1,
    ];
    $r1 = $service->importQuote($first, '2026-12-27 05:00:00');
    T::eq(true, $r1['created']);
    T::eq('public', $r1['status']);
    $row = $service->findPublic($r1['id']);
    T::eq("Прочел у некоего грека\n(не то Эвклид, не то Страбон),", $row['body']);
    T::eq('Игорь Губерман', $row['source']);
    T::eq('Губерман', $row['category']);
    T::eq('губерман', $row['category_fold'], 'категория нормализована в fold');
    T::eq('игорь губерман', $row['source_fold']);
    T::eq('2026-12-27 05:00:00', $row['published_at'], 'дата публикации из импорта');
    T::eq(0, (int) $app->pdo->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn(), 'импорт не расходует гостевые лимиты');

    // Повторный запуск с тем же ключом и тем же текстом — пропуск без дубля.
    $r2 = $service->importQuote($first, '2026-12-27 05:00:00');
    T::eq(false, $r2['created']);
    T::eq($r1['id'], $r2['id']);
    T::eq(1, (int) $app->pdo->query('SELECT COUNT(*) FROM quotes')->fetchColumn());

    // Второй элемент с более ранней датой идёт в «Новых» после первого.
    $r3 = $service->importQuote([
        'body' => 'Вторая цитата',
        'source' => 'Игорь Губерман',
        'category' => 'губерман',
        'submission_id' => QuoteService::importSubmissionId('inpearls:873149'),
    ], '2026-12-27 04:59:59');
    T::eq(true, $r3['created']);
    T::eq([$r1['id'], $r3['id']], array_map('intval', array_column($service->feed('new', '', '', 20, 0)['items'], 'id')), 'порядок «Новых» по дате публикации');
    T::eq(1, count($service->categories()), 'одинаковая категория не плодит дубль по регистру');
    T::eq(2, $service->categories()[0]['count']);

    // Тот же submission_id с другим текстом — конфликт.
    T::throws(ConflictException::class, fn () => $service->importQuote([
        'body' => 'Совсем другой текст',
        'source' => 'Игорь Губерман',
        'category' => 'Губерман',
        'submission_id' => $uuid1,
    ], '2026-12-27 05:00:00'));

    // Некорректная дата и пустой текст отклоняются.
    $badDate = T::throws(ValidationException::class, fn () => $service->importQuote([
        'body' => 'Текст', 'submission_id' => QuoteService::importSubmissionId('inpearls:1'),
    ], 'вчера'));
    T::ok(isset($badDate->fields['published_at']));
    $badBody = T::throws(ValidationException::class, fn () => $service->importQuote([
        'body' => "  \n ", 'submission_id' => QuoteService::importSubmissionId('inpearls:2'),
    ], '2026-12-27 05:00:00'));
    T::ok(isset($badBody->fields['body']));

    // Скрытую цитату повторный импорт не перепубликует.
    $app->pdo->exec("UPDATE quotes SET status = 'hidden' WHERE id = " . $r3['id']);
    $r4 = $service->importQuote([
        'body' => 'Вторая цитата',
        'source' => 'Игорь Губерман',
        'category' => 'губерман',
        'submission_id' => QuoteService::importSubmissionId('inpearls:873149'),
    ], '2026-12-27 04:59:59');
    T::eq(false, $r4['created']);
    T::eq('hidden', $r4['status']);
    T::eq('hidden', $app->pdo->query('SELECT status FROM quotes WHERE id = ' . $r3['id'])->fetchColumn());
});

test_rmdir($tmp);
exit(T::summary('service tests'));
