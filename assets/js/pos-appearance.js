// Preferencias locales por empresa y cajero; nunca se almacena su PIN.
window.PosAppearance = (() => {
    'use strict';
    let storageKey = null;
    const defaults = { cartView: 'classic', strongSelection: false, uniformProducts: false, consistentColors: false, compactHeader: false, hideLanBanner: false, showSaleTicket: true, darkMode: false, syncDetails: false, remember: true, keypadCollapsed: false, keypadExpanded: false, hideEmptyPanel: false, textScale: 1 };
    let settings = { ...defaults };
    let pending = 0;
    function load(user) {
        storageKey = user && user.id ? 'pos_appearance_v1_e' + Number(user.empresa || 1) + '_u' + encodeURIComponent(user.id) : null;
        settings = { ...defaults };
        try {
            const saved = storageKey ? JSON.parse(localStorage.getItem(storageKey) || 'null') : null;
            if (saved && saved.remember === false) settings.remember = false;
            else if (saved) {
                for (const key of Object.keys(defaults)) {
                    if (typeof saved[key] === typeof defaults[key]) settings[key] = saved[key];
                }
                if (!['classic', 'columns'].includes(settings.cartView)) settings.cartView = 'classic';
                if (!Number.isFinite(settings.textScale)) settings.textScale = 1;
                settings.textScale = Math.max(.65, Math.min(1.8, settings.textScale));
            }
        } catch (e) { /* Usar la vista inicial si no hay preferencias válidas. */ }
    }
    load(window.POS_APPEARANCE_USER);
    function save() {
        if (!storageKey) return;
        try {
            const panel = document.querySelector('.left-panel');
            const scale = panel && Number(panel.style.getPropertyValue('--cart-text-scale'));
            if (scale > 0) settings.textScale = scale;
            localStorage.setItem(storageKey, JSON.stringify(settings.remember ? settings : { remember: false }));
        } catch (e) { /* Los cambios siguen activos durante esta sesión. */ }
    }
    function setUser(user) {
        save();
        window.POS_APPEARANCE_USER = user || null;
        load(user);
        if (typeof window.setPosCartTextScale === 'function') window.setPosCartTextScale(settings.textScale);
        else document.querySelector('.left-panel')?.style.setProperty('--cart-text-scale', String(settings.textScale));
        document.body.classList.remove('pos-keypad-expanded');
        apply();
        if (typeof renderCart === 'function') renderCart();
    }
    function apply() {
        const classes = { strongSelection: 'pos-selection-strong', uniformProducts: 'pos-uniform-products', consistentColors: 'pos-consistent-colors', compactHeader: 'pos-compact-header', hideLanBanner: 'pos-hide-lan-banner', darkMode: 'pos-dark', keypadCollapsed: 'pos-keypad-collapsed' };
        for (const [key, name] of Object.entries(classes)) document.body.classList.toggle(name, settings[key]);
        document.body.classList.toggle('pos-keypad-expanded', settings.keypadExpanded);
        document.body.classList.toggle('pos-cart-columns', settings.cartView === 'columns');
        applySaleTicket();
        const button = document.getElementById('collapsePosKeypad');
        if (button) {
            const expanded = !settings.keypadCollapsed && (settings.keypadExpanded || window.matchMedia('(orientation: landscape)').matches);
            button.setAttribute('aria-expanded', String(expanded));
            button.setAttribute('aria-label', expanded ? 'Ocultar botones del teclado' : 'Mostrar botones del teclado');
            button.title = button.getAttribute('aria-label');
            button.innerHTML = '<i class="fas fa-arrow-' + (expanded ? 'down' : 'up') + '" aria-hidden="true"></i>';
        }
        updateSync(pending);
        updateEmptyCart(document.querySelectorAll('#cartContainer .cart-item').length);
    }
    function applySaleTicket() {
        const ticket = document.getElementById('printTicket');
        if (ticket) ticket.checked = settings.showSaleTicket;
    }
    function updateEmptyCart(lines) {
        document.body.classList.toggle('pos-empty-panel-hidden', settings.hideEmptyPanel && lines === 0);
    }
    function updateSync(count) {
        pending = count;
        const summary = document.getElementById('posSyncSummary');
        if (!summary) return;
        summary.hidden = !settings.syncDetails;
        if (!settings.syncDetails) return;
        const monitor = window.connectionMonitor;
        const online = monitor ? monitor.isOnline : (typeof posServerAvailable === 'function' ? posServerAvailable() : navigator.onLine);
        let confirmed = null;
        try { confirmed = JSON.parse(localStorage.getItem('pos_last_confirmed_sync_' + (window.POS_STORAGE_SCOPE || 'e1_s1_a1_c0')) || 'null'); } catch (e) {}
        const timestamp = Number(confirmed && confirmed.timestamp);
        const last = timestamp > 0 ? new Date(timestamp).toLocaleString('es') : 'Sin ventas sincronizadas registradas';
        summary.textContent = (online ? 'Servidor conectado' : 'Sin conexión al servidor') + ' · ' + pending + ' venta(s) pendientes · Última sincronización: ' + last;
        summary.classList.toggle('pos-sync-offline', !online);
    }
    function toggleKeypad() {
        const keypad = document.getElementById('keypadContainer');
        settings.keypadCollapsed = !!keypad && getComputedStyle(keypad).display !== 'none';
        settings.keypadExpanded = !settings.keypadCollapsed;
        apply();
        save();
    }
    function open() {
        const modal = document.getElementById('posAppearanceModal');
        if (!modal) return;
        for (const input of modal.querySelectorAll('[data-pos-option]')) {
            const value = settings[input.dataset.posOption];
            if (input.type === 'checkbox') input.checked = value;
            else input.value = value;
        }
        const panel = document.querySelector('.left-panel');
        const size = modal.querySelector('#posCartTextSize');
        size.value = Math.round(Number(panel?.style.getPropertyValue('--cart-text-scale') || 1) * 100);
        modal.querySelector('#posCartTextSizeValue').textContent = size.value + '%';
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }
    function init() {
        document.querySelector('.left-panel')?.style.setProperty('--cart-text-scale', String(settings.textScale));
        apply();
        document.getElementById('paymentModal')?.addEventListener('show.bs.modal', applySaleTicket);
        const modal = document.getElementById('posAppearanceModal');
        if (!modal) return;
        modal.addEventListener('change', event => {
            const key = event.target.dataset.posOption;
            if (!(key in defaults)) return;
            settings[key] = event.target.type === 'checkbox' ? event.target.checked : event.target.value;
            apply();
            save();
            if (key === 'cartView' && typeof renderCart === 'function') renderCart();
            if (key === 'syncDetails' && typeof updateSyncKeypadButton === 'function') updateSyncKeypadButton();
        });
        modal.querySelector('#posCartTextSize').addEventListener('input', event => {
            const value = Number(event.target.value) / 100;
            if (typeof window.setPosCartTextScale === 'function') window.setPosCartTextScale(value);
            modal.querySelector('#posCartTextSizeValue').textContent = event.target.value + '%';
            save();
        });
    }
    document.addEventListener('DOMContentLoaded', init);
    window.matchMedia('(orientation: landscape)').addEventListener('change', apply);
    window.toggleMobileKeypad = toggleKeypad;
    return { open, toggleKeypad, updateSync, updateEmptyCart, setUser, save, get: key => settings[key] };
})();
