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
    query.addEventListener('input', () => {
        if (query.value !== query.defaultValue) document.getElementById('menaraResults')?.remove();
    });
    menaraDialog.addEventListener('close', () => {
        const selection = menaraDialog.querySelector('details[open]');
        if (selection) selection.open = false;
        document.querySelector('[data-directory-dialog="menaraDialog"]').focus();
    });
}

document.querySelector('.directory-dialog[data-reopen]')?.showModal();
