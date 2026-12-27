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
use Quotes\QuoteService;
use Quotes\ValidationException;

$envFile = getenv('QUOTES_ENV_FILE');
if (!is_string($envFile) || $envFile === '') {
    $envFile = QUOTES_ROOT . '/.env';
}

$file = $argv[1] ?? '';
if ($file === '' || !is_file($file) || !is_readable($file)) {
    fwrite(STDERR, "Использование: php bin/import-quotes.php <файл.json>\n");
    exit(1);
}

try {
    $config = Config::load(is_file($envFile) ? $envFile : null);
    $app = App::boot($config);

    $raw = file_get_contents($file);
    if ($raw === false) {
        throw new RuntimeException('Не удалось прочитать файл: ' . $file);
    }
    $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($items) || !array_is_list($items) || $items === []) {
        throw new RuntimeException('JSON должен быть непустым списком цитат.');
    }

    $total = count($items);
    $base = $app->clock->now();
    $created = 0;
    $skipped = 0;
    $lines = [];

    foreach ($items as $index => $item) {
        if (!is_array($item)) {
            throw new RuntimeException('Элемент №' . ($index + 1) . ' должен быть объектом.');
        }
        $key = $item['submission_key'] ?? null;
        if (!is_string($key) || !preg_match('/^[a-z0-9]+:[A-Za-z0-9._-]+$/', $key)) {
            throw new RuntimeException('Элемент №' . ($index + 1) . ': некорректный submission_key.');
        }

        // Первый элемент списка получает самую свежую дату: лента «Новые» сохраняет порядок файла.
        $publishedAt = $app->clock->utc($base - $index);
        $result = $app->quotes->importQuote([
            'body' => $item['body'] ?? null,
            'source' => $item['source'] ?? '',
            'category' => $item['category'] ?? '',
            'submission_id' => QuoteService::importSubmissionId($key),
        ], $publishedAt);

        if ($result['created']) {
            $created++;
        } else {
            $skipped++;
        }
        $url = $app->config->url('/q/' . $result['id'] . '/');
        $lines[] = ($result['created'] ? 'создана' : 'пропущена')
            . ' #' . $result['id'] . ' [' . $result['status'] . '] '
            . $key . ' ' . $url;
    }

    // Строки выводим только после успешной обработки всего файла.
    foreach ($lines as $line) {
        echo $line . PHP_EOL;
    }
    echo 'Итого: создано ' . $created . ', пропущено ' . $skipped . ' из ' . $total . '.' . PHP_EOL;
} catch (ValidationException $e) {
    fwrite(STDERR, 'Ошибка валидации: ' . json_encode($e->fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка импорта: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
