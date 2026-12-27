<?php
/**
 * Админка модерации.
 *
 * @var string $csrf
 * @var array<string, mixed> $admin
 * @var string $filter
 * @var list<array<string, mixed>> $items
 * @var array{review: int, hidden: int, public: int, all: int} $counts
 * @var string|null $error
 * @var string|null $notice
 * @var int|null $highlightId
 */
$admin = $admin ?? ['login' => ''];
$filter = (string) ($filter ?? 'review');
$items = $items ?? [];
$counts = $counts ?? ['review' => 0, 'hidden' => 0, 'public' => 0, 'all' => 0];
$error = $error ?? null;
$notice = $notice ?? null;
$highlightId = $highlightId ?? null;

$filterLabels = [
    'review' => 'На проверке',
    'hidden' => 'Скрытые',
    'public' => 'Опубликованные',
    'all' => 'Все',
];
$notices = [
    'restored' => 'Цитата восстановлена и опубликована. Раунд увеличен, история решений сохранена.',
    'rejected' => 'Цитата отклонена и оставлена скрытой.',
    'hidden' => 'Цитата скрыта с сайта.',
];
$statusLabels = [
    'public' => 'Опубликована',
    'review' => 'На проверке',
    'hidden' => 'Скрыта',
];
$reasonLabels = [
    'spam' => 'Спам или реклама',
    'private' => 'Личные данные',
    'abuse' => 'Оскорбления или угрозы',
    'other' => 'Другое',
];
?>
<section class="admin" aria-labelledby="admin-heading">
    <div class="admin-head">
        <div>
            <h1 id="admin-heading">Модерация</h1>
            <p class="admin-sub">Вы вошли как <strong><?= e((string) $admin['login']) ?></strong></p>
        </div>
        <p class="admin-hint">Пять жалоб разных читателей переводят цитату на проверку. Каждое решение требует подтверждения и заметки и сохраняется в истории.</p>
    </div>

    <?php if ($error !== null && $error !== ''): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>
    <?php if ($notice !== null && isset($notices[$notice])): ?>
        <div class="alert alert-success" role="status"><?= e($notices[$notice]) ?></div>
    <?php endif; ?>

    <nav class="admin-filters" aria-label="Фильтр по статусу">
        <?php foreach ($filterLabels as $key => $label): ?>
            <a class="admin-filter<?= $filter === $key ? ' is-active' : '' ?>" href="<?= e(url_with('/admin/', $key === 'review' ? [] : ['filter' => $key])) ?>"<?= $filter === $key ? ' aria-current="page"' : '' ?>>
                <?= e($label) ?><span class="filter-count"><?= (int) ($counts[$key] ?? 0) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($items === []): ?>
        <div class="empty-state">
            <h2>Здесь пока пусто</h2>
            <?php if ($filter === 'review'): ?>
                <p>Цитат, ожидающих проверки, нет. Новые появятся, когда на публичную цитату пожалуются пять разных читателей.</p>
            <?php else: ?>
                <p>В этом фильтре нет цитат.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="admin-list">
        <?php foreach ($items as $item): ?>
            <?php
            $id = (int) $item['id'];
            $status = (string) $item['status'];
            $round = (int) $item['round'];
            $body = (string) $item['body'];
            $source = (string) $item['source'];
            $category = (string) $item['category'];
            $reports = is_array($item['reports'] ?? null) ? $item['reports'] : [];
            $decisions = is_array($item['decisions'] ?? null) ? $item['decisions'] : [];
            $currentReports = [];
            $oldReports = [];
            foreach ($reports as $report) {
                if ((int) $report['round'] === $round) {
                    $currentReports[] = $report;
                } else {
                    $oldReports[] = $report;
                }
            }
            ?>
            <article class="admin-card<?= $highlightId === $id ? ' is-highlight' : '' ?>" id="quote-<?= $id ?>">
                <header class="admin-card-head">
                    <div class="admin-card-title">
                        <h2>Цитата #<?= $id ?></h2>
                        <span class="status-badge status-<?= e($status) ?>"><?= e($statusLabels[$status] ?? $status) ?></span>
                    </div>
                    <dl class="admin-facts">
                        <div><dt>Раунд</dt><dd><?= $round ?></dd></div>
                        <div><dt>Нравится</dt><dd><?= (int) $item['likes_count'] ?></dd></div>
                        <div><dt>Опубликована</dt><dd><?= e(ru_date((string) $item['published_at'], true)) ?></dd></div>
                        <div><dt>Жалоб в раунде</dt><dd><?= count($currentReports) ?></dd></div>
                    </dl>
                </header>

                <p class="admin-quote-text"><?= nl2br(e($body), false) ?></p>

                <dl class="admin-meta">
                    <div><dt>Источник</dt><dd><?= $source !== '' ? e($source) : '<span class="muted">не указан</span>' ?></dd></div>
                    <div><dt>Категория</dt><dd><?= $category !== '' ? e($category) : '<span class="muted">не указана</span>' ?></dd></div>
                    <div><dt>Ключ публикации</dt><dd><code><?= e((string) $item['submission_id']) ?></code></dd></div>
                </dl>

                <section class="admin-section" aria-label="Жалобы">
                    <h3>Жалобы текущего раунда (<?= count($currentReports) ?>)</h3>
                    <?php if ($currentReports !== []): ?>
                        <ul class="report-list">
                            <?php foreach ($currentReports as $report): ?>
                                <li>
                                    <span class="badge badge-reason"><?= e($reasonLabels[(string) $report['reason']] ?? (string) $report['reason']) ?></span>
                                    <time datetime="<?= e(utc_to_moscow_iso((string) $report['created_at'])) ?>"><?= e(ru_date((string) $report['created_at'], true)) ?></time>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="muted">Жалоб в текущем раунде нет.</p>
                    <?php endif; ?>

                    <?php if ($oldReports !== []): ?>
                        <details class="admin-history">
                            <summary>Жалобы прошлых раундов (<?= count($oldReports) ?>)</summary>
                            <ul class="report-list">
                                <?php foreach ($oldReports as $report): ?>
                                    <li>
                                        <span class="badge badge-round">Раунд <?= (int) $report['round'] ?></span>
                                        <span class="badge badge-reason"><?= e($reasonLabels[(string) $report['reason']] ?? (string) $report['reason']) ?></span>
                                        <time datetime="<?= e(utc_to_moscow_iso((string) $report['created_at'])) ?>"><?= e(ru_date((string) $report['created_at'], true)) ?></time>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </section>

                <section class="admin-section" aria-label="История решений">
                    <h3>История решений (<?= count($decisions) ?>)</h3>
                    <?php if ($decisions !== []): ?>
                        <ol class="decision-list">
                            <?php foreach ($decisions as $decision): ?>
                                <li>
                                    <p class="decision-head">
                                        <strong><?= e((string) $decision['actor_login']) ?></strong>
                                        <span>·</span>
                                        <time datetime="<?= e(utc_to_moscow_iso((string) $decision['timestamp'])) ?>"><?= e(ru_date((string) $decision['timestamp'], true)) ?></time>
                                        <span>· раунд <?= (int) $decision['round'] ?></span>
                                    </p>
                                    <p class="decision-transition"><?= e($statusLabels[(string) $decision['before_status']] ?? (string) $decision['before_status']) ?> → <?= e($statusLabels[(string) $decision['after_status']] ?? (string) $decision['after_status']) ?></p>
                                    <p class="decision-note"><?= nl2br(e((string) $decision['note']), false) ?></p>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php else: ?>
                        <p class="muted">Решений пока нет.</p>
                    <?php endif; ?>
                </section>

                <form method="post" action="/admin/decisions/" class="decision-form" data-decision-form>
                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="quote_id" value="<?= $id ?>">
                    <input type="hidden" name="expected_status" value="<?= e($status) ?>">
                    <input type="hidden" name="expected_round" value="<?= $round ?>">
                    <input type="hidden" name="return_filter" value="<?= e($filter) ?>">
                    <label class="field">
                        <span class="field-label">Заметка модератора</span>
                        <textarea name="note" rows="2" maxlength="500" required placeholder="Кратко объясните решение (до 500 символов)"></textarea>
                    </label>
                    <div class="decision-actions">
                        <?php if ($status === 'review'): ?>
                            <button type="submit" name="action" value="restore" class="btn btn-primary" data-confirm="Восстановить цитату и опубликовать её? Раунд увеличится, жалобы текущего раунда закроются.">Восстановить</button>
                            <button type="submit" name="action" value="reject" class="btn btn-danger" data-confirm="Отклонить жалобу и оставить цитату скрытой?">Оставить скрытой</button>
                        <?php elseif ($status === 'hidden'): ?>
                            <button type="submit" name="action" value="restore" class="btn btn-primary" data-confirm="Восстановить скрытую цитату и опубликовать её? Раунд увеличится.">Восстановить</button>
                        <?php elseif ($status === 'public'): ?>
                            <button type="submit" name="action" value="hide" class="btn btn-danger" data-confirm="Скрыть цитату с сайта? Она пропадёт из публичной ленты до восстановления.">Скрыть</button>
                        <?php endif; ?>
                    </div>
                </form>
            </article>
        <?php endforeach; ?>
    </div>
</section>
