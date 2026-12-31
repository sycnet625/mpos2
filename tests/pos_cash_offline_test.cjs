const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require.resolve('../pos1.js'),'utf8');
const extract=name=>{const start=source.indexOf('function '+name+'(');return source.slice(start,source.indexOf('\n}',start)+2);};
const values=new Map();let stored=null;
const labels={cashBtn:{classList:{toggle(){}},innerText:''},cashStatusBadge:{style:{},innerText:''}};
const ctx={console,Date,Number,JSON,cashOpen:false,cashId:0,accountingDate:'',CASH_SESSION_KEY:'cash-test',
 document:{getElementById:id=>labels[id]||null},
 localStorage:{getItem:key=>values.get(key)||null,setItem:(key,value)=>values.set(key,value)},
 window:{POS_ACTIVE_CONTEXT:{id_empresa:1,id_sucursal:2,id_almacen:3},posCache:{db:true,saveCajaSession:async data=>{stored={...data};},getCajaSession:async()=>stored}},
 fetch:async()=>({ok:true,status:200,json:async()=>({status:'open',data:{id:777,fecha_contable:'2026-12-31'}})})};
vm.createContext(ctx);
vm.runInContext(extract('applyCashSessionState')+'\nasync '+extract('persistCashSessionState')+'\nasync '+extract('restoreOfflineCashSession')+'\nasync '+extract('checkCashStatusSilent'),ctx);
(async()=>{
 await ctx.checkCashStatusSilent();assert.equal(ctx.cashOpen,true);assert.equal(ctx.cashId,777);assert(stored);
 ctx.cashOpen=false;ctx.cashId=0;ctx.fetch=async()=>{throw new TypeError('Sin servidor');};
 await ctx.checkCashStatusSilent();assert.equal(ctx.cashOpen,true);assert.equal(ctx.cashId,777);assert.equal(ctx.accountingDate,'2026-12-31');
 ctx.fetch=async()=>({ok:false,status:401,json:async()=>({status:'error',msg:'Sesion requerida'})});
 await ctx.checkCashStatusSilent();assert.equal(ctx.cashId,777,'Una respuesta sin autenticar no confirma un cierre de caja');
 ctx.window.POS_ACTIVE_CONTEXT.id_almacen=99;ctx.cashOpen=false;ctx.cashId=0;
 assert.equal(await ctx.restoreOfflineCashSession(),false,'No restaurar una caja de otro almacén');
 ctx.window.POS_ACTIVE_CONTEXT.id_almacen=3;
 const expired={...stored,timestamp:Date.now()-86400001};values.set('cash-test',JSON.stringify(expired));stored=expired;
 assert.equal(await ctx.restoreOfflineCashSession(),false,'No restaurar una caja antigua');
 ctx.fetch=async()=>({ok:true,status:200,json:async()=>({status:'closed'})});
 await ctx.checkCashStatusSilent();assert.equal(ctx.cashOpen,false);
 const closed=JSON.parse(values.get('cash-test'));
 stored={...closed,open:true,cashId:777,timestamp:closed.timestamp-10000};
 assert.equal(await ctx.restoreOfflineCashSession(),true);assert.equal(ctx.cashOpen,false,'El cierre más reciente prevalece sobre la copia abierta');
 values.clear();stored={...closed,open:true,cashId:777,timestamp:Date.now()};
 assert.equal(await ctx.restoreOfflineCashSession(),true);assert.equal(ctx.cashId,777,'IndexedDB permite restaurar sin localStorage');
 ctx.window.posCache.getCajaSession=async()=>{throw Error('IndexedDB no disponible');};
 values.set('cash-test',JSON.stringify({...stored,cashId:888}));
 assert.equal(await ctx.restoreOfflineCashSession(),true);assert.equal(ctx.cashId,888,'localStorage permite restaurar sin IndexedDB');
 const records=new Map();let aborted=false;
 const local={window:{addEventListener(){}},document:{addEventListener(){}},navigator:{onLine:false},console,
  localStorage:{getItem:()=>null,setItem(){}},indexedDB:{}};
 vm.createContext(local);vm.runInContext(fs.readFileSync(require.resolve('../pos-offline-system.js'),'utf8'),local);
 local.window.posCache.db={transaction(){
  const tx={objectStore:()=>({
   put:row=>records.set(row.id,row),
   get:key=>{const req={};queueMicrotask(()=>{req.result=records.get(key);req.onsuccess();});return req;}
  })};
  queueMicrotask(()=>{if(aborted)tx.onabort?.();else tx.oncomplete?.();});return tx;
 }};
 assert.equal(await local.window.posCache.saveCajaSession({id:777,cashId:777}),true);
 assert.equal((await local.window.posCache.getCajaSession()).cashId,777,'El ID del servidor no debe sustituir la clave local current');
 assert(!records.has(777));
 aborted=true;
 assert.equal(await local.window.posCache.saveCajaSession({cashId:777}),false,'Un fallo de IndexedDB no debe dejar el acceso esperando indefinidamente');
 console.log('Caja offline correcta: recarga, respuesta 401, contexto, caducidad, cierre reciente y ambas copias de respaldo.');
})().catch(error=>{console.error(error);process.exit(1)});
