// Interfaz con datos simulados: no usa claves ni realiza llamadas al proveedor.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require('../wa_web_bridge/node_modules/puppeteer');
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
(async () => {
    const browser = await puppeteer.launch({
        executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/root/.cache/puppeteer/chrome/linux-145.0.7632.77/chrome-linux64/chrome',
        headless: true, pipe: true, args: ['--no-sandbox','--disable-setuid-sandbox']
    });
    try {
        const page = await browser.newPage();
        const errors = []; page.on('pageerror', error => errors.push(error.message));
        await page.setViewport({width:390,height:844});
        const html = read('pos_ai.php').split('<!doctype html>')[1]
            .replace(/<\?=\$yesterday\?>/g,'2026-12-27').replace(/<\?=\$today\?>/g,'2026-12-28')
            .replace(/<\?[\s\S]*?\?>/g,'').replace(/<script[^>]*src[^>]*><\/script>/g,'').replace(/<link[^>]*>/g,'');
        await page.setContent('<!doctype html>'+html);
        await page.addStyleTag({content:read('assets/css/bootstrap.min.css')});
        await page.addStyleTag({content:read('assets/css/pos-ai.css')});
        await page.evaluate(() => {
            window.requests=[];
            const configuration={habilitado:false,modelo:'gpt-6.1-terra',limite_tokens:200000,tokens_usados:0,clave_configurada:false,clave_entorno:false};
            const sales={total:76290,costo:64523,ganancia_bruta:11767,gastos_casa:{valor:2480},devoluciones:{valor:0}};
            const automatic={configuracion:{alertas_activas:1,resumen_activo:1,dias_entrega:3,dias_cobertura:7,umbral_caida_pct:30,ultima_ejecucion:'2026-12-28 10:00:00'},sin_revisar:1,
                alertas:[{id:123,fecha:'2026-12-27',nivel:'alta',titulo:'Venta por debajo del costo',datos:{ticket:11451,nombre:'Producto de prueba',precio:1000,costo:1400}}],
                resumen:{fecha_inicio:'2026-12-27',fecha_fin:'2026-12-27',ventas:sales,texto:'Resumen del 27/12. Ganancia bruta: $11.767. Gastos de casa excluidos.',nota:'Resumen verificado.'}};
            window.fetch=async (url,options) => {
                if (!options || !options.body) return Response.json({status:'success',configuracion:configuration,analisis:automatic});
                const body=JSON.parse(options.body); window.requests.push(body);
                if(body.accion==='revisar_alerta') {automatic.alertas[0].leida_en='2026-12-28 10:01:00';automatic.sin_revisar=0;return Response.json({status:'success',analisis:automatic});}
                if(body.accion==='actualizar_analisis') return Response.json({status:'success',analisis:automatic});
                if(body.accion==='configurar_analisis') {Object.assign(automatic.configuracion,body);return Response.json({status:'success',analisis:automatic});}
                if (body.accion==='configurar') {
                    Object.assign(configuration,{habilitado:body.habilitado,clave_configurada:true});
                    return Response.json({status:'success',configuracion:configuration});
                }
                if (body.accion==='informe') {
                    let data={fecha_inicio:'2026-12-27',fecha_fin:'2026-12-27',ventas:sales,nota:'Gastos excluidos. <img src=x onerror="window.injected=true">'};
                    if(body.consulta==='resumen_diario') data={...automatic.resumen};
                    if(body.consulta==='recomendar_compras') data={...data,productos_a_reponer:1,inversion_con_costos_conocidos:12000,productos_sin_costo:0,dias_historial:14,dias_entrega:3,dias_cobertura:7,fecha_inventario:'2026-12-28',productos:[{codigo:'660240',nombre:'Maicena',comprar:10,existencia:0,promedio_diario:1}]};
                    if(body.consulta==='auditar_caja') data={...data,cajas_con_diferencia:1,conteos:{pagos_desajustados:1,tickets_con_pagos_repetidos:1,devoluciones:0,anulaciones:1},cajas:[{id:101,fecha_contable:'2026-12-27',estado:'CERRADA',monto_final_sistema:2000,monto_final_real:2050,diferencia_calculada:50}],incidencias:[],reversiones:[]};
                    if(body.consulta==='comparar_sucursales') data={...data,id_empresa:1,sucursales:[{id_sucursal:6,sucursal:'Magnolia',venta:76290,ganancia:11767},{id_sucursal:5,sucursal:'Otra sucursal',venta:1000,ganancia:200}],transferencias_sugeridas:[]};
                    if(body.consulta==='simular_precio') data={producto:{codigo:body.codigo,nombre:'Maicena'},escenarios:{costo_unitario:1200,actual:{precio:1200,cantidad:1,ganancia:0},propuesto:{precio:body.precio_propuesto,cantidad:body.cantidad,ganancia:300},diferencia_ganancia:300,cantidad_para_igualar_ganancia:null},nota:'Simulación; no modifica precios.'};
                    return Response.json({status:'success',fuentes:[{consulta:body.consulta,datos:data}]});
                }
                if (body.accion==='preguntar') {
                    if(body.pregunta==='desactivada') {
                        configuration.habilitado=false;
                        return Response.json({status:'error',codigo:'ia_desactivada',mensaje:'La IA está desactivada. Activa el asistente en Configuración de IA.',configuracion:configuration},{status:409});
                    }
                    if(body.pregunta==='error') return Response.json({status:'error',mensaje:'Sin saldo en la cuenta de API.'},{status:409});
                    await new Promise(resolve=>setTimeout(resolve,100));
                    return Response.json({status:'success',respuesta:'Ganancia: $11.767. <script>window.injected=true</script>',fuentes:[{consulta:'resumen_periodo',datos:{ganancia:11767}}],configuracion:{...configuration,tokens_usados:220}});
                }
                throw new Error('Acción inesperada');
            };
        });
        await page.addScriptTag({content:read('assets/js/pos-ai.js')});
        await page.waitForFunction(()=>document.querySelector('#aiStatus').textContent.includes('desactivada'));
        assert.equal(await page.$eval('#aiSend',el=>el.disabled),true,'Permite preguntas con IA desactivada');
        await page.$eval('#aiQuestion',el=>el.value='Prueba desactivada');
        await page.$eval('#aiChatForm',form=>form.requestSubmit());
        assert.equal(await page.evaluate(()=>requests.length),0,'Envió una pregunta desactivada');
        assert.equal(await page.$eval('#aiSettings',el=>el.open),true,'No muestra cómo activar la IA');
        await page.click('[data-report="resumen_periodo"]');
        await page.waitForFunction(()=>document.querySelector('#aiMessages').textContent.includes('Ganancia bruta:'));
        assert.equal(await page.$('#aiMessages img'),null,'Texto de datos interpretado como HTML');
        assert.equal(await page.evaluate(()=>window.injected),undefined);
        assert.equal(await page.evaluate(()=>requests[0].accion),'informe');
        assert.equal(await page.$eval('#aiSend',el=>el.disabled),true,'Un informe reactivó el chat desactivado');
        await page.$eval('#aiEnabled',el=>el.checked=true);
        await page.$eval('#aiKey',el=>el.value='sk-simulada-sin-acceso-123456789');
        await page.$eval('#aiSettingsForm',form=>form.requestSubmit());
        await page.waitForFunction(()=>document.querySelector('#aiFeedback').textContent==='Configuración guardada.');
        assert.equal(await page.$eval('#aiKey',el=>el.value),'','Clave conservada en el formulario');
        assert.equal(await page.$eval('#aiSend',el=>el.disabled),false,'No habilitó el chat después de activar y guardar');
        await page.click('[data-prompt="comparar"]');
        await page.$eval('[data-prompt="comparar"]',button=>button.click());
        assert.match(await page.$eval('#aiQuestion',el=>el.value),/2026-12-26/,await page.$eval('#aiFeedback',el=>el.textContent));
        await page.$eval('#aiStart',el=>el.value='2026-10-01');
        await page.click('#aiSend');
        await page.waitForFunction(()=>document.querySelector('#aiFeedback').textContent.includes('31 días'));
        assert.equal(await page.evaluate(()=>requests.filter(row=>row.accion==='preguntar').length),0);
        await page.$eval('#aiStart',el=>el.value='2026-12-27');
        await page.$eval('#aiQuestion',el=>el.value='¿Cuál fue la ganancia?');
        await page.$eval('#aiChatForm',form=>{form.requestSubmit();form.requestSubmit();});
        await page.waitForFunction(()=>document.querySelectorAll('.ai-user').length===1);
        assert.equal(await page.evaluate(()=>requests.filter(r=>r.accion==='preguntar').length),1,'Doble envío');
        assert.equal(await page.evaluate(()=>window.injected),undefined);
        assert.equal(await page.$('#aiMessages script'),null);
        await page.$eval('#aiQuestion',el=>el.value='error');
        await page.click('#aiSend');
        await page.waitForFunction(()=>document.querySelector('#aiFeedback').textContent.includes('Sin saldo'));
        assert.equal(await page.$eval('#aiSend',el=>el.disabled),false,'Botón bloqueado tras error');
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth),true,'Desbordamiento móvil');
        assert.match(await page.$eval('#aiDailySummary',el=>el.textContent),/11.767/);
        await page.$eval('#aiAlerts details',el=>el.open=true);
        await page.$eval('#aiAlerts button',button=>button.click());
        await page.waitForFunction(()=>document.querySelector('#aiAlertCount').textContent==='0');
        for(const name of ['resumen_diario','recomendar_compras','auditar_caja','comparar_sucursales']) {
            const count=await page.$$eval('#aiMessages article',els=>els.length);
            await page.$eval(`[data-report="${name}"]`,button=>button.click());
            await page.waitForFunction(previous=>document.querySelectorAll('#aiMessages article').length>previous,{},count);
        }
        const purchase=await page.evaluate(()=>requests.find(row=>row.consulta==='recomendar_compras'));
        assert.equal(purchase.fecha_inicio,'2026-12-14','Compras no usan 14 días');
        await page.$eval('#aiSimCode',el=>el.value='660240'); await page.$eval('#aiSimPrice',el=>el.value='1500'); await page.$eval('#aiSimQty',el=>el.value='1');
        await page.$eval('#aiSimulationForm',form=>form.requestSubmit());
        await page.waitForFunction(()=>document.querySelector('#aiMessages').textContent.includes('Simulación; no modifica precios.'));
        await page.$eval('#aiOperationsForm',form=>form.requestSubmit());
        await page.waitForFunction(()=>document.querySelector('#aiFeedback').textContent.includes('Seguimiento guardado'));
        assert.equal(await page.evaluate(()=>requests.find(row=>row.accion==='configurar_analisis').dias_entrega),3);
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth),true,'Desbordamiento en nuevos informes');
        await page.$eval('#aiQuestion',el=>el.value='desactivada');
        await page.$eval('#aiChatForm',form=>form.requestSubmit());
        await page.waitForFunction(()=>document.querySelector('#aiSend').disabled && document.querySelector('#aiFeedback').textContent.includes('desactivada'));
        const before=await page.evaluate(()=>requests.filter(row=>row.accion==='preguntar').length);
        await page.$eval('#aiQuestion',el=>el.value='No debe enviarse');
        await page.$eval('#aiChatForm',form=>form.requestSubmit());
        assert.equal(await page.evaluate(()=>requests.filter(row=>row.accion==='preguntar').length),before,'Repitió un 409 con estado desactualizado');
        assert.equal(await page.$eval('[data-report="resumen_periodo"]',el=>el.disabled),false,'Bloqueó informes directos al desactivar IA');
        await page.$eval('#aiMessages details',el=>el.open=true);
        await page.evaluate(()=>window.scrollTo(0,0));
        await page.screenshot({path:'/tmp/pos_ai_mobile.png',fullPage:true});
        await page.setViewport({width:1366,height:1000});
        await page.screenshot({path:'/tmp/pos_ai_desktop.png',fullPage:true});
        assert.deepEqual(errors,[]);
        console.log('OK: informes sin IA, resumen automático, revisión de alertas, compras, auditoría, simulación, sucursales, controles, texto seguro y vista móvil.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
