<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Quotes\App;
use Quotes\Config;
use Quotes\Request;

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
// Не раскрываем версию PHP в ответах (дублирует expose_php=Off в пуле FPM).
header_remove('X-Powered-By');

try {
    $envFile = getenv('QUOTES_ENV_FILE');
    if (!is_string($envFile) || $envFile === '') {
        $envFile = QUOTES_ROOT . '/.env';
    }
    $config = Config::load(is_file($envFile) ? $envFile : null);
    $app = App::boot($config);
    $response = $app->kernel->handle(Request::fromGlobals());
} catch (Throwable $e) {
    error_log(sprintf('[quotes] boot failure: %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'Внутренняя ошибка сервера.';
    exit;
}

$response->send();
