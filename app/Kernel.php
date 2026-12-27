<?php

declare(strict_types=1);

namespace Quotes;

use PDOException;
use RuntimeException;
use Throwable;

final class Kernel
{
    private const SEARCH_MAX = 120;
    private const PAGE_SIZE = 20;

    public function __construct(private readonly App $app)
    {
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (HttpException $e) {
            $response = $this->renderHttpException($e, $request);
        } catch (PDOException $e) {
            $this->logError($e);
            if ($this->isBusy($e)) {
                $headers = ['Retry-After' => '2'];
                $response = $this->renderServerProblem(
                    $request,
                    503,
                    'Сервис временно недоступен. Попробуйте через несколько секунд.',
                    'service_unavailable',
                    $headers,
                );
            } else {
                $response = $this->renderServerProblem($request, 500, 'Внутренняя ошибка сервера.', 'server_error');
            }
        } catch (Throwable $e) {
            $this->logError($e);
            $response = $this->renderServerProblem($request, 500, 'Внутренняя ошибка сервера.', 'server_error');
        }

        return $this->withSecurityHeaders($response, $request);
    }

    private function dispatch(Request $request): Response
    {
        $path = $request->path;
        $method = $request->method;

        if (($path === '/healthz/' || $path === '/healthz') && $method === 'GET') {
            return $this->health();
        }
        if (str_starts_with($path, '/api/')) {
            return $this->handleApi($request);
        }
        if ($method === 'GET') {
            return $this->handleGet($request);
        }
        if ($method === 'POST') {
            return $this->handlePost($request);
        }

        throw new HttpException(405, 'method_not_allowed', 'Метод не поддерживается.', [], ['Allow' => 'GET, POST']);
    }

    private function health(): Response
    {
        try {
            $this->app->pdo->query('SELECT 1');
            $migrations = (int) $this->app->pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
            if ($migrations < 1) {
                throw new RuntimeException('Миграции не применены.');
            }
        } catch (Throwable $e) {
            return Response::json(['status' => 'error', 'db' => 'unavailable'], 503, ['Retry-After' => '5']);
        }
        return Response::json(['status' => 'ok', 'db' => 'ok'], 200);
    }

    private function handleGet(Request $request): Response
    {
        $path = $request->path;

        if ($path === '/admin/' || $path === '/admin') {
            return $this->adminGet($request);
        }
        if ($path === '/random/' || $path === '/random') {
            return $this->randomPage($request);
        }
        if (preg_match('#^/q/([1-9][0-9]*)/?$#', $path, $m)) {
            return $this->quotePage($request, (int) $m[1]);
        }
        if ($path === '/' || $path === '/index.php') {
            return $this->feed($request, 'new');
        }
        if ($path === '/best/' || $path === '/best') {
            return $this->feed($request, 'best');
        }
        if ($path === '/search/' || $path === '/search') {
            return $this->feed($request, 'search');
        }

        throw new NotFoundException('Страница не найдена.');
    }

    private function handlePost(Request $request): Response
    {
        $path = $request->path;
        if ($path === '/admin/login/' || $path === '/admin/login') {
            return $this->adminLogin($request);
        }
        if ($path === '/admin/logout/' || $path === '/admin/logout') {
            return $this->adminLogout($request);
        }
        if ($path === '/admin/decisions/' || $path === '/admin/decisions') {
            return $this->adminDecision($request);
        }
        throw new NotFoundException('Страница не найдена.');
    }

    // ---------------------------------------------------------------------
    // Публичные страницы
    // ---------------------------------------------------------------------

    /**
     * @return array{0: string, 1: ?string, 2: string} [CSRF-токен, значение новой гостевой cookie или null, guest id]
     */
    private function publicContext(Request $request): array
    {
        $this->startSession($request);
        $csrf = (string) ($_SESSION['csrf_token'] ?? '');
        $this->closeSession();

        $guestId = $this->app->guest->parse($request->cookie(GuestIdentity::COOKIE));
        if ($guestId === null) {
            $guestId = $this->app->guest->newId();
            return [$csrf, $this->app->guest->cookieValue($guestId), $guestId];
        }
        return [$csrf, null, $guestId];
    }

    private function attachGuestCookie(Response $response, ?string $newCookie, Request $request): Response
    {
        if ($newCookie !== null) {
            $response->withCookie(
                GuestIdentity::COOKIE,
                $newCookie,
                time() + GuestIdentity::TTL,
                GuestIdentity::TTL,
                $this->cookieSecure($request),
            );
        }
        return $response;
    }

    private function feed(Request $request, string $mode): Response
    {
        [$csrf, $newGuest, $guestId] = $this->publicContext($request);
        $guestHash = $this->app->guest->hash($guestId);

        $path = $mode === 'new' ? '/' : ($mode === 'best' ? '/best/' : '/search/');
        $categoryFold = $this->app->quotes->foldCategoryParam($request->queryString('category'));

        $q = '';
        $searchFold = '';
        if ($mode === 'search') {
            $q = $this->normalizeSearchQuery($request->queryString('q'));
            $searchFold = $this->app->quotes->foldSearchQuery($q);
        }
        $searchHint = $mode === 'search' && $searchFold === '';

        $maxPage = max(1, $this->app->config->int('FEED_MAX_PAGE', 50));
        $page = $this->parsePage($request->query('page'), $maxPage);

        if ($request->isPartial()) {
            $page = max(2, $page);
            $offset = ($page - 1) * self::PAGE_SIZE;
            $result = $searchHint
                ? ['items' => [], 'has_more' => false]
                : $this->app->quotes->feed($mode, $categoryFold, $searchFold, self::PAGE_SIZE, $offset, $guestHash);
            $hasMore = $result['has_more'] && $page < $maxPage;
            $nextUrl = url_with($path, $this->pageParams($categoryFold, $q, $mode, $page + 1));
            $html = $this->app->view->partial('partials/feed_partial.php', [
                'items' => $result['items'],
                'hasMore' => $hasMore,
                'nextUrl' => $nextUrl,
            ]);
            $response = Response::html($html);
            return $this->attachGuestCookie($response, $newGuest, $request);
        }

        $limit = $page * self::PAGE_SIZE;
        $result = $searchHint
            ? ['items' => [], 'has_more' => false]
            : $this->app->quotes->feed($mode, $categoryFold, $searchFold, $limit, 0, $guestHash);
        $hasMore = $result['has_more'] && $page < $maxPage;
        $nextUrl = url_with($path, $this->pageParams($categoryFold, $q, $mode, $page + 1));

        $categories = $this->app->quotes->categories();
        $activeCategoryLabel = $categoryFold;
        foreach ($categories as $category) {
            if ($category['fold'] === $categoryFold) {
                $activeCategoryLabel = $category['name'];
                break;
            }
        }

        $titles = [
            'new' => 'Quotes — новые цитаты',
            'best' => 'Лучшие цитаты — Quotes',
            'search' => $q !== '' ? 'Поиск: ' . $q . ' — Quotes' : 'Поиск — Quotes',
        ];

        $html = $this->app->view->page('feed.php', [
            'csrf' => $csrf,
            'title' => $titles[$mode],
            'description' => 'Quotes — короткие цитаты, истории и высказывания. Ставьте отметки «Нравится» и делитесь понравившимися записями.',
            'page' => 'feed',
            'isAdmin' => false,
            'publicChrome' => true,
            'mode' => $mode,
            'path' => $path,
            'q' => $q,
            'searchFold' => $searchFold,
            'searchHint' => $searchHint,
            'categoryFold' => $categoryFold,
            'activeCategoryLabel' => $activeCategoryLabel,
            'categories' => $categories,
            'items' => $result['items'],
            'page' => $page,
            'hasMore' => $hasMore,
            'nextUrl' => $nextUrl,
        ]);

        $response = Response::html($html);
        return $this->attachGuestCookie($response, $newGuest, $request);
    }

    /**
     * @return array<string, mixed>
     */
    private function pageParams(string $categoryFold, string $q, string $mode, int $page): array
    {
        $params = [];
        if ($categoryFold !== '') {
            $params['category'] = $categoryFold;
        }
        if ($mode === 'search' && $q !== '') {
            $params['q'] = $q;
        }
        if ($page > 1) {
            $params['page'] = $page;
        }
        return $params;
    }

    private function normalizeSearchQuery(string $raw): string
    {
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $raw);
        $trimmed = $trimmed === null ? trim($raw) : $trimmed;
        if (mb_strlen($trimmed, 'UTF-8') > self::SEARCH_MAX) {
            $trimmed = mb_substr($trimmed, 0, self::SEARCH_MAX, 'UTF-8');
        }
        return $trimmed;
    }

    private function parsePage(mixed $raw, int $maxPage): int
    {
        if (is_int($raw)) {
            $page = $raw;
        } elseif (is_string($raw) && ctype_digit($raw)) {
            $page = (int) $raw;
        } else {
            $page = 1;
        }
        return max(1, min($maxPage, $page));
    }

    private function randomPage(Request $request): Response
    {
        [$csrf, $newGuest] = $this->publicContext($request);
        $categoryFold = $this->app->quotes->foldCategoryParam($request->queryString('category'));
        $id = $this->app->quotes->randomPublicId($categoryFold);

        if ($id !== null) {
            $response = Response::redirect('/q/' . $id . '/', 302);
            return $this->attachGuestCookie($response, $newGuest, $request);
        }

        $categories = $this->app->quotes->categories();
        $activeCategoryLabel = $categoryFold;
        foreach ($categories as $category) {
            if ($category['fold'] === $categoryFold) {
                $activeCategoryLabel = $category['name'];
                break;
            }
        }

        $html = $this->app->view->page('random_empty.php', [
            'csrf' => $csrf,
            'title' => 'Случайная цитата — Quotes',
            'description' => 'Quotes — короткие цитаты, истории и высказывания.',
            'page' => 'random',
            'isAdmin' => false,
            'publicChrome' => true,
            'categoryFold' => $categoryFold,
            'activeCategoryLabel' => $activeCategoryLabel,
            'categories' => $categories,
        ]);
        $response = Response::html($html);
        return $this->attachGuestCookie($response, $newGuest, $request);
    }

    private function quotePage(Request $request, int $id): Response
    {
        [$csrf, $newGuest, $guestId] = $this->publicContext($request);
        $item = $this->app->quotes->findPublic($id, $this->app->guest->hash($guestId));
        if ($item === null) {
            throw new NotFoundException('Цитата не найдена или скрыта.');
        }

        $html = $this->app->view->page('quote.php', [
            'csrf' => $csrf,
            'title' => 'Цитата #' . $id . ' — Quotes',
            'description' => 'Цитата #' . $id . ' на Quotes.',
            'page' => 'quote',
            'isAdmin' => false,
            'publicChrome' => true,
            'item' => $item,
            'categories' => $this->app->quotes->categories(),
        ]);
        $response = Response::html($html);
        return $this->attachGuestCookie($response, $newGuest, $request);
    }

    // ---------------------------------------------------------------------
    // Админка
    // ---------------------------------------------------------------------

    private function adminGet(Request $request): Response
    {
        $this->startSession($request);
        $csrf = (string) ($_SESSION['csrf_token'] ?? '');
        $adminId = isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
        $this->closeSession();

        $admin = $adminId !== null ? $this->app->auth->currentAdmin($adminId) : null;
        if ($admin === null) {
            return $this->renderLoginPage($csrf, null, '');
        }

        $filter = $request->queryString('filter', 'review');
        if (!in_array($filter, ModerationService::FILTERS, true)) {
            $filter = 'review';
        }
        $notice = $request->queryString('notice');
        $highlight = (int) $request->queryString('id', '0');
        return $this->renderAdminPage($csrf, $admin, $filter, null, $notice, $highlight > 0 ? $highlight : null);
    }

    private function adminLogin(Request $request): Response
    {
        $this->startSession($request);
        $csrf = (string) ($_SESSION['csrf_token'] ?? '');
        try {
            $this->verifyCsrf($request, $request->post('_csrf'));
        } catch (HttpException $e) {
            $this->closeSession();
            throw $e;
        }
        $this->closeSession();

        $login = trim($request->post('login'));
        $password = $request->post('password');

        try {
            $admin = $this->app->auth->attempt($login, $password, $this->app->clientIp($request));
        } catch (RateLimitException $e) {
            return $this->renderLoginPage($csrf, $e->getMessage(), $login, 429, $e->headers);
        }

        if ($admin === null) {
            return $this->renderLoginPage($csrf, 'Неверный логин или пароль.', $login, 401);
        }

        $this->startSession($request);
        session_regenerate_id(true);
        $_SESSION = [
            'admin_id' => (int) $admin['id'],
            'csrf_token' => bin2hex(random_bytes(32)),
        ];
        $this->closeSession();

        return Response::redirect('/admin/', 303);
    }

    private function adminLogout(Request $request): Response
    {
        $this->startSession($request);
        try {
            $this->verifyCsrf($request, $request->post('_csrf'));
        } catch (HttpException $e) {
            $this->closeSession();
            throw $e;
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        $response = Response::redirect('/admin/', 303);
        $response->withCookie(
            $this->app->config->get('SESSION_NAME', 'quotes_sid'),
            '',
            time() - 42000,
            0,
            $this->cookieSecure($request),
        );
        return $response;
    }

    private function adminDecision(Request $request): Response
    {
        $this->startSession($request);
        $csrf = (string) ($_SESSION['csrf_token'] ?? '');
        try {
            $this->verifyCsrf($request, $request->post('_csrf'));
        } catch (HttpException $e) {
            $this->closeSession();
            throw $e;
        }
        $adminId = isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
        $this->closeSession();

        $admin = $adminId !== null ? $this->app->auth->currentAdmin($adminId) : null;
        if ($admin === null) {
            throw new ForbiddenException('auth_required', 'Требуется вход администратора.');
        }

        $filter = $request->post('return_filter', 'review');
        if (!in_array($filter, ModerationService::FILTERS, true)) {
            $filter = 'review';
        }
        $quoteId = (int) $request->post('quote_id', '0');
        $expectedRoundRaw = $request->post('expected_round', '0');
        $expectedRound = ctype_digit($expectedRoundRaw) ? (int) $expectedRoundRaw : 0;

        try {
            $result = $this->app->moderation->decide(
                (int) $admin['id'],
                $quoteId,
                $request->post('expected_status'),
                $expectedRound,
                $request->post('action'),
                $request->post('note'),
            );
        } catch (ConflictException $e) {
            return $this->renderAdminPage($csrf, $admin, $filter, $e->getMessage(), null, $quoteId > 0 ? $quoteId : null, 409);
        } catch (ValidationException $e) {
            $message = $e->fields !== [] ? implode(' ', $e->fields) : $e->getMessage();
            return $this->renderAdminPage($csrf, $admin, $filter, $message, null, $quoteId > 0 ? $quoteId : null, 400);
        }

        $notice = match ($result['after']) {
            'public' => 'restored',
            'hidden' => $result['before'] === 'review' ? 'rejected' : 'hidden',
            default => '',
        };
        $params = [];
        if ($filter !== 'review') {
            $params['filter'] = $filter;
        }
        if ($notice !== '') {
            $params['notice'] = $notice;
        }
        if ($quoteId > 0) {
            $params['id'] = $quoteId;
        }
        $location = url_with('/admin/', $params);
        if ($quoteId > 0) {
            $location .= '#quote-' . $quoteId;
        }
        return Response::redirect($location, 303);
    }

    private function renderLoginPage(string $csrf, ?string $error, string $login, int $status = 200, array $headers = []): Response
    {
        $html = $this->app->view->page('admin_login.php', [
            'csrf' => $csrf,
            'title' => 'Вход — Quotes',
            'description' => 'Вход для администратора Quotes.',
            'page' => 'admin-login',
            'isAdmin' => true,
            'publicChrome' => false,
            'admin' => null,
            'error' => $error,
            'login' => $login,
        ]);
        return Response::html($html, $status, $headers);
    }

    /**
     * @param array<string, mixed> $admin
     * @param array<string, string> $headers
     */
    private function renderAdminPage(
        string $csrf,
        array $admin,
        string $filter,
        ?string $error,
        ?string $notice,
        ?int $highlightId = null,
        int $status = 200,
        array $headers = [],
    ): Response {
        $items = $this->app->moderation->listForModeration($filter);
        $counts = $this->app->moderation->statusCounts();
        $html = $this->app->view->page('admin.php', [
            'csrf' => $csrf,
            'title' => 'Модерация — Quotes',
            'description' => 'Модерация цитат Quotes.',
            'page' => 'admin',
            'isAdmin' => true,
            'publicChrome' => false,
            'admin' => $admin,
            'filter' => $filter,
            'items' => $items,
            'counts' => $counts,
            'error' => $error,
            'notice' => $notice,
            'highlightId' => $highlightId,
        ]);
        return Response::html($html, $status, $headers);
    }

    // ---------------------------------------------------------------------
    // API
    // ---------------------------------------------------------------------

    private function handleApi(Request $request): Response
    {
        if ($request->method !== 'POST') {
            throw new HttpException(405, 'method_not_allowed', 'Метод не поддерживается.', [], ['Allow' => 'POST']);
        }

        $this->startSession($request);
        $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
        $headerToken = $request->header('X-CSRF-Token');
        $data = null;

        try {
            if ($headerToken !== null && $headerToken !== '') {
                if (!hash_equals($sessionToken, $headerToken)) {
                    throw new ForbiddenException('csrf_failed', 'Обновите страницу и попробуйте снова.');
                }
            } else {
                $data = $this->decodeJson($request);
                $bodyToken = $data['csrf_token'] ?? null;
                if (!is_string($bodyToken) || !hash_equals($sessionToken, $bodyToken)) {
                    throw new ForbiddenException('csrf_failed', 'Обновите страницу и попробуйте снова.');
                }
            }
        } catch (HttpException $e) {
            $this->closeSession();
            throw $e;
        }
        $this->closeSession();

        if ($data === null) {
            $data = $this->decodeJson($request);
        }

        $guestId = $this->app->guest->parse($request->cookie(GuestIdentity::COOKIE));
        if ($guestId === null) {
            throw new ForbiddenException('guest_cookie_required', 'Включите cookie в браузере, чтобы публиковать, ставить отметки и жаловаться.');
        }
        $guestHash = $this->app->guest->hash($guestId);
        $ip = $this->app->clientIp($request);

        $path = $request->path;
        if (preg_match('#^/api/v1/quotes/?$#', $path)) {
            $result = $this->app->quotes->createQuote($guestHash, $ip, $data);
            return Response::json($result, $result['created'] ? 201 : 200);
        }
        if (preg_match('#^/api/v1/quotes/([1-9][0-9]*)/like/?$#', $path, $m)) {
            $result = $this->app->quotes->setLike((int) $m[1], $guestHash, $ip, $data['liked'] ?? null);
            return Response::json($result, 200);
        }
        if (preg_match('#^/api/v1/quotes/([1-9][0-9]*)/report/?$#', $path, $m)) {
            $result = $this->app->quotes->report((int) $m[1], $guestHash, $ip, $data['reason'] ?? null);
            return Response::json($result, 200);
        }

        throw new NotFoundException('Метод API не найден.');
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(Request $request): array
    {
        $body = trim($request->body);
        if ($body === '') {
            throw new HttpException(400, 'invalid_json', 'Ожидается JSON-тело запроса.');
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || (json_last_error() !== JSON_ERROR_NONE)) {
            throw new HttpException(400, 'invalid_json', 'Некорректный JSON.');
        }
        return $decoded;
    }

    // ---------------------------------------------------------------------
    // Сессии, CSRF, cookie
    // ---------------------------------------------------------------------

    private function startSession(Request $request): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $savePath = $this->app->config->get('SESSION_PATH');
        if ($savePath !== '') {
            if (!is_dir($savePath) && !@mkdir($savePath, 0700, true) && !is_dir($savePath)) {
                throw new RuntimeException('Не удалось создать каталог сессий.');
            }
            session_save_path($savePath);
        }
        $name = $this->app->config->get('SESSION_NAME', 'quotes_sid');
        if (session_name() !== $name) {
            session_name($name);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->cookieSecure($request),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    private function closeSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function verifyCsrf(Request $request, ?string $token): void
    {
        $expected = (string) ($_SESSION['csrf_token'] ?? '');
        if ($token === null || $token === '' || $expected === '' || !hash_equals($expected, $token)) {
            throw new ForbiddenException('csrf_failed', 'Обновите страницу и попробуйте снова.');
        }
    }

    private function cookieSecure(Request $request): bool
    {
        $setting = strtolower($this->app->config->get('COOKIE_SECURE', 'auto'));
        if (in_array($setting, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($setting, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
        if ($this->app->config->isProduction()) {
            return true;
        }
        return $request->isHttps();
    }

    // ---------------------------------------------------------------------
    // Ошибки и заголовки
    // ---------------------------------------------------------------------

    private function renderHttpException(HttpException $e, Request $request): Response
    {
        if (str_starts_with($request->path, '/api/')) {
            $payload = ['code' => $e->errorCode, 'message' => $e->getMessage()];
            if ($e->fields !== []) {
                $payload['fields'] = $e->fields;
            }
            if ($e instanceof RateLimitException) {
                $payload['retry_after'] = $e->retryAfter;
            }
            return Response::json($payload, $e->status, $e->headers);
        }

        $html = $this->app->view->render('error.php', [
            'status' => $e->status,
            'title' => $this->statusTitle($e->status),
            'message' => $e->getMessage(),
        ]);
        return Response::html($html, $e->status, $e->headers);
    }

    /**
     * @param array<string, string> $headers
     */
    private function renderServerProblem(Request $request, int $status, string $message, string $code, array $headers = []): Response
    {
        if (str_starts_with($request->path, '/api/')) {
            return Response::json(['code' => $code, 'message' => $message], $status, $headers);
        }
        $html = $this->app->view->render('error.php', [
            'status' => $status,
            'title' => $this->statusTitle($status),
            'message' => $message,
        ]);
        return Response::html($html, $status, $headers);
    }

    private function statusTitle(int $status): string
    {
        return match ($status) {
            400 => 'Некорректный запрос',
            401 => 'Требуется вход',
            403 => 'Доступ запрещён',
            404 => 'Страница не найдена',
            405 => 'Метод не поддерживается',
            409 => 'Конфликт состояния',
            429 => 'Слишком много запросов',
            500 => 'Ошибка сервера',
            503 => 'Сервис временно недоступен',
            default => 'Ошибка',
        };
    }

    private function withSecurityHeaders(Response $response, Request $request): Response
    {
        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];
        if ($this->app->config->isProduction() || $request->isHttps()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        foreach ($defaults as $name => $value) {
            if (!isset($response->headers[$name])) {
                $response->headers[$name] = $value;
            }
        }
        if (!isset($response->headers['Cache-Control'])) {
            $response->headers['Cache-Control'] = 'no-store, max-age=0';
        }
        return $response;
    }

    private function isBusy(PDOException $e): bool
    {
        $message = strtolower($e->getMessage());
        return str_contains($message, 'database is locked')
            || str_contains($message, 'database table is locked')
            || str_contains($message, 'database schema is locked')
            || str_contains($message, 'sqlite_busy');
    }

    private function logError(Throwable $e): void
    {
        error_log(sprintf(
            '[quotes] %s: %s in %s:%d',
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
        ));
    }
}
