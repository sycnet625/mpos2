// POS real, IndexedDB y service worker reales. Todos los POST se interceptan;
// las identidades, caja y ventas son ficticias y no llegan a la base real.
const assert=require('node:assert/strict');
const puppeteer=require('../wa_web_bridge/node_modules/puppeteer');
(async()=>{
 const base=new URL(process.env.POS_LAN_TEST_URL||'https://pos.lan');
 const args=['--no-sandbox','--disable-setuid-sandbox','--proxy-server=direct://','--proxy-bypass-list=*'];
 if(process.env.POS_LAN_TEST_RESOLVE)args.push('--host-resolver-rules=MAP pos.lan '+process.env.POS_LAN_TEST_RESOLVE);
 if(process.env.POS_LAN_TEST_SPKI)args.push('--ignore-certificate-errors-spki-list='+process.env.POS_LAN_TEST_SPKI);
 const browser=await puppeteer.launch({executablePath:process.env.PUPPETEER_EXECUTABLE_PATH||'/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',headless:true,pipe:true,args});
 try {
  const page=await browser.newPage();await page.setViewport({width:1280,height:1000});
  const errors=[],unexpectedWrites=[],external=[],dialogs=[],saved=new Map();
  let mode='online',authenticated=false,cashIsOpen=true,context=null,token='a'.repeat(32),acceptedWrites=0,activityCalls=0;
  const product={codigo:'PRUEBA-OFFLINE',nombre:'Producto ficticio offline',precio:10,precio_venta:10,precio_mayorista:10,stock:20,costo:0,es_servicio:0,activo:1,has_image:false,categoria:'Pruebas',favorito:0};
  page.on('pageerror',error=>errors.push(error.message));
  page.on('dialog',async dialog=>{dialogs.push(dialog.message());await dialog.dismiss();});
  await page.evaluateOnNewDocument(()=>Object.defineProperty(Navigator.prototype,'onLine',{get:()=>false,configurable:true}));
  await page.setRequestInterception(true);
  page.on('request',async request=>{
   const url=new URL(request.url());
   if(['data:','blob:'].includes(url.protocol))return request.continue();
   if(url.origin!==base.origin){external.push(url.origin+url.pathname);return request.abort();}
   if(mode==='offline')return request.abort();
   const respond=(body,status=200)=>request.respond({status,contentType:'application/json; charset=utf-8',body:JSON.stringify(body)});
   if(url.pathname==='/pos_cash.php'){
    const action=url.searchParams.get('action');
    if(action==='csrf')return respond({status:'success',csrf_token:token,authenticated});
    if(action==='login'){
     const body=JSON.parse(request.postData()||'{}');
     if(body.pin!=='583917'||request.headers()['x-csrf-token']!==token)return respond({status:'error',msg:'PIN o CSRF incorrecto'},403);
     authenticated=true;token='b'.repeat(32);
     return respond({status:'success',cajero:'Operador de prueba offline',rol:'cajero',appearance_id:'test:offline',...context,csrf_token:token});
    }
    if(action==='status')return authenticated?respond(cashIsOpen?{status:'open',data:{id:9001,fecha_contable:'2026-12-31'}}:{status:'closed'}):respond({status:'error',msg:'Sesion requerida'},401);
   }
   if(url.pathname==='/pos_session_api.php'){
    if(url.searchParams.get('action')==='activity')activityCalls++;
    return authenticated?respond({status:'success'}):respond({status:'error',msg:'Sesion requerida'},401);
   }
   if(url.pathname==='/pos.php'&&url.searchParams.has('load_products'))return respond({status:'success',products:[product],incremental:false,timestamp:Math.floor(Date.now()/1000)});
   if(url.pathname==='/pos_save.php'){
    if(!authenticated||request.headers()['x-csrf-token']!==token)return respond({status:'error',msg:'Sesion requerida'},401);
    const sale=JSON.parse(request.postData());
    assert.equal(sale.items[0].id,product.codigo);assert.equal(Number(sale.id_caja),9001);
    acceptedWrites++;saved.set(sale.uuid,sale);
    return respond({status:'success',id:1,affected_codes:[]});
   }
   if(url.pathname==='/pos.php'&&url.searchParams.has('caja_lan')&&request.method()==='POST')return respond({status:'success'});
   if(!['GET','HEAD'].includes(request.method())){unexpectedWrites.push(url.pathname);return request.abort();}
   return request.continue();
  });
  await page.goto(new URL('/pos/',base).href,{waitUntil:'networkidle0',timeout:60000});
  await page.waitForFunction(()=>window.posCache?.db&&navigator.serviceWorker?.controller,{timeout:30000});
  const workerTarget=browser.targets().find(target=>target.type()==='service_worker'&&target.url().startsWith(base.origin));
  assert(workerTarget,'Debe estar activo el service worker real del POS');
  const workerSession=await workerTarget.createCDPSession();
  const transport=async offline=>{
   // CDP puede desconectar la pestaña y dejar conectado el proceso del SW.
   // Simular el mismo fallo de transporte allí, conservando su código y cachés.
   await workerSession.send('Runtime.evaluate',{expression:offline
    ? "self.__offlineTestFetch = self.__offlineTestFetch || self.fetch; self.fetch = () => Promise.reject(new TypeError('Servidor desconectado en prueba aislada'));"
    : "if (self.__offlineTestFetch) self.fetch = self.__offlineTestFetch;"});
   await page.setOfflineMode(offline);
  };
  // Los GET de autenticación del SW se hacen desde su propio proceso. Omitirlo
  // solo durante los intercambios ficticios de API; la recarga offline sí usa el SW real.
  await page.setBypassServiceWorker(true);
  context=await page.evaluate(()=>({...window.POS_ACTIVE_CONTEXT}));
  await page.evaluate(()=>{ALMACENES_BY_SUCURSAL[window.POS_ACTIVE_CONTEXT.id_sucursal]=[{id:window.POS_ACTIVE_CONTEXT.id_almacen,nombre:'Almacén de prueba'}];enteredPin='583917';});
  await page.evaluate(()=>verifyPin());
  assert.equal(await page.evaluate(()=>cashOpen&&window.POS_SERVER_AUTHENTICATED===true),true,'El acceso ficticio online debe completar la sesión y verificar la caja');
  await page.waitForFunction(async()=>!!(await window.posCache.verifyCajeroOffline('583917')));
  const initial=await page.evaluate(async()=>({box:await window.posCache.getCajaSession(),catalog:await window.posCache.getProducts()}));
  assert.equal(initial.box.cashId,9001);assert.equal(initial.box.id,'current');assert.equal(initial.catalog[0].codigo,product.codigo);
  mode='offline';authenticated=false;token='c'.repeat(32);
  await page.setBypassServiceWorker(false);
  await transport(true);
  await page.reload({waitUntil:'domcontentloaded',timeout:30000});
  await page.waitForFunction(()=>window.posCache?.db,{timeout:30000});
  await page.evaluate(async()=>{window.connectionMonitor.isOnline=false;window.connectionMonitor.consecutiveFailures=2;window.connectionMonitor.lastOkAt=0;enteredPin='583917';await verifyPin();});
  assert.deepEqual(await page.evaluate(()=>({cashOpen,cashId,onlineSession:window.POS_SERVER_AUTHENTICATED})),{cashOpen:true,cashId:9001,onlineSession:false});
  const previousActivityCalls=activityCalls;
  await page.evaluate(async()=>{window.connectionMonitor.isOnline=true;window.connectionMonitor.lastOkAt=Date.now();posLastServerActivityAt=0;await sendPosSessionActivity();window.connectionMonitor.isOnline=false;window.connectionMonitor.consecutiveFailures=2;});
  assert.equal(activityCalls,previousActivityCalls,'Una sesión local no debe renovarse en PHP');
  await page.waitForFunction(()=>window.productsDB.some(p=>p.codigo==='PRUEBA-OFFLINE'));
  await page.evaluate(()=>{
   window.METODOS_PAGO_POS=[{id:'Efectivo',nombre:'Efectivo',color_bootstrap:'success',icono:'fa-money-bill'}];
   window.POS_MONEDA_DEFAULT='CUP';
   addToCart(window.productsDB.find(p=>p.codigo==='PRUEBA-OFFLINE'));openPaymentModal();
  });
  await page.waitForSelector('#paymentModal.show');
  await page.evaluate(async()=>{document.getElementById('singleAmountInput').value='100';document.getElementById('printTicket').checked=false;await window.confirmPaymentSafe();});
  const pending=await page.evaluate(async()=>({local:readStorageArray(QUEUE_KEY),idb:await window.posCache.getPendingSales(),cartLength:cart.length,storedCart:await window.posCache.getCart()}));
  assert.equal(pending.local.length,1);assert.equal(pending.idb.length,1);assert.equal(pending.cartLength,0);
  assert.equal(pending.storedCart,null,'El carrito vendido no debe restaurarse como una venta nueva');
  const uuid=pending.local[0].uuid;assert.equal(pending.idb[0].uuid,uuid);
  await page.evaluate(()=>{addToCart(window.productsDB.find(p=>p.codigo==='PRUEBA-OFFLINE'));lockPos();return posServerLockPromise;});
  await page.reload({waitUntil:'domcontentloaded',timeout:30000});
  await page.waitForFunction(()=>window.posCache?.db,{timeout:30000});
  await page.evaluate(async()=>{window.connectionMonitor.isOnline=false;window.connectionMonitor.consecutiveFailures=2;enteredPin='583917';await verifyPin();});
  const restored=await page.evaluate(async()=>({uuids:(await window.posCache.getPendingSales()).map(s=>s.uuid),local:readStorageArray(QUEUE_KEY).map(s=>s.uuid),cashOpen,cartLength:cart.length}));
  assert.deepEqual(restored.uuids,[uuid]);assert.deepEqual(restored.local,[uuid]);assert.equal(restored.cashOpen,true);assert.equal(restored.cartLength,1);
  mode='online';await page.setBypassServiceWorker(true);await transport(false);
  await page.evaluate(async()=>{await window.connectionMonitor.checkConnection();await syncAllPending();});
  await page.waitForSelector('#sessionLoginModal.show');
  assert.equal(saved.size,0);assert.equal(await page.evaluate(async()=>(await window.posCache.getPendingSales()).length),1);
  await page.evaluate(async()=>{enteredPin='583917';await verifyPin();});
  await page.waitForFunction(async()=>readStorageArray(QUEUE_KEY).length===0&&(await window.posCache.getPendingSales()).length===0,{timeout:30000});
  assert.equal(saved.size,1);assert(saved.has(uuid));assert.equal(acceptedWrites,1,'Cada UUID debe enviarse una sola vez tras confirmación');
  await page.evaluate(()=>syncAllPending());assert.equal(acceptedWrites,1);
  cashIsOpen=false;await page.evaluate(()=>checkCashStatusSilent());
  mode='offline';await page.setBypassServiceWorker(false);await transport(true);
  await page.reload({waitUntil:'domcontentloaded',timeout:30000});
  await page.waitForFunction(()=>window.posCache?.db,{timeout:30000});
  await page.evaluate(async()=>{window.connectionMonitor.isOnline=false;window.connectionMonitor.consecutiveFailures=2;enteredPin='583917';await verifyPin();});
  assert.equal(await page.evaluate(()=>cashOpen),false,'No reabrir offline una caja cerrada y confirmada');
  assert.deepEqual(unexpectedWrites,[]);assert.deepEqual(external,[]);assert.deepEqual(dialogs,[]);assert.deepEqual(errors,[]);
  console.log('POS real: acceso LAN sin internet, recarga y cobro offline, carrito/cola persistentes, reautenticación y sincronización única; cierre de caja conservado. Ningún POST llegó a datos reales.');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
