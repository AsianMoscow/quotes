<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use Quotes\App;
use Quotes\Clock;
use Quotes\Config;
use Quotes\Database;

/**
 * Минимальный самодельный раннер: проект не зависит от Composer/PHPUnit.
 */
final class T
{
    public static int $passed = 0;
    public static int $failed = 0;
    /** @var list<string> */
    public static array $failures = [];
    public static string $current = '';

    public static function test(string $id, string $description, callable $fn): void
    {
        self::$current = $id;
        try {
            $fn();
            self::$passed++;
            fwrite(STDOUT, "PASS {$id} — {$description}\n");
        } catch (Throwable $e) {
            self::$failed++;
            $message = $e->getMessage();
            self::$failures[] = "{$id} — {$description}: {$message}";
            fwrite(STDOUT, "FAIL {$id} — {$description}: {$message}\n");
            $trace = $e->getTrace();
            if ($trace !== []) {
                $first = $trace[0];
                fwrite(STDOUT, '     at ' . ($first['file'] ?? '?') . ':' . ($first['line'] ?? '?') . "\n");
            }
        }
    }

    public static function ok(bool $condition, string $message = 'assertion failed'): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    public static function eq(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(
                ($message !== '' ? $message . ' — ' : '')
                . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
            );
        }
    }

    public static function contains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'missing substring: ' . $needle);
        }
    }

    public static function notContains(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'unexpected substring: ' . $needle);
        }
    }

    public static function matches(string $pattern, string $haystack, string $message = ''): void
    {
        if (!preg_match($pattern, $haystack)) {
            throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'pattern not matched: ' . $pattern);
        }
    }

    /**
     * @param class-string<Throwable> $class
     */
    public static function throws(string $class, callable $fn, ?callable $inspect = null): Throwable
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if (!$e instanceof $class) {
                throw new RuntimeException('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
            }
            if ($inspect !== null) {
                $inspect($e);
            }
            return $e;
        }
        throw new RuntimeException('expected exception ' . $class . ' was not thrown');
    }

    public static function summary(string $suite): int
    {
        fwrite(STDOUT, "\n{$suite}: passed=" . self::$passed . ' failed=' . self::$failed . "\n");
        if (self::$failures !== []) {
            fwrite(STDOUT, "Failures:\n");
            foreach (self::$failures as $failure) {
                fwrite(STDOUT, "  - {$failure}\n");
            }
        }
        return self::$failed === 0 ? 0 : 1;
    }
}

/**
 * Создаёт приложение на изолированной временной БД со свежими миграциями.
 *
 * @param array<string, mixed> $overrides
 */
function test_app(string $dbPath, ?callable $clock = null, array $overrides = []): App
{
    foreach (['', '-wal', '-shm'] as $suffix) {
        if (is_file($dbPath . $suffix)) {
            @unlink($dbPath . $suffix);
        }
    }
    $config = new Config(array_merge([
        'APP_ENV' => 'testing',
        'APP_URL' => 'https://quotes.example',
        'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        'GUEST_HASH_KEY' => 'base64:' . base64_encode(str_repeat('b', 32)),
        'DB_PATH' => $dbPath,
        'SESSION_PATH' => sys_get_temp_dir() . '/quotes-test-sessions',
        'COOKIE_SECURE' => '0',
    ], $overrides));
    $database = new Database($dbPath);
    $database->migrate(QUOTES_ROOT . '/migrations');
    return App::boot($config, new Clock($clock ?? static fn (): int => 1767225600));
}

function test_uuid(int $n = 1): string
{
    return sprintf('00000000-0000-4000-8000-%012d', $n);
}

function test_temp_dir(string $prefix = 'quotes-test'): string
{
    $dir = '/tmp/' . $prefix . '-' . bin2hex(random_bytes(4));
    if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Не удалось создать временный каталог');
    }
    return $dir;
}

function test_rmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function test_env_file(string $path, string $baseUrl, string $dbPath, string $sessionPath, array $extra = []): void
{
    // Фиксированные тестовые ключи; это не production-секреты.
    $values = array_merge([
        'APP_ENV' => 'testing',
        'APP_URL' => $baseUrl,
        'APP_KEY' => 'base64:' . base64_encode('test-app-key-0123456789abcdef-01'),
        'GUEST_HASH_KEY' => 'base64:' . base64_encode('test-guest-key-0123456789abcde-02'),
        'DB_PATH' => $dbPath,
        'SESSION_PATH' => $sessionPath,
        'SESSION_NAME' => 'quotes_sid',
        'COOKIE_SECURE' => '0',
        'TRUSTED_PROXIES' => '127.0.0.1,::1',
        'RATE_WINDOW' => '600',
        'RATE_PUBLISH' => '3',
        'RATE_REPORT' => '20',
        'RATE_LIKE' => '100',
        'RATE_IP_PUBLISH' => '100',
        'RATE_IP_REPORT' => '60',
        'RATE_IP_LIKE' => '300',
        'LOGIN_RATE_LIMIT' => '50',
        'LOGIN_RATE_WINDOW' => '900',
        'ADMIN_LIST_LIMIT' => '100',
        'FEED_MAX_PAGE' => '50',
    ], $extra);
    $lines = [];
    foreach ($values as $key => $value) {
        $lines[] = $key . '=' . $value;
    }
    file_put_contents($path, implode("\n", $lines) . "\n");
}

// ---------------------------------------------------------------------------
// HTTP-клиент на CLI curl (расширение curl для PHP на сервере не установлено).
// ---------------------------------------------------------------------------

/**
 * @param array<string, mixed> $opts
 * @return array{status: int, headers: array<string, string>, body: string, json: mixed, error: string}
 */
function http_call(string $method, string $url, ?string $jar = null, array $opts = []): array
{
    $headerFile = tempnam('/tmp', 'quotes-h-');
    $bodyFile = tempnam('/tmp', 'quotes-b-');
    $cmd = ['curl', '-sS', '--max-time', '30', '-X', $method, '-D', $headerFile, '-o', $bodyFile, '-H', 'Expect:'];
    if ($jar !== null) {
        $cmd[] = '-b';
        $cmd[] = $jar;
        if (empty($opts['readonly_jar'])) {
            $cmd[] = '-c';
            $cmd[] = $jar;
        }
    }
    foreach (($opts['headers'] ?? []) as $name => $value) {
        $cmd[] = '-H';
        $cmd[] = $name . ': ' . $value;
    }
    if (isset($opts['form'])) {
        $cmd[] = '--data';
        $cmd[] = http_build_query($opts['form'], '', '&');
    } elseif (isset($opts['body'])) {
        $cmd[] = '--data-binary';
        $cmd[] = (string) $opts['body'];
    }
    $cmd[] = $url;

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) {
        return ['status' => 0, 'headers' => [], 'body' => '', 'json' => null, 'error' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    $rawHeaders = (string) file_get_contents($headerFile);
    $body = (string) file_get_contents($bodyFile);
    @unlink($headerFile);
    @unlink($bodyFile);

    $status = 0;
    $headers = [];
    $blocks = preg_split("/\r?\n\r?\n/", trim($rawHeaders)) ?: [];
    foreach ($blocks as $block) {
        $lines = preg_split("/\r?\n/", $block) ?: [];
        $parsed = [];
        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $parsed = [];
                $status = (int) $m[1];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $parsed[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
        if ($parsed !== []) {
            $headers = $parsed;
        }
    }

    $json = null;
    if ($body !== '' && str_contains($headers['content-type'] ?? '', 'application/json')) {
        $decoded = json_decode($body, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $json = $decoded;
        }
    }

    return [
        'status' => $status,
        'headers' => $headers,
        'body' => $body,
        'json' => $json,
        'error' => $exit !== 0 ? trim((string) $stderr) : '',
    ];
}

/**
 * Запускает несколько HTTP-запросов одновременно (через отдельные процессы curl).
 *
 * @param list<array{method: string, url: string, jar?: ?string, form?: array<string, mixed>, body?: string, headers?: array<string, string>, readonly_jar?: bool}> $calls
 * @return list<array{status: int, headers: array<string, string>, body: string, json: mixed, error: string}>
 */
function http_parallel(array $calls): array
{
    $procs = [];
    foreach ($calls as $i => $call) {
        $headerFile = tempnam('/tmp', 'quotes-ph-');
        $bodyFile = tempnam('/tmp', 'quotes-pb-');
        $cmd = ['curl', '-sS', '--max-time', '30', '-X', $call['method'], '-D', $headerFile, '-o', $bodyFile, '-H', 'Expect:'];
        $jar = $call['jar'] ?? null;
        if ($jar !== null) {
            $cmd[] = '-b';
            $cmd[] = $jar;
            if (empty($call['readonly_jar'])) {
                $cmd[] = '-c';
                $cmd[] = $jar;
            }
        }
        foreach (($call['headers'] ?? []) as $name => $value) {
            $cmd[] = '-H';
            $cmd[] = $name . ': ' . $value;
        }
        if (isset($call['form'])) {
            $cmd[] = '--data';
            $cmd[] = http_build_query($call['form'], '', '&');
        } elseif (isset($call['body'])) {
            $cmd[] = '--data-binary';
            $cmd[] = (string) $call['body'];
        }
        $cmd[] = $call['url'];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('proc_open failed');
        }
        fclose($pipes[0]);
        $procs[$i] = [$proc, $pipes, $headerFile, $bodyFile];
    }

    $results = [];
    foreach ($procs as $i => [$proc, $pipes, $headerFile, $bodyFile]) {
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        $rawHeaders = (string) file_get_contents($headerFile);
        $body = (string) file_get_contents($bodyFile);
        @unlink($headerFile);
        @unlink($bodyFile);

        $status = 0;
        $headers = [];
        $blocks = preg_split("/\r?\n\r?\n/", trim($rawHeaders)) ?: [];
        foreach ($blocks as $block) {
            $lines = preg_split("/\r?\n/", $block) ?: [];
            $parsed = [];
            foreach ($lines as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $parsed = [];
                    $status = (int) $m[1];
                    continue;
                }
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $parsed[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
            }
            if ($parsed !== []) {
                $headers = $parsed;
            }
        }
        $json = null;
        if ($body !== '' && str_contains($headers['content-type'] ?? '', 'application/json')) {
            $decoded = json_decode($body, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $json = $decoded;
            }
        }
        $results[$i] = [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'json' => $json,
            'error' => $exit !== 0 ? trim((string) $stderr) : '',
        ];
    }
    ksort($results);
    return array_values($results);
}

function http_csrf(string $html): string
{
    if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $m)) {
        throw new RuntimeException('CSRF-токен не найден в HTML');
    }
    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function new_jar(): string
{
    return tempnam('/tmp', 'quotes-jar-');
}

/**
 * GET публичной страницы: возвращает [html, csrf].
 *
 * @return array{0: string, 1: string, 2: array{status: int, headers: array<string, string>, body: string, json: mixed, error: string}}
 */
function guest_page(string $base, string $path, string $jar): array
{
    $res = http_call('GET', $base . $path, $jar);
    if ($res['status'] !== 200) {
        throw new RuntimeException('GET ' . $path . ' вернул ' . $res['status']);
    }
    return [$res['body'], http_csrf($res['body']), $res];
}

/**
 * @param array<string, mixed> $payload
 * @return array{status: int, headers: array<string, string>, body: string, json: mixed, error: string}
 */
function api_post(string $base, string $path, string $jar, string $csrf, array $payload, bool $withCsrfHeader = true): array
{
    $headers = ['Content-Type' => 'application/json'];
    if ($withCsrfHeader) {
        $headers['X-CSRF-Token'] = $csrf;
    }
    return http_call('POST', $base . $path, $jar, [
        'body' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'headers' => $headers,
    ]);
}
