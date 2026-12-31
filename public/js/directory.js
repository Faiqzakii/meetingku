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
    const close = event.target.closest('[data-directory-close]');
    if (close) close.closest('dialog').close();
});

document.querySelector('.directory-dialog[data-reopen]')?.showModal();
