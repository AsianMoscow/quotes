<?php
/**
 * @var bool $hasMore
 * @var string $nextUrl
 */
?>
<?php if (!empty($hasMore)): ?>
    <div class="pagination" data-pagination>
        <a class="btn btn-secondary btn-more" href="<?= e($nextUrl) ?>" data-load-more>Показать ещё</a>
    </div>
<?php endif; ?>
