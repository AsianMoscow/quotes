<?php
/**
 * Автономная страница ошибки (не использует базовый макет).
 *
 * @var int $status
 * @var string $title
 * @var string $message
 */
$status = (int) ($status ?? 500);
$title = (string) ($title ?? 'Ошибка');
$message = (string) ($message ?? 'Что-то пошло не так.');
$asset = static function (string $file): string {
    $full = QUOTES_ROOT . '/public/assets/' . $file;
    $mtime = @filemtime($full);
    return '/assets/' . $file . ($mtime !== false ? '?v=' . $mtime : '');
};
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> — Quotes</title>
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#166753">
    <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/assets/favicon.ico" sizes="any">
    <link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="stylesheet" href="<?= e($asset('styles.css')) ?>">
</head>
<body class="page-error">
<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="/" aria-label="Quotes — на главную">
            <img class="brand-icon" src="/assets/favicon.svg" width="34" height="34" alt="">
            <span class="brand-name">Quotes</span>
        </a>
    </div>
</header>
<main class="container main-content" id="main">
    <section class="error-card" aria-labelledby="error-title">
        <p class="error-code" aria-hidden="true"><?= $status ?></p>
        <h1 id="error-title"><?= e($title) ?></h1>
        <p class="error-message"><?= e($message) ?></p>
        <div class="empty-actions">
            <a class="btn btn-primary" href="/">На главную</a>
            <a class="btn btn-secondary" href="/best/">Лучшие цитаты</a>
        </div>
    </section>
</main>
<footer class="site-footer">
    <div class="container footer-inner">
        <p>Quotes — цитаты, истории и высказывания.</p>
    </div>
</footer>
</body>
</html>
