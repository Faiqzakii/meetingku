document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-directory-dialog]');
    if (trigger) {
        const dialog = document.getElementById(trigger.dataset.directoryDialog);
        if (trigger.hasAttribute('data-remove')) {
            dialog.querySelector('[data-record]').textContent = trigger.dataset.remove;
            dialog.querySelector('form').action = trigger.dataset.action;
        }
        dialog.showModal();
        return;
    }
    const cancel = event.target.closest('[data-directory-cancel]');
    if (cancel) {
        const selection = cancel.closest('details');
        selection.open = false;
        selection.querySelector('summary').focus();
        return;
    }
    const close = event.target.closest('[data-directory-close]');
    if (close) close.closest('dialog').close();
});

const menaraDialog = document.getElementById('menaraDialog');
if (menaraDialog) {
    const query = document.getElementById('menaraQuery');
    const selectMenaraItem = idx => {
        menaraDialog.querySelectorAll('[data-menara-select]').forEach(btn => {
            const active = btn.dataset.menaraSelect === idx;
            btn.classList.toggle('is-selected', active);
            btn.setAttribute('aria-selected', String(active));
        });
        menaraDialog.querySelectorAll('[data-menara-panel]').forEach(panel => {
            panel.hidden = panel.dataset.menaraPanel !== idx;
        });
    };
    menaraDialog.addEventListener('click', event => {
        const option = event.target.closest('[data-menara-select]');
        if (option) selectMenaraItem(option.dataset.menaraSelect);
    });
    menaraDialog.addEventListener('keydown', event => {
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        const options = [...menaraDialog.querySelectorAll('[data-menara-select]')];
        const current = options.indexOf(document.activeElement);
        if (current === -1) return;
        event.preventDefault();
        const next = options[(current + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length];
        selectMenaraItem(next.dataset.menaraSelect);
        next.focus();
    });
    query.addEventListener('input', () => {
        if (query.value !== query.defaultValue) {
            const results = document.getElementById('menaraResults');
            if (results) results.replaceChildren();
        }
    });
    menaraDialog.addEventListener('close', () => {
        document.querySelector('[data-directory-dialog="menaraDialog"]')?.focus();
    });
}

document.querySelector('.directory-dialog[data-reopen]')?.showModal();
