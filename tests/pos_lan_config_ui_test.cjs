// Formulario real con configuración temporal; nunca escribe el pos.cfg del sistema.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');
const root = path.resolve(__dirname, '..');
const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'palweb-lan-ui-'));
const cfgPath = path.join(temp, 'pos.cfg');
for (const file of ['red_local.php','pos_lan_config.php','lan_mode_badge.php','menu_master.php','pos_security.php','pos_session_helpers.php','theme.php']) fs.copyFileSync(path.join(root, file), path.join(temp, file));
fs.mkdirSync(path.join(temp, 'assets/css'), {recursive: true});
fs.copyFileSync(path.join(root, 'assets/css/lan-mode.css'), path.join(temp, 'assets/css/lan-mode.css'));
fs.writeFileSync(cfgPath, JSON.stringify({solo_lan: false, website: 'https://previo.example', ticket_qr_url_base: '', id_empresa: 7}));
const php = (code, ...args) => execFileSync('php', ['-r', code, ...args], {encoding: 'utf8'});
const helper = path.join(temp, 'pos_lan_config.php');
const render = () => '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="icon" href="data:,"><link rel="stylesheet" href="assets/css/bootstrap.min.css"></head><body>' + php(
    'require $argv[1]; $_SERVER["PALWEB_SOLO_LAN"]="1"; $currentConfig=json_decode(file_get_contents($argv[2]),true); $lanCsrfToken="token-de-prueba"; $lanFormAction="config.php"; include $argv[3]; include $argv[4];',
    helper, cfgPath, path.join(root, 'pos_lan_config_form.php'), path.join(temp, 'menu_master.php')) + '</body></html>';
(async () => {
    let browser;
    try {
        browser = await puppeteer.launch({
            executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',
            headless: true, pipe: true, args: ['--no-sandbox','--disable-setuid-sandbox']
        });
        const page = await browser.newPage();
        const errors = [], external = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setRequestInterception(true);
        page.on('request', async request => {
            const url = new URL(request.url());
            if (url.protocol === 'data:') return request.continue();
            if (url.origin !== 'https://cfg-lan.test') { external.push(url.origin); return request.abort(); }
            if (url.pathname === '/chat_api.php') return request.respond({status: 200, contentType: 'application/json', body: '{"total_unread":0}'});
            if (url.pathname === '/config.php') {
                if (request.method() === 'POST') {
                    const body = new URLSearchParams(request.postData());
                    if (body.get('csrf_token') !== 'token-de-prueba') return request.respond({status: 403, body: 'CSRF inválido'});
                    try {
                        php('require $argv[1]; pos_lan_guardar_config($argv[2],$argv[3]==="1",$argv[4]);', helper, cfgPath, body.get('solo_lan') || '0', body.get('lan_url_base') || '');
                    } catch (error) { return request.respond({status: 400, body: 'Dirección LAN inválida'}); }
                }
                return request.respond({status: 200, contentType: 'text/html', body: render()});
            }
            const resources = {
                '/assets/css/bootstrap.min.css': ['assets/css/bootstrap.min.css','text/css'],
                '/assets/js/pos-lan-config.js': ['assets/js/pos-lan-config.js','application/javascript'],
                '/themes.css': ['themes.css','text/css']
            };
            const resource = resources[url.pathname];
            if (!resource) return request.abort();
            return request.respond({status: 200, contentType: resource[1], body: fs.readFileSync(path.join(root, resource[0]))});
        });
        await page.setViewport({width: 1280, height: 1000});
        await page.goto('https://cfg-lan.test/config.php', {waitUntil: 'networkidle0'});
        assert.equal(await page.$eval('#soloLan', input => input.checked), false, 'El valor guardado debe prevalecer sobre el valor inicial de Nginx');
        assert.equal(await page.$eval('#lanUrlBase', input => input.disabled), true);
        assert.equal(await page.$('[data-lan-indicator]'), null);
        await page.click('#soloLan');
        assert.equal(await page.$eval('#lanUrlBase', input => input.disabled), false);
        assert((await page.$eval('[data-lan-pending]', el => el.textContent)).includes('pendientes'));
        await Promise.all([page.waitForNavigation({waitUntil: 'networkidle0'}), page.click('button[type=submit]')]);
        let config = JSON.parse(fs.readFileSync(cfgPath));
        assert.equal(config.solo_lan, true);
        assert.equal(config.website, 'https://pos.lan');
        assert.equal(config.ticket_qr_url_base, 'https://pos.lan');
        assert.equal(config.id_empresa, 7);
        assert.equal(await page.$eval('#soloLan', input => input.checked), true);
        assert((await page.$eval('[data-lan-status]', el => el.textContent)).includes('activado'));
        assert.equal(await page.$eval('[data-lan-pos-url]', el => el.href), 'https://pos.lan/pos/');
        let indicator = await page.$eval('#pwFloatBtn [data-lan-indicator]', el => ({text: el.textContent, bg: getComputedStyle(el).backgroundColor, color: getComputedStyle(el).color, width: el.getBoundingClientRect().width, height: el.getBoundingClientRect().height}));
        assert(indicator.text.includes('MODO LAN'));
        assert.equal(indicator.bg, 'rgb(255, 223, 0)');
        assert.equal(indicator.color, 'rgb(0, 0, 0)');
        assert(indicator.width >= 180 && indicator.height >= 64);
        await page.click('#pwFloatBtn');
        assert.equal(await page.$eval('#pwMenuContent', el => el.classList.contains('active')), true);
        assert.equal(await page.$eval('#pwFloatBtn', el => el.getAttribute('aria-expanded')), 'true');
        await page.focus('#pwFloatBtn');
        await page.keyboard.press('Enter');
        assert.equal(await page.$eval('#pwFloatBtn', el => el.getAttribute('aria-expanded')), 'false');
        await page.evaluate(() => { setTheme('dark'); document.getElementById('pwFloatBtn').classList.add('pw-btn-alert'); });
        assert.equal(await page.$eval('#pwFloatBtn [data-lan-indicator]', el => getComputedStyle(el).backgroundColor), 'rgb(255, 223, 0)');
        assert.equal(await page.$eval('#pwFloatBtn [data-lan-indicator]', el => getComputedStyle(el).color), 'rgb(0, 0, 0)');
        await page.setViewport({width: 390, height: 844});
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'El formulario desborda en pantalla estrecha');
        await page.screenshot({path: '/tmp/palweb-lan-config.png', fullPage: true});
        await page.click('#soloLan');
        await Promise.all([page.waitForNavigation({waitUntil: 'networkidle0'}), page.click('button[type=submit]')]);
        config = JSON.parse(fs.readFileSync(cfgPath));
        assert.equal(config.solo_lan, false);
        assert.equal(config.website, 'https://previo.example');
        assert.equal(config.ticket_qr_url_base, '');
        assert.equal(await page.$eval('#soloLan', input => input.checked), false);
        assert.equal(await page.$eval('#lanUrlBase', input => input.disabled), true);
        assert.equal(await page.$('[data-lan-indicator]'), null, 'El indicador debe desaparecer al desactivar LAN');
        const before = fs.readFileSync(cfgPath, 'utf8');
        const rejected = await page.evaluate(async () => (await fetch('config.php', {method:'POST', body:new URLSearchParams({csrf_token:'incorrecto',solo_lan:'1',lan_url_base:'https://pos.lan'})})).status);
        assert.equal(rejected, 403);
        assert.equal(fs.readFileSync(cfgPath, 'utf8'), before);
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
        console.log('Interfaz LAN correcta: activar/desactivar, enlaces, indicador grande amarillo/negro, menú con ratón y teclado, tema oscuro, pantalla estrecha y CSRF; sin peticiones externas.');
    } finally {
        if (browser) await browser.close();
        fs.rmSync(temp, {recursive: true, force: true});
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
