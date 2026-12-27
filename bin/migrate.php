#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Только для командной строки.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/bootstrap.php';

use Quotes\Config;
use Quotes\Database;

$envFile = getenv('QUOTES_ENV_FILE');
if (!is_string($envFile) || $envFile === '') {
    $envFile = QUOTES_ROOT . '/.env';
}

try {
    $config = Config::load(is_file($envFile) ? $envFile : null);
    $database = new Database($config->get('DB_PATH'));
    $result = $database->migrate(QUOTES_ROOT . '/migrations');
    echo 'WAL: ' . $result['wal'] . PHP_EOL;
    echo 'Applied: ' . ($result['applied'] !== [] ? implode(', ', $result['applied']) : 'none') . PHP_EOL;
    echo 'Skipped: ' . ($result['skipped'] !== [] ? implode(', ', $result['skipped']) : 'none') . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка миграции: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
