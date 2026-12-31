// Regresión del PIN: Wi-Fi activo con servidor caído y rechazos explícitos.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../pos1.js'), 'utf8');
const csrf = source.slice(source.indexOf('async function ensurePosCsrfToken('), source.indexOf('\nfunction notifyOvernightCashSession'));
const login = source.slice(source.indexOf('async function verifyPin()'), source.indexOf('// ── PIN Lockout'));
const displayCashier = source.slice(source.indexOf('function updateCashierDisplay()'), source.indexOf('function unlockPos()'));
const response = (status, data) => ({ ok: status >= 200 && status < 300, status, json: async () => data });
async function scenario({online = true, csrfStatus = 200, loginStatus = 200, transport, localValid = true, otherBranch = false, appearance, singleWarehouse = false, cashierName = 'Prueba', reauth = false, serverLockPromise = Promise.resolve(), beforeFetch} = {}) {
    const calls = { local: 0, unlocked: 0, refresh: 0, picker: 0, login: 0, messages: [] };
    const active = { id_empresa: 1, id_sucursal: 2, id_almacen: 3 };
    const cashier = { ...active, nombre: cashierName, cajero: cashierName, rol: 'cajero', appearance_id: 'cashier:7' };
    const labels = Array.from({length: 3}, () => ({textContent: 'Yoelito'}));
    const context = {
        navigator: { onLine: online }, performance, console,
        posServerLockPromise: serverLockPromise,
        setTimeout: fn => { fn(); return 1; },
        document: { getElementById: id => id === 'cashierName' ? labels[0] : null, querySelectorAll: () => labels.slice(1) },
        pinLockedUntil: 0, pinLoginInProgress: false, enteredPin: '123456', pinAttempts: 0,
        PIN_MAX_ATTEMPTS: 5, pinEntryMode: reauth ? 'modal' : 'main', currentCashier: 'Yoelito', currentRole: '',
        pendingSessionRetry: null, closeSessionLoginModal: () => {},
        ALMACENES_BY_SUCURSAL: { 2: singleWarehouse ? [{ id: 3 }] : [{ id: 3 }, { id: 4 }] },
        window: {
            PosAppearance: appearance === 'current' ? {setUser: user => {calls.preferenceUser = user;}} : appearance,
            POS_ACTIVE_CONTEXT: active,
            posCache: { db: {},
                rememberAuthenticatedCashier: async () => {},
                verifyCajeroOffline: async () => { calls.local++; return localValid ? { ...cashier, id_sucursal: otherBranch ? 4 : 2 } : null; }
            },
            showAlmacenPicker: () => { calls.picker++; },
            location: { reload: () => { throw new Error('Recarga inesperada'); } }
        },
        fetch: async url => {
            if (beforeFetch) beforeFetch();
            if (transport) throw transport;
            if (url.includes('action=csrf')) return response(csrfStatus, csrfStatus === 200
                ? { status: 'success', csrf_token: 'a'.repeat(32) } : { status: 'error' });
            calls.login++;
            return response(loginStatus, loginStatus === 200 ? { status: 'success', ...cashier } : { status: 'error', msg: 'Rechazado' });
        },
        getPosJsonHeaders: () => ({}), setPinLoginBusy: () => {}, logAuthEvent: () => {},
        showToast: msg => calls.messages.push(msg), updateAuthModeBadge: mode => { calls.mode = mode; },
        updatePinDisplay: () => {}, showPinAttemptDots: () => {}, activatePinLockout: () => {},
        Synth: { tada: () => {} }, applyRoleRestrictions: () => {}, startInactivityTimer: () => {},
        unlockPos: () => { calls.unlocked++; context.updateCashierDisplay(); }, refreshProducts: async () => { calls.refresh++; },
        checkCashStatusSilent: async () => {},
    };
    vm.createContext(context);
    vm.runInContext(csrf + '\n' + displayCashier + '\n' + login, context);
    await context.verifyPin();
    calls.cashier = context.currentCashier;
    calls.labels = labels.map(label => label.textContent);
    return calls;
}
(async () => {
    for (const options of [
        {online: false, transport: new TypeError('Sin LAN')}, {transport: new TypeError('Servidor apagado')},
        {transport: Object.assign(new Error('Timeout'), {name: 'TimeoutError'})},
        {csrfStatus: 503}, {loginStatus: 503},
    ]) {
        const result = await scenario(options);
        assert.equal(result.unlocked, 1, JSON.stringify(options));
        assert.equal(result.mode, 'offline');
        assert.equal(result.local, 1);
        assert.equal(result.refresh, 0, 'El login offline no debe consultar el catálogo');
        assert.equal(result.picker, 0, 'El login offline no debe ofrecer cambiar de almacén');
    }
    for (const options of [{csrfStatus: 403}, {loginStatus: 401}, {loginStatus: 403}, {loginStatus: 429}]) {
        const result = await scenario(options);
        assert.equal(result.local, 0, 'Un rechazo explícito nunca permite fallback local');
        assert.equal(result.unlocked, 0);
    }
    assert.equal((await scenario({csrfStatus: 503, localValid: false})).unlocked, 0);
    assert.equal((await scenario({csrfStatus: 503, otherBranch: true})).unlocked, 0);
    const online = await scenario();
    assert.equal(online.local, 0);
    assert.equal(online.mode, 'online');
    const lan = await scenario({ online: false, localValid: false });
    assert.equal(lan.local, 0, 'Con servidor LAN disponible no se necesita un verificador previo');
    assert.equal(lan.mode, 'online', 'La ausencia de internet no debe forzar acceso offline');
    assert.equal(lan.login, 1);
    const rejectedLan = await scenario({ online: false, loginStatus: 401 });
    assert.equal(rejectedLan.local, 0, 'El navegador sin internet no permite ignorar un rechazo del servidor LAN');
    assert.equal(rejectedLan.unlocked, 0);
    const staleAppearance = {get: () => 'classic'};
    const staleLan = await scenario({online: false, appearance: staleAppearance, singleWarehouse: true});
    assert.equal(staleLan.unlocked, 1, 'Una revisión antigua de preferencias no debe bloquear el PIN en LAN');
    assert.equal(staleLan.mode, 'online');
    const staleOffline = await scenario({transport: new TypeError('Sin LAN'), appearance: staleAppearance});
    assert.equal(staleOffline.unlocked, 1, 'Una revisión antigua de preferencias no debe bloquear el PIN offline');
    assert.equal(staleOffline.mode, 'offline');
    const currentAppearance = await scenario({appearance: 'current', singleWarehouse: true});
    assert.equal(currentAppearance.unlocked, 1);
    assert.equal(currentAppearance.preferenceUser.id, 'cashier:7');
    assert.equal(currentAppearance.preferenceUser.empresa, 1);
    for (const options of [
        {singleWarehouse: true},
        {transport: new TypeError('Sin LAN')},
        {singleWarehouse: true, reauth: true},
    ]) {
        const grey = await scenario({...options, cashierName: 'Grey'});
        assert.equal(grey.cashier, 'Grey', 'El PIN nuevo debe sustituir la identidad anterior');
        assert.deepEqual(grey.labels, ['Grey', 'Grey', 'Grey'], 'La cabecera y el menú deben mostrar el cajero del PIN, incluso al reautenticar');
    }
    let lockFinished = false;
    const gate = new Promise(resolve => setImmediate(() => { lockFinished = true; resolve(); }));
    const afterLock = await scenario({singleWarehouse: true, serverLockPromise: gate, beforeFetch: () => assert(lockFinished, 'El PIN no debe comenzar antes de terminar el bloqueo del servidor')});
    assert.equal(afterLock.unlocked, 1);
    console.log('21 escenarios del PIN correctos: LAN, offline, rechazos, aislamiento, preferencias, identidad y bloqueo pendiente.');
})().catch(error => { console.error(error); process.exitCode = 1; });
