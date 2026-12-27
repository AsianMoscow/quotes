<?php
/**
 * Фрагмент ленты для подгрузки без перезагрузки. Без обёртки .feed —
 * клиентский скрипт сам добавляет карточки в список.
 *
 * @var list<array<string, mixed>> $items
 * @var bool $hasMore
 * @var string $nextUrl
 * @var Quotes\View $view
 */
foreach ($items as $item) {
    echo $view->partial('partials/quote_card.php', ['item' => $item]);
}
echo $view->partial('partials/pagination.php', ['hasMore' => $hasMore, 'nextUrl' => $nextUrl]);
