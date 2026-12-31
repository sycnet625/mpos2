// La pérdida de internet no debe impedir usar el servidor LAN ni vaciar colas fallidas.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../pos1.js'), 'utf8');
const extract = (from, to) => source.slice(source.indexOf(from), source.indexOf(to, source.indexOf(from)));
const helpers = extract('function posServerAvailable()', '\nfunction notifyOvernightCashSession');
const stock = extract('async function checkLiveStockForCart(', '\nfunction toggleServiceOptions');
const sync = extract('async function syncAllPending()', '\nasync function syncManual');
async function scenario({server = true, saveSucceeds = true, unknown = false, conflict = false, database = false, storageFails = false} = {}) {
    const queue = [{uuid: 'prueba-lan', items: [{id: 'prueba', qty: 1}]}];
    const storage = new Map([['cola', JSON.stringify(queue)]]);
    const savedConflicts = {};
    let localSales = database ? [{...queue[0], id: 12}] : [];
    const calls = [];
    const context = {
        navigator: {onLine: false}, window: unknown ? {} : {connectionMonitor: {isOnline: server, lastOkAt: server ? Date.now() : 0, consecutiveFailures: server ? 0 : 2}},
        console, QUEUE_KEY: 'cola', POS_STORAGE_SCOPE: 'prueba', offlineSyncInProgress: false,
        document: {getElementById: () => null},
        localStorage: {getItem: k => storage.get(k) || null, setItem: (k,v) => {
            if (k === 'cola' && storageFails) throw new Error('Almacenamiento no disponible');
            storage.set(k,v);
        }},
        sessionStorage: {setItem: () => {}},
        readStorageArray: k => JSON.parse(storage.get(k) || '[]'),
        getPosJsonHeaders: () => ({}),
        fetch: async (url, options) => {
            calls.push(url);
            if (url.includes('action=csrf')) return {ok: true, json: async () => ({status: 'success', csrf_token: 'a'.repeat(32)})};
            if (url === 'pagos_api.php') return {json: async () => ({all_ok: true, out: []})};
            if (url === 'pos_save.php') {
                assert.equal(JSON.parse(options.body).uuid, 'prueba-lan');
                if (!saveSucceeds) throw new TypeError('Servidor perdido durante el envío');
                return conflict
                    ? {ok: false, json: async () => ({status: 'error', msg: 'Stock insuficiente'})}
                    : {ok: true, json: async () => ({status: 'success', id: 1})};
            }
            throw new Error('Petición inesperada: ' + url);
        },
        notifyOvernightCashSession: () => {}, clearSyncConflict: () => {}, collectSaleStockCodes: () => {},
        showToast: () => {}, Synth: {tada: () => {}}, updateOnlineStatus: () => {},
        handleSessionAuthFailure: async () => false,
        readSyncConflicts: () => savedConflicts, saveSyncConflicts: () => {},
        alert: () => {}, openPendingSyncPanel: () => {},
        openSessionLoginModal: () => { throw new Error('No debe pedir reautenticación'); }
    };
    if (database) context.window.posCache = {
        db: true,
        getPendingSales: async () => localSales,
        markSaleSynced: async id => { localSales = localSales.filter(sale => sale.id !== id); }
    };
    vm.createContext(context);
    vm.runInContext(helpers + '\n' + stock + '\n' + sync, context);
    const liveStock = await context.checkLiveStockForCart(queue[0].items);
    const result = await context.syncAllPending();
    return {result, calls, liveStock, pending: JSON.parse(storage.get('cola')), localSales, savedConflicts,
        lockReleased: vm.runInContext('offlineSyncInProgress === false', context)};
}
(async () => {
    for (const options of [{}, {unknown: true}]) {
        const result = await scenario(options);
        assert.equal(result.liveStock.online, true);
        assert.equal(result.result.synced, 1);
        assert.equal(result.pending.length, 0);
        assert(result.calls.includes('pagos_api.php'));
        assert(result.calls.includes('pos_save.php'));
    }
    const offline = await scenario({server: false});
    assert.equal(offline.liveStock.online, false);
    assert.equal(offline.result.synced, 0);
    assert.equal(offline.pending.length, 1);
    assert.equal(offline.calls.length, 0);
    const lost = await scenario({saveSucceeds: false});
    assert.equal(lost.result.synced, 0);
    assert.equal(lost.result.errors, 1);
    assert.equal(lost.pending.length, 1, 'Un fallo LAN no puede borrar la venta pendiente');
    const duplicate = await scenario({database: true});
    assert.equal(duplicate.calls.filter(url => url === 'pos_save.php').length, 1);
    assert.equal(duplicate.pending.length + duplicate.localSales.length, 0);
    const rejected = await scenario({database: true, conflict: true});
    assert.equal(rejected.result.errors, 1);
    assert.equal(rejected.savedConflicts['prueba-lan'], 'Stock insuficiente');
    assert.equal(rejected.pending.length, 1);
    assert.equal(rejected.localSales.length, 1);
    const unavailable = await scenario({storageFails: true});
    assert.equal(unavailable.result.storageError, true);
    assert.equal(unavailable.pending.length, 1);
    assert.equal(unavailable.lockReleased, true);
    console.log('LAN sin internet: consulta de stock y sincronización correctas; las ventas se conservan al perder el servidor.');
})().catch(error => { console.error(error); process.exitCode = 1; });
