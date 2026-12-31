<script>
const API='pos_bot_api.php';
let lastBridgeState=null;
let promoChats=[];
let myGroupChats=[];
let promoProducts=[];
let promoBannerImages=[];
let promoTemplates=[];
let promoCampaigns=[];
let activePromoTemplateId='';
let promoGroupLists=[];
let promoGroupListEditingId='';
let conversationRows=[];
let activeConversationId='';
let activeCampaignLogId='';
let botClientRows=[];
let activeBotClientId='';
let promoSearchTimer=null;
let conversationFilter='all';
let promoChatsSearchTimer=null;
let promoChatsSearchTerm='';
const esc=s=>String(s??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const escPre=s=>esc(String(s??'')).replace(/\n/g,'<br>');
function fmtDt(v){
  const raw=String(v||'').trim();
  if(!raw) return '-';
  const d=new Date(raw);
  if(Number.isNaN(d.getTime())) return esc(raw);
  return esc(d.toLocaleString('es-CU',{dateStyle:'short',timeStyle:'short'}));
}
function campaignLastOkHtml(r){
  const at=String(r.last_success_at||'').trim();
  if(!at) return '<span class="text-muted small">Sin ejecución buena</span>';
  if(r.last_success_verification!=='server_ack') return `<div class="small">${fmtDt(at)}</div><div class="text-warning small">Resultado anterior sin confirmación del servidor</div>`;
  const summary=String(r.last_success_summary||'').trim();
  return `<div class="small">${fmtDt(at)}</div><div class="text-muted small">Recibido por el servidor de WhatsApp; entrega al grupo no verificada</div>${summary?`<div class="text-muted small">${esc(summary)}</div>`:''}`;
}
function campaignLastErrorHtml(r){
  const at=String(r.last_error_at||'').trim();
  const verbose=String(r.last_error_verbose||r.last_error||'').trim();
  if(!at || !verbose) return '<span class="text-muted small">Sin errores</span>';
  const short=String(r.last_error||verbose.split('\n')[0]||'Error').trim();
  return `<div class="small text-danger">${fmtDt(at)}</div>
    <details class="small">
      <summary class="text-danger">${esc(short.slice(0,160))}</summary>
      <div class="text-muted mt-1">${escPre(verbose)}</div>
    </details>`;
}
let toastTimer=null;
const hideToast=()=>{const e=document.getElementById('alertBox'); if(e) e.innerHTML='';};
function closeToastWithAnim(){
  if(toastTimer){
    clearTimeout(toastTimer);
    toastTimer=null;
  }
  const toast=document.querySelector('#alertBox .toast-msg');
  if(!toast){
    return;
  }
  toast.classList.remove('slide-in');
  toast.classList.add('hide');
  toast.addEventListener('animationend', ()=>{hideToast();}, {once:true});
}
const clearValidationMarks=()=>{
  document.querySelectorAll('.is-invalid,.error-block').forEach(el=>{
    el.classList.remove('is-invalid');
    el.classList.remove('error-block');
    el.removeAttribute('aria-invalid');
  });
  document.querySelectorAll('.invalid-feedback[data-pb-mark]').forEach(el=>el.remove());
};
const markFieldInvalid=(el,msg='')=>{
  if(!el) return;
  const node=el instanceof Element ? el : null;
  if(!node) return;
  if(node.matches('input,select,textarea,.form-control,.form-select')) node.classList.add('is-invalid');
  else node.classList.add('error-block');
  node.setAttribute('aria-invalid','true');
  node.scrollIntoView({behavior:'smooth',block:'center'});
  if(typeof node.focus==='function') node.focus();
  if(msg && !node.nextElementSibling?.classList?.contains('invalid-feedback')) {
    const fb=document.createElement('div');
    fb.className='invalid-feedback d-block';
    fb.setAttribute('data-pb-mark','1');
    fb.textContent=msg;
    node.parentElement?.appendChild(fb);
  }
};
const a=(type,msg,{focusEl=null}={})=>{
  const e=document.getElementById('alertBox');
  if(!e) return;
  const safeMsg=esc(msg||'');
  const cls=type==='danger' ? 'alert-danger' : `alert-${type}`;
  e.innerHTML=`<div class="alert ${cls} toast-msg slide-in" role="status"><span class="toast-msg-text">${safeMsg}</span><span class="toast-close" role="button" aria-label="Cerrar notificación" onclick="closeToastWithAnim()">×</span></div>`;
  const toast=e.querySelector('.toast-msg');
  if(toast){
    toast.addEventListener('click', ()=>closeToastWithAnim());
  }
  if(type==='danger' && focusEl){
    clearValidationMarks();
    markFieldInvalid(focusEl);
  }
  if(toastTimer) clearTimeout(toastTimer);
  toastTimer=setTimeout(closeToastWithAnim,4000);
};
async function parseApiResponse(r){
  const txt=await r.text();
  try{return JSON.parse(txt);}catch(_){
    if((txt||'').includes('<!DOCTYPE html') || (txt||'').includes('<html')) return {status:'error',msg:'Sesión expirada o respuesta inválida del servidor'};
    return {status:'error',msg:'Respuesta no JSON del servidor'};
  }
}
async function g(u){const sep=u.includes('?')?'&':'?';const r=await fetch(`${u}${sep}_ts=${Date.now()}`,{credentials:'same-origin',cache:'no-store'});return parseApiResponse(r)}
async function p(u,d){const r=await fetch(u,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},body:JSON.stringify(d)});return parseApiResponse(r)}
async function uploadPromoBanner(file){const fd=new FormData();fd.append('image',file);const r=await fetch(API+'?action=promo_upload_image',{method:'POST',credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd});return parseApiResponse(r)}
function renderBotTonePreview(){
  const box=document.getElementById('botTonePreview');
  if(!box) return;
  const name=(tname?.value||'Daniel').trim()||'Daniel';
  const site=location.host||'tu sitio web';
  const previews={
    premium:`Hola ${name}, es un placer atenderte.\nPuedo ayudarte a realizar tu pedido con rapidez o mostrarte el catálogo.\nTambién puedes consultar el catálogo y comprar automáticamente en ${site}.`,
    popular_cubano:`Hola ${name}, qué bolá, aquí te atiendo rapidito.\nTú dime lo que quieres y yo te lo voy armando sin lío.\nOye, en ${site} también puedes mirar el catálogo y comprar automático.`,
    formal_comercial:`Buenas ${name}, gracias por contactarnos.\nCon gusto gestiono su pedido o le muestro el menú disponible.\nPuede consultar el catálogo y comprar automáticamente en ${site}.`,
    muy_cercano:`Buenas ${name}, dime qué te apetece y te ayudo enseguida.\nEscríbeme como hablas normalmente y yo te voy guiando.\nTambién puedes ver el catálogo y comprar automático en ${site}.`
  };
  box.textContent=previews[bot_tone?.value||'muy_cercano']||previews.muy_cercano;
}

function applyModeUI(){
  const isMeta = wa_mode.value === 'meta_api';
  row_verify_token.classList.toggle('d-none', !isMeta);
  row_phone_id.classList.toggle('d-none', !isMeta);
  row_access_token.classList.toggle('d-none', !isMeta);
  verify_token.disabled = !isMeta;
  wa_phone_number_id.disabled = !isMeta;
  wa_access_token.disabled = !isMeta;
}
function renderAutoReplyState(state){
  const box=document.getElementById('botAutoStatus');
  if(!box) return;
  const s=state||{};
  const active=Number(s.effective_enabled||0)===1;
  box.style.background=active?'#ecfdf5':'#fff7ed';
  box.style.borderColor=active?'#86efac':'#fdba74';
  box.style.color=active?'#166534':'#9a3412';
  box.textContent='Estado de autorespuesta: ' + (s.reason||'Sin datos');
}
function botAutoPayload(){
  return {
    enabled:enabled.checked?1:0,
    auto_schedule_enabled:auto_schedule_enabled.checked?1:0,
    auto_off_start:(auto_off_start.value||'07:00'),
    auto_off_end:(auto_off_end.value||'20:00')
  };
}
async function loadCfg(){const d=await g(API+'?action=get_config');if(d.status!=='success')throw new Error(d.msg||'error');const c=d.config||{};enabled.checked=Number(c.enabled)===1;auto_schedule_enabled.checked=Number(c.auto_schedule_enabled)===1;auto_off_start.value=c.auto_off_start||'07:00';auto_off_end.value=c.auto_off_end||'20:00';wa_mode.value=(c.wa_mode==='meta_api'?'meta_api':'web');bot_tone.value=(c.bot_tone||'muy_cercano');verify_token.value=c.verify_token||'';wa_phone_number_id.value=c.wa_phone_number_id||'';business_name.value=c.business_name||'';welcome_message.value=c.welcome_message||'';menu_intro.value=c.menu_intro||'';no_match_message.value=c.no_match_message||'';applyModeUI();renderBotTonePreview();renderAutoReplyState(c.auto_reply_state||{});}
async function saveCfg(ev){
  ev.preventDefault();
  clearValidationMarks();
  const mode=(wa_mode.value||'web').trim();
  if(mode==='meta_api'){
    if(!verify_token.value.trim()){a('danger','Ingresa el Verify Token',{focusEl:verify_token});return;}
    if(!wa_phone_number_id.value.trim()){a('danger','Ingresa el Phone Number ID',{focusEl:wa_phone_number_id});return;}
    if(!wa_access_token.value.trim()){a('danger','Ingresa el Access Token',{focusEl:wa_access_token});return;}
  }
  const payload=botAutoPayload();
  payload.wa_mode=mode;
  payload.bot_tone=bot_tone.value;
  payload.verify_token=verify_token.value.trim();
  payload.wa_phone_number_id=wa_phone_number_id.value.trim();
  payload.wa_access_token=wa_access_token.value.trim();
  payload.business_name=business_name.value.trim();
  payload.welcome_message=welcome_message.value.trim();
  payload.menu_intro=menu_intro.value.trim();
  payload.no_match_message=no_match_message.value.trim();
  const d=await p(API+'?action=save_config',payload);
  if(d.status==='success'){
    wa_access_token.value='';
    clearValidationMarks();
    a('success','Guardado');
    loadAll();
  } else a('danger',d.msg||'error');
}
async function saveAutoReplyConfig(msg){
  const d=await p(API+'?action=save_config',botAutoPayload());
  if(d.status==='success'){
    if(msg) a('success',msg);
    await loadCfg();
  } else {
    a('danger',d.msg||'error');
  }
}
async function loadStats(){const d=await g(API+'?action=stats');if(d.status!=='success')return;s1.textContent=d.stats.sessions||0;s2.textContent=d.stats.msgs_today||0;s3.textContent=d.stats.orders_today||0;s4.textContent='$'+Number(d.stats.sales_today||0).toFixed(2)}
async function loadMsgs(){const d=await g(API+'?action=recent_messages');if(d.status!=='success'||!(d.rows||[]).length){tm.innerHTML='<tr><td colspan="5" class="text-center text-muted p-3">Sin datos</td></tr>';return;}tm.innerHTML=d.rows.map(r=>`<tr><td class="small">${esc(r.created_at)}</td><td class="small">${esc(r.wa_user_id)}</td><td class="small">${esc(r.wa_name||'-')}</td><td>${esc(r.direction)}</td><td class="small">${esc((r.message_text||'').slice(0,120))}</td></tr>`).join('')}
async function clearMessageLogs(){
  if(!confirm('¿Borrar todos los logs de Mensajes del bot? Esta acción no se puede deshacer.')) return;
  const d=await p(API+'?action=clear_message_logs',{});
  if(d.status==='success'){
    a('success',`Logs borrados: ${Number(d.deleted||0)}`);
    loadMsgs();
    loadStats();
  } else a('danger',d.msg||'No se pudieron borrar los logs');
}
async function loadOrders(){const d=await g(API+'?action=recent_orders');if(d.status!=='success'||!(d.rows||[]).length){to.innerHTML='<tr><td colspan="4" class="text-center text-muted p-3">Sin datos</td></tr>';return;}to.innerHTML=d.rows.map(r=>`<tr><td class="small">${esc(r.created_at)}</td><td>#${esc(r.id_pedido)}</td><td class="small">${esc(r.cliente_nombre||r.wa_user_id)}</td><td>$${Number(r.total||0).toFixed(2)}</td></tr>`).join('')}
function botClientStateBadge(row){
  if(Number(row.escalation_active||0)===1) return '<span class="badge bg-danger">Alarma</span>';
  if(Number(row.bot_paused||0)===1) return '<span class="badge bg-danger-subtle text-danger border border-danger-subtle">Humano</span>';
  if(String(row.awaiting_field||'').trim()) return `<span class="badge bg-warning-subtle text-dark border border-warning-subtle">Esperando ${esc(row.awaiting_field)}</span>`;
  if(Number(row.orders_count||0)>0) return '<span class="badge bg-success-subtle text-success border border-success-subtle">Compró</span>';
  return '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Activo</span>';
}
function renderBotClientList(){
  const wrap=document.getElementById('botClientList');
  if(!wrap) return;
  if(!botClientRows.length){
    wrap.innerHTML='<div class="text-center text-muted p-3">Sin clientes atendidos todavía.</div>';
    return;
  }
  wrap.innerHTML=botClientRows.map(r=>`<button type="button" class="list-group-item list-group-item-action border-0 border-bottom text-start ${String(r.wa_user_id)===String(activeBotClientId)?'active':''}" onclick="selectBotClient('${esc(r.wa_user_id)}')">
      <div class="d-flex justify-content-between align-items-start gap-2">
        <div>
          <div class="fw-semibold">${esc(r.wa_name||r.phone||r.wa_user_id)}</div>
          <div class="small text-muted">${esc(r.phone||r.wa_user_id)}</div>
          <div class="small text-muted">Última actividad: ${esc(r.last_seen||r.last_message_at||'-')}</div>
        </div>
        <div class="text-end">
          ${botClientStateBadge(r)}
          <div class="small mt-1">Resp: ${Number(r.out_count||0)} | Err: ${Number(r.misunderstood_count||0)}</div>
          <div class="small">Compras: ${Number(r.orders_count||0)}</div>
        </div>
      </div>
    </button>`).join('');
  wrap.classList.add('list-group');
}
function renderBotClientDetail(d){
  const box=document.getElementById('botClientDetail');
  if(!box) return;
  if(!d){
    box.innerHTML='<div class="text-muted">Selecciona un cliente para ver detalles.</div>';
    return;
  }
  const cartRows=(d.cart_items||[]).length
    ? `<div class="mt-3"><div class="fw-semibold mb-2">Carrito actual</div><ul class="small mb-0">${d.cart_items.map(i=>`<li>${esc(i.name||i.id)} x ${Number(i.qty||0)} · $${Number(i.price||0).toFixed(2)}</li>`).join('')}</ul></div>`
    : '';
  const ordersRows=(d.orders||[]).length
    ? `<div class="mt-3"><div class="fw-semibold mb-2">Compras / reservas</div><div class="table-responsive"><table class="table table-sm mb-0"><thead class="table-light"><tr><th>Fecha</th><th>Pedido</th><th>Total</th></tr></thead><tbody>${d.orders.map(o=>`<tr><td class="small">${esc(o.created_at)}</td><td>#${esc(o.id_pedido)}</td><td>$${Number(o.total||0).toFixed(2)}</td></tr>`).join('')}</tbody></table></div></div>`
    : '<div class="mt-3 text-muted small">Sin compras registradas.</div>';
  const msgRows=(d.messages||[]).length
    ? `<div class="mt-3"><div class="fw-semibold mb-2">Mensajes recientes</div><div class="table-responsive" style="max-height:260px"><table class="table table-sm mb-0"><thead class="table-light"><tr><th>Fecha</th><th>Dir</th><th>Tipo</th><th>Texto</th></tr></thead><tbody>${d.messages.map(m=>`<tr><td class="small">${esc(m.created_at)}</td><td>${esc(m.direction)}</td><td>${esc(m.msg_type)}</td><td class="small">${esc(m.message_text||'')}</td></tr>`).join('')}</tbody></table></div></div>`
    : '<div class="mt-3 text-muted small">Sin mensajes recientes.</div>';
  box.innerHTML=`<div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
      <div>
        <div class="h5 mb-1">${esc(d.wa_name||d.phone||d.wa_user_id)}</div>
        <div class="text-muted small">${esc(d.phone||d.wa_user_id)}</div>
        ${(d.customer_name&&d.customer_name!==d.wa_name)?`<div class="small text-muted">Nombre para pedido: ${esc(d.customer_name)}</div>`:''}
      </div>
      <div>${botClientStateBadge(d)}</div>
    </div>
    <div class="row g-2 mt-2">
      <div class="col-6 col-xl-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">Respuestas</div><div class="fw-bold">${Number(d.out_count||0)}</div></div></div>
      <div class="col-6 col-xl-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">No entendidos</div><div class="fw-bold">${Number(d.misunderstood_count||0)}</div></div></div>
      <div class="col-6 col-xl-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">Compras</div><div class="fw-bold">${Number(d.orders_count||0)}</div></div></div>
      <div class="col-6 col-xl-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">Total vendido</div><div class="fw-bold">$${Number(d.total_spent||0).toFixed(2)}</div></div></div>
    </div>
    <div class="row g-2 mt-2">
      <div class="col-md-6"><div class="small text-muted">Última actividad</div><div>${esc(d.last_seen||d.last_message_at||'-')}</div></div>
      <div class="col-md-6"><div class="small text-muted">Última compra</div><div>${esc(d.last_order_at||'-')}</div></div>
      <div class="col-md-6"><div class="small text-muted">Esperando dato</div><div>${esc(d.awaiting_field||'-')}</div></div>
      <div class="col-md-6"><div class="small text-muted">Respuesta manual</div><div>${esc(d.last_manual_reply_at||'-')}</div></div>
      <div class="col-md-6"><div class="small text-muted">Dirección</div><div>${esc(d.customer_address||'-')}</div></div>
      <div class="col-md-6"><div class="small text-muted">Entrega / recogida</div><div>${esc(d.fulfillment_mode||'-')} ${d.requested_datetime_label?`· ${esc(d.requested_datetime_label)}`:''}</div></div>
    </div>
    ${cartRows}
    ${ordersRows}
    ${msgRows}`;
}
async function loadBotClientDetail(){
  const box=document.getElementById('botClientDetail');
  if(!box) return;
  if(!activeBotClientId){
    renderBotClientDetail(null);
    return;
  }
  const d=await g(API+'?action=client_activity_detail&wa_user_id='+encodeURIComponent(activeBotClientId));
  if(d.status!=='success'){box.innerHTML=`<div class="text-danger">${esc(d.msg||'No se pudo cargar el detalle')}</div>`;return;}
  renderBotClientDetail(d.detail||null);
}
function selectBotClient(wa){
  activeBotClientId=String(wa||'');
  renderBotClientList();
  loadBotClientDetail();
}
async function loadBotClientActivity(){
  const d=await g(API+'?action=client_activity_list');
  if(d.status!=='success'){a('danger',d.msg||'No se pudo cargar actividad de clientes');return;}
  botClientRows=Array.isArray(d.rows)?d.rows:[];
  if(botClientRows.length && !botClientRows.some(r=>String(r.wa_user_id)===String(activeBotClientId))){
    activeBotClientId=String(botClientRows[0].wa_user_id||'');
  }
  if(!botClientRows.length) activeBotClientId='';
  renderBotClientList();
  loadBotClientDetail();
}
function conversationBadge(row){
  if(Number(row.escalation_active||0)===1) return `<span class="badge bg-danger text-white">ALARMA ${esc(row.escalation_label||'Humano')}</span>`;
  if(Number(row.bot_paused||0)===1) return '<span class="badge bg-danger-subtle text-danger border border-danger-subtle">Humano</span>';
  if((row.awaiting_field||'').trim()) return `<span class="badge bg-warning-subtle text-dark border border-warning-subtle">Esperando ${esc(row.awaiting_field)}</span>`;
  return '<span class="badge bg-success-subtle text-success border border-success-subtle">Bot activo</span>';
}
function isConversationAbandoned(row){
  if(Number(row.items_count||0)<=0) return false;
  const ref=row.last_cart_activity_at||row.last_seen||'';
  const ts=Date.parse(ref);
  if(!Number.isFinite(ts)) return false;
  return (Date.now()-ts) > (20*60*1000);
}
function filteredConversations(){
  const q=(document.getElementById('conversationSearch')?.value||'').trim().toLowerCase();
  return conversationRows.filter(r=>{
    if(q){
      const hay=`${String(r.wa_name||'').toLowerCase()} ${String(r.wa_user_id||'').toLowerCase()}`;
      if(!hay.includes(q)) return false;
    }
    if(conversationFilter==='alarm') return Number(r.escalation_active||0)===1;
    if(conversationFilter==='human') return Number(r.bot_paused||0)===1;
    if(conversationFilter==='cart') return Number(r.items_count||0)>0;
    if(conversationFilter==='awaiting') return String(r.awaiting_field||'').trim()!=='';
    if(conversationFilter==='abandoned') return isConversationAbandoned(r);
    return true;
  });
}
function updateConversationKpis(){
  const all=conversationRows.length;
  const alarm=conversationRows.filter(r=>Number(r.escalation_active||0)===1).length;
  const human=conversationRows.filter(r=>Number(r.bot_paused||0)===1).length;
  const cart=conversationRows.filter(r=>Number(r.items_count||0)>0).length;
  const awaiting=conversationRows.filter(r=>String(r.awaiting_field||'').trim()!=='').length;
  const abandoned=conversationRows.filter(r=>isConversationAbandoned(r)).length;
  const ids={
    kpiConvAll:all,
    kpiConvAlarm:alarm,
    kpiConvHuman:human,
    kpiConvCart:cart,
    kpiConvAwaiting:awaiting,
    kpiConvAbandoned:abandoned
  };
  Object.entries(ids).forEach(([id,val])=>{
    const el=document.getElementById(id);
    if(el) el.textContent=String(val);
  });
  document.querySelectorAll('[data-conv-filter]').forEach(btn=>{
    btn.classList.toggle('active',(btn.dataset.convFilter||'all')===conversationFilter);
    btn.style.outline=(btn.dataset.convFilter||'all')===conversationFilter?'2px solid #0f172a':'none';
    btn.style.transform=(btn.dataset.convFilter||'all')===conversationFilter?'translateY(-1px)':'none';
  });
}
function renderConversations(){
  const wrap=document.getElementById('conversationWrap');
  const summary=document.getElementById('conversationSummary');
  if(!wrap) return;
  updateConversationKpis();
  const rows=filteredConversations();
  const alarmCount=conversationRows.filter(r=>Number(r.escalation_active||0)===1).length;
  if(summary) summary.textContent=(alarmCount>0?`ALARMA: ${alarmCount} conversación(es) escaladas a humano. `:'') + (rows.length?`${rows.length} conversación(es) visibles de ${conversationRows.length} total`:'Sin conversaciones activas para ese filtro.');
  if(!rows.length){wrap.innerHTML='<div class="text-muted small">Sin conversaciones activas para ese filtro.</div>';return;}
  wrap.innerHTML=rows.map(r=>`<div class="border rounded p-2 mb-2 ${Number(r.escalation_active||0)===1?'border-danger border-2 bg-danger-subtle':''}">
    <div class="d-flex gap-2 align-items-start">
      <div class="flex-grow-1">
        <div class="fw-semibold">${esc(r.wa_name||r.wa_user_id)}</div>
        <div class="small text-muted">${esc(r.wa_user_id)} · ${esc(r.last_seen||'-')}</div>
        <div class="small mt-1">${conversationBadge(r)} <span class="ms-2">Items: ${Number(r.items_count||0)}</span></div>
        ${Number(r.escalation_active||0)===1?`<div class="small mt-1 text-danger fw-semibold"><i class="fas fa-triangle-exclamation"></i> ${esc(r.escalation_label||'Atención humana')} ${r.escalation_at?`· ${esc(r.escalation_at)}`:''}</div>`:''}
        ${isConversationAbandoned(r)?`<div class="small mt-1"><span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Carrito abandonado</span></div>`:''}
        ${r.customer_address?`<div class="small text-muted mt-1"><i class="fas fa-location-dot"></i> ${esc(r.customer_address)}</div>`:''}
        ${r.last_message_text?`<div class="small mt-1"><span class="text-muted">${esc(r.last_message_dir||'')}:</span> ${esc(String(r.last_message_text||'').slice(0,120))}</div>`:''}
      </div>
      <div class="d-flex flex-column gap-1">
        ${Number(r.bot_paused||0)===1
          ? `<button class="btn btn-sm btn-outline-success" type="button" onclick="resumeConversation('${esc(r.wa_user_id)}')"><i class="fas fa-robot"></i></button>`
          : `<button class="btn btn-sm btn-outline-danger" type="button" onclick="pauseConversation('${esc(r.wa_user_id)}')"><i class="fas fa-user"></i></button>`
        }
        <button class="btn btn-sm btn-outline-primary" type="button" onclick="openConversationModal('${esc(r.wa_user_id)}')"><i class="fas fa-reply"></i></button>
      </div>
    </div>
  </div>`).join('');
}
async function loadConversations(){
  const d=await g(API+'?action=conversation_list');
  if(d.status!=='success'){a('danger',d.msg||'No se pudieron cargar conversaciones');return;}
  conversationRows=Array.isArray(d.rows)?d.rows:[];
  renderConversations();
}
async function pauseConversation(wa){
  const d=await p(API+'?action=conversation_pause',{wa_user_id:wa});
  if(d.status==='success'){a('success','Conversación tomada por humano');loadConversations();} else a('danger',d.msg||'No se pudo pausar');
}
async function resumeConversation(wa){
  const d=await p(API+'?action=conversation_resume',{wa_user_id:wa});
  if(d.status==='success'){a('success','Bot reactivado en la conversación');loadConversations();} else a('danger',d.msg||'No se pudo reanudar');
}
function openConversationModal(wa){
  activeConversationId=String(wa||'');
  const row=conversationRows.find(x=>String(x.wa_user_id)===activeConversationId);
  conversationReplyText.value='';
  conversationSendQuick.checked=false;
  conversationModalMeta.textContent=row?`${row.wa_name||row.wa_user_id} · ${row.wa_user_id}`:activeConversationId;
  new bootstrap.Modal(document.getElementById('conversationModal')).show();
}
async function sendConversationManual(){
  if(!activeConversationId){a('danger','Conversación no seleccionada');return;}
  const text=(conversationReplyText.value||'').trim();
  const sendQuick=conversationSendQuick.checked?1:0;
  if(!text && !sendQuick){a('danger','Escribe un mensaje o marca accesos rápidos');return;}
  const d=await p(API+'?action=conversation_send_manual',{wa_user_id:activeConversationId,text,send_quick_actions:sendQuick});
  if(d.status==='success'){
    a('success','Mensaje manual en cola');
    bootstrap.Modal.getInstance(document.getElementById('conversationModal'))?.hide();
    loadConversations();
  } else a('danger',d.msg||'No se pudo enviar');
}
async function loadBridgeStatus(){
  const s = document.getElementById('waWebStatus');
  const ledDot = document.getElementById('waLedDot');
  const ledText = document.getElementById('waLedText');
  const ownerName = document.getElementById('waOwnerName');
  const ownerPhone = document.getElementById('waOwnerPhone');
  const ownerJid = document.getElementById('waOwnerJid');
  const ownerPlatform = document.getElementById('waOwnerPlatform');
  const d = await g(API+'?action=bridge_status');
  if(d.status!=='success' || !d.bridge){s.textContent='Estado: sin datos del bridge';if(ledDot){ledDot.style.background='#64748b';ledDot.style.boxShadow='0 0 0 4px rgba(100,116,139,.2)';}if(ledText){ledText.textContent='Sin datos';ledText.style.color='#334155';}if(ownerName)ownerName.textContent='Sin datos';if(ownerPhone)ownerPhone.textContent='-';if(ownerJid)ownerJid.textContent='-';if(ownerPlatform)ownerPlatform.textContent='-';return;}
  lastBridgeState=d.bridge;
  if(document.getElementById('qrModal')?.classList.contains('show')) renderBridgeQr();
  const st = String(d.bridge.state||'unknown');
  const map = {
    starting: {txt:'iniciando servicio...', color:'#64748b'},
    qr_required: {txt:'esperando escaneo QR en servicio.', color:'#dc2626'},
    authenticated: {txt:'sesión autenticada, cargando...', color:'#f59e0b'},
    ready: {txt:'conectado y listo para vender.', color:'#16a34a'},
    message_in: {txt:'conectado, recibiendo mensajes.', color:'#16a34a'},
    disconnected: {txt:'desconectado. revisa servicio.', color:'#7c3aed'},
    auth_failure: {txt:'fallo de autenticación. vuelve a vincular.', color:'#7c3aed'},
    stopped: {txt:'servicio detenido.', color:'#334155'},
    unknown: {txt:'sin estado disponible.', color:'#8b5cf6'}
  };
  const cfg = map[st] || {txt:st,color:'#8b5cf6'};
  s.textContent = 'Estado real: ' + cfg.txt;
  if(ledDot){
    ledDot.style.background = cfg.color;
    ledDot.style.boxShadow = `0 0 0 4px ${cfg.color}33`;
  }
  if(ledText){
    ledText.textContent = cfg.txt;
    ledText.style.color = cfg.color;
  }
  if(ownerName) ownerName.textContent = String(d.bridge.owner_name||'Sin datos');
  if(ownerPhone) ownerPhone.textContent = String(d.bridge.owner_phone||'-');
  if(ownerJid) ownerJid.textContent = String(d.bridge.owner_jid||'-');
  if(ownerPlatform) ownerPlatform.textContent = String(d.bridge.owner_platform||'-');
}
async function showBridgeQr(){
  await loadBridgeStatus();
  renderBridgeQr();
  const m=bootstrap.Modal.getOrCreateInstance(document.getElementById('qrModal'));
  m.show();
}
function renderBridgeQr(){
  const b=lastBridgeState||{};
  const qr=b.state==='qr_required' ? String(b.qr||'').trim() : '';
  const c=document.getElementById('qrCanvas');
  const h=document.getElementById('qrHelp');
  if(c.dataset.qr === qr && c.dataset.state === String(b.state||'')) return;
  c.dataset.qr=qr;
  c.dataset.state=String(b.state||'');
  c.innerHTML='';
  if(qr){
    new QRCode(c,{text:qr,width:260,height:260,correctLevel:QRCode.CorrectLevel.M});
    h.textContent='Escanea este QR desde WhatsApp > Dispositivos vinculados.';
  }else{
    h.textContent=b.state==='authenticated' ? 'Sesión autenticada, esperando conexión.' : (b.state==='ready' ? 'WhatsApp conectado.' : 'No hay QR disponible ahora. Espera a que el servicio genere uno.');
  }
}
async function restartBridge(){
  const d=await p(API+'?action=bridge_restart',{});
  if(d.status==='success'){
    a('success',d.msg||'Bridge reiniciado');
    setTimeout(()=>loadBridgeStatus(),1200);
    return;
  }
  const detail = d.detail ? ' Detalle: '+String(d.detail) : '';
  a('danger',(d.msg||'No se pudo reiniciar bridge') + detail);
}
async function resetBridgeSession(){
  if(!confirm('Esto cerrará la sesión actual de WhatsApp Web, borrará la sesión guardada y forzará un QR nuevo. ¿Continuar?')) return;
  const d=await p(API+'?action=bridge_reset_session',{});
  if(d.status==='success'){
    a('warning',(d.msg||'Sesión cerrada') + (d.detail ? ' ' + String(d.detail) : ''));
    setTimeout(async ()=>{
      await loadBridgeStatus();
      await showBridgeQr();
    }, 2500);
    return;
  }
  const detail = d.detail ? ' Detalle: '+String(d.detail) : '';
  a('danger',(d.msg||'No se pudo cerrar la sesión del bridge') + detail);
}
async function loadBridgeLogs(){
  const d=await g(API+'?action=bridge_logs');
  const t=document.getElementById('logsText');
  const st=document.getElementById('logsBridgeState');
  if(d.status!=='success'){t.textContent='No se pudo cargar logs.';st.textContent='';return;}
  const b=d.bridge||{};
  st.textContent='Estado bridge: '+(b.state||'desconocido')+' | actualiza: '+(b.updated_at||'-');
  t.textContent=(d.logs&&String(d.logs).trim()!=='')?String(d.logs):'Sin logs disponibles (o sin permisos de journal para el usuario web).';
}
async function showBridgeLogs(){
  await loadBridgeLogs();
  const m=new bootstrap.Modal(document.getElementById('logsModal'));
  m.show();
}
async function testBot(){const d=await p(API+'?action=test_incoming',{wa_user_id:twa.value.trim()||'5350000000',wa_name:tname.value.trim()||'Cliente Test',text:ttext.value.trim()||'MENU'});if(d.status==='success'){a('success','Procesado');loadAll()} else a('danger',d.msg||'error')}
function renderPromoChats(){
  const w=document.getElementById('promoChatsWrap');
  if(!w) return;
  const selectedIds=new Set(
    Array.from(document.querySelectorAll('.promo-chat:checked'))
      .map(i=>i.getAttribute('data-id')).filter(Boolean)
  );
  if(!promoChats.length){
    const hasFilter=promoChatsSearchTerm.trim().length>0;
    w.innerHTML=`<div class="text-muted small">${hasFilter?'No hay destinos que coincidan con el filtro.': 'Sin chats detectados aún. Verifica estado listo y refresca.'}</div>`;
    return;
  }
  w.innerHTML=promoChats.map((c,i)=>`<label class="d-flex align-items-center gap-2 py-1 border-bottom small">
      <input type="checkbox" class="form-check-input promo-chat" data-id="${esc(c.id)}" data-idx="${i}" data-group="${Number(c.is_group||0)}" ${selectedIds.has(String(c.id||''))?'checked':''}>
      ${groupRoleBadge(c)}
      <span>${esc(c.name||c.id)}</span>
      <span class="text-muted ms-auto">${esc(c.id)}</span>
    </label>`).join('');
  updatePromoSelectionSummary();
}
async function loadPromoChats(){
  const term=(promoChatsSearchTerm||'').trim();
  const query=term?`&q=${encodeURIComponent(term)}`:'';
  const d=await g(API+'?action=promo_chats'+query);
  if(d.status!=='success'){a('danger',d.msg||'No se pudieron cargar chats');return;}
  promoChats=Array.isArray(d.rows)?d.rows:[];
  renderPromoChats();
}

async function loadMyGroupChats(){
  const wrap=document.getElementById('myGroupWrap');
  try{
    const data=await g(API+'?action=promo_chats');
    if(data.status!=='success') throw new Error(data.msg||'No se pudieron cargar los grupos.');
    myGroupChats=Array.isArray(data.rows)?data.rows:[];
    renderMyGroupOptions();
  }catch(e){
    if(wrap) wrap.innerHTML=`<div class="text-danger small" role="alert">${esc(e.message||'No se pudieron cargar los grupos.')} <button type="button" class="btn btn-sm btn-outline-secondary" onclick="loadMyGroupChats()">Reintentar</button></div>`;
  }
}

async function loadPromoGroupLists(){
  const d=await g(API+'?action=promo_group_lists');
  if(d.status!=='success'){a('danger',d.msg||'No se pudieron cargar listas');return;}
  promoGroupLists=Array.isArray(d.rows)?d.rows:[];
  renderPromoGroupLists();
}

function renderPromoGroupLists(){
  const w=document.getElementById('promoGroupListWrap');
  if(!w) return;
  if(!promoGroupLists.length){
    w.innerHTML='<div class="text-muted small">Sin listas aún.</div>';
    return;
  }
  w.innerHTML=promoGroupLists.map(l=>{
    const targets=Array.isArray(l.targets)?l.targets:[];
    const names=targets.map(t=>esc(String(t.name||t.id||''))).join(' | ');
    return `<div class="d-flex align-items-center gap-2 py-2 border-bottom">
      <div class="flex-grow-1">
        <div class="fw-semibold small">${esc(String(l.name||'Sin nombre'))}</div>
        <div class="small text-muted">${targets.length} destinos</div>
        <div class="small text-muted text-truncate" style="max-width:360px">${names || '-'}</div>
      </div>
      <button class="btn btn-sm btn-outline-success" type="button" title="Aplicar lista" onclick="applyPromoGroupList('${esc(String(l.id||''))}')"><i class="fas fa-check-circle"></i></button>
      <button class="btn btn-sm btn-outline-primary" type="button" title="Editar lista" onclick="editPromoGroupList('${esc(String(l.id||''))}')"><i class="fas fa-pen"></i></button>
      <button class="btn btn-sm btn-outline-danger" type="button" title="Eliminar lista" onclick="deletePromoGroupList('${esc(String(l.id||''))}')"><i class="fas fa-trash"></i></button>
    </div>`;
  }).join('');
}

function selectedPromoChatTargets(){
  const checks=Array.from(document.querySelectorAll('.promo-chat:checked'));
  return checks.map(ch=>{
    const idx=parseInt(ch.dataset.idx,10);
    const item=promoChats[idx];
    if(!item) return null;
    return {id:String(item.id||''), name:String(item.name||item.id||'')};
  }).filter(Boolean);
}

async function savePromoGroupList(isUpdate=false){
  const input=document.getElementById('promoGroupListName');
  const name=(input?.value||'').trim();
  const targets=selectedPromoChatTargets();
  const id=(isUpdate && promoGroupListEditingId)?promoGroupListEditingId:'';
  if(!name){a('danger','Ingresa un nombre de lista');return;}
  if(!targets.length){a('danger','Selecciona al menos un destino para guardar la lista');return;}
  const d=await p(API+'?action=promo_group_list_save',{id,name,targets});
  if(d.status==='success'){
    a('success',isUpdate?'Lista actualizada':'Lista guardada');
    clearPromoGroupListEditing();
    await loadPromoGroupLists();
  }else{
    a('danger',d.msg||'No se pudo guardar la lista');
  }
}

async function applyPromoGroupList(id){
  const listId=String(id||'');
  const list=promoGroupLists.find(x=>String(x.id)===listId);
  if(!list){a('danger','Lista no encontrada');return;}
  const targetSet=new Set((Array.isArray(list.targets)?list.targets:[]).map(t=>String(t.id||t)));
  let checks=document.querySelectorAll('.promo-chat');
  if(!checks.length){
    await loadPromoChats();
    checks=document.querySelectorAll('.promo-chat');
  }
  let selectedCount=0;
  checks.forEach(ch=>{
    const itemId=String(ch.dataset.id||'');
    const on=targetSet.has(itemId);
    ch.checked=on;
    if(on) selectedCount++;
  });
  if(selectedCount===0){
    a('warning','La lista no tiene destinos cargados en la vista actual');
  }else{
    a('success',`Lista aplicada: ${selectedCount} destinos`);
  }
  if(__promoGroupsOnlyMode){
    __promoGroupsOnlyMode=false;
    const btn=document.getElementById('promoGroupsOnlyBtn');
    if(btn){btn.classList.add('btn-outline-info');btn.classList.remove('btn-info','text-white');btn.title='Seleccionar solo grupos';}
  }
  updatePromoSelectionSummary();
}

function editPromoGroupList(id){
  const listId=String(id||'');
  const list=promoGroupLists.find(x=>String(x.id)===listId);
  if(!list){a('danger','Lista no encontrada');return;}
  promoGroupListEditingId=listId;
  const input=document.getElementById('promoGroupListName');
  if(input) input.value=String(list.name||'');
  const targetSet=new Set((Array.isArray(list.targets)?list.targets:[]).map(t=>String(t.id||t)));
  const checks=document.querySelectorAll('.promo-chat');
  if(!checks.length){a('info','Carga nuevamente los destinos y vuelve a editar si no aparecen todos.');}
  checks.forEach(ch=>{ch.checked=targetSet.has(String(ch.dataset.id||''));});
  updatePromoSelectionSummary();
  if(__promoGroupsOnlyMode){
    __promoGroupsOnlyMode=false;
    const btn=document.getElementById('promoGroupsOnlyBtn');
    if(btn){btn.classList.add('btn-outline-info');btn.classList.remove('btn-info','text-white');btn.title='Seleccionar solo grupos';}
  }
  a('info','Ajusta los destinos y luego pulsa Actualizar lista');
}

async function deletePromoGroupList(id){
  const listId=String(id||'');
  if(!listId){a('danger','Lista inválida');return;}
  if(!window.confirm('¿Eliminar esta lista de destinos?')) return;
  const d=await p(API+'?action=promo_group_list_delete',{id:listId});
  if(d.status==='success'){
    a('success','Lista eliminada');
    if(promoGroupListEditingId===listId) clearPromoGroupListEditing();
    await loadPromoGroupLists();
  }else{
    a('danger',d.msg||'No se pudo eliminar la lista');
  }
}

function clearPromoGroupListEditing(){
  promoGroupListEditingId='';
  const input=document.getElementById('promoGroupListName');
  if(input) input.value='';
}

function groupRoleBadge(chat){
  if(!chat.is_group) return '<span class="badge bg-secondary">Chat</span>';
  if(chat.is_admin===true) return '<span class="badge bg-success">Administrador</span>';
  if(chat.is_admin===false && chat.admins_only===true) return '<span class="badge bg-warning text-dark">Sin permiso para publicar</span>';
  return '<span class="badge bg-primary">Grupo</span>';
}
function renderMyGroupOptions(){
  const w=document.getElementById('myGroupWrap');
  if(!w) return;
  const groups=myGroupChats.filter(c=>Number(c.is_group||0)===1);
  if(!groups.length){
    w.innerHTML='<div class="text-muted small">Sin grupos detectados aún. Conecta WhatsApp Web y refresca.</div>';
    return;
  }
  const selected=document.querySelector('input[name="my_group_chat"]:checked')?.value||'';
  w.innerHTML=groups.map(c=>`<label class="d-flex align-items-center gap-2 py-1 border-bottom small">
      <input type="radio" name="my_group_chat" class="form-check-input" value="${esc(c.id)}" ${selected===String(c.id)?'checked':''}>
      ${groupRoleBadge(c)}
      <span>${esc(c.name||c.id)}</span>
      <span class="text-muted ms-auto">${esc(c.id)}</span>
    </label>`).join('');
}
function selectedMyGroup(){
  const id=document.querySelector('input[name="my_group_chat"]:checked')?.value||'';
  if(!id) return null;
  return myGroupChats.find(c=>String(c.id)===String(id))||null;
}
async function previewMyGroupPrices(){
    const button=document.getElementById('myGroupPricesButton');
    const feedback=document.getElementById('myGroupPricesFeedback');
    const send=document.getElementById('myGroupPricesSend');
    const report=(type,message)=>{
        feedback.className='mt-2 alert alert-'+type;
        feedback.textContent=message;
    };
    if(button.disabled) return;
    const target=selectedMyGroup();
    if(!target){
        report('warning','Selecciona un grupo para enviar la lista.');
        document.getElementById('myGroupWrap').focus();
        return;
    }
    const url=API+'?action=promo_my_group_prices';
    button.disabled=true;
    report('info','Consultando existencias y precios...');
    try{
        const data=await g(url+'&group_id='+encodeURIComponent(target.id));
        if(data.status!=='success') throw new Error(data.msg||'No se pudo preparar la lista.');
        if(selectedMyGroup()?.id!==data.group.id) throw new Error('El grupo cambió. Vuelve a abrir la lista.');
        const name=data.group.name||data.group.id;
        const messages=n=>n===1?'1 mensaje':n+' mensajes';
        const products=data.count===1?'1 producto':data.count+' productos';
        document.getElementById('myGroupPricesSummary').textContent=
            name+' · '+products+' · '+messages(data.lists.length);
        document.getElementById('myGroupPricesPreview').innerHTML=data.lists.map(list=>
            `<div class="border rounded p-2 mb-2"><strong>${esc(list.category)}</strong><pre class="mt-1 mb-0">${esc(list.table)}</pre></div>`
        ).join('');
        const modal=bootstrap.Modal.getOrCreateInstance(document.getElementById('myGroupPricesModal'));
        send.disabled=false;
        send.onclick=async()=>{
            if(send.disabled) return;
            send.disabled=true;
            button.disabled=true;
            modal.hide();
            report('info','Preparando el envío a '+name+'...');
            try{
                const result=await p(url,{group_id:data.group.id,version:data.version});
                if(result.status!=='success') throw new Error(result.msg||'No se pudo encolar la lista.');
                report('success',messages(result.messages)+' en cola para '+name+'.');
            }catch(e){
                report('danger',e.message||'Comprueba el grupo antes de reenviar.');
            }finally{
                button.disabled=false;
            }
        };
        feedback.className='mt-2';
        feedback.textContent='';
        modal.show();
    }catch(e){
        report('danger',e.message||'No se pudo preparar la lista.');
    }finally{
        button.disabled=false;
    }
}
function renderMyGroupPreview(payload, groupName){
  const box=document.getElementById('myGroupPreview');
  if(!box) return;
  const products=Array.isArray(payload?.products)?payload.products:[];
  const reservables=Array.isArray(payload?.reservables)?payload.reservables:[];
  box.innerHTML=[
    `<div class="fw-semibold mb-2">Vista previa para ${esc(groupName||'grupo seleccionado')}</div>`,
    `<div class="mb-2"><span class="badge bg-success">${products.length}</span> productos con existencias</div>`,
    `<div class="mb-2"><span class="badge bg-info text-dark">${reservables.length}</span> productos reservables al cierre</div>`,
    `<div class="text-muted">Texto final:</div>`,
    `<pre class="mb-0 mt-2" style="white-space:pre-wrap;font-family:inherit">${esc(payload?.outro_text||'')}</pre>`
  ].join('');
}
async function loadMyGroupPreview(){
  const box=document.getElementById('myGroupPreview');
  if(!box) return;
  const target=selectedMyGroup();
  if(!target){
    box.innerHTML='Selecciona un grupo para ver la vista previa.';
    return;
  }
  box.innerHTML='Cargando vista previa...';
  const d=await g(API+'?action=promo_my_group_payload&include_reservables='+(document.getElementById('myGroupIncludeReservables').checked?'1':'0'));
  if(d.status!=='success'){
    box.innerHTML='No se pudo generar la vista previa.';
    a('danger',d.msg||'No se pudo cargar Mi grupo');
    return;
  }
  renderMyGroupPreview(d, target.name||target.id);
}
function renderPromoTemplates(){
  const s=document.getElementById('promoTemplateSelect');
  if(!s) return;
  const opts=['<option value="">(Sin plantilla)</option>'].concat(
    promoTemplates.map(t=>`<option value="${esc(t.id)}">${esc(t.name||t.id)}</option>`)
  );
  s.innerHTML=opts.join('');
}
async function loadPromoTemplates(){
  const d=await g(API+'?action=promo_templates');
  if(d.status!=='success'){a('danger',d.msg||'No se pudieron cargar plantillas');return;}
  promoTemplates=Array.isArray(d.rows)?d.rows:[];
  if(!activePromoTemplateId || !promoTemplates.some(t=>String(t.id)===String(activePromoTemplateId))){
    activePromoTemplateId=promoTemplates.length?String(promoTemplates[0].id||''):'';
  }
  renderPromoTemplates();
  renderProgrammingTab();
}
async function savePromoTemplate(){
  clearValidationMarks();
  let name=(promoTemplateName.value||'').trim();
  const text=(promoText.value||'').trim();
  if(!name){a('danger','Pon nombre a la plantilla',{focusEl:promoTemplateName});return;}
  if(!text && !promoProducts.length && !promoBannerImages.length){
    const focusTarget=(text===''?promoText:
      (promoProducts.length===0?document.getElementById('promoProductsWrap'):document.getElementById('promoBannerWrap')));
    a('danger','La plantilla no puede estar vacía',{focusEl:focusTarget||promoText});
    return;
  }
  let currentId=(promoTemplateSelect.value||'').trim();
  const normalized=(v)=>String(v||'').trim().toLowerCase();
  const conflict=promoTemplates.find(t=>normalized(t.name)===normalized(name) && String(t.id||'')!==currentId);
  let overwriteExisting=0;
  if(conflict){
    if(confirm(`Ya existe una plantilla llamada "${conflict.name}".\n\nAceptar: sobrescribir la existente.\nCancelar: crear una nueva con otro nombre.`)){
      currentId=String(conflict.id||'').trim();
      overwriteExisting=1;
    }else{
      const suggested=`${name} copia`;
      const nextName=(prompt('Escribe un nombre nuevo para guardar otra plantilla sin duplicar.', suggested)||'').trim();
      if(!nextName) return;
      if(promoTemplates.some(t=>normalized(t.name)===normalized(nextName))){
        a('danger','Ya existe otra plantilla con ese nombre.',{focusEl:promoTemplateName});
        return;
      }
      name=nextName;
      promoTemplateName.value=nextName;
      currentId='';
    }
  }
  const d=await p(API+'?action=promo_template_save',{id:currentId,name,text,products:promoProducts,banner_images:promoBannerImages,overwrite_existing:overwriteExisting});
  if(d.status==='success'){
    const banners = Array.isArray(promoBannerImages)?promoBannerImages.length:0;
    a('success',`Plantilla guardada` + (banners>0 ? ` (banners: ${Math.min(banners,3)})` : ''));
    clearValidationMarks();
    await loadPromoTemplates();
    promoTemplateSelect.value=d.id||'';
  } else a('danger',d.msg||'No se pudo guardar plantilla');
}
function applyPromoTemplate(){
  const id=(promoTemplateSelect.value||'').trim();
  if(!id){a('danger','Selecciona una plantilla');return;}
  const t=promoTemplates.find(x=>String(x.id)===id);
  if(!t){a('danger','Plantilla no encontrada');return;}
  promoTemplateName.value=t.name||'';
  promoText.value=t.text||'';
  promoProducts=Array.isArray(t.products)?t.products:[];
  promoBannerImages=Array.isArray(t.banner_images)?t.banner_images:[];
  renderPromoProducts();
  renderPromoBanners();
  a('info','Plantilla cargada');
}
async function deletePromoTemplate(){
  const id=(promoTemplateSelect.value||'').trim();
  if(!id){a('danger','Selecciona una plantilla');return;}
  const d=await p(API+'?action=promo_template_delete',{id});
  if(d.status==='success'){
    a('success','Plantilla eliminada' + (Number(d.deleted_campaigns||0)>0?` y ${Number(d.deleted_campaigns||0)} campaña(s) enlazada(s)`:'')); 
    await loadPromoTemplates();
    promoTemplateName.value='';
  } else a('danger',d.msg||'No se pudo eliminar plantilla');
}
async function deletePromoTemplateById(id){
  id=String(id||'').trim();
  if(!id){a('danger','Selecciona una plantilla');return;}
  const t=promoTemplates.find(x=>String(x.id)===id);
  if(!confirm(`¿Eliminar plantilla "${t?.name||id}"? Si hay campañas enlazadas se eliminarán también.`)) return;
  const d=await p(API+'?action=promo_template_delete',{id});
  if(d.status==='success'){
    a('success','Plantilla eliminada' + (Number(d.deleted_campaigns||0)>0?` y ${Number(d.deleted_campaigns||0)} campaña(s) enlazada(s)`:'')); 
    if(activePromoTemplateId===id) activePromoTemplateId='';
    if((promoTemplateSelect.value||'').trim()===id) promoTemplateSelect.value='';
    await loadPromoTemplates();
    await loadPromoList();
  } else a('danger',d.msg||'No se pudo eliminar plantilla');
}
function selectPromoTemplateDetail(id){
  activePromoTemplateId=String(id||'');
  renderProgrammingTab();
}
function renderPromoTemplateDetailCard(t){
  const products=Array.isArray(t.products)?t.products:[];
  const banners=Array.isArray(t.banner_images)?t.banner_images:[];
  const linked=promoCampaigns.filter(c=>String(c.template_id||'')===String(t.id||''));
  return `<div class="border rounded p-3 h-100 bg-white">
    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
      <div>
        <div class="fw-bold">${esc(t.name||t.id||'-')}</div>
        <div class="small text-muted">${esc(t.id||'-')} · ${esc(t.updated_at||'-')}</div>
      </div>
      <div class="d-flex gap-1">
        <button class="btn btn-sm btn-outline-primary" type="button" onclick="promoTemplateSelect.value='${esc(t.id||'')}';applyPromoTemplate()" title="Cargar plantilla"><i class="fas fa-file-import"></i></button>
        <button class="btn btn-sm btn-outline-danger" type="button" onclick="deletePromoTemplateById('${esc(t.id||'')}')" title="Eliminar plantilla"><i class="fas fa-trash"></i></button>
      </div>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-3">
      <span class="badge bg-light text-dark border">${products.length} productos</span>
      <span class="badge bg-light text-dark border">${banners.length} banners</span>
      <span class="badge bg-light text-dark border">${linked.length} campañas enlazadas</span>
    </div>
    <div class="small text-muted mb-1">Texto</div>
    <div class="border rounded p-2 small mb-3" style="min-height:74px;white-space:pre-wrap;background:#f8fafc">${esc(t.text||'(Sin texto)')}</div>
    <div class="small text-muted mb-1">Productos</div>
    <div class="small mb-3" style="max-height:120px;overflow:auto">${products.length?products.map(p=>`<div class="py-1 border-bottom">${esc(p.name||p.id||'-')} <span class="text-muted">(${esc(p.id||'-')})</span></div>`).join(''):'<div class="text-muted">Sin productos</div>'}</div>
    <div class="small text-muted mb-1">Campañas enlazadas</div>
    <div class="small" style="max-height:120px;overflow:auto">${linked.length?linked.map(c=>`<div class="py-1 border-bottom">${esc(c.name||c.id||'-')} <span class="text-muted">· ${esc(c.status||'-')}</span></div>`).join(''):'<div class="text-muted">Sin campañas enlazadas</div>'}</div>
  </div>`;
}
function selectedPromoDays(){
  return [...document.querySelectorAll('.promo-day:checked')].map(x=>parseInt(x.value,10)).filter(x=>!Number.isNaN(x));
}
function daysToText(days){
  const map={0:'D',1:'L',2:'M',3:'X',4:'J',5:'V',6:'S'};
  const arr=(Array.isArray(days)?days:[]).map(x=>parseInt(x,10)).filter(x=>map[x]!==undefined);
  return arr.length?arr.map(x=>map[x]).join(','):'-';
}
function targetsToText(targets){
  const arr=Array.isArray(targets)?targets:[];
  if(!arr.length) return '-';
  return arr.map(t=>{
    const id=String(t.id||'');
    const name=String(t.name||id);
    return id.endsWith('@g.us') ? name+' (…'+id.split('@')[0].slice(-4)+')' : name;
  }).filter(Boolean).join(' | ');
}
function selectAllPromoChats(v){
  if (__promoGroupsOnlyMode) {
    __promoGroupsOnlyMode = false;
    const btn = document.getElementById('promoGroupsOnlyBtn');
    if (btn) {
      btn.classList.add('btn-outline-info');
      btn.classList.remove('btn-info','text-white');
      btn.title = 'Seleccionar solo grupos';
    }
  }
  document.querySelectorAll('.promo-chat[data-group="1"]').forEach(x=>x.checked=!!v);
  updatePromoSelectionSummary();
}
let __promoGroupsOnlyMode = false;
function togglePromoGroupsOnly(){
  __promoGroupsOnlyMode = !__promoGroupsOnlyMode;
  const btn = document.getElementById('promoGroupsOnlyBtn');
  const target = document.querySelectorAll('.promo-chat');
  if (__promoGroupsOnlyMode) {
    target.forEach(x=>{x.checked = String(x.dataset.group || '0') === '1';});
    if (btn) {
      btn.classList.remove('btn-outline-info');
      btn.classList.add('btn-info','text-white');
      btn.title = 'Desactivar solo grupos';
    }
  } else {
    updatePromoSelectionSummary();
    if (btn) {
      btn.classList.add('btn-outline-info');
      btn.classList.remove('btn-info','text-white');
      btn.title = 'Seleccionar solo grupos';
    }
    return;
  }
  updatePromoSelectionSummary();
}
function updatePromoSelectionSummary(){
  const checks = Array.from(document.querySelectorAll('.promo-chat'));
  const total = checks.length;
  const groupsSel = checks.filter(x => String(x.dataset.group || '0') === '1' && x.checked).length;
  const chatsSel = checks.filter(x => x.checked).length;
  const el = document.getElementById('promoSelectionSummary');
  if (el) el.textContent = `${chatsSel} chats · ${groupsSel} grupos seleccionados`;
}

document.addEventListener('change', function(e){
  if (e.target && e.target.classList && e.target.classList.contains('promo-chat')) {
    if (__promoGroupsOnlyMode) {
      __promoGroupsOnlyMode = false;
      const btn = document.getElementById('promoGroupsOnlyBtn');
      if (btn) {
        btn.classList.add('btn-outline-info');
        btn.classList.remove('btn-info','text-white');
        btn.title = 'Seleccionar solo grupos';
      }
    }
    updatePromoSelectionSummary();
  }
});

function renderPromoProducts(){
  const w=document.getElementById('promoProductsWrap');
  if(!w) return;
  if(!promoProducts.length){w.innerHTML='<div class="text-muted small">Sin productos seleccionados.</div>';return;}
  w.innerHTML=promoProducts.map((p,idx)=>`<div class="d-flex align-items-center gap-2 border-bottom py-1">
    <img src="${esc(p.image||'')}" alt="" width="42" height="42" style="object-fit:cover;border-radius:6px;border:1px solid #ddd">
    <div class="small">
      <div class="fw-semibold">${esc(p.name)}</div>
      <div class="text-muted">$${Number(p.price||0).toFixed(2)} · ${esc(p.id)} · ${String(p.price_mode||'retail')==='wholesale'?'Mayorista':'Minorista'}</div>
    </div>
    <button class="btn btn-sm btn-outline-danger ms-auto" type="button" onclick="removePromoProduct(${idx})"><i class="fas fa-times"></i></button>
  </div>`).join('');
}
function renderPromoBanners(){
  const w=document.getElementById('promoBannerWrap');
  if(!w) return;
  if(!promoBannerImages.length){w.innerHTML='<div class="text-muted small">Sin imágenes cargadas.</div>';return;}
  w.innerHTML=promoBannerImages.map((img,idx)=>`<div class="d-flex align-items-center gap-2 border-bottom py-2">
    <img src="${esc(img.url||'')}" alt="" width="72" height="48" style="object-fit:cover;border-radius:6px;border:1px solid #ddd">
    <div class="small" style="min-width:0">
      <div class="fw-semibold text-truncate">${esc(img.name||('Banner '+(idx+1)))}</div>
      <div class="text-muted text-truncate">${esc(img.url||'')}</div>
    </div>
    <button class="btn btn-sm btn-outline-danger ms-auto" type="button" onclick="removePromoBanner(${idx})"><i class="fas fa-times"></i></button>
  </div>`).join('');
}
function removePromoBanner(idx){promoBannerImages.splice(idx,1);renderPromoBanners();}
function normalizePromoProductChoice(p, mode){
  const retail=Number(p?.retail_price ?? p?.price ?? 0);
  const wholesaleRaw=Number(p?.wholesale_price ?? 0);
  const useWholesale=mode==='wholesale';
  const wholesale=wholesaleRaw>0?wholesaleRaw:retail;
  return {
    ...p,
    retail_price:retail,
    wholesale_price:wholesaleRaw,
    price_mode:useWholesale?'wholesale':'retail',
    price:useWholesale?wholesale:retail
  };
}
function askPromoPriceMode(p, existingMode=''){
  const retail=Number(p?.retail_price ?? p?.price ?? 0);
  const wholesale=Number(p?.wholesale_price ?? 0);
  const defaultCode=existingMode==='wholesale'?'M':'N';
  const hasWholesale=wholesale>0 && wholesale!==retail;
  const msg=[
    `Precio para ${p?.name||p?.id||'producto'} (${p?.id||'-'}):`,
    `N = Minorista $${retail.toFixed(2)}`,
    `M = Mayorista $${(hasWholesale?wholesale:retail).toFixed(2)}${hasWholesale?'':' (igual al minorista)'}`,
    'Escribe N o M'
  ].join('\n');
  const raw=(prompt(msg, defaultCode)||'').trim().toUpperCase();
  if(!raw) return null;
  if(raw==='M') return hasWholesale?'wholesale':'retail';
  if(raw==='N') return 'retail';
  a('danger','Respuesta inválida. Usa N para minorista o M para mayorista.');
  return null;
}
async function onPromoBannerInput(ev){
  const files=[...(ev.target.files||[])];
  if(!files.length) return;
  const remaining=Math.max(0,3-promoBannerImages.length);
  if(!remaining){a('danger','Solo se permiten hasta 3 imágenes');ev.target.value='';return;}
  const selected=files.slice(0,remaining);
  for(const file of selected){
    const d=await uploadPromoBanner(file);
    if(d.status==='success'){
      promoBannerImages.push({url:d.url,name:d.name||file.name});
      renderPromoBanners();
    }else{
      a('danger',d.msg||('No se pudo subir '+file.name));
    }
  }
  if(files.length>remaining) a('info','Máximo 3 imágenes por campaña.');
  ev.target.value='';
}
function removePromoProduct(idx){promoProducts.splice(idx,1);renderPromoProducts();}
function addPromoProduct(p){
  if(!p||!p.id) return;
  const existingIdx=promoProducts.findIndex(x=>String(x.id)===String(p.id));
  const existing=existingIdx>=0?promoProducts[existingIdx]:null;
  const mode=askPromoPriceMode(p, existing?.price_mode||'');
  if(!mode) return;
  const chosen=normalizePromoProductChoice(p, mode);
  if(existingIdx>=0){
    promoProducts[existingIdx]=chosen;
    a('info','Precio actualizado para '+(p.name||p.id));
  }else{
    promoProducts.push(chosen);
  }
  renderPromoProducts();
}
function addPromoProductFromSearch(idx){
  const rows=Array.isArray(window.__promoProductSearchRows)?window.__promoProductSearchRows:[];
  const item=rows[idx];
  if(!item) return;
  addPromoProduct(item);
  const box=document.getElementById('promoSearchRes');
  if(box) box.innerHTML='';
}
async function searchPromoProducts(q){
  const box=document.getElementById('promoSearchRes');
  if(!box) return;
  if(!q || q.trim().length<2){box.innerHTML='';return;}
  const d=await g(API+'?action=promo_products&q='+encodeURIComponent(q.trim()));
  if(d.status!=='success'){box.innerHTML='';return;}
  const rows=Array.isArray(d.rows)?d.rows:[];
  window.__promoProductSearchRows=rows;
  if(!rows.length){box.innerHTML='<div class="list-group-item small text-muted">Sin productos para esa búsqueda.</div>';return;}
  box.innerHTML=rows.map((r,idx)=>`<button class="list-group-item list-group-item-action d-flex align-items-center gap-2" type="button" onclick="addPromoProductFromSearch(${idx})">
    <img src="${esc(r.image||'')}" alt="" width="32" height="32" style="object-fit:cover;border-radius:5px;border:1px solid #ddd">
    <span class="small">${esc(r.name)} <span class="text-muted">(${esc(r.id)})</span> - Min $${Number(r.retail_price||r.price||0).toFixed(2)} · May $${Number((r.wholesale_price||0)>0?r.wholesale_price:r.retail_price||r.price||0).toFixed(2)}</span>
  </button>`).join('');
}
async function createPromoCampaign(){
  try{
    clearValidationMarks();
    const text=(promoText.value||'').trim();
    const campaignName=(promoCampaignName.value||'').trim();
    const campaignGroup=(promoCampaignGroup.value||'').trim()||'General';
    const scheduleTime=(promoScheduleTime.value||'').trim();
    const scheduleDays=selectedPromoDays();
    const minSec=Math.max(60,parseInt(promoMinSec.value||'60',10)||60);
    const maxSec=Math.max(minSec,parseInt(promoMaxSec.value||'120',10)||120);
    const targets=[...document.querySelectorAll('.promo-chat:checked')].map(ch=>promoChats[parseInt(ch.dataset.idx,10)]).filter(Boolean);
    if(!promoProducts.length){
      const ok=confirm('No has seleccionado productos. ¿Quieres continuar la campaña solo con texto y/o banners?');
      if(!ok) return;
    }
    const hasBanner = Array.isArray(promoBannerImages) && promoBannerImages.length > 0;
    if(!text && !hasBanner){
      a('danger','Agrega texto o banner para la campaña',{focusEl:promoText});
      return;
    }
    if(!targets.length){a('danger','Selecciona al menos un grupo/chat',{focusEl:document.getElementById('promoChatsWrap')});return;}
    if(!scheduleTime){a('danger','Selecciona hora de lanzamiento',{focusEl:promoScheduleTime});return;}
    if(!scheduleDays.length){a('danger','Selecciona al menos un día',{focusEl:document.querySelector('.promo-day')});return;}
    const d=await p(API+'?action=promo_create',{
      campaign_name:campaignName,
      campaign_group:campaignGroup,
      template_id:(promoTemplateSelect.value||'').trim(),
      text,
      banner_images:promoBannerImages,
      targets,
      products:promoProducts,
      min_seconds:minSec,
      max_seconds:maxSec,
      schedule_enabled:1,
      schedule_time:scheduleTime,
      schedule_days:scheduleDays
    });
    if(d.status==='success'){clearValidationMarks();a('success','Campaña programada: '+(d.id||''));loadPromoList();} else a('danger',d.msg||'Error al crear campaña');
  }catch(e){
    a('danger','No se pudo programar la campaña: '+(e?.message||'error inesperado'));
  }
}
async function createMyGroupCampaign(){
  const button=document.getElementById('myGroupScheduleButton');
  const feedback=document.getElementById('myGroupScheduleFeedback');
  if(button.disabled) return;
  const originalButton=button.innerHTML;
  const report=(type,message)=>{
    feedback.className='mt-2 alert alert-'+type;
    feedback.textContent=message;
  };
  button.disabled=true;
  button.innerHTML='<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Programando...';
  report('info','Preparando la publicación diaria...');
  try{
    clearValidationMarks();
    const target=selectedMyGroup();
    const scheduleTime=(myGroupScheduleTime.value||'').trim();
    const campaignGroup=(myGroupCampaignGroup.value||'').trim()||'Mi grupo';
    if(!target){report('danger','Selecciona un grupo.');a('danger','Selecciona un grupo',{focusEl:document.getElementById('myGroupWrap')});return;}
    if(!scheduleTime){report('danger','Selecciona la hora diaria.');a('danger','Selecciona la hora diaria',{focusEl:myGroupScheduleTime});return;}
    const payload=await g(API+'?action=promo_my_group_payload&include_reservables='+(document.getElementById('myGroupIncludeReservables').checked?'1':'0'));
    if(payload.status!=='success') throw new Error(payload.msg||'No se pudo preparar Mi grupo');
    const products=Array.isArray(payload.products)?payload.products:[];
    if(!products.length) throw new Error('No hay productos con existencias disponibles');
    report('info','Guardando la programación...');
    const d=await p(API+'?action=promo_create',{
      campaign_name:'Mi grupo diario',
      my_group_mode:true,
      include_reservables:document.getElementById('myGroupIncludeReservables').checked,
      campaign_group:campaignGroup,
      text:'',
      outro_text:String(payload.outro_text||'').trim(),
      targets:[target],
      products,
      min_seconds:60,
      max_seconds:120,
      schedule_enabled:1,
      schedule_time:scheduleTime,
      schedule_days:[0,1,2,3,4,5,6]
    });
    if(d.status==='success'){
      clearValidationMarks();
      report('success','Publicación diaria programada para las '+scheduleTime+' (hora de Cuba).');
      a('success','Mi grupo programado: '+(d.id||''));
      try { renderMyGroupPreview(payload, target.name||target.id); } catch(e) { console.error(e); }
      loadPromoList().catch(console.error);
    } else throw new Error(d.msg||'Error al crear Mi grupo');
  }catch(e){
    const message='No se pudo programar Mi grupo: '+(e?.message||'error inesperado');
    report('danger',message);
    a('danger',message);
  }finally{
    button.disabled=false;
    button.innerHTML=originalButton;
  }
}
async function loadPromoList(){
  const d=await g(API+'?action=promo_list');
  const tb=document.getElementById('promoRows');
  if(!tb) return;
  if(d.status!=='success'){tb.innerHTML='<tr><td colspan="9" class="text-center text-muted p-3">Sin campañas</td></tr>';promoCampaigns=[];renderProgrammingTab();return;}
  promoCampaigns=Array.isArray(d.rows)?d.rows:[];
  if(!promoCampaigns.length){tb.innerHTML='<tr><td colspan="9" class="text-center text-muted p-3">Sin campañas</td></tr>';renderProgrammingTab();return;}
  tb.innerHTML=promoCampaigns.map(r=>`<tr>
    <td class="small">${esc(r.created_at||'')}</td>
    <td class="small">${esc(r.name||r.id||'')}</td>
    <td class="small">${esc(r.campaign_group||'General')}</td>
    <td class="small">${esc(r.schedule_time||'-')} (${esc(daysToText(r.schedule_days||[]))})<br><span class="text-muted">${esc(targetsToText(r.targets||[]))}</span></td>
    <td><span class="badge ${r.status==='done'?'bg-success':(r.status==='error'?'bg-danger':(r.status==='paused'?'bg-secondary':(r.status==='scheduled'?'bg-info text-dark':(r.status==='waiting'?'bg-secondary':'bg-warning text-dark'))))}">${esc(r.status||'')}</span>${r.queue_note?`<div class="text-muted small mt-1">${esc(r.queue_note)}</div>`:''}</td>
    <td class="small">${Number(r.current_index||0)}/${(r.targets||[]).length}</td>
    <td style="min-width:160px">${campaignLastOkHtml(r)}</td>
    <td style="min-width:260px">${campaignLastErrorHtml(r)}</td>
    <td class="small">
      <div class="d-flex gap-1">
        <button class="btn btn-sm btn-outline-secondary" type="button" title="Clonar" onclick="cloneScheduledCampaign('${esc(r.id||'')}')"><i class="fas fa-clone"></i></button>
        <button class="btn btn-sm btn-outline-success" type="button" title="Enviar ahora" onclick="forceCampaignNow('${esc(r.id||'')}')"><i class="fas fa-bolt"></i></button>
        <button class="btn btn-sm btn-outline-warning" type="button" title="${r.status==='paused'?'Reanudar':'Pausar'}" onclick="toggleCampaignPause('${esc(r.id||'')}')"><i class="fas ${r.status==='paused'?'fa-play':'fa-pause'}"></i></button>
        <button class="btn btn-sm btn-outline-primary" type="button" title="Editar" onclick="editScheduledCampaign('${esc(r.id||'')}')"><i class="fas fa-pen"></i></button>
        <button class="btn btn-sm btn-outline-danger" type="button" title="Eliminar" onclick="deleteScheduledCampaign('${esc(r.id||'')}')"><i class="fas fa-trash"></i></button>
      </div>
    </td>
  </tr>`).join('');
  renderProgrammingTab();
}
async function cloneScheduledCampaign(id){
  const row=promoCampaigns.find(x=>String(x.id)===String(id));
  if(!row){a('danger','Campaña no encontrada');return;}
  const d=await p(API+'?action=promo_clone',{id});
  if(d.status==='success'){a('success','Campaña clonada: '+(d.name||d.id||''));loadPromoList();} else a('danger',d.msg||'No se pudo clonar');
}
async function deleteScheduledCampaign(id){
  const row=promoCampaigns.find(x=>String(x.id)===String(id));
  if(!row){a('danger','Campaña no encontrada');return;}
  if(!confirm(`¿Eliminar campaña "${row.name||row.id}"?`)) return;
  const d=await p(API+'?action=promo_delete',{id});
  if(d.status==='success'){a('success','Campaña eliminada');loadPromoList();} else a('danger',d.msg||'No se pudo eliminar');
}
async function toggleCampaignPause(id){
  const row=promoCampaigns.find(x=>String(x.id)===String(id));
  if(!row){a('danger','Campaña no encontrada');return;}
  const paused=String(row.status||'')==='paused';
  const question=paused
    ? `¿Quitar pausa a la campaña "${row.name||row.id}"?`
    : `¿Pausar la campaña "${row.name||row.id}"? Mientras esté en pausa no se ejecutará.`;
  if(!confirm(question)) return;
  const d=await p(API+'?action=promo_pause',{id,paused:paused?0:1});
  if(d.status==='success'){a('success',paused?'Campaña reanudada':'Campaña en pausa');loadPromoList();} else a('danger',d.msg||'No se pudo cambiar la pausa');
}
async function forceCampaignNow(id){
  const row=promoCampaigns.find(x=>String(x.id)===String(id));
  if(!row){a('danger','Campaña no encontrada');return;}
  if(!confirm(`¿Lanzar ahora la campaña "${row.name||row.id}"?`)) return;
  const d=await p(API+'?action=promo_force_now',{id});
  if(d.status==='success'){a('success','Campaña enviada a cola para ejecutar ahora');loadPromoList();} else a('danger',d.msg||'No se pudo forzar');
}
async function changeCampaignGroup(id){
  const row=promoCampaigns.find(x=>x.id===id);
  if(!row) return;
  const data=await g(API+'?action=promo_chats');
  if(data.status!=='success') return a('danger',data.msg||'No se pudieron cargar los grupos');
  const dialog=document.createElement('dialog');
  dialog.className='border-0 rounded shadow p-4';
  dialog.style.maxWidth='min(95vw, 540px)';
  dialog.innerHTML='<h5>Cambiar grupo de WhatsApp</h5><p></p><label class="w-100">Nuevo destino<select class="form-select my-2"></select></label><button class="btn btn-secondary">Cancelar</button> <button class="btn btn-primary">Guardar destino</button>';
  dialog.querySelector('p').textContent=row.name+' → '+targetsToText(row.targets);
  const select=dialog.querySelector('select');
  select.add(new Option('Selecciona un grupo',''));
  for(const c of data.rows.filter(c=>c.is_group && c.id!==row.targets[0].id)){
    const denied=c.admins_only && c.is_admin===false;
    const option=new Option(targetsToText([c])+(denied?' · Sin permiso':c.is_admin?' · Administrador':''),c.id);
    option.disabled=!!denied;
    select.add(option);
  }
  const [cancel,save]=dialog.querySelectorAll('button');
  cancel.onclick=()=>dialog.close();
  save.disabled=true;
  select.onchange=()=>save.disabled=!select.value;
  save.onclick=async ()=>{
    save.disabled=true;
    try{
      const result=await p(API+'?action=promo_update',{id,destination_group_id:select.value});
      if(result.status!=='success') throw new Error(result.msg||'No se pudo cambiar el destino');
      a('success','Destino actualizado');
      loadPromoList();
    }catch(e){a('danger',e.message);}
    finally{dialog.close();}
  };
  dialog.onclose=()=>dialog.remove();
  document.body.append(dialog);
  dialog.showModal();
}
async function toggleCampaignReservables(id,include){
  try{
    const d=await p(API+'?action=promo_update',{id,include_reservables:include});
    if(d.status!=='success') throw new Error(d.msg||'No se pudo actualizar');
    a('success',include?'Productos reservables incluidos':'Productos reservables excluidos');
    loadPromoList();
    return true;
  }catch(e){a('danger',e.message);return false;}
}
async function editScheduledCampaign(id){
  const row=promoCampaigns.find(x=>String(x.id)===String(id));
  if(!row){a('danger','Campaña no encontrada');return;}
  if(!['scheduled','paused'].includes(row.status)){
    a('danger','Espera a que termine el envío antes de editar la campaña.');
    return;
  }
  const dialog=document.createElement('dialog');
  dialog.className='border-0 rounded shadow p-4';
  dialog.style.width='min(95vw, 540px)';
  dialog.innerHTML=`<form>
    <h5>Editar campaña programada</h5>
    <label class="d-block mb-2">Nombre<input name="name" class="form-control" required maxlength="120"></label>
    <label class="d-block mb-2">Categoría de campaña<input name="campaign_group" class="form-control" maxlength="80"></label>
    <label class="d-block mb-2">Hora diaria (Cuba)<input name="schedule_time" type="time" class="form-control" required></label>
    <fieldset class="mb-3"><legend class="fs-6">Días de publicación</legend>
      ${['Dom','Lun','Mar','Mié','Jue','Vie','Sáb'].map((day,index)=>`<label class="me-2"><input name="days" type="checkbox" value="${index}"> ${day}</label>`).join('')}
    </fieldset>
    ${row.my_group_mode?`<label class="form-check mb-3"><input name="include_reservables" type="checkbox" class="form-check-input"><span class="form-check-label">Publicar productos reservables</span></label><p class="small text-muted">Al desmarcar esta opción se excluyen sus fichas y el listado de reservables del texto final.</p>`:''}
    <div class="edit-feedback mb-2" role="status" aria-live="polite"></div>
    <button type="button" class="btn btn-secondary">Cancelar</button>
    <button type="submit" class="btn btn-primary">Guardar cambios</button>
  </form>`;
  const form=dialog.querySelector('form');
  for(const key of ['name','campaign_group','schedule_time']) form.elements[key].value=row[key]||'';
  for(const box of form.querySelectorAll('[name="days"]')) box.checked=(row.schedule_days||[]).map(Number).includes(Number(box.value));
  if(row.my_group_mode) form.elements.include_reservables.checked=row.include_reservables!==false;
  dialog.querySelector('[type="button"]').onclick=()=>dialog.close();
  dialog.onclose=()=>dialog.remove();
  form.onsubmit=async event=>{
    event.preventDefault();
    const feedback=dialog.querySelector('.edit-feedback');
    const days=Array.from(form.querySelectorAll('[name="days"]:checked'),x=>Number(x.value));
    if(!days.length){feedback.className='edit-feedback text-danger mb-2';feedback.textContent='Selecciona al menos un día.';return;}
    const save=form.querySelector('[type="submit"]');
    save.disabled=true;
    save.textContent='Guardando...';
    feedback.className='edit-feedback mb-2';
    feedback.textContent='Actualizando la campaña...';
    const body={id,name:form.elements.name.value.trim(),campaign_group:form.elements.campaign_group.value.trim()||'General',schedule_time:form.elements.schedule_time.value,schedule_days:days};
    if(row.my_group_mode) body.include_reservables=form.elements.include_reservables.checked;
    try{
      const d=await p(API+'?action=promo_update',body);
      if(d.status!=='success') throw new Error(d.msg||'No se pudo actualizar');
      dialog.close();
      a('success','Campaña actualizada');
      loadPromoList().catch(console.error);
    }catch(e){
      feedback.className='edit-feedback text-danger mb-2';
      feedback.textContent=e.message||'No se pudo actualizar';
    }finally{
      save.disabled=false;
      save.textContent='Guardar cambios';
    }
  };
  document.body.append(dialog);
  dialog.showModal();
}
function renderCampaignLogsModal(job){
  const summary=document.getElementById('campaignLogsSummary');
  const rowsEl=document.getElementById('campaignLogsRows');
  const logs=Array.isArray(job.log)?job.log:[];
  const ok=logs.filter(x=>x && x.ok===true && x.verification==='server_ack').length;
  const fail=logs.filter(x=>x && x.ok===false).length;
  const sent=logs.reduce((acc,x)=>acc + (x&&x.verification==='server_ack'?Number(x.messages_sent||0):0),0);
  const targets=(Array.isArray(job.targets)?job.targets:[]).map(t=>String(t.name||t.id||'')).join(' | ');
  summary.textContent=`Campaña: ${job.name||job.id||'-'} | Grupo: ${job.campaign_group||'General'} | Estado: ${job.status||'-'} | Mensajes aceptados: ${sent} | Destinos aceptados: ${ok} | Fallos: ${fail} | Último error: ${job.last_error_at||'-'} | Destinos: ${targets||'-'}. La entrega al grupo no está verificada.`;
  if(!logs.length){
    rowsEl.innerHTML='<tr><td colspan="5" class="text-center text-muted p-3">Sin logs aún</td></tr>';
    return;
  }
  rowsEl.innerHTML=logs.slice().reverse().map(l=>`<tr>
    <td class="small">${esc(l.at||'-')}</td>
    <td class="small">${esc(l.target_name||l.target_id||'-')}</td>
    <td class="small">${Number(l.messages_sent||0)}</td>
    <td>${l.type==='forced_start'?'<span class="badge bg-secondary">Inicio manual</span>':(l.ok===true?(l.verification==='server_ack'?'<span class="badge bg-info text-dark">Confirmado por servidor</span>':'<span class="badge bg-warning text-dark">Sin verificar</span>'):'<span class="badge bg-danger">Fallo</span>')}</td>
    <td class="small text-danger">${esc(l.error||'')}${l.error_verbose?`<details class="mt-1"><summary>verbose</summary><div class="text-muted">${escPre(l.error_verbose||'')}</div></details>`:''}</td>
  </tr>`).join('');
}
async function refreshCampaignLogs(){
  if(!activeCampaignLogId) return;
  const d=await g(API+'?action=promo_detail&id='+encodeURIComponent(activeCampaignLogId));
  if(d.status!=='success' || !d.row){a('danger',d.msg||'No se pudieron cargar logs');return;}
  renderCampaignLogsModal(d.row);
}
async function openCampaignLogs(id){
  activeCampaignLogId=String(id||'');
  await refreshCampaignLogs();
  const m=new bootstrap.Modal(document.getElementById('campaignLogsModal'));
  m.show();
}
function renderProgrammingTab(){
  const tplRows=document.getElementById('promoTemplateRows');
  if(tplRows){
    if(!promoTemplates.length){
      tplRows.innerHTML='<div class="text-center text-muted p-3">Sin plantillas</div>';
    }else{
      const active=promoTemplates.find(t=>String(t.id)===String(activePromoTemplateId)) || promoTemplates[0];
      if(active) activePromoTemplateId=String(active.id||'');
      tplRows.innerHTML=`<div class="row g-3">
        <div class="col-12 col-xl-5">
          <div class="border rounded overflow-auto" style="max-height:420px;background:#fff">
            ${promoTemplates.map(t=>{
              const selected=String(t.id)===String(activePromoTemplateId);
              return `<div class="d-flex align-items-center gap-2 px-3 py-2 border-bottom ${selected?'bg-primary-subtle':''}" style="cursor:pointer" onclick="selectPromoTemplateDetail('${esc(t.id||'')}')">
                <div class="flex-grow-1">
                  <div class="small fw-semibold">${esc(t.name||t.id||'-')}</div>
                  <div class="small text-muted">${Array.isArray(t.products)?t.products.length:0} prod · ${Array.isArray(t.banner_images)?t.banner_images.length:0} banners</div>
                </div>
                <button class="btn btn-sm btn-outline-danger" type="button" title="Eliminar plantilla" onclick="event.stopPropagation();deletePromoTemplateById('${esc(t.id||'')}')"><i class="fas fa-trash"></i></button>
              </div>`;
            }).join('')}
          </div>
        </div>
        <div class="col-12 col-xl-7">
          ${active?renderPromoTemplateDetailCard(active):'<div class="text-muted">Selecciona una plantilla</div>'}
        </div>
      </div>`;
    }
  }

  const wrap=document.getElementById('promoProgramGroups');
  if(!wrap) return;
  const scheduled=promoCampaigns.filter(r=>Number(r.schedule_enabled||0)===1);
  if(!scheduled.length){
    wrap.innerHTML='<div class="text-muted small">Sin campañas programadas.</div>';
    return;
  }
  const groups={};
  for(const r of scheduled){
    const g=String(r.campaign_group||'General');
    if(!groups[g]) groups[g]=[];
    groups[g].push(r);
  }
  wrap.innerHTML=Object.keys(groups).sort().map(g=>`<div class="border rounded p-2 mb-2">
    <div class="fw-semibold mb-1">${esc(g)}</div>
    <div class="table-responsive">
      <table class="table table-sm mb-0">
        <thead class="table-light"><tr><th>Campaña</th><th>Hora</th><th>Días</th><th>Estado</th><th>Destinos</th><th>Chats/Grupos</th><th>Acciones</th></tr></thead>
        <tbody>
          ${groups[g].map(r=>`<tr>
            <td class="small">${esc(r.name||r.id||'-')}
              ${r.my_group_mode && ['scheduled','paused'].includes(r.status) ? `<label class="d-block mt-1"><input type="checkbox" data-campaign="${esc(r.id)}" ${r.include_reservables!==false?'checked':''} onchange="this.disabled=true;toggleCampaignReservables(this.dataset.campaign,this.checked).then(ok=>{this.disabled=false;if(!ok)this.checked=!this.checked})"> Publicar reservables</label>` : ''}
            </td>
            <td class="small">${esc(r.schedule_time||'-')}</td>
            <td class="small">${esc(daysToText(r.schedule_days||[]))}</td>
            <td><span class="badge ${r.status==='scheduled'?'bg-info text-dark':(r.status==='running'?'bg-warning text-dark':(r.status==='done'?'bg-success':(r.status==='error'?'bg-danger':(r.status==='paused'?'bg-secondary':(r.status==='waiting'?'bg-secondary':'bg-secondary')))))}">${esc(r.status||'-')}</span></td>
            <td class="small">${Array.isArray(r.targets)?r.targets.length:0}</td>
            <td class="small text-muted">${esc(targetsToText(r.targets||[]))}
              ${r.targets?.length===1 && r.targets[0].id?.endsWith('@g.us') && ['scheduled','paused'].includes(r.status) ? `<button type="button" class="btn btn-sm btn-link" data-campaign="${esc(r.id)}" onclick="changeCampaignGroup(this.dataset.campaign)">Cambiar grupo</button>` : ''}
            </td>
	            <td class="small">
	              <div class="d-flex gap-1">
	                <button class="btn btn-sm btn-outline-success" type="button" title="Enviar ahora" onclick="forceCampaignNow('${esc(r.id||'')}')"><i class="fas fa-bolt"></i></button>
	                <button class="btn btn-sm btn-outline-warning" type="button" title="${r.status==='paused'?'Reanudar':'Pausar'}" onclick="toggleCampaignPause('${esc(r.id||'')}')"><i class="fas ${r.status==='paused'?'fa-play':'fa-pause'}"></i></button>
	                <button class="btn btn-sm btn-outline-secondary" type="button" title="Clonar" onclick="cloneScheduledCampaign('${esc(r.id||'')}')"><i class="fas fa-clone"></i></button>
	                <button class="btn btn-sm btn-outline-dark" type="button" title="Ver logs" onclick="openCampaignLogs('${esc(r.id||'')}')"><i class="fas fa-list-check"></i></button>
	                <button class="btn btn-sm btn-outline-primary" type="button" onclick="editScheduledCampaign('${esc(r.id||'')}')"><i class="fas fa-pen"></i></button>
	                <button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteScheduledCampaign('${esc(r.id||'')}')"><i class="fas fa-trash"></i></button>
              </div>
            </td>
          </tr>`).join('')}
        </tbody>
      </table>
    </div>
  </div>`).join('');
}
async function loadAll(){try{await Promise.all([loadCfg(),loadStats(),loadMsgs(),loadOrders(),loadBotClientActivity(),loadConversations(),loadBridgeStatus(),loadPromoList(),loadPromoChats(),loadMyGroupChats(),loadPromoTemplates(),loadPromoGroupLists()])}catch(e){a('danger',e.message||'error')}}
function openWhatsAppWeb(){
  const w = window.open('https://web.whatsapp.com/','_blank','noopener,noreferrer');
  const s = document.getElementById('waWebStatus');
  if (w) {
    s.textContent = 'Estado: web.whatsapp.com abierto. Escanea el QR desde tu teléfono.';
    return;
  }
  s.textContent = 'Estado: solicitud enviada. Si ya se abrió WhatsApp Web, escanea el QR desde tu teléfono.';
  a('info','Si la pestaña ya se abrió, la conexión está lista para escanear QR.');
}

document.getElementById('f').addEventListener('submit',saveCfg);
wa_mode.addEventListener('change',applyModeUI);
bot_tone.addEventListener('change',renderBotTonePreview);
enabled.addEventListener('change',()=>saveAutoReplyConfig(enabled.checked?'Autorespuesta activada':'Autorespuesta desactivada'));
auto_schedule_enabled.addEventListener('change',()=>saveAutoReplyConfig(auto_schedule_enabled.checked?'Horario automatico activado':'Horario automatico desactivado'));
auto_off_start.addEventListener('change',()=>saveAutoReplyConfig('Horario de apagado actualizado'));
auto_off_end.addEventListener('change',()=>saveAutoReplyConfig('Horario de apagado actualizado'));
tname.addEventListener('input',renderBotTonePreview);
document.getElementById('conversationSearch').addEventListener('input',renderConversations);
document.querySelectorAll('[data-conv-filter]').forEach(btn=>btn.addEventListener('click',()=>{
  conversationFilter=btn.dataset.convFilter||'all';
  document.querySelectorAll('[data-conv-filter]').forEach(x=>x.classList.remove('active'));
  btn.classList.add('active');
  renderConversations();
}));
document.getElementById('promoSearch').addEventListener('input',ev=>{
  if(promoSearchTimer) clearTimeout(promoSearchTimer);
  promoSearchTimer=setTimeout(()=>searchPromoProducts(ev.target.value||''),260);
});
document.getElementById('promoBannerInput').addEventListener('change',onPromoBannerInput);
document.getElementById('promoChatsFilter')?.addEventListener('input',ev=>{
  promoChatsSearchTerm=(ev.target?.value||'').trim();
  if(promoChatsSearchTimer) clearTimeout(promoChatsSearchTimer);
  promoChatsSearchTimer=setTimeout(()=>loadPromoChats(promoChatsSearchTerm),220);
});
document.getElementById('tab-mi-grupo-btn')?.addEventListener('shown.bs.tab',loadMyGroupChats);
document.addEventListener('change',ev=>{
  if(ev.target && ev.target.matches('input[name="my_group_chat"]')) loadMyGroupPreview();
});
loadAll();
setInterval(()=>{loadStats();loadMsgs();loadOrders();loadBotClientActivity();loadConversations();loadBridgeStatus();loadPromoList();loadPromoChats();loadMyGroupChats();loadPromoTemplates();loadPromoGroupLists()},12000);
</script>
