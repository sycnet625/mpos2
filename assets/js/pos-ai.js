(() => {
    'use strict';
    const el = id => document.getElementById(id);
    const token = document.querySelector('meta[name="csrf-token"]').content;
    const history = [];
    let busy = false;
    let settingsLoaded = false;
    let aiReady = false;
    let availabilityMessage = 'Cargando el estado de la IA…';
    const names = {resumen_periodo:'Ventas y ganancias',comparar_periodos:'Comparación de períodos',revisar_productos:'Productos y alertas',gastos_casa:'Gastos de casa excluidos',inventario_actual:'Inventario actual',consultar_ticket:'Detalle de ticket',resumen_diario:'Resumen diario',recomendar_compras:'Compras sugeridas',auditar_caja:'Auditoría de caja',simular_precio:'Simulación de precio',comparar_sucursales:'Comparación de sucursales',consultar_alertas:'Alertas automáticas'};
    function feedback(message, error = false) {
        const node = el('aiFeedback'); node.textContent = message;
        node.className = `alert ${error ? 'alert-danger' : 'alert-success'}`; node.hidden = !message;
    }
    function setBusy(value) {
        busy = value; el('aiBusy').hidden = !value;
        document.querySelectorAll('main button').forEach(button => { button.disabled = value; });
        updateComposer();
    }
    function updateComposer() {
        el('aiSend').disabled = busy || !settingsLoaded || !aiReady;
        el('aiAvailability').textContent = availabilityMessage;
        el('aiAvailability').hidden = settingsLoaded && aiReady;
        el('aiOpenSettings').hidden = !settingsLoaded || aiReady;
    }
    function openSettings() {
        el('aiSettings').open = true;
        el('aiSettings').scrollIntoView({behavior:'smooth',block:'center'});
        el('aiEnabled').focus({preventScroll:true});
    }
    async function api(body) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 65000);
        try {
            const response = await fetch('pos_ai_api.php', body ? {method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify(body),signal:controller.signal} : {credentials:'same-origin',cache:'no-store',signal:controller.signal});
            let data;
            try { data = await response.json(); } catch (_) { throw new Error('El servidor no devolvió una respuesta válida.'); }
            if (!response.ok || data.status !== 'success') {
                if (data.configuracion) renderSettings(data.configuracion);
                if (['ia_desactivada','ia_sin_clave'].includes(data.codigo)) openSettings();
                throw new Error(data.mensaje || data.msg || data.message || 'No se pudo completar la consulta.');
            }
            return data;
        } catch (error) {
            if (error.name === 'AbortError') throw new Error('La consulta tardó demasiado. No la repitas inmediatamente: podría haberse procesado.');
            throw error;
        } finally { clearTimeout(timeout); }
    }
    function renderSettings(s) {
        el('aiEnabled').checked = s.habilitado; el('aiModel').value = s.modelo; el('aiLimit').value = s.limite_tokens;
        el('aiStatus').textContent = s.habilitado && s.clave_configurada ? 'Asistente activo.' : 'IA desactivada. Puedes usar los informes directos.';
        if (s.clave_entorno) el('aiStatus').textContent += ' Usa la clave configurada en el servidor.';
        el('aiKey').placeholder = s.clave_configurada ? 'Clave configurada; deja vacío para conservarla' : 'sk-…';
        el('aiQuota').max = s.limite_tokens; el('aiQuota').value = s.tokens_usados;
        el('aiUsage').textContent = `${s.tokens_usados.toLocaleString('es')} / ${s.limite_tokens.toLocaleString('es')} tokens este mes`;
        settingsLoaded = true;
        aiReady = Boolean(s.habilitado && s.clave_configurada);
        availabilityMessage = !s.habilitado
            ? 'La IA está desactivada. Actívala y guarda en Configuración de IA para hacer preguntas. Los informes directos siguen disponibles.'
            : 'Falta configurar la clave de API. Guárdala en Configuración de IA para hacer preguntas. Los informes directos siguen disponibles.';
        updateComposer();
    }
    function period() {
        const start = el('aiStart').value, end = el('aiEnd').value;
        const days = (Date.parse(`${end}T00:00:00Z`) - Date.parse(`${start}T00:00:00Z`)) / 86400000;
        if (!start || !end || !Number.isFinite(days) || days < 0 || days > 30) throw new Error('Selecciona un período de entre 1 y 31 días.');
        return {fecha_inicio:start,fecha_fin:end};
    }
    const number = value => value === null || value === undefined ? '—' : Number(value).toLocaleString('es',{maximumFractionDigits:2});
    function table(parent, rows, columns) {
        if (!rows || !rows.length) return;
        const wrapper = document.createElement('div'); wrapper.className = 'ai-data-table';
        const node = document.createElement('table'), head = document.createElement('thead'), heading = document.createElement('tr'), body = document.createElement('tbody');
        for (const [label] of columns) { const cell=document.createElement('th'); cell.scope='col'; cell.textContent=label; heading.append(cell); }
        head.append(heading);
        for (const row of rows) {
            const tr=document.createElement('tr');
            for (const [,field,format] of columns) {
                const cell=document.createElement('td'); const value=typeof field==='function'?field(row):row[field];
                cell.textContent=format?format(value):Array.isArray(value)?value.join('; '):String(value??'—'); tr.append(cell);
            }
            body.append(tr);
        }
        node.append(head,body); wrapper.append(node); parent.append(wrapper);
    }
    function sourceDetails(parent, source) {
        const d=source.datos;
        const note=document.createElement('p');
        note.textContent=d.fecha_inicio?`${d.fecha_inicio} a ${d.fecha_fin} · Fecha contable`:d.fecha_consulta?`Consultado: ${d.fecha_consulta}`:'';
        parent.append(note);
        if(d.contexto) { const scope=document.createElement('p'); scope.textContent=`Empresa ${d.contexto.id_empresa} · Sucursal ${d.contexto.id_sucursal} · Almacén ${d.contexto.id_almacen}`; parent.append(scope); }
        const productColumns=[['Código','codigo'],['Producto','nombre'],['Cantidad','cantidad',number],['Venta','importe',number],['Costo','costo',number],['Margen','margen',number]];
        if(['resumen_periodo','resumen_diario'].includes(source.consulta) && d.ventas) {
            const v=d.ventas;
            table(parent,[{concepto:'Ventas',valor:v.total},{concepto:'Costo',valor:v.costo},{concepto:'Ganancia bruta',valor:v.ganancia_bruta},{concepto:'Margen (%)',valor:v.margen_bruto_pct},{concepto:'Gastos de casa excluidos',valor:v.gastos_casa?.valor},{concepto:'Devoluciones',valor:v.devoluciones?.valor}], [['Concepto','concepto'],['Importe / valor','valor',number]]);
            table(parent,d.top_productos,[['Código','codigo'],['Producto','nombre'],['Cantidad','cantidad',number],['Venta','monto',number],['Ganancia','ganancia',number]]);
            if(d.control_costos) table(parent,[d.control_costos],[['Líneas','lineas',number],['Sin ficha','productos_sin_ficha',number],['Sin costo','costos_faltantes',number],['Costo cero','costos_cero',number]]);
            if(d.comparacion_anterior) table(parent,[d.comparacion_anterior],[['Día anterior','fecha'],['Ventas anteriores','ventas',number],['Ganancia anterior','ganancia',number],['Cambio de ganancia','diferencia_ganancia',number]]);
            if(d.provisional) { const warning=document.createElement('p'); warning.textContent='Resumen provisional: el día o alguna caja sigue abierto.'; parent.append(warning); }
        } else if(source.consulta==='comparar_periodos' && d.principal && d.comparacion) {
            table(parent,[d.principal,d.comparacion].map(p=>({periodo:`${p.fecha_inicio} a ${p.fecha_fin}`,venta:p.ventas.total,costo:p.ventas.costo,ganancia:p.ventas.ganancia_bruta})),[['Período','periodo'],['Venta','venta',number],['Costo','costo',number],['Ganancia','ganancia',number]]);
            table(parent,d.productos_mayor_cambio,[['Producto','nombre'],['Ganancia principal',r=>r.periodo_principal?.ganancia??0,number],['Ganancia comparación',r=>r.comparacion?.ganancia??0,number],['Diferencia','cambio_ganancia',number]]);
        } else if(source.consulta==='inventario_actual') {
            table(parent,d.productos,[['Código','codigo'],['Producto','nombre'],['Existencias','cantidad',number],['Mínimo','stock_minimo',number],['Costo','costo',number],['Precio','precio',number]]);
        } else if(source.consulta==='consultar_ticket') {
            if(d.ticket) table(parent,[d.ticket],[['Ticket','id'],['Fecha','fecha'],['Fecha contable','fecha_contable'],['Total','total',number],['Pago','metodo_pago']]);
            table(parent,d.productos,[['Código','codigo'],['Producto','nombre'],['Cantidad','cantidad',number],['Precio','precio',number],['Costo unitario','costo',number],['Importe','importe',number]]);
        } else if(source.consulta==='recomendar_compras') {
            table(parent,d.productos,[['Código','codigo'],['Producto','nombre'],['Venta neta','vendido_neto',number],['Promedio diario','promedio_diario',number],['Existencia','existencia',number],['Cobertura (días)','dias_cobertura',number],['Comprar','comprar',number],['Inversión estimada','inversion_estimada',number],['Prioridad','riesgo']]);
            const assumptions=document.createElement('p'); assumptions.textContent=`Historial: ${d.dias_historial} días. Entrega: ${d.dias_entrega} días. Cobertura tras entrega: ${d.dias_cobertura} días. Existencias consultadas: ${d.fecha_inventario}.`; parent.append(assumptions);
        } else if(source.consulta==='auditar_caja') {
            table(parent,d.cajas,[['Caja','id'],['Fecha contable','fecha_contable'],['Estado','estado'],['Sistema','monto_final_sistema',number],['Contado','monto_final_real',number],['Diferencia','diferencia_calculada',number]]);
            table(parent,d.incidencias,[['Ticket','ticket'],['Total','total',number],['Suma de pagos','total_pagos',number],['Observaciones','observaciones']]);
            table(parent,d.reversiones,[['Ticket','ticket'],['Fecha','fecha'],['Tipo','tipo_reversion'],['Total','total',number],['Ticket original','id_venta_original']]);
        } else if(source.consulta==='simular_precio') {
            const description=document.createElement('p'); description.textContent=`${d.producto.nombre} (${d.producto.codigo}) · Costo unitario: ${number(d.escenarios.costo_unitario)} CUP`; parent.append(description);
            table(parent,['actual','propuesto'].map(kind=>({escenario:kind,...d.escenarios[kind]})),[['Escenario','escenario'],['Precio','precio',number],['Cantidad','cantidad',number],['Venta','venta',number],['Costo','costo',number],['Ganancia','ganancia',number],['Margen (%)','margen_pct',number]]);
            const equivalent=document.createElement('p'); equivalent.textContent=`Cantidad necesaria para igualar la ganancia actual: ${number(d.escenarios.cantidad_para_igualar_ganancia)}. Diferencia de ganancia a igual cantidad: ${number(d.escenarios.diferencia_ganancia)} CUP.`; parent.append(equivalent);
        } else if(source.consulta==='comparar_sucursales') {
            table(parent,d.sucursales,[['Sucursal','sucursal'],['Venta','venta',number],['Costo','costo',number],['Ganancia','ganancia',number],['Margen (%)','margen_pct',number],['Tickets','tickets',number],['Gastos excluidos','gastos_excluidos',number]]);
            const branches=new Map((d.sucursales||[]).map(row=>[row.id_sucursal,row.sucursal]));
            table(parent,d.transferencias_sugeridas,[['Producto','nombre'],['Origen',r=>branches.get(r.sucursal_origen)||r.sucursal_origen],['Destino',r=>branches.get(r.sucursal_destino)||r.sucursal_destino],['Cantidad sugerida','cantidad',number]]);
        } else if(source.consulta==='consultar_alertas') {
            table(parent,d.alertas,[['Fecha','fecha'],['Prioridad','nivel'],['Aviso','titulo'],['Revisada',r=>r.leida_en?'Sí':'No']]);
        } else {
            table(parent,d.productos,productColumns);
            table(parent,d.detalle,[['Ticket','ticket'],['Fecha contable','fecha_contable'],['Producto','nombre'],['Cantidad','cantidad',number],['Precio','precio',number],['Costo unitario','costo',number],['Observaciones','observaciones']]);
        }
        const ending=document.createElement('p'); ending.textContent=(d.nota||'')+(d.hay_mas?' Hay más resultados; afina la búsqueda.':''); parent.append(ending);
    }
    function message(text, role, sources = []) {
        const article = document.createElement('article'); article.className = `ai-message ai-${role}`;
        const title = document.createElement('strong'); title.textContent = role === 'user' ? 'Tú' : 'Asistente PalWeb'; article.append(title);
        const content = document.createElement('p'); content.textContent = text; article.append(content);
        for (const source of sources) {
            const detail = document.createElement('details'), summary = document.createElement('summary');
            summary.textContent = `Datos consultados · ${names[source.consulta] || source.consulta}`;
            detail.append(summary); sourceDetails(detail,source); article.append(detail);
        }
        el('aiMessages').append(article); article.scrollIntoView({block:'nearest'});
    }
    function reportText(source) {
        const d = source.datos;
        const money = value => new Intl.NumberFormat('es-CU',{style:'currency',currency:'CUP'}).format(value);
        if (source.consulta === 'resumen_diario') return d.texto;
        if (source.consulta === 'resumen_periodo') {
            const v = d.ventas;
            return `${d.fecha_inicio} a ${d.fecha_fin} · Fecha contable\nVentas: ${money(v.total)}\nCosto: ${money(v.costo)}\nGanancia bruta: ${money(v.ganancia_bruta)}\nGastos de casa excluidos: ${money(v.gastos_casa.valor)}\nDevoluciones: ${money(v.devoluciones.valor)}\n${d.nota}`;
        }
        if (source.consulta === 'gastos_casa') return `${d.fecha_inicio} a ${d.fecha_fin}\n${d.tickets} tickets de gastos de casa excluidos. Valor: ${money(d.importe)}. Costo: ${money(d.costo)}.\n${d.nota}`;
        if (source.consulta === 'recomendar_compras') return `${d.productos_a_reponer} productos para reponer. Inversión estimada con costos conocidos: ${money(d.inversion_con_costos_conocidos)}. Productos sin costo: ${d.productos_sin_costo}.\n${d.nota}`;
        if (source.consulta === 'auditar_caja') return `Cajas con diferencia: ${d.cajas_con_diferencia}. Pagos desajustados: ${d.conteos.pagos_desajustados}. Tickets con pagos repetidos para comprobar: ${d.conteos.tickets_con_pagos_repetidos}. Devoluciones: ${d.conteos.devoluciones}. Anulaciones: ${d.conteos.anulaciones}.\n${d.nota}`;
        if (source.consulta === 'simular_precio') return `${d.producto.nombre}: ganancia actual ${money(d.escenarios.actual.ganancia)}; con el precio propuesto ${money(d.escenarios.propuesto.ganancia)}. Diferencia: ${money(d.escenarios.diferencia_ganancia)}.\n${d.nota}`;
        if (source.consulta === 'comparar_sucursales') return `Comparación de ${d.sucursales.length} sucursales de la empresa ${d.id_empresa}.\n${d.nota}`;
        return `${names[source.consulta]}. ${d.nota}\nAbre los datos consultados para ver productos y tickets.`;
    }
    el('aiChatForm').addEventListener('submit', async event => {
        event.preventDefault(); if (busy) return;
        if (!settingsLoaded || !aiReady) {
            feedback(availabilityMessage,true);
            if (settingsLoaded) openSettings();
            return;
        }
        try {
            const p = period(), question = el('aiQuestion').value.trim(); if (!question) return;
            feedback(''); setBusy(true);
            const data = await api({accion:'preguntar',pregunta:question,...p,historial:history.slice(-6)});
            message(question,'user'); message(data.respuesta,'assistant',data.fuentes);
            history.push({role:'user',content:question},{role:'assistant',content:data.respuesta.slice(0,4000)});
            if (history.length > 6) history.splice(0,history.length-6);
            el('aiQuestion').value = ''; renderSettings(data.configuracion);
        } catch (error) { feedback(error.message,true); }
        finally { setBusy(false); }
    });
    el('aiOpenSettings').addEventListener('click',openSettings);
    document.querySelectorAll('[data-report]').forEach(button => button.addEventListener('click', async () => {
        if (busy) return;
        try {
            const p = period(); feedback(''); setBusy(true);
            if(button.dataset.report==='resumen_diario') p.fecha_inicio=p.fecha_fin;
            if(button.dataset.report==='recomendar_compras') {
                const days=Number(el('aiHistoryDays').value);
                p.fecha_inicio=new Date(Date.parse(`${p.fecha_fin}T00:00:00Z`)-(days-1)*86400000).toISOString().slice(0,10);
            }
            const data = await api({accion:'informe',consulta:button.dataset.report,...p});
            message(reportText(data.fuentes[0]),'assistant',data.fuentes);
        } catch (error) { feedback(error.message,true); }
        finally { setBusy(false); }
    }));
    document.querySelectorAll('[data-prompt]').forEach(button => button.addEventListener('click', () => {
        const prompts = {resumen:'Resume las ventas, costos y ganancia del período seleccionado.',costos:'Revisa precios y costos sospechosos del período seleccionado. Muéstrame los tickets que debo comprobar.',gastos:'Comprueba que los productos llevados a gastos de casa quedaron fuera de la ganancia del período seleccionado.'};
        if (button.dataset.prompt === 'comparar') {
            try {
                const p = period(); const start = Date.parse(`${p.fecha_inicio}T00:00:00Z`), end = Date.parse(`${p.fecha_fin}T00:00:00Z`), duration = end-start+86400000;
                const format = date => new Date(date).toISOString().slice(0,10);
                el('aiQuestion').value = `Compara del ${p.fecha_inicio} al ${p.fecha_fin} con el período del ${format(start-duration)} al ${format(start-86400000)}. Explica qué productos cambiaron la ganancia.`;
            } catch (error) { feedback(error.message,true); return; }
        } else el('aiQuestion').value = prompts[button.dataset.prompt];
        el('aiQuestion').focus();
    }));
    ['aiToday','aiYesterday'].forEach(id => el(id).addEventListener('click', () => { el('aiStart').value = el(id).dataset.date; el('aiEnd').value = el(id).dataset.date; }));
    el('aiClear').addEventListener('click', () => { history.length=0; el('aiMessages').replaceChildren(); el('aiQuestion').value=''; feedback(''); message('Conversación nueva. Selecciona un período y escribe tu pregunta.','assistant'); });
    el('aiSettingsForm').addEventListener('submit', async event => {
        event.preventDefault(); if (busy || !settingsLoaded) return;
        try {
            setBusy(true);
            const data = await api({accion:'configurar',habilitado:el('aiEnabled').checked,modelo:el('aiModel').value,limite_tokens:Number(el('aiLimit').value),clave:el('aiKey').value,borrar_clave:el('aiDeleteKey').checked});
            renderSettings(data.configuracion); el('aiKey').value=''; el('aiDeleteKey').checked=false; feedback('Configuración guardada.');
        } catch (error) { feedback(error.message,true); }
        finally { setBusy(false); }
    });
    function renderAutomation(data, includeSettings=false) {
        if(!data) return;
        const s=data.configuracion;
        el('aiAutoStatus').textContent=s.ultimo_error || (s.ultima_ejecucion?`Última revisión: ${s.ultima_ejecucion} · Hora de Cuba`:'Pendiente de la primera revisión automática.');
        el('aiAlertCount').textContent=String(data.sin_revisar);
        if(includeSettings) {
            el('aiAutoAlerts').checked=Boolean(Number(s.alertas_activas)); el('aiAutoDaily').checked=Boolean(Number(s.resumen_activo));
            el('aiLeadDays').value=s.dias_entrega; el('aiCoverDays').value=s.dias_cobertura; el('aiDropPct').value=s.umbral_caida_pct;
        }
        el('aiAlerts').replaceChildren();
        for(const alert of data.alertas||[]) {
            const detail=document.createElement('details'); detail.className=`ai-alert ${['alta','media','info'].includes(alert.nivel)?alert.nivel:'info'} ${alert.leida_en?'revisada':''}`;
            const summary=document.createElement('summary'); summary.textContent=`${alert.fecha} · ${alert.titulo}`; detail.append(summary);
            const note=document.createElement('small'); note.textContent=`Prioridad: ${alert.nivel}. ${alert.leida_en?'Revisada: '+alert.leida_en:'Pendiente de revisión.'}`; detail.append(note);
            const row=alert.datos||{};
            const fields={ticket:'Ticket',codigo:'Código',nombre:'Producto',precio:'Precio vendido',precio_actual:'Precio actual',costo:'Costo unitario',fecha_contable:'Fecha contable',diferencia_calculada:'Diferencia de caja',id:'Caja',total:'Total ticket',total_pagos:'Suma de pagos',caida_pct:'Caída (%)',ganancia:'Ganancia',ganancia_anterior:'Ganancia anterior',observaciones:'Observaciones',total_incidencias:'Incidencias',lineas_revisadas:'Líneas mostradas'};
            table(detail,Object.entries(fields).filter(([key])=>row[key]!==undefined).map(([key,label])=>({concepto:label,valor:row[key]})),[['Dato','concepto'],['Valor','valor']]);
            if(!alert.leida_en) {
                const button=document.createElement('button'); button.type='button'; button.className='btn btn-outline-secondary'; button.textContent='Marcar revisada';
                button.addEventListener('click',async()=>{
                    if(busy) return;
                    try { setBusy(true); const result=await api({accion:'revisar_alerta',id:Number(alert.id)}); renderAutomation(result.analisis); }
                    catch(error){feedback(error.message,true);} finally{setBusy(false);}
                }); detail.append(button);
            }
            el('aiAlerts').append(detail);
        }
        if(!data.alertas?.length) { const empty=document.createElement('p'); empty.textContent='No hay alertas activas en los últimos siete días.'; el('aiAlerts').append(empty); }
        if(data.hay_mas) { const more=document.createElement('p'); more.textContent='Se muestran 50 avisos. Hay más pendientes de consultar.'; el('aiAlerts').append(more); }
        if(data.resumen) {
            el('aiDailySummary').replaceChildren(); const text=document.createElement('p'); text.textContent=data.resumen.texto; el('aiDailySummary').append(text);
            const detail=document.createElement('details'), summary=document.createElement('summary'); summary.textContent='Ver cifras y productos'; detail.append(summary);
            sourceDetails(detail,{consulta:'resumen_diario',datos:data.resumen}); el('aiDailySummary').append(detail);
        }
    }
    el('aiRefresh').addEventListener('click',async()=>{
        if(busy) return;
        try { feedback(''); setBusy(true); const data=await api({accion:'actualizar_analisis'}); renderAutomation(data.analisis); }
        catch(error){feedback(error.message,true);} finally{setBusy(false);}
    });
    el('aiOperationsForm').addEventListener('submit',async event=>{
        event.preventDefault(); if(busy) return;
        try {
            setBusy(true); const data=await api({accion:'configurar_analisis',alertas_activas:el('aiAutoAlerts').checked,resumen_activo:el('aiAutoDaily').checked,
                dias_entrega:Number(el('aiLeadDays').value),dias_cobertura:Number(el('aiCoverDays').value),umbral_caida_pct:Number(el('aiDropPct').value)});
            renderAutomation(data.analisis,true); feedback('Seguimiento guardado. Los nuevos parámetros se usarán en la próxima revisión.');
        } catch(error){feedback(error.message,true);} finally{setBusy(false);}
    });
    el('aiSimulationForm').addEventListener('submit',async event=>{
        event.preventDefault(); if(busy) return;
        try {
            setBusy(true); feedback(''); const data=await api({accion:'informe',consulta:'simular_precio',codigo:el('aiSimCode').value.trim(),precio_propuesto:Number(el('aiSimPrice').value),cantidad:Number(el('aiSimQty').value)});
            message(reportText(data.fuentes[0]),'assistant',data.fuentes);
        } catch(error){feedback(error.message,true);} finally{setBusy(false);}
    });
    updateComposer();
    api().then(data => {renderSettings(data.configuracion); renderAutomation(data.analisis,true);}).catch(error => {
        el('aiStatus').textContent='No se pudo cargar la configuración.';
        availabilityMessage='No se pudo comprobar el estado de la IA. Recarga la página para volver a intentarlo.';
        updateComposer(); feedback(error.message,true);
    });
    window.setInterval(()=>{if(!busy && !document.hidden) api().then(data=>renderAutomation(data.analisis)).catch(()=>{el('aiAutoStatus').textContent='No se pudo actualizar el seguimiento. Comprueba tu conexión y sesión.';});},60000);
})();
