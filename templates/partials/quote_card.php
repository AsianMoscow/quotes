<?php
/**
 * Карточка цитаты.
 *
 * @var array<string, mixed> $item
 */
$id = (int) $item['id'];
$url = '/q/' . $id . '/';
$body = (string) $item['body'];
$source = (string) $item['source'];
$category = (string) $item['category'];
$categoryFold = (string) $item['category_fold'];
$likes = (int) $item['likes_count'];
$liked = !empty($item['liked']);
$longText = mb_strlen($body, 'UTF-8') > 420 || substr_count($body, "\n") > 6;
?>
<article class="quote-card" id="quote-<?= $id ?>" data-quote-card data-quote-id="<?= $id ?>" data-quote-url="<?= e($url) ?>">
    <blockquote class="quote-body">
        <p class="quote-text" data-quote-text><?= nl2br(e($body), false) ?></p>
        <?php if ($longText): ?>
            <button type="button" class="quote-more" data-expand-quote hidden aria-expanded="false">Читать полностью</button>
        <?php endif; ?>
    </blockquote>
    <footer class="quote-meta">
        <?php if ($source !== ''): ?>
            <p class="quote-source">— <?= e($source) ?></p>
        <?php endif; ?>
        <div class="quote-tags">
            <?php if ($category !== ''): ?>
                <a class="badge badge-category" href="<?= e(url_with('/', ['category' => $categoryFold])) ?>"><?= e($category) ?></a>
            <?php endif; ?>
            <a class="quote-date" href="<?= e($url) ?>"><time datetime="<?= e(utc_to_moscow_iso((string) $item['published_at'])) ?>"><?= e(ru_date((string) $item['published_at'])) ?></time></a>
        </div>
    </footer>
    <div class="quote-actions">
        <button type="button" class="action-btn like-btn<?= $liked ? ' is-liked' : '' ?>" data-like="<?= $id ?>" aria-pressed="<?= $liked ? 'true' : 'false' ?>" aria-label="<?= $liked ? 'Убрать отметку «Нравится»' : 'Нравится' ?>">
            <svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>
            <span class="like-count" data-like-count><?= $likes ?></span>
            <span class="action-label">Нравится</span>
        </button>
        <button type="button" class="action-btn" data-share="<?= e($url) ?>" data-share-title="<?= e('Цитата #' . $id . ' — Quotes') ?>">
            <svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M18 16.08c-.76 0-1.44.3-1.96.77L8.91 12.7c.05-.23.09-.46.09-.7s-.04-.47-.09-.7l7.05-4.11c.54.5 1.25.81 2.04.81a3 3 0 1 0-3-3c0 .24.04.47.09.7L8.04 9.81C7.5 9.31 6.79 9 6 9a3 3 0 1 0 0 6c.79 0 1.5-.31 2.04-.81l7.12 4.16c-.05.21-.08.43-.08.65a2.92 2.92 0 1 0 2.92-2.92z"/></svg>
            <span class="action-label">Поделиться</span>
        </button>
        <button type="button" class="action-btn" data-report="<?= $id ?>">
            <svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M14.4 6 14 4H5v17h2v-7h5.6l.4 2h7V6h-5.6z"/></svg>
            <span class="action-label">Пожаловаться</span>
        </button>
        <button type="button" class="action-btn" data-copy-text="<?= e($body) ?>" aria-label="Скопировать текст цитаты">
            <svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M16 1H4a2 2 0 0 0-2 2v14h2V3h12V1zm3 4H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16H8V7h11v14z"/></svg>
            <span class="action-label">Скопировать</span>
        </button>
        <button type="button" class="action-btn" data-copy="<?= e($url) ?>">
            <svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M16 1H4a2 2 0 0 0-2 2v14h2V3h12V1zm3 4H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16H8V7h11v14z"/></svg>
            <span class="action-label">Ссылка</span>
        </button>
    </div>
</article>
