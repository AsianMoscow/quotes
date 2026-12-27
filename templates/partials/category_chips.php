<?php
/**
 * Чипсы фильтра по публичным категориям.
 *
 * @var list<array{fold: string, name: string, count: int}> $categories
 * @var string $categoryFold
 * @var string $activeCategoryLabel
 * @var string $path
 * @var string $mode
 * @var string $q
 */
$categories = $categories ?? [];
$categoryFold = (string) ($categoryFold ?? '');
$activeCategoryLabel = (string) ($activeCategoryLabel ?? $categoryFold);
$path = (string) ($path ?? '/');
$mode = (string) ($mode ?? 'new');
$q = (string) ($q ?? '');

$baseParams = [];
if ($mode === 'search' && $q !== '') {
    $baseParams['q'] = $q;
}

$foundActive = false;
$chips = [];
foreach ($categories as $category) {
    if ($category['fold'] === $categoryFold && $categoryFold !== '') {
        $foundActive = true;
    }
    $chips[] = [
        'fold' => $category['fold'],
        'name' => $category['name'],
        'count' => (int) $category['count'],
        'active' => $category['fold'] === $categoryFold && $categoryFold !== '',
    ];
}
if ($categoryFold !== '' && !$foundActive) {
    $chips[] = [
        'fold' => $categoryFold,
        'name' => $activeCategoryLabel !== '' ? $activeCategoryLabel : $categoryFold,
        'count' => 0,
        'active' => true,
    ];
}
if ($categoryFold === '' && $chips === []) {
    return;
}
?>
<nav class="chips" aria-label="Фильтр по категориям">
    <a class="chip<?= $categoryFold === '' ? ' is-active' : '' ?>" href="<?= e(url_with($path, $baseParams)) ?>"<?= $categoryFold === '' ? ' aria-current="true"' : '' ?>>Все</a>
    <?php foreach ($chips as $chip): ?>
        <a class="chip<?= $chip['active'] ? ' is-active' : '' ?>" href="<?= e(url_with($path, $baseParams + ['category' => $chip['fold']])) ?>"<?= $chip['active'] ? ' aria-current="true"' : '' ?>>
            <?= e($chip['name']) ?><span class="chip-count"><?= $chip['count'] ?></span>
        </a>
    <?php endforeach; ?>
</nav>
