const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');
const root = path.resolve(__dirname, '../apk/ReservasMovil/app/src/main/assets');
(async () => {
    const browser = await puppeteer.launch({
        executablePath:process.env.PUPPETEER_EXECUTABLE_PATH || '/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',
        headless:true, args:['--no-sandbox','--disable-setuid-sandbox']
    });
    try {
        const page=await browser.newPage();
        await page.setViewport({width:390,height:510});
        const errors=[];
        page.on('pageerror', err=>errors.push(err.message));
        await page.setRequestInterception(true);
        page.on('request', req=>{
            const url=new URL(req.url());
            const files={'/route.html':'text/html','/leaflet.css':'text/css','/leaflet.js':'application/javascript'};
            if(url.hostname==='tile.openstreetmap.org') return req.respond({status:200,contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF9sAAAAASUVORK5CYII=','base64')});
            if(url.hostname!=='appassets.androidplatform.net'||!files[url.pathname]) return req.abort();
            return req.respond({status:200,contentType:files[url.pathname],body:fs.readFileSync(path.join(root,url.pathname))});
        });
        await page.goto('https://appassets.androidplatform.net/route.html');
        await page.evaluate(()=>draw([[23.09,-82.39,1,false],[23.10,-82.4,2,false],[23.08,-82.38,1,true]],false));
        assert.deepEqual(await page.$$eval('.stop', nodes=>nodes.map(n=>n.textContent)),['1','2','R1']);
        assert.equal(await page.$$eval('.leaflet-overlay-pane path', nodes=>nodes.length),1);
        await page.reload();
        await page.evaluate(()=>draw([],true));
        await page.mouse.click(195,255);
        const picked=await page.evaluate(()=>chosen);
        assert.ok(Math.abs(picked[0]-23.106)<0.01 && Math.abs(picked[1]+82.38)<0.01);
        assert.deepEqual(errors,[]);
        console.log('OK. Dos entregas, ruta, repartidor y selección de punto con teselas simuladas.');
    } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
