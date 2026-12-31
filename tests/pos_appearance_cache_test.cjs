// El código del POS y sus preferencias se actualizan sin reutilizar el caché HTTP.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../service-worker.js'), 'utf8');
async function scenario(path, offline) {
    const events = {}, fetches = [], writes = [], matches = [];
    const context = {
        URL, Request, Response, Headers,
        console: {log() {},warn() {},error() {}},
        self: {location: {href:'https://127.0.0.1:8443/service-worker.js?v=V3.08'},addEventListener:(name,fn)=>{events[name]=fn;}},
        fetch: async (request, options) => {
            fetches.push({url:request.url,cache:options.cache});
            if (offline) throw new TypeError('Servidor no disponible');
            return new Response('revisión actual',{headers:{'Content-Type':path.endsWith('.css')?'text/css':'application/javascript'}});
        },
        caches: {
            open: async () => ({put:async (request,response)=>writes.push({url:request.url,body:await response.text()})}),
            match: async (request,options) => {
                matches.push(options);
                return options?.ignoreSearch ? new Response('revisión disponible offline') : undefined;
            }
        }
    };
    vm.createContext(context);
    vm.runInContext(source,context);
    let result;
    events.fetch({request:new Request('https://127.0.0.1:8443/'+path+'?v=V3.08'),respondWith:promise=>{result=promise;}});
    const response = await result;
    assert.equal(fetches.length,1);
    assert.equal(fetches[0].cache,'no-store');
    assert.equal(await response.text(),offline?'revisión disponible offline':'revisión actual');
    if (offline) {
        assert.equal(matches.length,2);
        assert.equal(matches[1].ignoreSearch,true);
    } else {
        assert.equal(writes.length,1);
        assert.equal(writes[0].body,'revisión actual');
    }
}
(async()=>{
    for (const path of ['pos1.js','assets/js/pos-appearance.js','assets/css/pos-appearance.css']) {
        await scenario(path,false);
        await scenario(path,true);
    }
    console.log('6 escenarios correctos: actualización directa y respaldo offline del POS, preferencias y estilos en LAN.');
})().catch(error=>{console.error(error);process.exitCode=1;});
