<?php

declare(strict_types=1);

if (!defined('QUOTES_ROOT')) {
    define('QUOTES_ROOT', dirname(__DIR__));
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Quotes\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once __DIR__ . '/Exceptions.php';

/**
 * Экранирование пользовательского текста для HTML.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Собирает URL с query-параметрами, отбрасывая пустые значения.
 *
 * @param array<string, mixed> $params
 */
function url_with(string $path, array $params = []): string
{
    $filtered = [];
    foreach ($params as $key => $value) {
        if ($value === null || $value === '' || $value === false) {
            continue;
        }
        $filtered[$key] = $value;
    }
    if ($filtered === []) {
        return $path;
    }
    return $path . '?' . http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Русская дата по московскому времени из UTC-строки или unix-времени.
 */
function ru_date(string $utc, bool $withTime = false): string
{
    static $months = [
        1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля',
        5 => 'мая', 6 => 'июня', 7 => 'июля', 8 => 'августа',
        9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
    ];

    try {
        $date = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    } catch (Throwable) {
        return $utc;
    }
    $date = $date->setTimezone(new DateTimeZone('Europe/Moscow'));
    $text = $date->format('j') . ' ' . $months[(int) $date->format('n')] . ' ' . $date->format('Y');
    if ($withTime) {
        $text .= ' ' . $date->format('H:i');
    }
    return $text;
}

function utc_to_moscow_iso(string $utc): string
{
    try {
        $date = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('Europe/Moscow'))->format(DATE_ATOM);
    } catch (Throwable) {
        return $utc;
    }
}
