// Abrir el POS real con perfil vacío y bloquear toda petición exterior.
const assert = require('node:assert/strict');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');
(async () => {
    const base = new URL(process.env.POS_LAN_TEST_URL || 'https://pos.lan');
    const args = ['--no-sandbox', '--disable-setuid-sandbox', '--proxy-server=direct://', '--proxy-bypass-list=*'];
    if (process.env.POS_LAN_TEST_RESOLVE) args.push('--host-resolver-rules=MAP pos.lan ' + process.env.POS_LAN_TEST_RESOLVE);
    // Solo la clave pública del certificado temporal de la prueba aislada.
    if (process.env.POS_LAN_TEST_SPKI) args.push('--ignore-certificate-errors-spki-list=' + process.env.POS_LAN_TEST_SPKI);
    const browser = await puppeteer.launch({
        executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',
        headless: true, pipe: true, args
    });
    try {
        const page = await browser.newPage();
        const external = [], errors = [], missing = [], writes = [], resources = new Set();
        const registrosCaja = [];
        await page.evaluateOnNewDocument(() => {
            Object.defineProperty(Navigator.prototype, 'onLine', {get: () => false, configurable: true});
        });
        page.on('pageerror', error => errors.push(error.message));
        await page.setRequestInterception(true);
        page.on('request', async request => {
            const url = new URL(request.url());
            if (url.protocol === 'data:' || url.protocol === 'blob:') return request.continue();
            if (url.origin !== base.origin) { external.push(url.origin + url.pathname); return request.abort(); }
            if (url.pathname === '/pos.php' && url.searchParams.has('caja_lan') && request.method() === 'POST') {
                registrosCaja.push(JSON.parse(request.postData()));
                return request.respond({status: 200, contentType: 'application/json', body: '{"status":"success"}'});
            }
            if (!['GET', 'HEAD'].includes(request.method())) { writes.push(url.pathname); return request.abort(); }
            resources.add(url.pathname);
            return request.continue();
        });
        page.on('response', response => {
            const url = new URL(response.url());
            if (response.status() >= 400 && /\.(?:js|css|woff2?|ttf|png|jpg|webp|mp3)$/.test(url.pathname)) {
                missing.push({path: url.pathname, status: response.status()});
            }
        });
        const response = await page.goto(new URL('/pos/', base).href, {waitUntil: 'networkidle0', timeout: 60000});
        assert.equal(response.status(), 200);
        await page.waitForFunction(() => window.posCache?.db && window.connectionMonitor?.isOnline === true, {timeout: 20000});
        await page.waitForFunction(() => navigator.serviceWorker?.controller, {timeout: 30000});
        const state = await page.evaluate(() => ({
            origin: location.origin, navegadorConInternet: navigator.onLine,
            contextoSeguro: window.isSecureContext, webCrypto: !!window.crypto?.subtle,
            pinVisible: !!document.querySelector('#pinOverlay') && getComputedStyle(document.querySelector('#pinOverlay')).display !== 'none',
            tecladoPin: document.querySelectorAll('#pinGrid button').length,
            controladorPin: typeof window.verifyPin === 'function' && window.verifyPin.toString().includes('pageContextBeforeLogin'),
            servidorDisponible: window.posServerAvailable(),
            indexedDB: !!window.posCache?.db,
            serviceWorker: !!navigator.serviceWorker?.controller,
            indicadoresLan: document.querySelectorAll('[data-lan-indicator]').length,
            menuLan: document.querySelector('#pwFloatBtn')?.dataset.lanMode === '1'
        }));
        assert.equal(state.navegadorConInternet, false);
        assert(state.contextoSeguro && state.webCrypto && state.serviceWorker && state.indexedDB);
        assert(state.pinVisible && state.tecladoPin > 0 && state.controladorPin && state.servidorDisponible);
        assert(state.indicadoresLan >= 3 && state.menuLan, 'Faltan indicadores LAN en el PIN, cabecera o menú');
        const leerEstadoLan = () => page.$$eval('[data-lan-server]', nodes => nodes.map(node => node.textContent));
        const comprobarEstadoLan = async mensaje => {
            assert.deepEqual(await leerEstadoLan(), Array(2).fill(mensaje + ' · ' + base.host));
        };
        await comprobarEstadoLan('Servidor disponible');
        // Simular la pérdida de transporte aunque el service worker siga activo.
        await page.evaluate(async () => {
            const monitor = window.connectionMonitor;
            monitor.fetchWithTimeout = () => Promise.reject(new TypeError('Servidor no disponible'));
            try {
                await monitor.checkConnection();
                await monitor.checkConnection();
            } finally {
                delete monitor.fetchWithTimeout;
            }
        });
        await comprobarEstadoLan('Sin conexión con el servidor');
        await page.evaluate(() => window.connectionMonitor.checkConnection());
        await comprobarEstadoLan('Servidor disponible');
        assert.equal(registrosCaja[0]?.nombre, '');
        await page.evaluate(() => {
            window.prompt = () => 'Caja de prueba';
            document.querySelector('[data-lan-caja]').click();
        });
        await page.waitForFunction(() => document.querySelector('[data-lan-caja]').textContent === 'Caja: Caja de prueba');
        await page.reload({waitUntil: 'networkidle0'});
        await page.waitForFunction(() => document.querySelector('[data-lan-caja]').textContent === 'Caja: Caja de prueba');
        assert(registrosCaja.length >= 3);
        assert(registrosCaja.every(caja => caja.dispositivo === registrosCaja[0].dispositivo));
        assert.equal(registrosCaja.at(-1).nombre, 'Caja de prueba');
        await page.evaluate(async () => {
            const ticket = {uuid: 'ticket-cola-lan', total: 10, timestamp: Date.now(), items: [{id: 'producto', qty: 1}]};
            localStorage.setItem(QUEUE_KEY, JSON.stringify([ticket]));
            localStorage.setItem(SYNC_CONFLICT_KEY, JSON.stringify({[ticket.uuid]: 'Stock insuficiente'}));
            try {
                await refreshPendingSyncPanel();
            } finally {
                localStorage.removeItem(QUEUE_KEY);
                localStorage.removeItem(SYNC_CONFLICT_KEY);
            }
        });
        assert.equal(await page.$eval('#pendingSyncTotal', node => node.textContent), '1');
        assert.equal(await page.$eval('#pendingSyncErrors', node => node.textContent), '1');
        assert.match(await page.$eval('#pendingSyncList', node => node.textContent), /ticket-cola-lan.*Stock insuficiente/);
        assert.deepEqual(external, [], 'El POS intentó acceder a servicios externos');
        assert.deepEqual(missing, [], 'Faltan recursos locales');
        assert.deepEqual(writes, [], 'La carga inicial intentó modificar datos');
        assert.deepEqual(errors, [], 'Errores JavaScript durante la carga');
        console.log(JSON.stringify({...state, recursosLocales: resources.size, peticionesExternas: external.length, recursosAusentes: missing.length, erroresJavaScript: errors.length}));
        await page.setBypassServiceWorker(true);
        const dino = await page.goto(new URL('/dino.php', base).href, {waitUntil: 'networkidle0'});
        assert.equal(dino.status(), 200);
        await page.waitForFunction(() => getComputedStyle(document.querySelector('h1')).fontSize === '48px');
        assert(resources.has('/assets/vendor/tailwind/tailwind-3.4.17.js'));
        assert.deepEqual(external, [], 'Dino intentó acceder a servicios externos');
        assert(!missing.some(resource => resource.path.endsWith('/tailwind-3.4.17.js')));
        assert.deepEqual(errors, [], 'Errores JavaScript al cargar Dino');
        console.log('Dino carga Tailwind local sin solicitudes externas.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
