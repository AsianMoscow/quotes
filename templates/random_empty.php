<?php
/**
 * Заглушка случайной цитаты, когда публичных записей нет.
 *
 * @var string $categoryFold
 * @var string $activeCategoryLabel
 * @var list<array{fold: string, name: string, count: int}> $categories
 * @var Quotes\View $view
 */
$categoryFold = (string) ($categoryFold ?? '');
$activeCategoryLabel = (string) ($activeCategoryLabel ?? '');
$categories = $categories ?? [];
?>
<div class="list-head">
    <h1 class="list-title">Случайная цитата</h1>
</div>

<?= $view->partial('partials/category_chips.php', [
    'categories' => $categories,
    'categoryFold' => $categoryFold,
    'activeCategoryLabel' => $activeCategoryLabel,
    'path' => '/random/',
    'mode' => 'new',
    'q' => '',
]); ?>

<div class="empty-state" data-empty-state>
    <?php if ($categoryFold !== ''): ?>
        <h2>В категории «<?= e($activeCategoryLabel) ?>» пока нет цитат</h2>
        <p>Выберите другую категорию или добавьте цитату — она сразу появится в ленте.</p>
        <div class="empty-actions">
            <button type="button" class="btn btn-primary" data-open-add>Добавить цитату</button>
            <a class="btn btn-secondary" href="/random/">Без фильтра</a>
        </div>
    <?php else: ?>
        <h2>Пока нет опубликованных цитат</h2>
        <p>Добавьте первую цитату — и она сразу появится в ленте.</p>
        <div class="empty-actions">
            <button type="button" class="btn btn-primary" data-open-add>Добавить цитату</button>
        </div>
    <?php endif; ?>
</div>
