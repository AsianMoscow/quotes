/* Quotes — публичная часть: лайки, жалобы, публикация, подгрузка ленты. */
(() => {
    'use strict';

    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

    // ------------------------------------------------------------------
    // Уведомления
    // ------------------------------------------------------------------

    const toastEl = document.getElementById('toast');
    let toastTimer = null;

    function showToast(message, isError = false) {
        if (!toastEl) {
            return;
        }
        toastEl.textContent = message;
        toastEl.classList.toggle('is-error', Boolean(isError));
        toastEl.classList.add('is-visible');
        if (toastTimer !== null) {
            window.clearTimeout(toastTimer);
        }
        toastTimer = window.setTimeout(() => {
            toastEl.classList.remove('is-visible');
        }, isError ? 4800 : 3400);
    }

    // ------------------------------------------------------------------
    // API
    // ------------------------------------------------------------------

    class ApiError extends Error {
        constructor(message, status, code, fields, data) {
            super(message);
            this.name = 'ApiError';
            this.status = status || 0;
            this.code = code || '';
            this.fields = fields || {};
            this.data = data || null;
        }
    }

    async function api(path, payload) {
        let response;
        try {
            response = await fetch(path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify(payload)
            });
        } catch (networkError) {
            throw new ApiError('Нет соединения с сервером. Проверьте интернет и попробуйте снова.', 0, 'network_error');
        }

        let data = null;
        const contentType = response.headers.get('content-type') || '';
        if (contentType.indexOf('application/json') !== -1) {
            try {
                data = await response.json();
            } catch (parseError) {
                data = null;
            }
        }

        if (!response.ok) {
            const message = data && typeof data.message === 'string' && data.message !== ''
                ? data.message
                : 'Не удалось выполнить действие. Попробуйте ещё раз.';
            throw new ApiError(
                message,
                response.status,
                data && data.code ? data.code : '',
                data && data.fields ? data.fields : {},
                data
            );
        }

        return data || {};
    }

    function formatApiError(error) {
        const fields = error && error.fields ? Object.values(error.fields).filter(Boolean) : [];
        if (fields.length > 0) {
            return fields.join(' ');
        }
        return (error && error.message) || 'Не удалось выполнить действие. Попробуйте ещё раз.';
    }

    function setFormError(box, message) {
        if (!box) {
            return;
        }
        if (message) {
            box.textContent = message;
            box.hidden = false;
        } else {
            box.textContent = '';
            box.hidden = true;
        }
    }

    // ------------------------------------------------------------------
    // Диалоги
    // ------------------------------------------------------------------

    function openDialog(dialog) {
        if (!dialog) {
            return;
        }
        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) {
                dialog.showModal();
            }
        } else {
            dialog.setAttribute('open', '');
        }
    }

    function closeDialog(dialog) {
        if (!dialog) {
            return;
        }
        if (typeof dialog.close === 'function') {
            if (dialog.open) {
                dialog.close();
            }
        } else {
            dialog.removeAttribute('open');
        }
    }

    document.querySelectorAll('dialog.modal').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                closeDialog(dialog);
            }
        });
    });

    // ------------------------------------------------------------------
    // Гостевое уведомление
    // ------------------------------------------------------------------

    const guestNotice = document.querySelector('[data-guest-notice]');
    if (guestNotice) {
        let dismissed = false;
        try {
            dismissed = window.sessionStorage.getItem('quotes_notice_dismissed') === '1';
        } catch (storageError) {
            dismissed = false;
        }
        if (!dismissed) {
            guestNotice.hidden = false;
        }
        const dismissBtn = guestNotice.querySelector('[data-dismiss-notice]');
        if (dismissBtn) {
            dismissBtn.addEventListener('click', () => {
                guestNotice.hidden = true;
                try {
                    window.sessionStorage.setItem('quotes_notice_dismissed', '1');
                } catch (storageError) {
                    // Приватный режим может запрещать storage — уведомление просто скроется до перезагрузки.
                }
            });
        }
    }

    // ------------------------------------------------------------------
    // Карточки: разворачивание длинного текста
    // ------------------------------------------------------------------

    function initQuoteCard(card) {
        const text = card.querySelector('[data-quote-text]');
        const button = card.querySelector('[data-expand-quote]');
        if (!text || !button || button.dataset.bound === '1') {
            return;
        }
        button.dataset.bound = '1';
        text.classList.add('is-clampable');
        if (text.scrollHeight <= text.clientHeight + 2) {
            // Текст целиком помещается в восемь строк — кнопка не нужна.
            text.classList.remove('is-clampable');
            button.hidden = true;
            return;
        }
        button.hidden = false;
        button.addEventListener('click', () => {
            const expanded = text.classList.toggle('is-expanded');
            button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            button.textContent = expanded ? 'Свернуть' : 'Читать полностью';
            if (!expanded) {
                card.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }
        });
    }

    document.querySelectorAll('[data-quote-card]').forEach(initQuoteCard);

    // ------------------------------------------------------------------
    // Лайки
    // ------------------------------------------------------------------

    function setLikeState(button, liked, count) {
        button.classList.toggle('is-liked', liked);
        button.setAttribute('aria-pressed', liked ? 'true' : 'false');
        button.setAttribute('aria-label', liked ? 'Убрать отметку «Нравится»' : 'Нравится');
        const countEl = button.querySelector('[data-like-count]');
        if (countEl) {
            countEl.textContent = String(Math.max(0, count));
        }
    }

    async function toggleLike(button) {
        if (button.getAttribute('aria-busy') === 'true') {
            return;
        }
        const id = button.dataset.like;
        if (!id) {
            return;
        }
        const previouslyLiked = button.getAttribute('aria-pressed') === 'true';
        const desired = !previouslyLiked;
        const countEl = button.querySelector('[data-like-count]');
        const previousCount = countEl ? Number.parseInt(countEl.textContent || '0', 10) || 0 : 0;

        setLikeState(button, desired, desired ? previousCount + 1 : Math.max(0, previousCount - 1));
        button.setAttribute('aria-busy', 'true');

        try {
            const result = await api('/api/v1/quotes/' + encodeURIComponent(id) + '/like/', { liked: desired });
            setLikeState(button, Boolean(result.liked), Number(result.count) || 0);
        } catch (error) {
            setLikeState(button, previouslyLiked, previousCount);
            showToast(formatApiError(error), true);
            if (error.status === 404) {
                removeQuoteCards(id);
            }
        } finally {
            button.removeAttribute('aria-busy');
        }
    }

    // ------------------------------------------------------------------
    // Удаление карточек, ставших недоступными
    // ------------------------------------------------------------------

    function removeQuoteCards(id) {
        const cards = Array.from(document.querySelectorAll('[data-quote-card]')).filter(
            (card) => card.dataset.quoteId === String(id)
        );
        cards.forEach((card) => card.remove());
        const feed = document.querySelector('[data-feed]');
        if (feed && feed.querySelectorAll('[data-quote-card]').length === 0) {
            window.setTimeout(() => window.location.reload(), 1200);
        }
    }

    // ------------------------------------------------------------------
    // Диалог добавления цитаты
    // ------------------------------------------------------------------

    const addDialog = document.getElementById('add-dialog');
    const addForm = document.getElementById('add-form');
    const addBody = addForm ? addForm.querySelector('[data-add-body]') : null;
    const addCounter = addForm ? addForm.querySelector('[data-add-counter]') : null;
    let addSubmission = null; // { id, signature }

    function uuidv4() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        const bytes = new Uint8Array(16);
        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            window.crypto.getRandomValues(bytes);
        } else {
            for (let i = 0; i < 16; i += 1) {
                bytes[i] = Math.floor(Math.random() * 256);
            }
        }
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
        return (
            hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' +
            hex.slice(16, 20) + '-' + hex.slice(20)
        );
    }

    function updateAddCounter() {
        if (addCounter && addBody) {
            addCounter.textContent = String(addBody.value.length);
        }
    }

    if (addBody && addCounter) {
        addBody.addEventListener('input', updateAddCounter);
        updateAddCounter();
    }

    function openAddDialog() {
        if (!addDialog || !addForm) {
            return;
        }
        setFormError(addForm.querySelector('[data-form-error]'), '');
        openDialog(addDialog);
        window.setTimeout(() => {
            if (addBody) {
                addBody.focus();
                addBody.setSelectionRange(addBody.value.length, addBody.value.length);
            }
        }, 30);
    }

    if (addForm) {
        addForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const errorBox = addForm.querySelector('[data-form-error]');
            const submitBtn = addForm.querySelector('[data-submit-add]');
            if (!submitBtn || submitBtn.disabled) {
                return;
            }

            const bodyValue = addBody ? addBody.value.trim() : '';
            const sourceInput = addForm.querySelector('input[name="source"]');
            const categoryInput = addForm.querySelector('input[name="category"]');
            const sourceValue = sourceInput ? sourceInput.value.trim() : '';
            const categoryValue = categoryInput ? categoryInput.value.trim() : '';

            let localError = '';
            if (bodyValue === '') {
                localError = 'Введите текст цитаты.';
            } else if (Array.from(bodyValue).length > 3000) {
                localError = 'Текст цитаты не должен быть длиннее 3000 символов.';
            } else if (Array.from(sourceValue).length > 120) {
                localError = 'Источник не должен быть длиннее 120 символов.';
            } else if (Array.from(categoryValue).length > 40) {
                localError = 'Категория не должна быть длиннее 40 символов.';
            }
            if (localError !== '') {
                setFormError(errorBox, localError);
                return;
            }

            const signature = JSON.stringify([bodyValue, sourceValue, categoryValue]);
            if (!addSubmission || addSubmission.signature !== signature) {
                addSubmission = { id: uuidv4(), signature: signature };
            }

            setFormError(errorBox, '');
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
            submitBtn.textContent = 'Публикуем…';

            try {
                const result = await api('/api/v1/quotes/', {
                    body: bodyValue,
                    source: sourceValue,
                    category: categoryValue,
                    submission_id: addSubmission.id
                });
                addSubmission = null;
                if (result && typeof result.url === 'string' && result.url !== '') {
                    window.location.assign(result.url);
                    return;
                }
                window.location.reload();
            } catch (error) {
                if (error.code === 'submission_conflict') {
                    addSubmission = null;
                }
                setFormError(errorBox, formatApiError(error));
                submitBtn.disabled = false;
                submitBtn.removeAttribute('aria-busy');
                submitBtn.textContent = 'Опубликовать';
            }
        });
    }

    // ------------------------------------------------------------------
    // Жалобы
    // ------------------------------------------------------------------

    const reportDialog = document.getElementById('report-dialog');
    const reportForm = document.getElementById('report-form');
    let reportQuoteId = null;

    function resetReportForm() {
        if (!reportForm) {
            return;
        }
        reportForm.reset();
        setFormError(reportForm.querySelector('[data-form-error]'), '');
    }

    function openReportDialog(id) {
        if (!reportDialog || !reportForm) {
            return;
        }
        reportQuoteId = id;
        resetReportForm();
        openDialog(reportDialog);
    }

    if (reportForm) {
        reportForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submitBtn = reportForm.querySelector('[data-submit-report]');
            const errorBox = reportForm.querySelector('[data-form-error]');
            if (!submitBtn || submitBtn.disabled) {
                return;
            }
            if (!reportQuoteId) {
                closeDialog(reportDialog);
                return;
            }
            const selected = reportForm.querySelector('input[name="reason"]:checked');
            if (!selected) {
                setFormError(errorBox, 'Выберите причину жалобы.');
                return;
            }

            setFormError(errorBox, '');
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
            submitBtn.textContent = 'Отправляем…';

            const id = reportQuoteId;
            try {
                const result = await api('/api/v1/quotes/' + encodeURIComponent(id) + '/report/', {
                    reason: selected.value
                });
                reportQuoteId = null;
                closeDialog(reportDialog);
                resetReportForm();
                if (result.hidden) {
                    showToast('Спасибо. Жалоба принята, цитата скрыта до проверки модератором.', false);
                    removeQuoteCards(id);
                } else if (result.accepted === false) {
                    showToast('Вы уже жаловались на эту цитату. Повторная жалоба не учитывается.', false);
                } else {
                    showToast('Спасибо, жалоба принята. Модератор проверит цитату.', false);
                }
            } catch (error) {
                setFormError(errorBox, formatApiError(error));
                if (error.status === 404) {
                    reportQuoteId = null;
                    closeDialog(reportDialog);
                    removeQuoteCards(id);
                }
            } finally {
                submitBtn.disabled = false;
                submitBtn.removeAttribute('aria-busy');
                submitBtn.textContent = 'Отправить жалобу';
            }
        });
    }

    // ------------------------------------------------------------------
    // Поделиться и копирование ссылки
    // ------------------------------------------------------------------

    const linkDialog = document.getElementById('link-dialog');

    function openLinkDialog(url, hint) {
        if (!linkDialog) {
            window.prompt('Скопируйте ссылку:', url);
            return;
        }
        const input = linkDialog.querySelector('[data-link-value]');
        const hintEl = linkDialog.querySelector('[data-link-hint]');
        if (hintEl) {
            hintEl.textContent = hint || 'Скопируйте ссылку вручную.';
        }
        if (input) {
            input.value = url;
        }
        openDialog(linkDialog);
        window.setTimeout(() => {
            if (input) {
                input.focus();
                input.select();
            }
        }, 30);
    }

    async function copyUrl(url) {
        let copied = false;
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(url);
                copied = true;
            }
        } catch (clipboardError) {
            copied = false;
        }
        if (copied) {
            showToast('Ссылка скопирована.');
            return;
        }
        openLinkDialog(url, 'Буфер обмена недоступен — скопируйте ссылку вручную.');
    }

    async function copyText(text) {
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);
                return true;
            }
        } catch (clipboardError) {
            // Попробуем запасной способ ниже.
        }
        try {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.top = '-1000px';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            const copied = document.execCommand('copy');
            area.remove();
            return copied;
        } catch (fallbackError) {
            return false;
        }
    }

    async function shareUrl(url, title) {
        if (typeof navigator.share === 'function') {
            try {
                await navigator.share({ title: title || document.title, url: url });
                return;
            } catch (shareError) {
                if (shareError && shareError.name === 'AbortError') {
                    return;
                }
            }
        }
        await copyUrl(url);
    }

    function absoluteUrl(raw) {
        try {
            return new URL(raw, window.location.origin).href;
        } catch (urlError) {
            return raw;
        }
    }

    // ------------------------------------------------------------------
    // Подгрузка ленты без перезагрузки
    // ------------------------------------------------------------------

    async function loadMore(button) {
        if (button.getAttribute('aria-busy') === 'true') {
            return;
        }
        const url = button.getAttribute('href');
        const feed = document.querySelector('[data-feed]');
        if (!url || !feed) {
            return;
        }
        const originalText = button.textContent;
        button.setAttribute('aria-busy', 'true');
        button.textContent = 'Загружаем…';

        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { 'X-Partial': '1', 'Accept': 'text/html' }
            });
            if (!response.ok) {
                throw new Error('Не удалось загрузить цитаты. Попробуйте ещё раз.');
            }
            const html = await response.text();
            const template = document.createElement('template');
            template.innerHTML = html.trim();

            const newCards = Array.from(template.content.querySelectorAll('[data-quote-card]'));
            newCards.forEach((card) => {
                feed.appendChild(card);
                initQuoteCard(card);
            });

            const oldPagination = button.closest('[data-pagination]');
            const newPagination = template.content.querySelector('[data-pagination]');
            if (oldPagination) {
                if (newPagination) {
                    oldPagination.replaceWith(newPagination);
                } else {
                    oldPagination.remove();
                }
            }
        } catch (error) {
            button.removeAttribute('aria-busy');
            button.textContent = originalText;
            showToast((error && error.message) || 'Не удалось загрузить цитаты. Попробуйте ещё раз.', true);
        }
    }

    // ------------------------------------------------------------------
    // Восстановление позиции ленты при возврате из карточки
    // ------------------------------------------------------------------

    const hasFeed = Boolean(document.querySelector('[data-feed]'));
    const scrollKey = () => 'quotes_scroll:' + window.location.pathname + window.location.search;

    if (hasFeed) {
        let pendingScroll = false;
        let lastScrollY = window.scrollY;

        window.addEventListener('scroll', () => {
            lastScrollY = window.scrollY;
            if (pendingScroll) {
                return;
            }
            pendingScroll = true;
            window.requestAnimationFrame(() => {
                pendingScroll = false;
                try {
                    window.sessionStorage.setItem(scrollKey(), String(lastScrollY));
                } catch (storageError) {
                    // storage может быть недоступен в приватном режиме.
                }
            });
        }, { passive: true });

        window.addEventListener('pagehide', () => {
            try {
                window.sessionStorage.setItem(scrollKey(), String(window.scrollY));
            } catch (storageError) {
                // ignore
            }
        });

        const restoreScroll = () => {
            let navType = '';
            if (window.performance && typeof window.performance.getEntriesByType === 'function') {
                const entries = window.performance.getEntriesByType('navigation');
                if (entries.length > 0 && entries[0].type) {
                    navType = entries[0].type;
                }
            }
            if (navType !== 'back_forward') {
                return;
            }
            let saved = null;
            try {
                saved = window.sessionStorage.getItem(scrollKey());
            } catch (storageError) {
                saved = null;
            }
            if (saved === null) {
                return;
            }
            const y = Number.parseInt(saved, 10);
            if (Number.isFinite(y) && y > 0) {
                window.requestAnimationFrame(() => {
                    window.scrollTo(0, y);
                    try {
                        window.sessionStorage.removeItem(scrollKey());
                    } catch (storageError) {
                        // ignore
                    }
                });
            }
        };

        if (document.readyState === 'complete') {
            restoreScroll();
        } else {
            window.addEventListener('load', restoreScroll, { once: true });
        }
    }

    // ------------------------------------------------------------------
    // Делегирование кликов
    // ------------------------------------------------------------------

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const closeBtn = target.closest('[data-close-dialog]');
        if (closeBtn) {
            closeDialog(closeBtn.closest('dialog'));
            return;
        }

        const openAddBtn = target.closest('[data-open-add]');
        if (openAddBtn) {
            event.preventDefault();
            openAddDialog();
            return;
        }

        const likeBtn = target.closest('[data-like]');
        if (likeBtn) {
            event.preventDefault();
            toggleLike(likeBtn);
            return;
        }

        const reportBtn = target.closest('[data-report]');
        if (reportBtn) {
            event.preventDefault();
            openReportDialog(reportBtn.dataset.report || '');
            return;
        }

        const copyTextBtn = target.closest('[data-copy-text]');
        if (copyTextBtn) {
            event.preventDefault();
            const text = copyTextBtn.dataset.copyText || '';
            if (text === '') {
                showToast('Текст цитаты пуст — нечего копировать.', true);
                return;
            }
            copyText(text).then((copied) => {
                if (copied) {
                    showToast('Цитата скопирована.');
                } else {
                    showToast('Не удалось скопировать. Выделите текст цитаты вручную.', true);
                }
            });
            return;
        }

        const copyBtn = target.closest('[data-copy]');
        if (copyBtn) {
            event.preventDefault();
            copyUrl(absoluteUrl(copyBtn.dataset.copy || ''));
            return;
        }

        const shareBtn = target.closest('[data-share]');
        if (shareBtn) {
            event.preventDefault();
            shareUrl(absoluteUrl(shareBtn.dataset.share || ''), shareBtn.dataset.shareTitle || '');
            return;
        }

        const moreBtn = target.closest('[data-load-more]');
        if (moreBtn) {
            event.preventDefault();
            loadMore(moreBtn);
        }
    });
})();
