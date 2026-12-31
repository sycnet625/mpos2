// Renderizadores reales con contenido de prueba; ninguna petición llega al POS real.
const fs=require('node:fs'),assert=require('node:assert/strict');
const puppeteer=require('../wa_web_bridge/node_modules/puppeteer');
const source=fs.readFileSync(require.resolve('../pos1.js'),'utf8');
const section=(from,to)=>source.slice(source.indexOf(from),source.indexOf(to,source.indexOf(from)));
const renderers=[
 section('function escHtml(s)','function showToast('),
 section('function escapeHtml(text)','// =========================================='),
 section('function renderProducts(','function bindProductQuantityGesture('),
 section('function renderFavoritesBar()','function toggleFavorite('),
 section('function renderCart()','// Imprime el contenido actual del carrito'),
 section('function showParkedOrders()','function loadParkedOrder('),
 section('function renderHistorialModalFromJson(data)','async function loadHistorialModalContent()')
].join('\n');
(async()=>{
 const browser=await puppeteer.launch({executablePath:process.env.PUPPETEER_EXECUTABLE_PATH||'/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',headless:true,pipe:true,args:['--no-sandbox']});
 try {
  const page=await browser.newPage(),errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.setRequestInterception(true);
  page.on('request',r=>r.respond({status:200,contentType:'text/html; charset=utf-8',body:'<div id="productContainer"></div><div id="favoritesBar"><div id="favBarLabel"></div><div id="favCardsRow"></div></div><div id="cartContainer"></div><div id="totalAmount"></div><div id="totalItems"></div><div id="totalLines"></div><div id="history"></div>'}));
  await page.goto('http://pos-xss.test');
  await page.addScriptTag({content:`
   let cart=[],selectedIndex=0,globalDiscountPct=0,invModeActive=false,productSearchTimer=null;
   const PARKED_ORDERS_KEY='test_orders';
   const bootstrap={Modal:class {show(){}}};
   function getPrice(){return 10;}
   function _applyPriceModeUI(){}
   function updateStockBadges(){}
   function bindProductQuantityGesture(){}
   function getCartPriceOriginBadge(){return '';}
   function showToast(){}
   function saveSaleAsTemplate(id,name){window.savedTemplate={id,name};}
   function refundItemFromHistorial(id,name){window.refundedItem={id,name};}
   ${renderers}
  `});
  const result=await page.evaluate(()=>{
   const text='<img src=x onerror="window.xssExecuted=true"> \' " & <script>window.xssExecuted=true<\/script>';
   window.productsDB=[{codigo:'SKU-1',nombre:text,precio:10,stock:5,favorito:1,has_image:false,color:'red;" onmouseover="window.xssExecuted=true'}];
   renderProducts('all','');
   cart=[{id:'SKU-1',name:text,qty:2,price:10,discountPct:0,note:text}];
   renderCart();
   const classicName=document.querySelector('.cart-item').textContent.includes(text);
   window.PosAppearance={get:key=>key==='cartView'?'columns':undefined};
   renderCart();
   const columnName=document.querySelector('.cart-item').textContent.includes(text);
   localStorage.setItem(PARKED_ORDERS_KEY,JSON.stringify([{name:text,items:cart,total:20,timestamp:new Date().toISOString()}]));
   showParkedOrders();
   const body=document.getElementById('history');
   body.innerHTML=renderHistorialModalFromJson({sesion:{id:1,id_sucursal:1,id_almacen:1,cajero:'Prueba'},tickets:[{id:1,total:20,cliente_nombre:text,metodo_pago:'Efectivo',estado_pago:'confirmado'}],detalles:[{id:10,id_venta_cabecera:1,nombre:text,cantidad:2,precio:10}],totales:{total:20,count:1}});
   body.querySelector('[onclick^="saveSaleAsTemplate"]').click();
   body.querySelector('[onclick^="refundItemFromHistorial"]').click();
   return {
    classicName,columnName,templateName:window.savedTemplate?.name===text,refundName:window.refundedItem?.name===text,
    productName:document.querySelector('.product-name').textContent===text,
    favoriteName:document.querySelector('.fav-name').textContent===text,
    parkedName:document.querySelector('#parkedOrdersBody strong').textContent===text,
    unexpected:document.querySelectorAll('#productContainer img,#favoritesBar img,#cartContainer img,#parkedOrdersBody img,#history img,#history [onerror],#history [onmouseover]').length,
    script:!!window.xssExecuted
   };
  });
  for(const key of ['classicName','columnName','templateName','refundName','productName','favoriteName','parkedName']) assert.equal(result[key],true,key);
  assert.equal(result.unexpected,0);assert.equal(result.script,false);assert.deepEqual(errors,[]);
  const config=fs.readFileSync(require.resolve('../pos_config2.php'),'utf8');
  const rebuild=config.slice(config.indexOf('function submitShopImageRebuild()'),config.indexOf('function toggleShopPricePctField()'));
  await page.addScriptTag({content:rebuild});
  const form=await page.evaluate(()=>{
   const token=document.createElement('input');token.type='hidden';token.name='csrf_token';token.value='token-de-prueba';document.body.appendChild(token);
   window.confirm=()=>true;
   HTMLFormElement.prototype.submit=function(){window.lastSubmitted=Object.fromEntries(new FormData(this));};
   submitShopImageRebuild();return window.lastSubmitted;
  });
  assert.equal(form.csrf_token,'token-de-prueba');assert.equal(form.form_action,'rebuild_shop_product_images');
  const functionCode=(file,name)=>{const text=fs.readFileSync(require.resolve(file),'utf8'),start=text.indexOf('function '+name+'(');return text.slice(start,text.indexOf('\n}',start)+2);};
  const close=fs.readFileSync(require.resolve('../modal_close_register.php'),'utf8'),start=close.indexOf('window.showOpenCashModal = function()');
  await page.addScriptTag({content:[functionCode('../modal_payment.php','renderPaymentMethodsPOS'),functionCode('../modal_payment.php','renderMixedInputsPOS'),functionCode('../assets/js/pos-sale-editor.js','editSaleRenderPayments'),close.slice(start,close.indexOf('\n};',start)+3),
   'function setPaymentMode(id){window.chosenMethod=id;} function fillRemainingMixed(id){window.filledMethod=id;} function autoCompleteMixedDynamic(id){window.completedMethod=id;} function editSaleDistributePayment(){}'
  ].join('\n')});
  const payments=await page.evaluate(()=>{
   const text='<img src=x onerror="window.xssExecuted=true"> \' " &';
   document.body.insertAdjacentHTML('beforeend','<div id="paymentMethodsGroup"></div><div id="mixedInputsContainer"></div><div id="editSalePaymentsContainer"></div><div id="cashModal"><div id="cashModalBody"></div></div>');
   window.currentCashier=text;
   window.METODOS_PAGO_POS=[{id:text,nombre:text,icono:'fa-money" onmouseover="window.xssExecuted=true',color_bootstrap:'success" onmouseover="window.xssExecuted=true'}];
   renderPaymentMethodsPOS();renderMixedInputsPOS();editSaleRenderPayments([],20);showOpenCashModal();
   document.querySelector('#paymentMethodsGroup input').click();
   document.querySelector('#mixedInputsContainer .input-group-text').click();
   document.querySelector('#mixedInputsContainer input').dispatchEvent(new Event('input'));
   return {method:chosenMethod===text,fill:filledMethod===text,input:completedMethod===text,
    name:document.querySelector('#paymentMethodsGroup label').textContent.includes(text),
    cashier:document.querySelector('#cashModalBody h5').textContent.includes(text),
    unexpected:document.querySelectorAll('#paymentMethodsGroup img,#mixedInputsContainer img,#editSalePaymentsContainer img,#cashModalBody img,[onmouseover]').length,script:!!window.xssExecuted};
  });
  assert(payments.method&&payments.fill&&payments.input&&payments.name&&payments.cashier);assert.equal(payments.unexpected,0);assert.equal(payments.script,false);assert.deepEqual(errors,[]);
  console.log('Textos seguros en catálogo, carritos, histórico, cobro, editor y apertura de caja; callbacks y formulario dinámico con CSRF correctos.');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exit(1)});
