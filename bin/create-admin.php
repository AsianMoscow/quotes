#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Только для командной строки.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/bootstrap.php';

use Quotes\App;
use Quotes\Config;
use Quotes\ValidationException;

/**
 * Читает строку без эха, если ввод идёт с терминала.
 */
function quotes_read_hidden(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $isTty = function_exists('posix_isatty') && posix_isatty(STDIN);
    $sttyState = null;
    if ($isTty) {
        $sttyState = shell_exec('stty -g');
        if (is_string($sttyState)) {
            shell_exec('stty -echo');
        } else {
            $sttyState = null;
        }
    }
    try {
        $line = fgets(STDIN);
    } finally {
        if ($sttyState !== null) {
            shell_exec('stty ' . escapeshellarg(trim($sttyState)));
            fwrite(STDOUT, PHP_EOL);
        }
    }
    if ($line === false) {
        throw new RuntimeException('Не удалось прочитать пароль.');
    }
    return rtrim($line, "\r\n");
}

$envFile = getenv('QUOTES_ENV_FILE');
if (!is_string($envFile) || $envFile === '') {
    $envFile = QUOTES_ROOT . '/.env';
}

try {
    $config = Config::load(is_file($envFile) ? $envFile : null);
    $app = App::boot($config);

    $login = $argv[1] ?? '';
    if ($login === '') {
        fwrite(STDOUT, 'Логин администратора: ');
        $line = fgets(STDIN);
        if ($line === false) {
            throw new RuntimeException('Ввод логина прерван.');
        }
        $login = trim($line);
    }

    $password = quotes_read_hidden('Пароль (не короче 8 символов): ');
    $repeat = quotes_read_hidden('Повторите пароль: ');
    if ($password !== $repeat) {
        fwrite(STDERR, "Пароли не совпадают.\n");
        exit(1);
    }

    $result = $app->auth->createOrUpdateAdmin($login, $password);
    if ($result['created']) {
        fwrite(STDOUT, 'Администратор ' . $result['login'] . ' создан.' . PHP_EOL);
    } else {
        fwrite(STDOUT, 'Пароль администратора ' . $result['login'] . ' обновлён, доступ активирован.' . PHP_EOL);
    }
} catch (ValidationException $e) {
    fwrite(STDERR, implode(' ', $e->fields) . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
