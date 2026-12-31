// Prueba de interfaz: las respuestas del pedido se simulan; no crea reservas.
const assert = require('node:assert/strict');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');

(async () => {
    const browser = await puppeteer.launch({
        headless: true,
        acceptInsecureCerts: true,
        args: ['--no-sandbox', '--disable-setuid-sandbox', '--host-resolver-rules=MAP www.palweb.net 127.0.0.1'],
    });
    try {
        const page = await browser.newPage();
        await page.setViewport({width: 390, height: 844, deviceScaleFactor: 1});
        await page.setRequestInterception(true);
        const orders = [];
        page.on('request', request => {
            const url = new URL(request.url());
            if (url.pathname.endsWith('/cakes_builder_api.php')) {
                if (request.method() === 'POST') {
                    const body = JSON.parse(request.postData());
                    orders.push(body);
                    return request.respond({status: 200, contentType: 'application/json', body: JSON.stringify({status:'success',id:12345,count:2,tracking_token:body.request_id})});
                }
                return request.respond({status:200,contentType:'application/json',body:'{"status":"success","count":0}'});
            }
            if (url.hostname !== 'www.palweb.net') return request.abort();
            return request.continue();
        });
        await page.goto('https://www.palweb.net/cakes.php', {waitUntil:'domcontentloaded'});
        const miniWidth = await page.$eval('#cakePreview svg rect', el => Number(el.getAttribute('width')));
        await page.click('[data-meringue-color="Azul"]');
        assert.match(await page.$eval('#cakePreview', el => el.innerHTML), /#72b7e8/i);
        await page.click('#addCake');
        await page.click('input[name="model"][value="cake22"] + img');
        const cakeWidth = await page.$eval('#cakePreview svg rect', el => Number(el.getAttribute('width')));
        assert(miniWidth < cakeWidth, 'El minicake debe ser más estrecho que el de 22 cm');
        const normalHeight = await page.$eval('#cakePreview svg rect', el => Number(el.getAttribute('height')));
        await page.click('input[name="model"][value="cake22alto"] + img');
        assert.equal(await page.$eval('#cakePreview svg rect', el => Number(el.getAttribute('width'))), cakeWidth);
        assert((await page.$eval('#cakePreview svg rect', el => Number(el.getAttribute('height')))) > normalHeight);
        assert.equal(await page.$$eval('#cakePreview [data-filling-layer]', els => els.length), 2);
        assert.match(await page.$eval('#customSteps', el => el.textContent), /dos capas de relleno/i);
        await page.click('input[name="filling"][value="Fresa"] + .choice-icon');
        assert.deepEqual(await page.$$eval('#cakePreview [data-filling-layer]', els => els.map(el => el.getAttribute('fill'))), ['#e95c83', '#e95c83']);
        assert.match(await page.$eval('#receipt', el => el.textContent), /7[.,\s]?000/);
        await page.click('input[name="coverage"][value="Nata"] + .choice-icon');
        await page.click('input[name="extra"][value="Nutella"] + .choice-icon');
        assert.match(await page.$eval('#receipt', el => el.textContent), /17[.,\s]?800/);
        await page.click('input[name="model"][value="cake22"] + img');
        assert.equal(await page.$$eval('#cakePreview [data-filling-layer]', els => els.length), 1);
        await page.click('#addCake');
        await page.click('[data-details-tarta="tarta-de-nutella"]');
        assert.equal(await page.$eval('#tartaDialog', el => el.open), true);
        assert.equal(await page.$eval('#tartaDialogTitle', el => el.textContent), 'Cake de Nutella');
        assert.match(await page.$eval('#tartaDialogPrice', el => el.textContent), /8[,.\s]?200/);
        assert.match(await page.$eval('#tartaDialogDescription', el => el.textContent), /Nutella/);
        assert.match(await page.$eval('#tartaDialogImage', el => el.getAttribute('src')), /^assets\/cakes_tartas\//);
        await page.click('#tartaDialogClose');
        await page.click('[data-details-tarta="tarta-fiesta"]');
        assert.equal(await page.$eval('#tartaDialogTitle', el => el.textContent), 'Cake Fiesta');
        await page.click('#tartaDialogClose');
        await page.click('[data-details-tarta="tarta-bombon-extra"]');
        const bombonDescription = await page.$eval('#tartaDialogDescription', el => el.textContent);
        assert.match(bombonDescription, /14–15 cm/);
        assert.match(bombonDescription, /M&M/);
        assert.match(bombonDescription, /leche condensada/);
        await page.click('#tartaDialogClose');
        await page.click('[data-details-tarta="tarta-de-nutella"]');
        await page.click('#tartaDialogAdd');
        assert.match(await page.$eval('#cart', el => el.textContent), /Cakes añadidos \(3\)/);
        assert.match(await page.$eval('#cart', el => el.textContent), /Cake de Nutella/);
        await page.type('#customerName', 'Prueba de interfaz');
        await page.type('#customerPhone', '000000');
        const dates = await page.evaluate(() => {
            const parts = new Intl.DateTimeFormat('en-US', {timeZone:'America/Havana',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date());
            const today = Object.fromEntries(parts.map(p => [p.type,p.value]));
            const year = Number(today.year);
            return {same:today.year+'-'+today.month+'-15', other:(year+1)+'-'+today.month+'-15', days:Math.round((Date.UTC(year+1,Number(today.month)-1,15)-Date.UTC(year,Number(today.month)-1,Number(today.day)))/86400000)};
        });
        const selectDate = value => page.$eval('#pickupDate', (el, value) => {el.value=value;el.dispatchEvent(new Event('change'));}, value);
        await selectDate(dates.same);
        assert.equal(await page.$eval('#pickupDateWarning', el => el.hidden),true);
        await selectDate(dates.other);
        const warning = await page.$eval('#pickupDateWarning', el => el.textContent);
        assert(warning.includes('dentro de '+dates.days+' días'));
        assert(warning.includes(dates.other.slice(0,4)));
        assert.equal(await page.$eval('#pickupDateWarning', el => el.hidden),false);
        page.once('dialog', dialog => dialog.dismiss());
        await page.click('#submitOrder');
        assert.equal(orders.length,0,'Cancelar la advertencia no debe enviar la reserva');
        assert.equal(await page.$eval('#submitOrder', el => el.disabled),false);
        page.once('dialog', dialog => dialog.accept());
        await page.click('#submitOrder');
        await page.waitForSelector('#successOverlay.is-visible');
        assert.equal(orders.length,1);
        assert.equal(orders[0].fecha_reserva,dates.other);
        assert.equal(orders[0].items.length,3);
        assert.equal(orders[0].items[0].meringue_color,'Azul');
        assert.equal(orders[0].items[2].preset_id,'tarta-de-nutella');
        assert.equal(orders[0].total,13700);
        assert.match(await page.$eval('#successReservationNumber', el => el.textContent), /12345/);
        assert.match(await page.$eval('#successTrackingLink', el => el.getAttribute('href')), /^cakes_estado\.php\?token=/);
        const popup = await page.$eval('.success-card', el => {const r=el.getBoundingClientRect(); return {left:r.left,right:r.right,top:r.top,bottom:r.bottom};});
        assert(popup.left>=0 && popup.right<=390 && popup.top>=0 && popup.bottom<=844, 'El aviso debe caber en la pantalla');
        await page.click('.restart-btn');
        assert.equal(await page.$eval('#cart', el => el.textContent.trim()),'');
        assert.equal(await page.$eval('#pickupDateWarning', el => el.hidden),true);
        assert.equal(await page.$eval('#submitOrder', el => el.disabled),false);
        console.log('Interfaz móvil: colores, carrito, confirmación y reinicio OK; sin reservas reales.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode=1; });
