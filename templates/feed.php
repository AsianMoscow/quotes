<?php
/**
 * Лента: новые, лучшие, поиск.
 *
 * @var string $mode
 * @var string $path
 * @var string $q
 * @var string $searchFold
 * @var bool $searchHint
 * @var string $categoryFold
 * @var string $activeCategoryLabel
 * @var list<array{fold: string, name: string, count: int}> $categories
 * @var list<array<string, mixed>> $items
 * @var int $page
 * @var bool $hasMore
 * @var string $nextUrl
 * @var Quotes\View $view
 */
$mode = (string) $mode;
$path = (string) $path;
$q = (string) $q;
$searchFold = (string) $searchFold;
$searchHint = !empty($searchHint);
$categoryFold = (string) $categoryFold;
$activeCategoryLabel = (string) $activeCategoryLabel;
$categories = $categories ?? [];
$items = $items ?? [];
$hasMore = !empty($hasMore);
$nextUrl = (string) ($nextUrl ?? '');
$page = (int) ($page ?? 1);

$categoryParams = $categoryFold !== '' ? ['category' => $categoryFold] : [];
$searchParams = [];
if ($q !== '') {
    $searchParams['q'] = $q;
}
if ($categoryFold !== '') {
    $searchParams['category'] = $categoryFold;
}
$randomUrl = url_with('/random/', $categoryParams);
$chipsPath = $mode === 'search' ? '/search/' : $path;

$heading = match ($mode) {
    'best' => 'Лучшие цитаты',
    'search' => 'Поиск',
    default => 'Новые цитаты',
};
?>
<section class="feed-header" aria-labelledby="feed-heading">
    <nav class="tabs" aria-label="Лента">
        <a class="tab<?= $mode === 'new' ? ' is-active' : '' ?>" href="<?= e(url_with('/', $categoryParams)) ?>"<?= $mode === 'new' ? ' aria-current="page"' : '' ?>>Новые</a>
        <a class="tab<?= $mode === 'best' ? ' is-active' : '' ?>" href="<?= e(url_with('/best/', $categoryParams)) ?>"<?= $mode === 'best' ? ' aria-current="page"' : '' ?>>Лучшие</a>
        <a class="tab tab-random" href="<?= e($randomUrl) ?>">Случайная</a>
    </nav>
    <div class="search-row">
        <form class="search-form" action="/search/" method="get" role="search">
            <?php if ($categoryFold !== ''): ?>
                <input type="hidden" name="category" value="<?= e($categoryFold) ?>">
            <?php endif; ?>
            <label class="visually-hidden" for="search-q">Поиск по цитатам</label>
            <input id="search-q" type="search" name="q" value="<?= e($q) ?>" maxlength="120" placeholder="Поиск по тексту и источнику" autocomplete="off">
            <button type="submit" class="btn btn-secondary">Найти</button>
        </form>
    </div>
</section>

<?= $view->partial('partials/category_chips.php', [
    'categories' => $categories,
    'categoryFold' => $categoryFold,
    'activeCategoryLabel' => $activeCategoryLabel,
    'path' => $chipsPath,
    'mode' => $mode,
    'q' => $q,
]); ?>

<div class="list-head">
    <h1 id="feed-heading" class="list-title"><?= e($heading) ?></h1>
    <?php if ($mode === 'search' && $q !== '' && !$searchHint): ?>
        <p class="list-summary">Результаты по запросу «<?= e($q) ?>»<?= $categoryFold !== '' ? ' в категории «' . e($activeCategoryLabel) . '»' : '' ?></p>
    <?php elseif ($categoryFold !== '' && $mode !== 'search'): ?>
        <p class="list-summary">Категория «<?= e($activeCategoryLabel) ?>»</p>
    <?php endif; ?>
</div>

<?php if ($searchHint): ?>
    <div class="empty-state" data-empty-state>
        <h2>Введите поисковый запрос</h2>
        <p>Поиск идёт по тексту цитаты и источнику. Регистр букв не важен; категорию можно выбрать в фильтре.</p>
    </div>
<?php else: ?>
    <div class="feed" data-feed>
        <?php foreach ($items as $item): ?>
            <?= $view->partial('partials/quote_card.php', ['item' => $item]) ?>
        <?php endforeach; ?>
    </div>

    <?php if ($items === []): ?>
        <div class="empty-state" data-empty-state>
            <?php if ($mode === 'search'): ?>
                <h2>Ничего не найдено</h2>
                <p>Попробуйте изменить запрос или сбросить фильтр категории.</p>
                <div class="empty-actions">
                    <a class="btn btn-secondary" href="<?= e(url_with('/search/', $categoryFold !== '' ? ['q' => $q] : [])) ?>">Сбросить фильтр</a>
                    <a class="btn btn-quiet" href="/">Ко всем цитатам</a>
                </div>
            <?php elseif ($categoryFold !== ''): ?>
                <h2>В категории «<?= e($activeCategoryLabel) ?>» пока нет цитат</h2>
                <p>Посмотрите другие категории или добавьте первую цитату сюда.</p>
                <div class="empty-actions">
                    <button type="button" class="btn btn-primary" data-open-add>Добавить цитату</button>
                    <a class="btn btn-secondary" href="<?= e(url_with($path, [])) ?>">Показать все категории</a>
                </div>
            <?php else: ?>
                <h2>Пока нет цитат</h2>
                <p>Станьте первым: добавьте цитату, историю или высказывание, которое стоит сохранить.</p>
                <div class="empty-actions">
                    <button type="button" class="btn btn-primary" data-open-add>Добавить цитату</button>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?= $view->partial('partials/pagination.php', ['hasMore' => $hasMore, 'nextUrl' => $nextUrl]); ?>
<?php endif; ?>
