const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require.resolve('../pos1.js'),'utf8');
const start=source.indexOf('async function initializeProductCatalog()');
const code=source.slice(start,source.indexOf('\nfunction loadFromCacheOrRefresh()',start));
async function scenario({local=true,indexed=true,lan=false,blocked=false}={}){
 const calls=[],saved=[];
 const recent=[{codigo:'SKU',stock:7,nombre:'Existencia local'}],old=[{codigo:'SKU',stock:20,nombre:'HTML cacheado'}];
 const window={posCache:{db:false,getProducts:async()=>indexed?recent:[],saveProducts:async data=>saved.push(data)}};
 window.initPOSOffline=async()=>{calls.push('init');window.posCache.db=true;};
 const ctx={window,CACHE_KEY:'products',PRODUCTS_DATA:old,productsDB:[],localStorage:{getItem:()=>{if(blocked)throw Error('Bloqueado');return local?JSON.stringify({data:recent}):null;}},
  saveToCache:data=>saved.push(data),recalculateCartPrices(){},renderProducts:()=>calls.push('render'),posServerAvailable:()=>lan,
  refreshProducts:async()=>{calls.push('refresh');ctx.productsDB=[{codigo:'SKU',stock:11}];window.productsDB=ctx.productsDB;}};
 vm.createContext(ctx);vm.runInContext(code,ctx);await ctx.initializeProductCatalog();
 return{calls,saved,products:ctx.productsDB};
}
(async()=>{
 for(const options of [{},{local:false},{local:false,blocked:true}]){
  const result=await scenario(options);assert.equal(result.products[0].stock,7);assert.equal(result.saved.length,0,'No escribir el HTML viejo encima de datos persistidos');assert.deepEqual(result.calls,['init','render']);
 }
 const fallback=await scenario({local:false,indexed:false});assert.equal(fallback.products[0].stock,20);assert.equal(fallback.saved.length,2);
 const lan=await scenario({lan:true});assert.equal(lan.products[0].stock,11);assert.deepEqual(lan.calls,['init','render','refresh']);
 console.log('Arranque del catálogo correcto: caché local/IndexedDB, HTML antiguo sin sobrescritura y actualización posterior por LAN.');
})().catch(error=>{console.error(error);process.exit(1)});
