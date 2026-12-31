// El modo se guarda en el servidor y se comparte entre todas sus cajas.
(function () {
    'use strict';
    document.querySelectorAll('[data-lan-config]').forEach(function (form) {
        const toggle = form.querySelector('[name="solo_lan"]');
        const input = form.querySelector('[name="lan_url_base"]');
        const pending = form.querySelector('[data-lan-pending]');
        const initialMode = toggle.checked;
        const initialUrl = input.value;
        function update() {
            input.disabled = !toggle.checked;
            input.required = toggle.checked;
            pending.textContent = toggle.checked !== initialMode || (toggle.checked && input.value !== initialUrl)
                ? 'Cambios pendientes de guardar.' : '';
        }
        toggle.addEventListener('change', update);
        input.addEventListener('input', update);
        update();
    });
})();
