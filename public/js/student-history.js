'use strict';

document.addEventListener('click', event => {
    const open = event.target.closest('[data-history-open]');
    if (open) document.getElementById(open.dataset.historyOpen).showModal();
    const close = event.target.closest('[data-history-close]');
    if (close) close.closest('dialog').close();
});

document.addEventListener('submit', event => {
    if (event.target.matches('[data-history-delete]') && !confirm('Delete this status history event? The current status will not change.')) {
        event.preventDefault();
    }
}, true);
