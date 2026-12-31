// Prueba de navegador: recursos reales, sin servidor PHP ni acceso a internet.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');
const root = path.resolve(__dirname, '..');
(async () => {
    const browser = await puppeteer.launch({
        executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',
        headless: true, pipe: true, args: ['--no-sandbox', '--disable-setuid-sandbox']
    });
    try {
        const page = await browser.newPage();
        const external = [], errors = [], missing = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setRequestInterception(true);
        page.on('request', async request => {
            const url = new URL(request.url());
            if (url.protocol === 'data:') return request.continue();
            if (url.origin !== 'https://pos-assets.test') { external.push(request.url()); return request.abort(); }
            if (url.pathname === '/') return request.respond({status: 200, contentType: 'text/html', body: `<!doctype html><html><head><link rel="icon" href="data:,">
                <link rel="stylesheet" href="/assets/fonts/pos-fonts.css">
                <link rel="stylesheet" href="/assets/fonts/catalog-fonts.css">
                <link rel="stylesheet" href="/assets/fonts/editor-fonts.css">
                <script src="/assets/js/qrcode.min.js" defer></script>
                <script src="/assets/js/pos-customer-qr.js" defer></script>
                <script src="/assets/js/chart.umd.js" defer></script>
                <script src="/assets/js/chartjs-plugin-datalabels.min.js" defer></script>
                </head><body><img data-order-url="https://pos-assets.test/client_order.php" alt="QR">
                <img data-order-url="https://pos-assets.test/client_order.php" alt="QR pequeño">
                <canvas id="chart" width="400" height="200"></canvas>
                <audio src="/assets/audio/chime_bell.mp3" preload="auto"></audio></body></html>`});
            const file = path.join(root, url.pathname);
            if (!file.startsWith(root + '/assets/') || !fs.existsSync(file)) { missing.push(url.pathname); return request.abort(); }
            const types = {'.js':'application/javascript','.css':'text/css','.ttf':'font/ttf','.woff2':'font/woff2','.mp3':'audio/mpeg'};
            return request.respond({status: 200, contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
        });
        await page.goto('https://pos-assets.test/', {waitUntil: 'networkidle0'});
        const result = await page.evaluate(async () => {
            Chart.register(ChartDataLabels);
            const chart = new Chart(document.getElementById('chart'), {type: 'bar', data: {labels: ['Ventas'], datasets: [{data: [125]}]}, options: {animation: false, responsive: false}});
            const fonts = await Promise.all(['400 16px Audiowide','700 16px Orbitron','900 16px Roboto','400 16px "DM Sans"','700 16px "Playfair Display"','400 16px Lato','600 16px Montserrat','600 16px "Open Sans"','600 16px Nunito','600 16px Raleway'].map(font => document.fonts.load(font)));
            return {version: Chart.version, charts: chart.data.datasets[0].data[0], fonts: fonts.every(set => set.length > 0),
                qr: [...document.querySelectorAll('img')].map(img => ({width: img.naturalWidth, src: img.src})),
                audio: document.querySelector('audio').readyState};
        });
        assert.equal(result.version, '4.4.8');
        assert.equal(result.charts, 125);
        assert(result.fonts, 'Las fuentes no cargaron');
        assert(result.qr.every(image => image.width === 300 && image.src.startsWith('data:image/png')));
        assert.equal(result.qr[0].src, result.qr[1].src);
        assert(result.audio >= 2, 'El sonido local no se pudo cargar');
        assert.deepEqual(external, []);
        assert.deepEqual(missing, []);
        assert.deepEqual(errors, []);
        console.log('Navegador: gráficos y etiquetas, dos QR, fuentes y audio locales correctos; cero peticiones externas.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
