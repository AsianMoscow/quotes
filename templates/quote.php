<?php
/**
 * Страница одной цитаты.
 *
 * @var array<string, mixed> $item
 * @var Quotes\View $view
 */
$itemId = (int) $item['id'];
?>
<nav class="breadcrumbs" aria-label="Навигация">
    <a class="text-link" href="/">← Все цитаты</a>
</nav>

<div class="list-head">
    <h1 class="list-title">Цитата #<?= $itemId ?></h1>
</div>

<div class="feed feed-single" data-feed>
    <?= $view->partial('partials/quote_card.php', ['item' => $item]) ?>
</div>

<div class="single-actions">
    <a class="btn btn-secondary" href="/random/">Случайная цитата</a>
    <button type="button" class="btn btn-primary" data-open-add>Добавить свою</button>
</div>
