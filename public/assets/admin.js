/* Quotes — админка: подтверждение решений и защита от двойной отправки. */
(() => {
    'use strict';

    const forms = document.querySelectorAll('[data-decision-form]');

    forms.forEach((form) => {
        const note = form.querySelector('textarea[name="note"]');

        if (note) {
            note.addEventListener('input', () => {
                note.setCustomValidity('');
            });
        }

        form.addEventListener('submit', (event) => {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }

            if (note && note.value.trim() === '') {
                event.preventDefault();
                note.setCustomValidity('Добавьте заметку к решению.');
                note.reportValidity();
                note.focus();
                return;
            }

            const submitter = event.submitter || null;
            const confirmText = submitter && submitter.dataset ? submitter.dataset.confirm : '';
            if (confirmText) {
                const confirmed = window.confirm(confirmText);
                if (!confirmed) {
                    event.preventDefault();
                    return;
                }
            }

            form.dataset.submitting = '1';
            form.querySelectorAll('button[type="submit"]').forEach((button) => {
                if (button !== submitter) {
                    button.disabled = true;
                }
            });
            if (submitter) {
                submitter.setAttribute('aria-busy', 'true');
            }
        });
    });

    // Если страница восстановлена из bfcache, возвращаем кнопки в рабочее состояние.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) {
            return;
        }
        document.querySelectorAll('[data-decision-form]').forEach((form) => {
            delete form.dataset.submitting;
            form.querySelectorAll('button[type="submit"]').forEach((button) => {
                button.disabled = false;
                button.removeAttribute('aria-busy');
            });
        });
    });
})();
