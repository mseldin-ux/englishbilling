'use strict';

(() => {
    const form = document.querySelector('[data-education-form]');
    const rows = document.getElementById('age-count-rows');
    const container = document.getElementById('age-counts');
    const template = document.getElementById('age-count-row-template');
    const type = document.getElementById('education-field-practicum_type');
    const other = document.querySelector('[data-other-practicum]');
    if (!form || !rows || !container || !template) return;

    form.addEventListener('input', () => form.classList.add('dirty'));
    form.addEventListener('change', () => form.classList.add('dirty'));
    form.addEventListener('submit', () => { form.dataset.saving = '1'; });
    document.getElementById('add-age-count').addEventListener('click', () => {
        const index = Number(container.dataset.nextIndex);
        container.dataset.nextIndex = String(index + 1);
        rows.append(template.content.cloneNode(true));
        rows.lastElementChild.querySelectorAll('[name]').forEach(control => {
            control.name = control.name.replace('__INDEX__', String(index));
        });
    });
    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-remove-age-count]');
        if (button) button.closest('[data-age-count-row]').remove();
    });

    document.querySelectorAll('[data-existing-practicum-visit]').forEach(visitForm => {
        visitForm.addEventListener('input', () => visitForm.classList.add('dirty'));
        visitForm.addEventListener('change', () => visitForm.classList.add('dirty'));
        visitForm.addEventListener('submit', event => {
            if (!confirm('Are you sure you want to modify this existing practicum visit?')) {
                event.preventDefault();
                return;
            }
            visitForm.elements.confirmed.value = '1';
            visitForm.dataset.saving = '1';
        });
    });

    document.querySelectorAll('[data-new-practicum-visit]').forEach(visitForm => {
        visitForm.addEventListener('input', () => visitForm.classList.add('dirty'));
        visitForm.addEventListener('change', () => visitForm.classList.add('dirty'));
        visitForm.addEventListener('submit', () => { visitForm.dataset.saving = '1'; });
    });

    function showOtherType() {
        if (other) other.hidden = type?.value !== 'Other';
    }
    type?.addEventListener('change', showOtherType);
    showOtherType();
})();
