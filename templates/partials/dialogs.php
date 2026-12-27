<?php
/**
 * Модальные окна публичной части: добавление, жалоба, ссылка.
 */
$categories = $categories ?? [];
?>
<dialog id="add-dialog" class="modal" aria-labelledby="add-title">
    <form id="add-form" class="modal-form" novalidate>
        <div class="modal-head">
            <h2 id="add-title">Добавить цитату</h2>
            <button type="button" class="icon-btn" data-close-dialog aria-label="Закрыть окно">&times;</button>
        </div>
        <p class="modal-hint">Цитата публикуется сразу и видна всем. Не добавляйте персональные данные, чужие тексты без права на публикацию и ссылки на спам.</p>
        <div class="form-error" data-form-error role="alert" hidden></div>
        <label class="field">
            <span class="field-label">Текст цитаты</span>
            <textarea name="body" rows="5" maxlength="3000" required placeholder="Текст цитаты без HTML" data-add-body></textarea>
            <span class="field-meta"><span data-add-counter>0</span> / 3000</span>
        </label>
        <label class="field">
            <span class="field-label">Источник · по желанию</span>
            <input type="text" name="source" maxlength="120" autocomplete="off" placeholder="Автор, книга или ссылка">
        </label>
        <label class="field">
            <span class="field-label">Категория · по желанию</span>
            <input type="text" name="category" maxlength="40" autocomplete="off" placeholder="Например, книги" list="category-suggestions">
        </label>
        <datalist id="category-suggestions">
            <?php foreach ($categories as $category): ?>
                <option value="<?= e((string) $category['name']) ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <div class="modal-actions">
            <button type="button" class="btn btn-quiet" data-close-dialog>Отмена</button>
            <button type="submit" class="btn btn-primary" data-submit-add>Опубликовать</button>
        </div>
    </form>
</dialog>

<dialog id="report-dialog" class="modal" aria-labelledby="report-title">
    <form id="report-form" class="modal-form">
        <div class="modal-head">
            <h2 id="report-title">Пожаловаться на цитату</h2>
            <button type="button" class="icon-btn" data-close-dialog aria-label="Закрыть окно">&times;</button>
        </div>
        <p class="modal-hint">Жалоба анонимна. Если на цитату пожалуются пять разных читателей, она скроется до проверки модератором.</p>
        <div class="form-error" data-form-error role="alert" hidden></div>
        <fieldset class="report-reasons">
            <legend class="field-label">Причина</legend>
            <label class="radio"><input type="radio" name="reason" value="spam" required><span>Спам или реклама</span></label>
            <label class="radio"><input type="radio" name="reason" value="private" required><span>Личные данные</span></label>
            <label class="radio"><input type="radio" name="reason" value="abuse" required><span>Оскорбления или угрозы</span></label>
            <label class="radio"><input type="radio" name="reason" value="other" required><span>Другое</span></label>
        </fieldset>
        <div class="modal-actions">
            <button type="button" class="btn btn-quiet" data-close-dialog>Отмена</button>
            <button type="submit" class="btn btn-primary" data-submit-report>Отправить жалобу</button>
        </div>
    </form>
</dialog>

<dialog id="link-dialog" class="modal" aria-labelledby="link-title">
    <form method="dialog" class="modal-form">
        <div class="modal-head">
            <h2 id="link-title">Ссылка на цитату</h2>
            <button type="button" class="icon-btn" data-close-dialog aria-label="Закрыть окно">&times;</button>
        </div>
        <p class="modal-hint" data-link-hint>Скопируйте ссылку вручную.</p>
        <label class="field">
            <span class="field-label">Адрес</span>
            <input type="text" readonly data-link-value>
        </label>
        <div class="modal-actions">
            <button type="button" class="btn btn-primary" data-close-dialog>Готово</button>
        </div>
    </form>
</dialog>
