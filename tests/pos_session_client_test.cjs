const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require.resolve('../pos1.js'),'utf8');
function extract(name){const start=source.indexOf('function '+name+'(');return source.slice(start,source.indexOf('\n}',start)+2);}
const storage=new Map(),requests=[];
let release;
const ctx={
 console,Date,Promise,
 window:{POS_CSRF_TOKEN_VALUE:'token-prueba',POS_SERVER_AUTHENTICATED:true},
 document:{getElementById:id=>id==='pinOverlay'?{style:{display:'none'}}:null},
 bootstrap:{Modal:{getOrCreateInstance:()=>({show(){},hide(){}})}},
 clearTimeout(){},inactivityTimer:1,
 posTerminalLocked:false,posServerLockPromise:Promise.resolve(),posLastLocalActivityAt:Date.now(),posLastServerActivityAt:0,
 currentCashier:'Prueba',currentRole:'admin',enteredPin:'',cart:[{id:'SKU',qty:2,price:10}],globalDiscountPct:0,
 terminalLockModalInstance:{show(){}},
 sessionStorage:{setItem:(k,v)=>storage.set(k,v)},
 getPosJsonHeaders:()=>({'X-CSRF-Token':'token-prueba'}),
 updatePinDisplay(){},showPinAttemptDots(){},applyRoleRestrictions(){},showToast(){},startInactivityTimer(){ctx.timerReset=(ctx.timerReset||0)+1;},
 posServerAvailable:()=>true,
 fetch:(url,options)=>{requests.push({url,options});return new Promise(resolve=>{release=resolve;});}
};
vm.createContext(ctx);
vm.runInContext(extract('resetInactivityTimer')+'\nasync '+extract('sendPosSessionActivity')+'\n'+extract('lockPos'),ctx);
(async()=>{
 ctx.lockPos();
 assert.equal(requests.length,1);assert.equal(requests[0].url,'pos_session_api.php?action=lock');
 assert.equal(requests[0].options.method,'POST');assert.equal(requests[0].options.headers['X-CSRF-Token'],'token-prueba');
 assert.equal(ctx.posTerminalLocked,true);assert.equal(ctx.currentRole,'cajero');
 assert.equal(JSON.parse(storage.get('pos_cart_locked')).cart[0].qty,2);
 ctx.lockPos();assert.equal(requests.length,1,'No duplicar bloqueos simultáneos');
 release({status:200});await ctx.posServerLockPromise;
 assert.equal(ctx.window.POS_CSRF_TOKEN_VALUE,'','El siguiente PIN debe obtener un token nuevo');
 await ctx.sendPosSessionActivity();assert.equal(requests.length,1,'El terminal bloqueado no debe renovar sesión');
 ctx.posTerminalLocked=false;ctx.window.POS_SERVER_AUTHENTICATED=true;ctx.posLastLocalActivityAt=Date.now()-61000;
 await ctx.sendPosSessionActivity();assert.equal(requests.length,1,'El sondeo de fondo no cuenta como actividad');
 ctx.posLastLocalActivityAt=Date.now();
 ctx.fetch=async(url,options)=>{requests.push({url,options});return {status:200};};
 await ctx.sendPosSessionActivity();assert.equal(requests.at(-1).url,'pos_session_api.php?action=activity');
 const count=requests.length;await ctx.sendPosSessionActivity();assert.equal(requests.length,count,'No enviar actividad más de una vez por minuto');
 const previous=ctx.posLastLocalActivityAt;
 ctx.resetInactivityTimer({isTrusted:false});assert.equal(ctx.posLastLocalActivityAt,previous);assert.equal(ctx.timerReset,undefined);
 ctx.resetInactivityTimer({isTrusted:true});assert.equal(ctx.timerReset,1);
 ctx.window.POS_SERVER_AUTHENTICATED=false;
 ctx.posLastServerActivityAt=0;
 const offlineRequests=requests.length;
 ctx.fetch=async(url,options)=>{requests.push({url,options});return {status:401};};
 await ctx.sendPosSessionActivity();
 assert.equal(requests.length,offlineRequests,'Una sesión validada offline no debe renovar una sesión PHP inexistente');
 assert.equal(ctx.posTerminalLocked,false,'Un rechazo de la sesión PHP no debe volver a bloquear el acceso offline');
 ctx.window.POS_SERVER_AUTHENTICATED=true;
 ctx.posLastServerActivityAt=0;
 ctx.fetch=async(url,options)=>{requests.push({url,options});return {status:url.includes('activity')?401:200};};
 await ctx.sendPosSessionActivity();await ctx.posServerLockPromise;
 assert.equal(ctx.posTerminalLocked,true,'La caducidad del servidor debe bloquear el terminal');
 console.log('Bloqueo remoto, carrito conservado, token renovado y actividad real sin prolongar sesiones inactivas: correctos.');
})().catch(error=>{console.error(error);process.exit(1)});
