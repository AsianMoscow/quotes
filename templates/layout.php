<?php
/**
 * Базовый макет.
 *
 * @var string $content
 * @var string $csrf
 * @var string $title
 * @var string $description
 * @var string $page
 * @var bool $isAdmin
 * @var bool $publicChrome
 * @var array<string, mixed>|null $admin
 * @var array<string, mixed> $categories
 */
$asset = static function (string $file): string {
    $full = QUOTES_ROOT . '/public/assets/' . $file;
    $mtime = @filemtime($full);
    return '/assets/' . $file . ($mtime !== false ? '?v=' . $mtime : '');
};
$isAdmin = !empty($isAdmin);
$publicChrome = array_key_exists('publicChrome', get_defined_vars()) ? (bool) $publicChrome : !$isAdmin;
$admin = $admin ?? null;
$csrf = (string) ($csrf ?? '');
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e((string) ($title ?? 'Quotes')) ?></title>
    <meta name="description" content="<?= e((string) ($description ?? '')) ?>">
    <meta name="csrf-token" content="<?= e($csrf) ?>">
    <meta name="theme-color" content="#166753">
    <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/assets/favicon.ico" sizes="any">
    <link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="apple-touch-icon" href="/assets/apple-touch-icon.png">
    <link rel="manifest" href="/assets/site.webmanifest">
    <link rel="stylesheet" href="<?= e($asset('styles.css')) ?>">
</head>
<body class="page-<?= e((string) ($page ?? 'page')) ?><?= $isAdmin ? ' is-admin' : '' ?>" data-page="<?= e((string) ($page ?? '')) ?>">
<a class="skip-link" href="#main">К содержимому</a>
<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="/" aria-label="Quotes — на главную">
            <img class="brand-icon" src="/assets/favicon.svg" width="34" height="34" alt="">
            <span class="brand-name">Quotes</span>
        </a>
        <?php if ($isAdmin): ?>
            <?php if ($admin !== null): ?>
                <nav class="admin-nav" aria-label="Администрирование">
                    <a class="text-link" href="/">На сайт</a>
                    <form method="post" action="/admin/logout/" class="logout-form">
                        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                        <button type="submit" class="btn btn-quiet btn-small">Выйти</button>
                    </form>
                </nav>
            <?php endif; ?>
        <?php else: ?>
            <button type="button" class="btn btn-primary btn-add" data-open-add>Добавить цитату</button>
        <?php endif; ?>
    </div>
</header>
<main id="main" class="container main-content" tabindex="-1">
    <?php if ($publicChrome): ?>
        <aside class="guest-notice" data-guest-notice hidden>
            <p>Отметки «Нравится» и жалобы учитываются по браузеру. Если очистить cookie, можно голосовать снова.</p>
            <button type="button" class="btn btn-quiet btn-small" data-dismiss-notice>Понятно</button>
        </aside>
    <?php endif; ?>
    <?= $content ?>
</main>
<footer class="site-footer">
    <div class="container footer-inner">
        <p>Quotes — цитаты, истории и высказывания.</p>
        <p class="footer-note">Публикуйте только то, что можно показывать всем. <a href="/admin/">Администрирование</a></p>
    </div>
</footer>
<?php if ($publicChrome): ?>
    <?php require __DIR__ . '/partials/dialogs.php'; ?>
<?php endif; ?>
<div id="toast" class="toast" role="status" aria-live="polite" aria-atomic="true"></div>
<?php if ($isAdmin && $admin !== null): ?>
    <script src="<?= e($asset('admin.js')) ?>" defer></script>
<?php elseif (!$isAdmin): ?>
    <script src="<?= e($asset('app.js')) ?>" defer></script>
<?php endif; ?>
</body>
</html>
