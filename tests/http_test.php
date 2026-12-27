<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';

$base = getenv('QUOTES_TEST_BASE');
$envFile = getenv('QUOTES_ENV_FILE');
$tmpDir = getenv('QUOTES_TEST_TMP');
if (!is_string($base) || !is_string($envFile) || !is_string($tmpDir)) {
    fwrite(STDERR, "Нужны QUOTES_TEST_BASE, QUOTES_ENV_FILE и QUOTES_TEST_TMP\n");
    exit(2);
}
$base = rtrim($base, '/');
$dbPath = $tmpDir . '/quotes.sqlite';
$uuidCounter = 0;

function db(): PDO
{
    global $dbPath;
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}

function reset_state(): void
{
    global $dbPath, $envFile;
    foreach (['', '-wal', '-shm'] as $suffix) {
        if (is_file($dbPath . $suffix)) {
            @unlink($dbPath . $suffix);
        }
    }
    $cmd = 'QUOTES_ENV_FILE=' . escapeshellarg($envFile) . ' ' . escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg(QUOTES_ROOT . '/bin/migrate.php') . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('migrate failed: ' . implode("\n", $output));
    }
}

function create_admin_cli(string $login, string $password): void
{
    global $envFile;
    $cmd = 'QUOTES_ENV_FILE=' . escapeshellarg($envFile) . ' ' . escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg(QUOTES_ROOT . '/bin/create-admin.php') . ' ' . escapeshellarg($login);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open create-admin failed');
    }
    fwrite($pipes[0], $password . "\n" . $password . "\n");
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException('create-admin failed: ' . $out . $err);
    }
}

function next_uuid(): string
{
    global $uuidCounter;
    $uuidCounter++;
    return sprintf('11111111-2222-4333-8444-%012d', $uuidCounter);
}

/**
 * @param array<string, mixed> $extra
 * @return array{id: int, response: array<string, mixed>, status: int}
 */
function publish(string $jar, string $body, array $extra = []): array
{
    global $base;
    [, $csrf] = guest_page($base, '/', $jar);
    $payload = array_merge([
        'body' => $body,
        'source' => '',
        'category' => '',
        'submission_id' => next_uuid(),
    ], $extra);
    $res = api_post($base, '/api/v1/quotes/', $jar, $csrf, $payload);
    if ($res['status'] !== 201) {
        throw new RuntimeException('publish failed: HTTP ' . $res['status'] . ' ' . $res['body']);
    }
    return ['id' => (int) $res['json']['id'], 'response' => $res, 'status' => $res['status']];
}

function guest_with_csrf(string $path = '/'): array
{
    global $base;
    $jar = new_jar();
    [, $csrf, $res] = guest_page($base, $path, $jar);
    return [$jar, $csrf, $res];
}

/**
 * @param array<string, mixed> $payload
 * @return array{status: int, headers: array<string, string>, body: string, json: mixed, error: string}
 */
function report_as(string $jar, string $csrf, int $id, string $reason = 'spam'): array
{
    global $base;
    return api_post($base, '/api/v1/quotes/' . $id . '/report/', $jar, $csrf, ['reason' => $reason]);
}

/**
 * @param array<string, mixed> $payload
 * @return array{status: int, headers: array<string, string>, body: string, json: mixed, error: string}
 */
function like_as(string $jar, string $csrf, int $id, mixed $liked): array
{
    global $base;
    return api_post($base, '/api/v1/quotes/' . $id . '/like/', $jar, $csrf, ['liked' => $liked]);
}

/**
 * @return array{0: string, 1: string} [html, csrf]
 */
function admin_login(string $jar, string $login, string $password): array
{
    global $base;
    [$html, $csrf] = guest_page($base, '/admin/', $jar);
    $res = http_call('POST', $base . '/admin/login/', $jar, [
        'form' => ['_csrf' => $csrf, 'login' => $login, 'password' => $password],
    ]);
    if ($res['status'] !== 303 || ($res['headers']['location'] ?? '') !== '/admin/') {
        throw new RuntimeException('admin login failed: HTTP ' . $res['status'] . ' ' . $res['body']);
    }
    $page = http_call('GET', $base . '/admin/', $jar);
    if ($page['status'] !== 200 || str_contains($page['body'], 'action="/admin/login/"')) {
        throw new RuntimeException('admin page not available after login: HTTP ' . $page['status']);
    }
    return [$page['body'], http_csrf($page['body'])];
}

function decision_form(string $csrf, int $id, string $status, int $round, string $action, string $note, string $filter = 'review'): array
{
    return [
        '_csrf' => $csrf,
        'quote_id' => $id,
        'expected_status' => $status,
        'expected_round' => $round,
        'return_filter' => $filter,
        'note' => $note,
        'action' => $action,
    ];
}

function find_quote_by_body(string $body): array
{
    $stmt = db()->prepare('SELECT * FROM quotes WHERE body = ?');
    $stmt->execute([$body]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        throw new RuntimeException('quote not found: ' . $body);
    }
    return $row;
}

// ===========================================================================
// Q01. Чтение и лайк без входа
// ===========================================================================
T::test('Q01', 'Главная в чистом профиле: чтение и лайк доступны без входа', function () use ($base): void {
    reset_state();
    $jar = new_jar();
    $res = http_call('GET', $base . '/', $jar);
    T::eq(200, $res['status']);
    T::contains('Quotes', $res['body']);
    T::contains('data-open-add', $res['body']);
    T::contains('quotes_guest', (string) file_get_contents($jar), 'гостевая cookie выдана при первом чтении');
    T::contains('quotes_sid', (string) file_get_contents($jar), 'сессия для CSRF создана');
    T::notContains('action="/admin/login/"', $res['body'], 'форма входа не показывается гостю');
    $csrf = http_csrf($res['body']);
    $pub = publish($jar, 'Цитата для Q01');
    $like = like_as($jar, $csrf, $pub['id'], true);
    T::eq(200, $like['status']);
    T::eq(['liked' => true, 'count' => 1], $like['json']);
    T::contains('Max-Age=15552000', implode("\n", [$res['headers']['set-cookie'] ?? '']), 'cookie на 180 дней');
    T::ok(stripos($res['headers']['set-cookie'] ?? '', 'HttpOnly') !== false, 'HttpOnly');
    T::ok(stripos($res['headers']['set-cookie'] ?? '', 'SameSite=Lax') !== false, 'SameSite=Lax');
});

// ===========================================================================
// Q02. Лайк, обновление, снятие
// ===========================================================================
T::test('Q02', 'Гость A: лайк → обновление страницы → снятие лайка', function () use ($base): void {
    reset_state();
    $jarA = new_jar();
    [, $csrfA] = guest_page($base, '/', $jarA);
    $id = publish($jarA, 'Цитата для Q02')['id'];

    T::eq(['liked' => true, 'count' => 1], like_as($jarA, $csrfA, $id, true)['json']);

    $page = http_call('GET', $base . '/q/' . $id . '/', $jarA);
    T::eq(200, $page['status']);
    T::matches('/data-like="' . $id . '"[^>]*aria-pressed="true"/', $page['body'], 'после обновления лайк активен');
    T::matches('/data-like-count>' . 1 . '</', $page['body'], 'счётчик 1');
    T::contains('class="action-btn like-btn is-liked"', $page['body']);

    $feed = http_call('GET', $base . '/', $jarA);
    T::matches('/data-like="' . $id . '"[^>]*aria-pressed="true"/', $feed['body'], 'состояние лайка сохраняется и в ленте');

    T::eq(['liked' => false, 'count' => 0], like_as($jarA, $csrfA, $id, false)['json']);
    $page2 = http_call('GET', $base . '/q/' . $id . '/', $jarA);
    T::matches('/data-like="' . $id . '"[^>]*aria-pressed="false"/', $page2['body'], 'после снятия лайк неактивен');
    T::matches('/data-like-count>0</', $page2['body']);
});

// ===========================================================================
// Q03. 10 параллельных лайков
// ===========================================================================
T::test('Q03', '10 параллельных запросов на лайк от A: одна запись и прирост на 1', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $id = publish($jar, 'Цитата для Q03')['id'];
    $calls = [];
    for ($i = 0; $i < 10; $i++) {
        $calls[] = [
            'method' => 'POST',
            'url' => $base . '/api/v1/quotes/' . $id . '/like/',
            'jar' => $jar,
            'readonly_jar' => true,
            'body' => json_encode(['liked' => true]),
            'headers' => ['Content-Type' => 'application/json', 'X-CSRF-Token' => $csrf],
        ];
    }
    $results = http_parallel($calls);
    $statuses = array_map(static fn (array $r): int => $r['status'], $results);
    $errors = array_filter($results, static fn (array $r): bool => $r['status'] !== 200);
    T::eq([], array_values($errors), 'все 10 запросов успешны: ' . json_encode($statuses));
    foreach ($results as $r) {
        T::eq(['liked' => true, 'count' => 1], $r['json']);
    }
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id)->fetchColumn());
});

// ===========================================================================
// Q04. A и B, A снимает дважды
// ===========================================================================
T::test('Q04', 'A и B ставят лайки, A снимает свой дважды — остаётся только голос B', function () use ($base): void {
    reset_state();
    [$jarA, $csrfA] = guest_with_csrf();
    $id = publish($jarA, 'Цитата для Q04')['id'];
    [$jarB, $csrfB] = guest_with_csrf();
    T::eq(1, like_as($jarA, $csrfA, $id, true)['json']['count']);
    T::eq(2, like_as($jarB, $csrfB, $id, true)['json']['count']);
    T::eq(['liked' => false, 'count' => 1], like_as($jarA, $csrfA, $id, false)['json']);
    T::eq(['liked' => false, 'count' => 1], like_as($jarA, $csrfA, $id, false)['json']);
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id)->fetchColumn());
    T::eq(true, like_as($jarA, $csrfA, $id, true)['json']['liked']);
    T::eq(['liked' => true, 'count' => 2], like_as($jarB, $csrfB, $id, true)['json'], 'повторный лайк B идемпотентен');
});

// ===========================================================================
// Q05. Повтор после сбоя сети (API-часть; UI-часть — ручная проверка)
// ===========================================================================
T::test('Q05', 'Повторный запрос лайка идемпотентен и приводит к запрошенному состоянию', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $id = publish($jar, 'Цитата для Q05')['id'];
    // Имитация потерянного ответа: клиент повторил тот же запрос.
    $first = like_as($jar, $csrf, $id, true);
    $retry = like_as($jar, $csrf, $id, true);
    T::eq(200, $first['status']);
    T::eq(['liked' => true, 'count' => 1], $retry['json']);
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id)->fetchColumn());
    // Снятие и повтор снятия не уводят счётчик в минус.
    T::eq(['liked' => false, 'count' => 0], like_as($jar, $csrf, $id, false)['json']);
    T::eq(['liked' => false, 'count' => 0], like_as($jar, $csrf, $id, false)['json']);
    T::eq(['liked' => true, 'count' => 1], like_as($jar, $csrf, $id, true)['json']);
});

// ===========================================================================
// Q06. Скрытая цитата: прямой URL и голос
// ===========================================================================
T::test('Q06', 'Скрытая цитата по прямому URL и при голосовании — 404, счётчик прежний', function () use ($base): void {
    reset_state();
    [$jarA, $csrfA] = guest_with_csrf();
    $id = publish($jarA, 'Цитата для Q06')['id'];
    like_as($jarA, $csrfA, $id, true);
    create_admin_cli('moderator', 'strong-pass-1');
    $jarAdmin = new_jar();
    [$adminHtml, $adminCsrf] = admin_login($jarAdmin, 'moderator', 'strong-pass-1');
    $hide = http_call('POST', $base . '/admin/decisions/', $jarAdmin, [
        'form' => decision_form($adminCsrf, $id, 'public', 1, 'hide', 'Скрыть по Q06', 'public'),
    ]);
    T::eq(303, $hide['status']);

    [$jarB, $csrfB] = guest_with_csrf();
    T::eq(404, http_call('GET', $base . '/q/' . $id . '/', $jarB)['status']);
    $like = like_as($jarB, $csrfB, $id, true);
    T::eq(404, $like['status']);
    T::eq('not_found', $like['json']['code']);
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id)->fetchColumn(), 'счётчик прежний');
    T::eq('hidden', db()->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());
    T::notContains('data-quote-id="' . $id . '"', http_call('GET', $base . '/', $jarB)['body']);
    T::notContains('data-quote-id="' . $id . '"', http_call('GET', $base . '/best/', $jarB)['body']);
});

// ===========================================================================
// Q07. Пустая база, длинный текст без пробелов
// ===========================================================================
T::test('Q07', 'Пустая база и длинный текст без пробелов: понятные состояния и защита от переполнения', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $home = http_call('GET', $base . '/', $jar);
    T::eq(200, $home['status']);
    T::contains('Пока нет цитат', $home['body']);
    T::contains('data-open-add', $home['body']);
    $best = http_call('GET', $base . '/best/', $jar);
    T::contains('Пока нет цитат', $best['body']);
    $search = http_call('GET', $base . '/search/?q=' . rawurlencode('ничего'), $jar);
    T::eq(200, $search['status']);
    T::contains('Ничего не найдено', $search['body']);
    T::contains('Сбросить фильтр', $search['body']);
    T::contains('href="/"', $search['body'], 'кнопка возврата ко всем цитатам');
    $random = http_call('GET', $base . '/random/', $jar);
    T::eq(200, $random['status'], 'при пустой базе /random/ показывает приглашение, а не 302');
    T::contains('Пока нет опубликованных цитат', $random['body']);

    $long = str_repeat('Длинноесловобезпробелов', 120); // 2880 символов
    $long = mb_substr($long, 0, 3000);
    $id = publish($jar, $long)['id'];
    $quote = http_call('GET', $base . '/q/' . $id . '/', $jar);
    T::eq(200, $quote['status']);
    T::contains($long, $quote['body'], 'текст не обрезан');
    $home2 = http_call('GET', $base . '/', $jar);
    T::contains('data-expand-quote', $home2['body'], 'для длинного текста есть кнопка «Читать полностью»');
    $css = http_call('GET', $base . '/assets/styles.css', $jar)['body'];
    T::contains('overflow-wrap: anywhere', $css);
    T::contains('@media (max-width: 720px)', $css);
    T::contains('font-size: 1.0625rem', $css, '17px на телефоне');
    T::contains('min-height: 44px', $css, 'цели касания от 44px');
});

// ===========================================================================
// Q08. HTML экранируется
// ===========================================================================
T::test('Q08', 'HTML в тексте, подписи и категории выводится буквально и не исполняется', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $body = '<script>alert("xss")</script><b>жирный</b>';
    $source = '<img src=x onerror=alert(1)>';
    $category = '<svg onload=alert(1)>';
    $id = publish($jar, $body, ['source' => $source, 'category' => $category])['id'];

    $feed = http_call('GET', $base . '/', $jar)['body'];
    T::notContains($body, $feed);
    T::notContains('<img src=x', $feed);
    T::notContains('<svg onload', $feed);
    T::contains('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $feed);
    T::contains('&lt;b&gt;жирный&lt;/b&gt;', $feed);
    T::contains('&lt;img src=x onerror=alert(1)&gt;', $feed);
    T::contains('&lt;svg onload=alert(1)&gt;', $feed);

    $quote = http_call('GET', $base . '/q/' . $id . '/', $jar)['body'];
    T::notContains($body, $quote);
    T::contains('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $quote);

    $search = http_call('GET', $base . '/search/?q=' . rawurlencode('"><script>alert(2)</script>'), $jar)['body'];
    T::notContains('<script>alert(2)</script>', $search);
    T::contains('&lt;script&gt;alert(2)&lt;/script&gt;', $search);

    // В админке после перевода в review текст тоже экранирован.
    for ($i = 0; $i < 5; $i++) {
        [$j, $c] = guest_with_csrf();
        report_as($j, $c, $id, 'spam');
    }
    $admin = create_admin_cli('moderator', 'strong-pass-1');
    [$adminHtml] = admin_login(new_jar(), 'moderator', 'strong-pass-1');
    T::notContains($body, $adminHtml);
    T::notContains('<img src=x', $adminHtml);
    T::notContains('<svg onload', $adminHtml);
    T::contains('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $adminHtml);
    T::contains('&lt;img src=x onerror=alert(1)&gt;', $adminHtml);
});

// ===========================================================================
// Q09. CSRF и отсутствие гостевой cookie
// ===========================================================================
T::test('Q09', 'Изменения без CSRF отклоняются, состояние БД не меняется; без cookie — понятная 403', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $id = publish($jar, 'Цитата для Q09')['id'];

    $noToken = api_post($base, '/api/v1/quotes/', $jar, $csrf, ['body' => 'Без CSRF', 'submission_id' => next_uuid()], false);
    T::eq(403, $noToken['status']);
    T::eq('csrf_failed', $noToken['json']['code']);
    T::ok(isset($noToken['json']['message']));

    $wrong = http_call('POST', $base . '/api/v1/quotes/' . $id . '/like/', $jar, [
        'body' => json_encode(['liked' => true]),
        'headers' => ['Content-Type' => 'application/json', 'X-CSRF-Token' => str_repeat('0', 64)],
    ]);
    T::eq(403, $wrong['status']);
    T::eq('csrf_failed', $wrong['json']['code']);

    // Токен в теле JSON (без заголовка) принимается.
    $bodyToken = api_post($base, '/api/v1/quotes/' . $id . '/like/', $jar, $csrf, ['liked' => true, 'csrf_token' => $csrf], false);
    T::eq(200, $bodyToken['status']);
    T::eq(['liked' => true, 'count' => 1], $bodyToken['json']);

    // Без гостевой cookie (новая сессия, только CSRF) действия недоступны с объяснением.
    $jarNoGuest = new_jar();
    $loginPage = http_call('GET', $base . '/admin/', $jarNoGuest);
    $csrf2 = http_csrf($loginPage['body']);
    $noCookie = api_post($base, '/api/v1/quotes/', $jarNoGuest, $csrf2, ['body' => 'Без cookie', 'submission_id' => next_uuid()]);
    T::eq(403, $noCookie['status']);
    T::eq('guest_cookie_required', $noCookie['json']['code']);
    T::contains('cookie', mb_strtolower($noCookie['json']['message']));

    // Подделанная гостевая cookie не принимается.
    $fake = new_jar();
    guest_page($base, '/', $fake);
    $contents = (string) file_get_contents($fake);
    $contents = preg_replace('/quotes_guest\s+(\S+)/', 'quotes_guest deadbeef.' . str_repeat('0', 64), $contents);
    file_put_contents($fake, $contents);
    $fakeReq = http_call('GET', $base . '/', $fake);
    T::ok(preg_match('/quotes_guest\s+([0-9a-f]{64})\./', (string) file_get_contents($fake), $m) === 1, 'сервер выдал новую корректную cookie вместо поддельной');
    $csrf3 = http_csrf($fakeReq['body']);
    $resFake = api_post($base, '/api/v1/quotes/' . $id . '/like/', $fake, $csrf3, ['liked' => false]);
    T::eq(200, $resFake['status'], 'новый валидный гость может действовать');

    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM quotes')->fetchColumn(), ' unauthorized-запросы не создали цитат');
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id)->fetchColumn());
});

// ===========================================================================
// Q10. Адаптивность и доступность: статические проверки + ручная матрица
// ===========================================================================
T::test('Q10', 'Статические основы адаптивности/доступности: viewport, 17px, 44px, focus-visible, aria-pressed', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $id = publish($jar, 'Цитата для Q10')['id'];
    $page = http_call('GET', $base . '/q/' . $id . '/', $jar)['body'];
    T::contains('name="viewport" content="width=device-width, initial-scale=1"', $page);
    T::contains('aria-pressed="false"', $page);
    T::contains('aria-label="Нравится"', $page);
    $css = http_call('GET', $base . '/assets/styles.css', $jar)['body'];
    T::contains(':focus-visible', $css);
    T::contains('.skip-link', $css);
    T::contains('@media (max-width: 720px)', $css);
    T::contains('font-size: 1.0625rem', $css);
    T::contains('min-height: 44px', $css);
    T::contains('prefers-reduced-motion', $css);
    $js = http_call('GET', $base . '/assets/app.js', $jar)['body'];
    T::contains("quotes_scroll:", $js, 'восстановление позиции ленты');
    T::contains("aria-pressed", $js, 'состояние лайка обновляется для скринридеров');
    T::contains("showModal", $js, 'диалоги с Escape и возвратом фокуса');
});

// ===========================================================================
// Q12. Идемпотентность формы и конфликт UUID
// ===========================================================================
T::test('Q12', 'Дважды один UUID: одна запись и 200; изменённый текст с тем же UUID — 409', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $uuid = next_uuid();
    $payload = ['body' => 'Цитата Q12', 'source' => 'Источник', 'category' => 'Тест', 'submission_id' => $uuid];
    $first = api_post($base, '/api/v1/quotes/', $jar, $csrf, $payload);
    T::eq(201, $first['status']);
    T::eq(true, $first['json']['created']);
    T::eq('public', $first['json']['status']);
    T::ok(is_int($first['json']['id']));
    T::eq($base . '/q/' . $first['json']['id'] . '/', $first['json']['url'], 'url абсолютный и ведёт на карточку');

    $second = api_post($base, '/api/v1/quotes/', $jar, $csrf, $payload);
    T::eq(200, $second['status']);
    T::eq(false, $second['json']['created']);
    T::eq($first['json']['id'], $second['json']['id']);
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM quotes')->fetchColumn());
    $cards = substr_count(http_call('GET', $base . '/', $jar)['body'], 'data-quote-card');
    T::eq(1, $cards, 'одна видимая запись');

    $changed = api_post($base, '/api/v1/quotes/', $jar, $csrf, array_merge($payload, ['body' => 'Изменённый текст']));
    T::eq(409, $changed['status']);
    T::eq('submission_conflict', $changed['json']['code']);
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM quotes')->fetchColumn());

    // Тот же UUID с изменённой категорией — тоже конфликт.
    $changedCat = api_post($base, '/api/v1/quotes/', $jar, $csrf, array_merge($payload, ['category' => 'Другая']));
    T::eq(409, $changedCat['status']);

    // Валидация 400 с fields.
    $bad = api_post($base, '/api/v1/quotes/', $jar, $csrf, ['body' => '', 'source' => str_repeat('x', 121), 'submission_id' => $uuid . 'x']);
    T::eq(400, $bad['status']);
    T::eq('validation_error', $bad['json']['code']);
    T::ok(isset($bad['json']['fields']['body'], $bad['json']['fields']['source'], $bad['json']['fields']['submission_id']));
});

// ===========================================================================
// Q13. Жалобы: A пять раз, затем B, C, D — четыре голоса
// ===========================================================================
T::test('Q13', 'A жалуется 5 раз, затем B, C, D по разу: 4 голоса, запись публична', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $id = publish($jar, 'Цитата для Q13')['id'];
    [$jarA, $csrfA] = guest_with_csrf();
    $acceptedA = [];
    for ($i = 0; $i < 5; $i++) {
        $res = report_as($jarA, $csrfA, $id, 'spam');
        T::eq(200, $res['status']);
        $acceptedA[] = $res['json']['accepted'];
        T::eq(false, $res['json']['hidden']);
        T::ok(!array_key_exists('guest_hash', $res['json']), 'ответ без личных данных');
    }
    T::eq([true, false, false, false, false], $acceptedA, 'один голос браузера за раунд');
    foreach (['B', 'C', 'D'] as $who) {
        [$j, $c] = guest_with_csrf();
        $res = report_as($j, $c, $id, 'abuse');
        T::eq(200, $res['status']);
        T::eq(true, $res['json']['accepted']);
        T::eq(false, $res['json']['hidden']);
    }
    T::eq(4, (int) db()->query('SELECT COUNT(*) FROM reports WHERE quote = ' . $id . ' AND round = 1')->fetchColumn());
    T::eq('public', db()->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());
    T::contains('data-quote-id="' . $id . '"', http_call('GET', $base . '/', $jarA)['body']);
    $reasons = db()->query('SELECT DISTINCT reason FROM reports WHERE quote = ' . $id)->fetchAll(PDO::FETCH_COLUMN);
    sort($reasons);
    T::eq(['abuse', 'spam'], $reasons);
});

// ===========================================================================
// Q14. E и F одновременно после четырёх голосов
// ===========================================================================
T::test('Q14', 'E и F одновременно жалуются после Q13: ровно 5 учтённых, один переход в review, исчезновение отовсюду', function () use ($base): void {
    reset_state();
    [$jarAuthor, $csrfAuthor] = guest_with_csrf();
    $id = publish($jarAuthor, 'Уникальная цитата для Q14', ['category' => 'Проверка'])['id'];
    for ($i = 0; $i < 4; $i++) {
        [$j, $c] = guest_with_csrf();
        $res = report_as($j, $c, $id, 'spam');
        T::eq(true, $res['json']['accepted']);
        T::eq(false, $res['json']['hidden']);
    }

    [$jarE, $csrfE] = guest_with_csrf();
    [$jarF, $csrfF] = guest_with_csrf();
    $results = http_parallel([
        [
            'method' => 'POST',
            'url' => $base . '/api/v1/quotes/' . $id . '/report/',
            'jar' => $jarE,
            'readonly_jar' => true,
            'body' => json_encode(['reason' => 'spam']),
            'headers' => ['Content-Type' => 'application/json', 'X-CSRF-Token' => $csrfE],
        ],
        [
            'method' => 'POST',
            'url' => $base . '/api/v1/quotes/' . $id . '/report/',
            'jar' => $jarF,
            'readonly_jar' => true,
            'body' => json_encode(['reason' => 'other']),
            'headers' => ['Content-Type' => 'application/json', 'X-CSRF-Token' => $csrfF],
        ],
    ]);
    $statuses = array_map(static fn (array $r): int => $r['status'], $results);
    sort($statuses);
    T::eq([200, 404], $statuses, 'один голос принят, второй опоздал: ' . json_encode(array_column($results, 'status')));
    $ok = $results[0]['status'] === 200 ? $results[0] : $results[1];
    $late = $results[0]['status'] === 404 ? $results[0] : $results[1];
    T::eq(['accepted' => true, 'hidden' => true], $ok['json']);
    T::eq('not_found', $late['json']['code']);

    T::eq(5, (int) db()->query('SELECT COUNT(*) FROM reports WHERE quote = ' . $id . ' AND round = 1')->fetchColumn());
    T::eq('review', db()->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM quotes WHERE id = ' . $id . ' AND round = 1')->fetchColumn(), 'ровно один переход, раунд не изменился');

    $needle = 'data-quote-id="' . $id . '"';
    T::notContains($needle, http_call('GET', $base . '/', $jarAuthor)['body'], 'нет в Новых');
    T::notContains($needle, http_call('GET', $base . '/best/', $jarAuthor)['body'], 'нет в Лучших');
    T::notContains($needle, http_call('GET', $base . '/search/?q=' . rawurlencode('Уникальная цитата для Q14'), $jarAuthor)['body'], 'нет в поиске');
    T::notContains($needle, http_call('GET', $base . '/?category=' . rawurlencode('проверка'), $jarAuthor)['body'], 'нет в фильтре категории');
    T::notContains('Проверка', http_call('GET', $base . '/', $jarAuthor)['body'], 'пустая категория не показывается в чипсах');
    $random = http_call('GET', $base . '/random/', $jarAuthor);
    T::eq(200, $random['status'], 'random не редиректит на скрытую');
    T::eq(404, http_call('GET', $base . '/q/' . $id . '/', $jarAuthor)['status']);
    T::eq(404, like_as($jarAuthor, $csrfAuthor, $id, true)['status']);
    T::eq(404, report_as($jarAuthor, $csrfAuthor, $id, 'spam')['status']);

    // В админке запись в review с 5 жалобами.
    create_admin_cli('moderator', 'strong-pass-1');
    [$adminHtml] = admin_login(new_jar(), 'moderator', 'strong-pass-1');
    T::contains('Уникальная цитата для Q14', $adminHtml);
    T::contains('id="quote-' . $id . '"', $adminHtml);
});

// ===========================================================================
// Q15. Восстановить и пожаловаться один раз
// ===========================================================================
T::test('Q15', 'Восстановление: тот же ID, лайки, исходная дата; новый раунд; старые жалобы доступны в админке', function () use ($base): void {
    reset_state();
    [$jarLiker, $csrfLiker] = guest_with_csrf();
    $id = publish($jarLiker, 'Цитата для Q15', ['source' => 'Источник Q15', 'category' => 'Кино'])['id'];
    like_as($jarLiker, $csrfLiker, $id, true);
    [$jarLiker2, $csrfLiker2] = guest_with_csrf();
    like_as($jarLiker2, $csrfLiker2, $id, true);
    $before = find_quote_by_body('Цитата для Q15');
    for ($i = 0; $i < 5; $i++) {
        [$j, $c] = guest_with_csrf();
        report_as($j, $c, $id, 'spam');
    }
    T::eq('review', db()->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());

    create_admin_cli('moderator', 'strong-pass-1');
    $jarAdmin = new_jar();
    [$adminHtml, $adminCsrf] = admin_login($jarAdmin, 'moderator', 'strong-pass-1');
    T::contains('Цитата для Q15', $adminHtml);
    T::contains('Жалобы текущего раунда (5)', $adminHtml);
    T::contains('Спам или реклама', $adminHtml);

    // Конфликт ожидаемой версии не меняет состояние и показывает сообщение.
    $stale = http_call('POST', $base . '/admin/decisions/', $jarAdmin, [
        'form' => decision_form($adminCsrf, $id, 'review', 99, 'restore', 'Устаревшая вкладка'),
    ]);
    T::eq(409, $stale['status']);
    T::contains('обновите страницу', mb_strtolower(stale_body($stale)));
    T::eq(0, (int) db()->query('SELECT COUNT(*) FROM decisions')->fetchColumn());

    // Заметка обязательна.
    $noNote = http_call('POST', $base . '/admin/decisions/', $jarAdmin, [
        'form' => decision_form($adminCsrf, $id, 'review', 1, 'restore', '   '),
    ]);
    T::eq(400, $noNote['status']);
    T::eq(0, (int) db()->query('SELECT COUNT(*) FROM decisions')->fetchColumn());

    $restore = http_call('POST', $base . '/admin/decisions/', $jarAdmin, [
        'form' => decision_form($adminCsrf, $id, 'review', 1, 'restore', 'Проверено вручную'),
    ]);
    T::eq(303, $restore['status']);
    $location = $restore['headers']['location'] ?? '';
    T::contains('/admin/?', $location);
    T::contains('notice=restored', $location);
    T::contains('id=' . $id, $location);

    $after = find_quote_by_body('Цитата для Q15');
    T::eq((int) $before['id'], (int) $after['id']);
    T::eq('public', $after['status']);
    T::eq(2, (int) $after['round']);
    T::eq($before['published_at'], $after['published_at'], 'исходная дата сохранена');
    T::eq(2, (int) db()->query('SELECT COUNT(*) FROM likes WHERE quote = ' . $id)->fetchColumn(), 'лайки сохранены');
    $decision = db()->query('SELECT * FROM decisions WHERE quote = ' . $id)->fetch();
    T::eq('review', $decision['before_status']);
    T::eq('public', $decision['after_status']);
    T::eq(1, (int) $decision['round']);
    T::eq('Проверено вручную', $decision['note']);
    $actor = db()->query('SELECT login FROM admins WHERE id = ' . (int) $decision['actor'])->fetchColumn();
    T::eq('moderator', $actor);
    T::eq(5, (int) db()->query('SELECT COUNT(*) FROM reports WHERE quote = ' . $id . ' AND round = 1')->fetchColumn(), 'старые жалобы сохранены');

    $adminAfter = http_call('GET', $base . $location, $jarAdmin);
    T::eq(200, $adminAfter['status']);
    T::contains('Цитата восстановлена и опубликована', $adminAfter['body'], 'уведомление об успехе');
    T::notContains('id="quote-' . $id . '"', http_call('GET', $base . '/admin/?filter=review', $jarAdmin)['body'], 'восстановленная запись ушла из review');
    // История решений и старые жалобы (раунд 1) видны в фильтре «Все» после восстановления.
    $detailsFilter = http_call('GET', $base . '/admin/?filter=all&id=' . $id, $jarAdmin);
    T::eq(200, $detailsFilter['status']);
    T::contains('Цитата для Q15', $detailsFilter['body']);
    T::contains('Проверено вручную', $detailsFilter['body'], 'история решений доступна');
    T::contains('moderator', $detailsFilter['body'], 'автор решения виден');
    T::contains('Жалобы прошлых раундов (5)', $detailsFilter['body'], 'жалобы старого раунда доступны');
    T::contains('Раунд 1', $detailsFilter['body']);

    // Один голос нового раунда.
    $feed = http_call('GET', $base . '/', $jarLiker);
    T::contains('data-quote-id="' . $id . '"', $feed['body']);
    $likeState = http_call('GET', $base . '/q/' . $id . '/', $jarLiker)['body'];
    T::matches('/data-like="' . $id . '"[^>]*aria-pressed="true"/', $likeState);
    [, $csrfNew] = guest_page($base, '/', $jarLiker);
    $late = report_as($jarLiker, $csrfNew, $id, 'spam');
    T::eq(200, $late['status']);
    T::eq(true, $late['json']['accepted']);
    T::eq(false, $late['json']['hidden']);
    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM reports WHERE quote = ' . $id . ' AND round = 2')->fetchColumn());
    T::eq('public', db()->query('SELECT status FROM quotes WHERE id = ' . $id)->fetchColumn());
});

function stale_body(array $res): string
{
    return $res['body'];
}

// ===========================================================================
// Q16. Два администратора одновременно
// ===========================================================================
T::test('Q16', 'Два администратора одновременно принимают разные решения: одно решение, второй получает 409', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $id = publish($jar, 'Цитата для Q16')['id'];
    for ($i = 0; $i < 5; $i++) {
        [$j, $c] = guest_with_csrf();
        report_as($j, $c, $id, 'spam');
    }
    create_admin_cli('moderator1', 'strong-pass-1');
    create_admin_cli('moderator2', 'strong-pass-2');
    $jar1 = new_jar();
    $jar2 = new_jar();
    [$html1, $csrf1] = admin_login($jar1, 'moderator1', 'strong-pass-1');
    [$html2, $csrf2] = admin_login($jar2, 'moderator2', 'strong-pass-2');
    T::contains('id="quote-' . $id . '"', $html1);
    T::contains('id="quote-' . $id . '"', $html2);

    $results = http_parallel([
        [
            'method' => 'POST',
            'url' => $base . '/admin/decisions/',
            'jar' => $jar1,
            'readonly_jar' => true,
            'form' => decision_form($csrf1, $id, 'review', 1, 'restore', 'Восстановить (админ 1)'),
        ],
        [
            'method' => 'POST',
            'url' => $base . '/admin/decisions/',
            'jar' => $jar2,
            'readonly_jar' => true,
            'form' => decision_form($csrf2, $id, 'review', 1, 'reject', 'Оставить скрытой (админ 2)'),
        ],
    ]);
    $statuses = array_map(static fn (array $r): int => $r['status'], $results);
    sort($statuses);
    T::eq([303, 409], $statuses, 'ровно один успех и один конфликт: ' . json_encode($statuses));
    $winnerIndex = $results[0]['status'] === 303 ? 0 : 1;
    $loserIndex = 1 - $winnerIndex;
    T::contains('обновите страницу', mb_strtolower($results[$loserIndex]['body']), 'второму показан конфликт');
    T::contains('Обновите страницу', $results[$loserIndex]['body']);

    T::eq(1, (int) db()->query('SELECT COUNT(*) FROM decisions WHERE quote = ' . $id)->fetchColumn(), 'одно решение');
    $decision = db()->query('SELECT * FROM decisions WHERE quote = ' . $id)->fetch();
    $quote = db()->query('SELECT * FROM quotes WHERE id = ' . $id)->fetch();
    if ($winnerIndex === 0) {
        T::eq('public', $quote['status']);
        T::eq(2, (int) $quote['round']);
        T::eq('public', $decision['after_status']);
        T::eq('moderator1', db()->query('SELECT login FROM admins WHERE id = ' . (int) $decision['actor'])->fetchColumn());
    } else {
        T::eq('hidden', $quote['status']);
        T::eq(1, (int) $quote['round']);
        T::eq('hidden', $decision['after_status']);
        T::eq('moderator2', db()->query('SELECT login FROM admins WHERE id = ' . (int) $decision['actor'])->fetchColumn());
    }
    // Проигравший обновляет страницу и видит актуальное состояние.
    $loserJar = $loserIndex === 0 ? $jar1 : $jar2;
    $fresh = http_call('GET', $base . '/admin/?filter=all', $loserJar);
    T::eq(200, $fresh['status']);
    T::contains('Цитата для Q16', $fresh['body']);
});

// ===========================================================================
// Q17. Поиск источника, Лучшие при равенстве, случайная при одной публичной
// ===========================================================================
T::test('Q17', 'Поиск «ПУШКИН», Лучшие при равенстве лайков, случайная при одной публичной', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $q1 = publish($jar, 'Первая цитата', ['source' => 'А. С. Пушкин', 'category' => 'Классика'])['id'];
    $q2 = publish($jar, 'Вторая цитата', ['source' => 'пушкин', 'category' => 'Поэзия'])['id'];
    $q3 = publish($jar, 'Третья цитата', ['source' => 'Другой автор'])['id'];
    // Лимит гостя — 3 публикации за окно, поэтому четвёртую публикует другой браузер.
    [$jarSecond, $csrfSecond] = guest_with_csrf();
    $q4 = publish($jarSecond, 'Четвёртая цитата 100% _', ['source' => 'Заметки'])['id'];

    // Поиск по источнику в другом регистре.
    $search = http_call('GET', $base . '/search/?q=' . rawurlencode('ПУШКИН'), $jar)['body'];
    T::contains('data-quote-id="' . $q1 . '"', $search);
    T::contains('data-quote-id="' . $q2 . '"', $search);
    T::notContains('data-quote-id="' . $q3 . '"', $search);
    T::notContains('data-quote-id="' . $q4 . '"', $search);
    // Буквальные % и _.
    $pct = http_call('GET', $base . '/search/?q=' . rawurlencode('%'), $jar)['body'];
    T::contains('data-quote-id="' . $q4 . '"', $pct);
    T::notContains('data-quote-id="' . $q1 . '"', $pct);
    $underscore = http_call('GET', $base . '/search/?q=' . rawurlencode('_'), $jar)['body'];
    T::contains('data-quote-id="' . $q4 . '"', $underscore);
    // Пустой запрос — подсказка.
    $empty = http_call('GET', $base . '/search/?q=', $jar)['body'];
    T::contains('Введите поисковый запрос', $empty);
    T::contains('категорию можно выбрать в фильтре', $empty);
    // Сброс и категория в поиске.
    $catSearch = http_call('GET', $base . '/search/?q=' . rawurlencode('пушкин') . '&category=' . rawurlencode('классика'), $jar)['body'];
    T::contains('data-quote-id="' . $q1 . '"', $catSearch);
    T::notContains('data-quote-id="' . $q2 . '"', $catSearch);

    // Лучшие: при равенстве лайков (0) сначала новые.
    $best = http_call('GET', $base . '/best/', $jar)['body'];
    $pos4 = strpos($best, 'data-quote-id="' . $q4 . '"');
    $pos3 = strpos($best, 'data-quote-id="' . $q3 . '"');
    $pos2 = strpos($best, 'data-quote-id="' . $q2 . '"');
    $pos1 = strpos($best, 'data-quote-id="' . $q1 . '"');
    T::ok($pos4 !== false && $pos3 !== false && $pos2 !== false && $pos1 !== false);
    T::ok($pos4 < $pos3 && $pos3 < $pos2 && $pos2 < $pos1, 'порядок при равенстве лайков: новые выше');
    // Меняем число лайков: q1 получает 2, q3 получает 1.
    [$jL1, $cL1] = guest_with_csrf();
    [$jL2, $cL2] = guest_with_csrf();
    like_as($jL1, $cL1, $q1, true);
    like_as($jL2, $cL2, $q1, true);
    like_as($jL1, $cL1, $q3, true);
    $best2 = http_call('GET', $base . '/best/', $jar)['body'];
    $positions = [];
    foreach ([$q1, $q3, $q4, $q2] as $qid) {
        $positions[$qid] = strpos($best2, 'data-quote-id="' . $qid . '"');
    }
    T::ok($positions[$q1] < $positions[$q3] && $positions[$q3] < $positions[$q4] && $positions[$q4] < $positions[$q2], 'лайки важнее новизны');

    // Случайная при одной публичной.
    db()->exec("UPDATE quotes SET status = 'hidden' WHERE id <> " . $q2);
    $random = http_call('GET', $base . '/random/', $jar);
    T::eq(302, $random['status']);
    T::eq('/q/' . $q2 . '/', $random['headers']['location'] ?? '');

    // «Показать ещё» сохраняет фильтр категории и поиск (20 записей на страницу).
    reset_state();
    // Лимит гостя — 3 публикации; 22 цитаты публикуем с восьми браузеров (IP-лимит в тестах 100).
    $publisherJar = null;
    for ($i = 1; $i <= 22; $i++) {
        if ($i % 3 === 1) {
            [$publisherJar] = guest_with_csrf();
        }
        publish($publisherJar, 'Много цитат ' . $i, ['category' => $i <= 21 ? 'Много' : 'Другая']);
    }
    [$j2] = guest_with_csrf();
    $firstPage = http_call('GET', $base . '/?category=' . rawurlencode('много'), $j2)['body'];
    T::eq(20, substr_count($firstPage, 'data-quote-card'));
    T::contains('data-load-more', $firstPage);
    T::contains('category=', $firstPage);
    T::contains('page=2', $firstPage);
    $partial = http_call('GET', $base . '/?category=' . rawurlencode('много') . '&page=2', $j2, ['headers' => ['X-Partial' => '1']]);
    T::eq(200, $partial['status']);
    T::eq(1, substr_count($partial['body'], 'data-quote-card'), 'вторая страница содержит 21-ю цитату категории');
    T::contains('Много цитат 1<', $partial['body']);
    T::notContains('Много цитат 22', $partial['body']);
});

// ===========================================================================
// Q18. Четвёртая цитата за 10 минут
// ===========================================================================
T::test('Q18', 'Четвёртая публикация за 10 минут — 429 с Retry-After; данные не созданы; сброс окна — в S07', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    for ($i = 1; $i <= 3; $i++) {
        $res = api_post($base, '/api/v1/quotes/', $jar, $csrf, [
            'body' => 'Цитата Q18 №' . $i, 'submission_id' => next_uuid(),
        ]);
        T::eq(201, $res['status']);
    }
    $fourth = api_post($base, '/api/v1/quotes/', $jar, $csrf, [
        'body' => 'Четвёртая цитата Q18', 'submission_id' => next_uuid(),
    ]);
    T::eq(429, $fourth['status']);
    T::eq('rate_limited', $fourth['json']['code']);
    T::ok(isset($fourth['json']['retry_after']) && $fourth['json']['retry_after'] > 0);
    T::eq((string) $fourth['json']['retry_after'], $fourth['headers']['retry-after'] ?? '');
    T::contains('Попробуйте позже', $fourth['json']['message']);
    T::eq(3, (int) db()->query('SELECT COUNT(*) FROM quotes')->fetchColumn(), 'отказ не создал запись');
    // Текст не потерян на сервере: повтор с тем же UUID после сброса окна создаст запись (S07).
    // Другой гость с того же IP не заблокирован (IP-лимит 10).
    [$jar2, $csrf2] = guest_with_csrf();
    T::eq(201, api_post($base, '/api/v1/quotes/', $jar2, $csrf2, ['body' => 'Другой гость', 'submission_id' => next_uuid()])['status']);
});

// ===========================================================================
// Q19. Кнопка «Скопировать» — текст цитаты в data-copy-text
// ===========================================================================
T::test('Q19', 'Кнопка «Скопировать» в ленте и на странице цитаты содержит экранированный текст с переносами', function () use ($base): void {
    reset_state();
    [$jar] = guest_with_csrf();
    $body = "Первая строка\nВторая \"кавычка\" & <b>тег</b>";
    $id = publish($jar, $body, ['source' => 'Источник'])['id'];
    $expected = 'data-copy-text="Первая строка' . "\n"
        . 'Вторая &quot;кавычка&quot; &amp; &lt;b&gt;тег&lt;/b&gt;"';

    $feed = http_call('GET', $base . '/', $jar)['body'];
    T::contains($expected, $feed, 'текст цитаты в атрибуте кнопки ленты');
    T::contains('Скопировать', $feed);
    T::contains('data-copy="/q/' . $id . '/"', $feed, 'кнопка «Ссылка» сохранена');

    $quote = http_call('GET', $base . '/q/' . $id . '/', $jar)['body'];
    T::contains($expected, $quote, 'текст цитаты в атрибуте кнопки на странице цитаты');
    T::contains('Скопировать', $quote);
    T::contains('data-copy="/q/' . $id . '/"', $quote, 'кнопка «Ссылка» сохранена');
});

// ===========================================================================
// H. HTTP-гигиена: healthz, 404, заголовки, вход/выход, смена админа
// ===========================================================================
T::test('H01', 'healthz, 404, security-заголовки, статика, отсутствие утечек', function () use ($base): void {
    reset_state();
    $health = http_call('GET', $base . '/healthz/');
    T::eq(200, $health['status']);
    T::eq(['status' => 'ok', 'db' => 'ok'], $health['json']);

    $notFound = http_call('GET', $base . '/nope/');
    T::eq(404, $notFound['status']);
    T::contains('text/html', $notFound['headers']['content-type'] ?? '');

    $apiNotFound = api_post($base, '/api/v1/unknown/', new_jar(), '', []);
    T::ok(in_array($apiNotFound['status'], [403, 404], true));

    $page = http_call('GET', $base . '/', new_jar());
    T::contains("default-src 'self'", $page['headers']['content-security-policy'] ?? '');
    T::eq('nosniff', $page['headers']['x-content-type-options'] ?? '');
    T::eq('DENY', $page['headers']['x-frame-options'] ?? '');
    T::contains('no-store', $page['headers']['cache-control'] ?? '');
    T::eq('strict-origin-when-cross-origin', $page['headers']['referrer-policy'] ?? '');
    T::ok(!isset($page['headers']['x-powered-by']), 'PHP не раскрывает версию');

    foreach (['/assets/styles.css', '/assets/app.js', '/assets/admin.js', '/assets/favicon.svg', '/assets/favicon.ico', '/assets/favicon-32.png', '/assets/favicon-192.png', '/assets/apple-touch-icon.png', '/assets/site.webmanifest'] as $asset) {
        $r = http_call('GET', $base . $asset);
        T::eq(200, $r['status'], 'статика ' . $asset);
        T::ok(strlen($r['body']) > 50, 'непустой ' . $asset);
    }
});

T::test('H02', 'Админка: вход, смена сессии, права на каждом запросе, выход закрывает доступ', function () use ($base): void {
    reset_state();
    create_admin_cli('moderator', 'strong-pass-1');
    $jar = new_jar();
    $loginPage = http_call('GET', $base . '/admin/', $jar);
    T::eq(200, $loginPage['status']);
    T::contains('action="/admin/login/"', $loginPage['body']);
    $sidBefore = null;
    foreach (file($jar) ?: [] as $line) {
        if (str_contains($line, 'quotes_sid')) {
            $sidBefore = trim(explode("\t", $line)[6] ?? '');
        }
    }

    // Неверный пароль не пускает.
    $csrf = http_csrf($loginPage['body']);
    $bad = http_call('POST', $base . '/admin/login/', $jar, ['form' => ['_csrf' => $csrf, 'login' => 'moderator', 'password' => 'wrong-pass']]);
    T::eq(401, $bad['status']);
    T::contains('Неверный логин или пароль', $bad['body']);
    T::contains('action="/admin/login/"', $bad['body']);
    T::eq(403, http_call('POST', $base . '/admin/login/', $jar, ['form' => ['login' => 'moderator', 'password' => 'strong-pass-1']])['status'], 'вход без CSRF запрещён');

    // Успешный вход: 303 и новая сессия.
    [$html, $adminCsrf] = admin_login($jar, 'moderator', 'strong-pass-1');
    $sidAfter = null;
    foreach (file($jar) ?: [] as $line) {
        if (str_contains($line, 'quotes_sid')) {
            $sidAfter = trim(explode("\t", $line)[6] ?? '');
        }
    }
    T::ok($sidAfter !== null && $sidAfter !== '' && $sidAfter !== $sidBefore, 'ID сессии сменён после входа');
    T::notContains('strong-pass-1', $html);

    // Выход: нужен CSRF, затем доступ закрыт.
    T::eq(403, http_call('POST', $base . '/admin/logout/', $jar, ['form' => []])['status'], 'выход без CSRF запрещён');
    $logout = http_call('POST', $base . '/admin/logout/', $jar, ['form' => ['_csrf' => $adminCsrf]]);
    T::eq(303, $logout['status']);
    $after = http_call('GET', $base . '/admin/', $jar);
    T::contains('action="/admin/login/"', $after['body'], 'после выхода снова форма входа');

    // Деактивированный администратор теряет доступ немедленно.
    create_admin_cli('moderator', 'strong-pass-1');
    $jar2 = new_jar();
    [, $csrf2] = admin_login($jar2, 'moderator', 'strong-pass-1');
    db()->exec("UPDATE admins SET active = 0 WHERE login = 'moderator'");
    $page = http_call('GET', $base . '/admin/', $jar2);
    T::contains('action="/admin/login/"', $page['body'], 'неактивный админ не видит панель');
    $dec = http_call('POST', $base . '/admin/decisions/', $jar2, ['form' => decision_form($csrf2, 1, 'public', 1, 'hide', 'Попытка')]);
    T::eq(403, $dec['status']);
});

T::test('H03', 'API: 404/405, некорректный JSON, строгий liked, Retry-After', function () use ($base): void {
    reset_state();
    [$jar, $csrf] = guest_with_csrf();
    $id = publish($jar, 'Цитата для H03')['id'];
    T::eq(405, http_call('GET', $base . '/api/v1/quotes/', $jar)['status']);
    T::eq(404, api_post($base, '/api/v1/quotes/99999/like/', $jar, $csrf, ['liked' => true])['status']);
    $badJson = http_call('POST', $base . '/api/v1/quotes/' . $id . '/like/', $jar, [
        'body' => '{bad',
        'headers' => ['Content-Type' => 'application/json', 'X-CSRF-Token' => $csrf],
    ]);
    T::eq(400, $badJson['status']);
    T::eq('invalid_json', $badJson['json']['code']);
    $badBool = like_as($jar, $csrf, $id, 1);
    T::eq(400, $badBool['status']);
    T::eq('validation_error', $badBool['json']['code']);
    T::ok(isset($badBool['json']['fields']['liked']));
    $badReason = report_as($jar, $csrf, $id, 'nonsense');
    T::eq(400, $badReason['status']);
    T::ok(isset($badReason['json']['fields']['reason']));
    // Category и source в API сохраняются и возвращаются в HTML.
    $pub = publish($jar, 'С категорией', ['source' => 'Источник H03', 'category' => '  Наука   и техника ']);
    $quote = http_call('GET', $base . '/q/' . $pub['id'] . '/', $jar)['body'];
    T::contains('Наука и техника', $quote);
    T::contains('— Источник H03', $quote);
});

test_rmdir($tmpDir);
exit(T::summary('http/QA tests'));
