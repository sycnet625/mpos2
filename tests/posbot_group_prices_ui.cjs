// Prueba local de Mi grupo con respuestas simuladas, sin conexión a WhatsApp.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');

(async () => {
    const browser = await puppeteer.launch({
        executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',
        headless: true, pipe: true, args: ['--no-sandbox', '--disable-setuid-sandbox']
    });
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.setViewport({width: 390, height: 844});
        const html = read('posbot/page.php').split('<?php require __DIR__ . \'/app.js.php\'')[0]
            .replace(/<\?php[\s\S]*?\?>/g, '').replace(/<link[^>]*>/g, '');
        await page.setContent(html);
        await page.addStyleTag({content: read('assets/css/bootstrap.min.css')});
        await page.addScriptTag({content: read('assets/js/bootstrap.bundle.min.js')});
        await page.evaluate(() => {
            const group = {id: '123@g.us', name: 'Grupo de prueba', is_group: 1};
            window.requests = [];
            window.fetch = async (url, options) => {
                const action = new URL(url, 'https://example.test').searchParams.get('action');
                if (action === 'promo_chats') return Response.json({status: 'success', rows: [group]});
                if (action === 'promo_my_group_payload') return Response.json({status: 'success'});
                if (action !== 'promo_my_group_prices') throw new Error(action);
                if (options.method === 'POST') {
                    window.requests.push(options);
                    return Response.json({status: 'success', messages: 2});
                }
                return Response.json({status: 'success', group, version: 'v1', count: 2, lists: [
                    {category: 'Bebidas', table: 'Agua    50.00'},
                    {category: 'Dulces', table: 'Piña <b>100.00</b>'}
                ]});
            };
        });
        const script = read('posbot/app.js.php').split('\nloadAll();')[0].replace('<script>', '');
        await page.addScriptTag({content: script});
        await page.evaluate(() => Promise.all([loadPromoChats(),loadMyGroupChats()]));
        await page.click('#tab-mi-grupo-btn');
        await page.click('#myGroupPricesButton');
        assert.match(await page.$eval('#myGroupPricesFeedback', el => el.textContent), /Selecciona/);
        await page.click('input[name="my_group_chat"]');
        await page.evaluate(() => {
            promoChats=[];
            renderPromoChats();
        });
        assert.equal(await page.$$eval('input[name="my_group_chat"]', els => els.length), 1);
        assert.equal(await page.$eval('input[name="my_group_chat"]', el => el.checked), true);
        const open = async () => {
            await page.click('#myGroupPricesButton');
            await page.waitForSelector('#myGroupPricesModal.show', {visible: true});
            await page.waitForFunction(() => document.activeElement.id === 'myGroupPricesModal');
        };
        await open();
        assert.equal(await page.$$eval('#myGroupPricesPreview pre', els => els.length), 2);
        assert.equal(await page.$('#myGroupPricesPreview b'), null);
        await page.click('#myGroupPricesModal .modal-footer [data-bs-dismiss]');
        await page.waitForFunction(() => !document.querySelector('.modal-backdrop'));
        assert.equal(await page.evaluate(() => requests.length), 0);
        await open();
        await page.$eval('#myGroupPricesSend', el => { el.click(); el.click(); });
        await page.waitForSelector('#myGroupPricesFeedback.alert-success');
        const sent = await page.evaluate(() => requests);
        assert.equal(sent.length, 1);
        assert.deepEqual(JSON.parse(sent[0].body), {group_id: '123@g.us', version: 'v1'});
        assert.equal(sent[0].headers['X-Requested-With'], 'XMLHttpRequest');
        assert.deepEqual(errors, []);
        console.log('OK: selección, vista previa, cancelación y envío manual único.');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error(e); process.exitCode = 1; });
