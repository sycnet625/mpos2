// Vista real del POS con datos de prueba; no usa sesiones, PIN ni base de datos reales.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const php = read('pos.php');
const main = read('pos1.js');
const styles = [...php.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]).join('\n');
const modalStart = php.indexOf('<div class="modal fade" id="posAppearanceModal"');
const layoutStart = php.indexOf('<div class="pos-container">', modalStart);
const rightStart = php.indexOf('<div class="right-panel">', layoutStart);
const markup = php.slice(modalStart, rightStart).replace(/<\?php[\s\S]*?\?>/g, '');
const zoom = main.slice(main.indexOf('function initCartTextZoom()'), main.indexOf('function renderCart()'));
const render = main.slice(main.indexOf('function escHtml(s)'), main.indexOf('function showToast(')) + main.slice(main.indexOf('function renderCart()'), main.indexOf('// Imprime el contenido actual del carrito'));
const syncStart = main.indexOf('async function updateSyncKeypadButton()');
const sync = main.slice(syncStart, main.indexOf('\n}', syncStart) + 2);
const stub = `
window.POS_APPEARANCE_USER={id:'cashier:101',empresa:1};
window.POS_STORAGE_SCOPE='e1_s1_a1_c0';
const QUEUE_KEY='test_pending';
let cart=[], selectedIndex=-1,globalDiscountPct=0;
function readStorageArray(key){return JSON.parse(localStorage.getItem(key)||'[]');}
function getCartPriceOriginBadge(){return '';}
function askQty(){window.quantityIndex=selectedIndex;}
function removeCartItem(index){cart.splice(index,1);renderCart();}
function posServerAvailable(){return true;}
function openPendingSyncPanel(){window.syncPanelOpened=true;}
window.connectionMonitor={isOnline:true};
window.posCache={getPendingSales:async()=>[{uuid:'duplicate'},{uuid:'idb-only'}]};
window.testCart=items=>{cart=items;selectedIndex=items.length-1;renderCart();};
`;
const html = '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>' + read('assets/css/bootstrap.min.css') + styles + read('assets/css/pos-appearance.css') + '</style></head><body>' + markup + '<div class="right-panel"><button id="btnPosAppearanceCatalog" onclick="PosAppearance.open()">Configuración</button><div class="product-card"><div class="product-img-container"><img class="product-img"></div><div class="product-info"><div class="product-name">Producto de prueba</div><div class="product-price">$10</div></div></div></div></div><script>' + read('assets/js/bootstrap.bundle.min.js') + '</script><script>' + stub + '</script><script>' + read('assets/js/pos-appearance.js') + '</script><script>' + zoom + render + sync + ';document.addEventListener("DOMContentLoaded",()=>renderCart());</script></body></html>';
const sample = {id:'p1',name:'Producto con nombre largo de prueba',qty:2,price:12.5,discountPct:0,note:'Sin azúcar'};
(async () => {
 let browser;
 try {
  browser = await puppeteer.launch({executablePath:process.env.PUPPETEER_EXECUTABLE_PATH || '/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',headless:true,pipe:true,args:['--no-sandbox']});
  const page = await browser.newPage();
  const errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.setRequestInterception(true);
  page.on('request',r=>r.respond(r.isNavigationRequest()?{status:200,contentType:'text/html',body:html}:{status:204,body:''}));
  await page.setViewport({width:1280,height:1000,hasTouch:true});
  await page.goto('http://pos-appearance.test');
  const option = async(key,value) => page.evaluate((key,value)=>{
   const input=document.querySelector('[data-pos-option="'+key+'"]');
   if(input.type==='checkbox')input.checked=value;else input.value=value;
   input.dispatchEvent(new Event('change',{bubbles:true}));
  },key,value);
  const visible=selector=>page.$eval(selector,e=>getComputedStyle(e).display!=='none'&&e.getBoundingClientRect().height>0);
  await page.click('#btnPosAppearance');
  await page.waitForSelector('#posAppearanceModal.show');
  await page.waitForFunction(()=>!bootstrap.Modal.getInstance(document.querySelector('#posAppearanceModal'))._isTransitioning);
  assert.equal(await page.$eval('#posCartView',e=>e.value),'classic');
  await option('cartView','columns');
  await page.evaluate(sample=>testCart([sample]),sample);
  assert.equal(await page.$$eval('.cart-column-head span',els=>els.map(e=>e.textContent).join('|')),'Cant.|Producto|Precio|Importe');
  assert.equal(await page.$eval('#totalAmount',e=>e.textContent),'$25.00');
  await page.evaluate(()=>document.querySelector('.cart-column-qty').click());
  assert.equal(await page.evaluate(()=>window.quantityIndex),0);
  const lightCart = await page.$eval('.cart-item',e=>getComputedStyle(e).backgroundColor);
  await option('darkMode',true);
  const contrast = await page.evaluate(()=>{
   const luminance=rgb=>{
    const channels=rgb.match(/[\d.]+/g).slice(0,3).map(Number).map(v=>{v/=255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4;});
    return .2126*channels[0]+.7152*channels[1]+.0722*channels[2];
   };
   return ['.cart-item.selected','#posAppearanceModal .modal-content','.product-card','#btnCaja'].map(selector=>{
    const style=getComputedStyle(document.querySelector(selector));
    const fg=luminance(style.color),bg=luminance(style.backgroundColor);
    return {dark:bg<.15,ratio:(Math.max(fg,bg)+.05)/(Math.min(fg,bg)+.05)};
   });
  });
  assert(contrast.every(c=>c.dark&&c.ratio>=4.5),'El modo oscuro debe mantener texto legible en carrito, configuración y productos');
  await option('darkMode',false);
  assert.equal(await page.$eval('.cart-item',e=>getComputedStyle(e).backgroundColor),lightCart);
  await option('darkMode',true);
  await option('strongSelection',true);
  await option('uniformProducts',true);
  await option('consistentColors',true);
  const normalHeader=await page.$eval('.top-bar',e=>e.getBoundingClientRect().height);
  await option('compactHeader',true);
  assert(await page.$eval('.top-bar',e=>e.getBoundingClientRect().height)<normalHeader);
  assert.equal(await page.$eval('.btn-pay',e=>getComputedStyle(e).backgroundColor),'rgb(25, 135, 84)');
  assert.equal(await page.$eval('.product-img',e=>getComputedStyle(e).objectFit),'contain');
  await option('syncDetails',true);
  await page.evaluate(async()=>{
   localStorage.setItem('test_pending',JSON.stringify([{uuid:'duplicate'},{uuid:'local-only'}]));
   localStorage.setItem('pos_last_confirmed_sync_e1_s1_a1_c0',JSON.stringify({timestamp:Date.now(),count:3}));
   await updateSyncKeypadButton();
  });
  assert((await page.$eval('#posSyncSummary',e=>e.textContent)).includes('3 venta(s) pendientes'));
  assert(!(await page.$eval('#posSyncSummary',e=>e.textContent)).includes('Sin ventas sincronizadas'));
  await page.evaluate(()=>{connectionMonitor.isOnline=false;PosAppearance.updateSync(3);});
  assert((await page.$eval('#posSyncSummary',e=>e.textContent)).includes('Sin conexión'));
  await page.evaluate(()=>{const s=document.querySelector('#posCartTextSize');s.value=140;s.dispatchEvent(new Event('input',{bubbles:true}));});
  await page.click('#posAppearanceModal .modal-footer button');
  await page.waitForSelector('#posAppearanceModal',{hidden:true});
  await page.waitForSelector('.modal-backdrop',{hidden:true});
  const height=await page.$eval('#cartContainer',e=>e.clientHeight);
  await page.click('#collapsePosKeypad');
  assert.equal(await visible('#keypadContainer'),false);
  assert.equal(await visible('.btn-pay'),true);
  assert(await page.$eval('#cartContainer',e=>e.clientHeight)>height);
  await page.click('#collapsePosKeypad');
  assert.equal(await visible('#keypadContainer'),true);
  await option('hideEmptyPanel',true);
  await page.evaluate(()=>testCart([]));
  assert.equal(await visible('.left-panel'),false);
  assert.equal(await page.$eval('.right-panel',e=>Math.round(e.getBoundingClientRect().width)),1280);
  assert.equal(await visible('#btnPosAppearanceCatalog'),true);
  await page.click('#btnPosAppearanceCatalog');
  await page.waitForSelector('#posAppearanceModal.show');
  await page.waitForFunction(()=>!bootstrap.Modal.getInstance(document.querySelector('#posAppearanceModal'))._isTransitioning);
  await page.click('#posAppearanceModal .modal-footer button');
  await page.waitForSelector('#posAppearanceModal',{hidden:true});
  await page.waitForSelector('.modal-backdrop',{hidden:true});
  await page.evaluate(sample=>testCart([sample]),sample);
  assert.equal(await visible('.left-panel'),true);
  const pinchScale = await page.evaluate(()=>{
   const target=document.getElementById('cartContainer');
   const fire=(type,points)=>{
    const touches=points.map(([x,y],identifier)=>new Touch({identifier,target,clientX:x,clientY:y}));
    target.dispatchEvent(new TouchEvent(type,{touches,targetTouches:touches,bubbles:true,cancelable:true}));
   };
   fire('touchstart',[[10,20],[110,20]]);
   fire('touchmove',[[10,20],[60,20]]);
   fire('touchend',[]);
   const value=PosAppearance.get('textScale');
   setPosCartTextScale(1.4);PosAppearance.save();
   return value;
  });
  assert.equal(pinchScale,.7);
  await page.evaluate(()=>PosAppearance.setUser({id:'cashier:202',empresa:1}));
  assert.equal(await page.evaluate(()=>PosAppearance.get('cartView')),'classic');
  assert.equal(await page.evaluate(()=>PosAppearance.get('hideEmptyPanel')),false);
  assert.equal(await page.evaluate(()=>document.body.classList.contains('pos-dark')),false);
  assert.equal(await page.$eval('.left-panel',e=>e.style.getPropertyValue('--cart-text-scale')),'1');
  await option('uniformProducts',false);
  await page.evaluate(()=>PosAppearance.setUser({id:'cashier:101',empresa:1}));
  assert.equal(await page.evaluate(()=>PosAppearance.get('cartView')),'columns');
  assert.equal(await page.evaluate(()=>PosAppearance.get('hideEmptyPanel')),true);
  assert.equal(await page.evaluate(()=>document.body.classList.contains('pos-dark')),true);
  assert.equal(await page.$eval('.left-panel',e=>e.style.getPropertyValue('--cart-text-scale')),'1.4');
  await page.reload();
  assert.equal(await page.evaluate(()=>PosAppearance.get('cartView')),'columns');
  assert.equal(await page.evaluate(()=>PosAppearance.get('hideEmptyPanel')),true);
  assert.equal(await page.evaluate(()=>PosAppearance.get('keypadExpanded')),true);
  assert.equal(await page.evaluate(()=>document.body.classList.contains('pos-dark')),true);
  await page.setViewport({width:390,height:844,hasTouch:true});
  await page.evaluate(sample=>testCart([sample]),sample);
  assert.equal(await visible('#keypadContainer'),true);
  await page.setViewport({width:1280,height:1000,hasTouch:true});
  await page.evaluate(()=>PosAppearance.setUser({id:'cashier:101',empresa:2}));
  assert.equal(await page.evaluate(()=>PosAppearance.get('cartView')),'classic');
  await page.evaluate(()=>PosAppearance.setUser({id:'cashier:101',empresa:1}));
  await option('remember',false);
  await page.reload();
  assert.equal(await page.evaluate(()=>PosAppearance.get('cartView')),'classic');
  assert.equal(await page.evaluate(()=>PosAppearance.get('remember')),false);
  assert.equal(await page.evaluate(()=>document.body.classList.contains('pos-dark')),false);
  await page.setViewport({width:390,height:844,hasTouch:true});
  await option('hideEmptyPanel',true);
  assert.equal(await visible('.left-panel'),false);
  assert.equal(await page.$eval('.right-panel',e=>Math.round(e.getBoundingClientRect().width)),390);
  await page.evaluate(sample=>testCart([sample]),sample);
  assert.equal(await visible('.left-panel'),true);
  await page.click('#collapsePosKeypad');
  assert.equal(await visible('#keypadContainer'),true);
  await page.click('#collapsePosKeypad');
  assert.equal(await visible('#keypadContainer'),false);
  assert.equal(await visible('.btn-pay'),true);
  assert.deepEqual(errors,[]);
  console.log('Correcto: modo oscuro legible y reversible, preferencias por cajero, carrito, sincronización, teclado y catálogo completo; escritorio y móvil.');
 } finally {if(browser)await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
