'use strict';

(() => {
    const fieldset = document.querySelector('[data-practicum-fields]');
    if (!fieldset) return;
    const checkbox = fieldset.querySelector('[data-sponsor-same]');
    const controls = fieldset.querySelectorAll('input:not([data-sponsor-same]), select, textarea');
    const update = () => controls.forEach(control => control.disabled = checkbox.checked);
    checkbox.addEventListener('change', update);
    update();
})();
