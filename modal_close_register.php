<div class="modal fade" id="closeRegisterModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold">Cierre de Turno Administrativo</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4 bg-light">
                <div class="text-center mb-4">
                    <span class="badge bg-primary px-3 py-2 fs-6 mb-2"><i class="fas fa-calendar-alt me-1"></i> Fecha Contable: <span id="closeDateDisplay">...</span></span>
                </div>
                <div class="row g-4">
                    <div class="col-md-6 border-end">
                        <h6 class="fw-bold text-muted mb-3 border-bottom pb-2">Ventas por Método</h6>
                        <div class="d-flex justify-content-between mb-2"><span>Efectivo</span><span class="fw-bold text-success" id="sysCash">$0.00</span></div>
                        <div class="d-flex justify-content-between mb-2"><span>Transferencia</span><span class="fw-bold text-primary" id="sysTransfer">$0.00</span></div>
                        <div class="d-flex justify-content-between mb-3"><span>Tarjeta/Gasto</span><span class="fw-bold text-warning" id="sysCard">$0.00</span></div>
                        <div class="d-flex justify-content-between mb-2 pt-2 border-top bg-white p-2 rounded"><span class="fw-bold">TOTAL VENTAS</span><span class="fw-bold text-dark fs-5" id="summaryTotalSales">$0.00</span></div>
                        <h6 class="fw-bold text-muted mb-2 border-bottom pb-2 mt-4">Arqueo Físico Esperado</h6>
                        <div class="d-flex justify-content-between mb-2"><span>Fondo Inicial</span><span class="fw-bold" id="summaryInitialFund">$0.00</span></div>
                        <div class="d-flex justify-content-between mb-2 p-2 bg-primary bg-opacity-10 rounded border border-primary"><span class="fw-bold text-primary">Total Efectivo en Caja</span><span class="fw-bold text-primary fs-5" id="summaryTheoreticalTotal">$0.00</span></div>
                    </div>
                    <div class="col-md-6">
                        <form id="close-register-form">
                            <div class="mb-4">
                                <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                                    <label for="final-cash" class="form-label fw-bold text-uppercase mb-0">Dinero Real Contado:</label>
                                    <button type="button" id="open-money-counter" class="btn btn-outline-primary btn-sm flex-shrink-0" onclick="openMoneyCounter()"><i class="fas fa-money-bill-wave me-1" aria-hidden="true"></i> Desglose de dinero</button>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <input type="number" class="form-control form-control-lg text-center fw-bold border-danger shadow-sm" id="final-cash" placeholder="0.00" required min="0" step="0.01" style="font-size: 1.5rem; min-width: 0;" oninput="updateCloseDifference()">
                                    <div class="small text-end" style="width: 118px; flex-shrink: 0;">
                                        <div class="fw-bold" id="diffDisplay">Diferencia: $0.00</div>
                                        <div id="cashAdjustmentDisplay" class="text-primary mt-1" hidden></div>
                                    </div>
                                </div>
                            </div>
                            <div class="mb-4">
                                <label for="close-note" class="form-label fw-bold">Observaciones:</label>
                                <textarea class="form-control" id="close-note" rows="3" placeholder="Comentarios sobre el cuadre..."></textarea>
                            </div>
                            <div class="d-grid mt-auto"><button type="button" onclick="validateAndCloseCash()" class="btn btn-danger btn-lg fw-bold shadow-sm py-3"><i class="fas fa-lock me-2"></i> CERRAR TURNO</button></div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="moneyCounterModal" tabindex="-1" aria-labelledby="moneyCounterTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold" id="moneyCounterTitle"><i class="fas fa-money-bill-wave me-2" aria-hidden="true"></i>Desglose de dinero</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Volver al cierre"></button>
            </div>
            <div class="modal-body p-2 p-sm-3">
                <p class="text-muted small px-2">Introduce la cantidad de billetes de cada denominación en pesos cubanos (CUP).</p>
                <div class="px-2 mb-3">
                    <label for="moneyCounterImport" class="form-label small fw-bold">Importar desglose TXT</label>
                    <input type="file" id="moneyCounterImport" class="form-control form-control-sm" accept=".txt,text/plain" onchange="importMoneySummary(this)">
                    <p id="moneyCounterImportStatus" class="small mt-2 mb-0" role="status"></p>
                </div>
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th scope="col">Billete</th><th scope="col" class="text-center">Cantidad</th><th scope="col" class="text-end">Subtotal</th></tr></thead>
                    <tbody>
                    <?php foreach ([20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 3, 1] as $denominacion): ?>
                        <tr>
                            <th scope="row">
                                <label for="money-count-<?= $denominacion ?>" class="d-flex flex-column flex-sm-row align-items-center gap-1">
                                    <?php if (is_file(__DIR__ . '/assets/img/billetes-cup/' . $denominacion . '.webp')): ?>
                                    <img src="assets/img/billetes-cup/<?= $denominacion ?>.webp" alt="Billete cubano de <?= $denominacion ?> pesos" width="64" height="32" style="object-fit: contain;" onerror="this.style.display='none'">
                                    <?php endif; ?>
                                    <span class="text-nowrap">$<?= number_format($denominacion, 0, '.', ' ') ?></span>
                                </label>
                            </th>
                            <td style="width: 150px;">
                                <div class="input-group input-group-sm flex-nowrap">
                                    <input type="number" class="form-control text-center money-count" style="min-width: 46px;" id="money-count-<?= $denominacion ?>" data-denomination="<?= $denominacion ?>" min="0" max="<?= (int) floor(9999999999.99 / $denominacion) ?>" step="1" inputmode="numeric" placeholder="0" aria-label="Cantidad de billetes de <?= $denominacion ?> pesos" oninput="updateMoneyCounter()">
                                    <button type="button" class="btn btn-outline-success fw-bold money-increase" aria-label="Añadir un billete de <?= $denominacion ?> pesos" onclick="changeMoneyCount(<?= $denominacion ?>, 1)">+</button>
                                    <button type="button" class="btn btn-outline-danger fw-bold money-decrease" aria-label="Quitar un billete de <?= $denominacion ?> pesos" onclick="changeMoneyCount(<?= $denominacion ?>, -1)">−</button>
                                </div>
                            </td>
                            <td class="text-end text-nowrap" id="money-subtotal-<?= $denominacion ?>">$0.00</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <section id="moneyAdjustmentPanel" class="border rounded p-3 mt-3" aria-labelledby="moneyAdjustmentTitle" hidden>
                    <h6 id="moneyAdjustmentTitle" class="fw-bold">Acomodar cifra</h6>
                    <p class="small text-muted">Indica cuánto dinero quieres dejar. Se propondrán los billetes que debes retirar del conteo actual.</p>
                    <label for="moneyAdjustmentTarget" class="form-label small fw-bold">Nuevo monto en CUP</label>
                    <div class="input-group mb-2">
                        <input id="moneyAdjustmentTarget" type="number" min="0" step="1" inputmode="numeric" class="form-control" placeholder="Monto menor al contado" oninput="clearMoneyProposal()">
                        <button id="propose-money-adjustment" type="button" class="btn btn-outline-primary" onclick="proposeMoneyAdjustment()">Proponer billetes</button>
                    </div>
                    <pre id="moneyAdjustmentResult" class="small mb-2" style="white-space: pre-wrap;" role="status"></pre>
                    <button id="apply-money-adjustment" type="button" class="btn btn-primary btn-sm" onclick="applyMoneyAdjustment()" hidden>Aplicar y llevar al cierre</button>
                </section>
                <section id="moneyCounterSummary" class="border rounded p-3 mt-3" aria-labelledby="moneyCounterSummaryTitle" hidden>
                    <h6 id="moneyCounterSummaryTitle" class="fw-bold">Resumen en texto</h6>
                    <textarea id="moneyCounterSummaryText" class="form-control font-monospace small" rows="10" readonly aria-label="Resumen del desglose de billetes"></textarea>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="copy-money-summary" onclick="copyMoneySummary()">Copiar texto</button>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="download-money-summary" onclick="downloadMoneySummary()">Descargar TXT</button>
                        <button type="button" class="btn btn-success btn-sm" id="share-money-summary" aria-expanded="false" aria-controls="moneyWhatsappPanel" onclick="openMoneyWhatsapp()"><i class="fab fa-whatsapp me-1" aria-hidden="true"></i>Enviar por WhatsApp</button>
                    </div>
                    <div id="moneyWhatsappPanel" class="border-top pt-3 mt-3" hidden>
                        <label for="moneyWhatsappContact" class="form-label small fw-bold">Contacto WhatsApp</label>
                        <select id="moneyWhatsappContact" class="form-select form-select-sm mb-2" onchange="document.getElementById('moneyWhatsappPhone').value = this.value"><option value="">Selecciona un contacto...</option></select>
                        <label for="moneyWhatsappPhone" class="form-label small fw-bold">Número con código de país</label>
                        <input type="tel" id="moneyWhatsappPhone" class="form-control form-control-sm mb-2" placeholder="Ej.: +53 51234567" autocomplete="tel">
                        <button type="button" id="send-money-whatsapp" class="btn btn-success btn-sm" onclick="sendMoneyWhatsapp()">Enviar resumen</button>
                        <p id="moneyWhatsappStatus" class="small mt-2 mb-0" role="status"></p>
                    </div>
                    <p id="moneyCounterSummaryStatus" class="small text-muted mt-2 mb-0" role="status"></p>
                </section>
                <p class="small text-muted mt-3 mb-0 px-2">Imágenes: <a href="https://www.bc.gob.cu/billetes/cup/1" target="_blank" rel="noopener noreferrer">Banco Central de Cuba</a>.</p>
            </div>
            <div class="modal-footer d-block">
                <div class="d-flex justify-content-between align-items-center mb-2 fw-bold fs-5"><span>Total CUP</span><output id="moneyCounterTotal" aria-live="polite">$0.00</output></div>
                <div id="moneyCounterError" class="text-danger small mb-2" role="alert" hidden>Usa cantidades enteras positivas o cero. El total no puede superar $9 999 999 999.99.</div>
                <button type="button" id="show-money-summary" class="btn btn-outline-primary btn-sm w-100 mb-2" aria-expanded="false" aria-controls="moneyCounterSummary" onclick="toggleMoneySummary()"><i class="fas fa-file-alt me-1" aria-hidden="true"></i>Ver resumen TXT / WhatsApp</button>
                <button type="button" id="show-money-adjustment" class="btn btn-outline-success btn-sm w-100 mb-2" aria-expanded="false" aria-controls="moneyAdjustmentPanel" onclick="toggleMoneyAdjustment()"><i class="fas fa-calculator me-1" aria-hidden="true"></i>Acomodar cifra</button>
                <div class="d-flex justify-content-between gap-2">
                    <button type="button" class="btn btn-outline-secondary" onclick="resetMoneyCounter()">Limpiar</button>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="button" class="btn btn-primary fw-bold" id="applyMoneyCounter" onclick="applyMoneyCounter()">Usar total</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
// Conserva el último conteo de cada empresa, sucursal y almacén en este navegador.
const moneyCounterStorage = {key: null, counts: {}};
let moneyAdjustmentProposal = null;
let moneyAdjustmentSearchSnapshot = null;
let lastMoneyAdjustment = null;
let moneyAdjustmentVersion = 0;
window.moneyCountSnapshot = function() {
    return Array.from(document.querySelectorAll('#moneyCounterModal .money-count'), input => ({
        denomination: Number(input.dataset.denomination), quantity: input.valueAsNumber || 0
    }));
};

window.clearMoneyProposal = function() {
    moneyAdjustmentVersion++;
    moneyAdjustmentProposal = null;
    moneyAdjustmentSearchSnapshot = null;
    document.getElementById('moneyAdjustmentResult').textContent = '';
    document.getElementById('apply-money-adjustment').hidden = true;
};

window.toggleMoneyAdjustment = function() {
    const panel = document.getElementById('moneyAdjustmentPanel');
    panel.hidden = !panel.hidden;
    document.getElementById('show-money-adjustment').setAttribute('aria-expanded', String(!panel.hidden));
    if (!panel.hidden) {
        panel.scrollIntoView({block: 'nearest', behavior: 'smooth'});
        document.getElementById('moneyAdjustmentTarget').focus({preventScroll: true});
    }
};

// Búsqueda exacta con existencias limitadas; la suma y el divisor común descartan ramas imposibles.
window.findMoneyRemoval = async function(stock, target) {
    const sum = Array(stock.length + 1).fill(0), divisor = Array(stock.length + 1).fill(0);
    const gcd = (a, b) => { while (b) [a, b] = [b, a % b]; return a; };
    for (let i = stock.length - 1; i >= 0; i--) {
        sum[i] = sum[i + 1] + stock[i].denomination * stock[i].quantity;
        divisor[i] = stock[i].quantity ? gcd(stock[i].denomination, divisor[i + 1]) : divisor[i + 1];
    }
    const failed = new Set();
    let steps = 0;
    const search = async (index, remaining) => {
        if (++steps % 2000 === 0) await new Promise(resolve => setTimeout(resolve, 0));
        if (remaining === 0) return Array(stock.length - index).fill(0);
        if (index === stock.length || remaining > sum[index] || !divisor[index] || remaining % divisor[index]) return null;
        const key = index + ':' + remaining;
        if (failed.has(key)) return null;
        const {denomination, quantity} = stock[index];
        const lower = Math.max(0, Math.ceil((remaining - sum[index + 1]) / denomination));
        let upper = Math.min(quantity, Math.floor(remaining / denomination));
        const nextGcd = divisor[index + 1];
        if (!nextGcd) {
            const count = remaining / denomination;
            return Number.isInteger(count) && count <= quantity ? [count, ...Array(stock.length - index - 1).fill(0)] : null;
        }
        const step = nextGcd / gcd(denomination, nextGcd);
        while (upper >= lower && (remaining - upper * denomination) % nextGcd) upper--;
        for (let count = upper; count >= lower; count -= step) {
            const rest = await search(index + 1, remaining - count * denomination);
            if (rest) return [count, ...rest];
        }
        failed.add(key);
        return null;
    };
    // Si se deja poco efectivo, buscar los billetes que quedan reduce el trabajo.
    const keep = target > sum[0] / 2;
    const solution = await search(0, keep ? sum[0] - target : target);
    return solution && (keep ? solution.map((count, i) => stock[i].quantity - count) : solution);
};

window.proposeMoneyAdjustment = async function() {
    clearMoneyProposal();
    const total = updateMoneyCounter();
    const field = document.getElementById('moneyAdjustmentTarget');
    const target = field.valueAsNumber;
    const result = document.getElementById('moneyAdjustmentResult');
    if (total === null || !field.validity.valid || !Number.isSafeInteger(target) || target < 0 || target >= total) {
        result.textContent = 'Introduce un monto entero, desde cero y menor que el total contado.';
        return;
    }
    const stock = moneyCountSnapshot(), snapshot = JSON.stringify(stock), version = moneyAdjustmentVersion;
    moneyAdjustmentSearchSnapshot = snapshot;
    result.textContent = 'Buscando billetes disponibles...';
    const removal = await findMoneyRemoval(stock, total - target);
    if (version !== moneyAdjustmentVersion || snapshot !== JSON.stringify(moneyCountSnapshot()) || field.valueAsNumber !== target) return;
    moneyAdjustmentSearchSnapshot = null;
    if (!removal) {
        result.textContent = 'No se puede llegar exactamente a esa cifra con los billetes contados. Prueba otro monto.';
        return;
    }
    moneyAdjustmentProposal = {stock, snapshot, removal, total, target};
    const lines = ['Contado: $' + total.toFixed(2) + ' CUP', 'Retirar: $' + (total - target).toFixed(2) + ' CUP', ''];
    removal.forEach((count, i) => {
        if (count) lines.push('Quita ' + count + ' billete' + (count === 1 ? '' : 's') + ' de $' + stock[i].denomination + ' = $' + (count * stock[i].denomination).toFixed(2));
    });
    lines.push('', 'Quedan: $' + target.toFixed(2) + ' CUP');
    result.textContent = lines.join('\n');
    document.getElementById('apply-money-adjustment').hidden = false;
};

window.applyMoneyAdjustment = function() {
    const proposal = moneyAdjustmentProposal;
    if (!proposal || proposal.snapshot !== JSON.stringify(moneyCountSnapshot()) || document.getElementById('moneyAdjustmentTarget').valueAsNumber !== proposal.target) return clearMoneyProposal();
    proposal.stock.forEach((entry, i) => {
        document.getElementById('money-count-' + entry.denomination).value = entry.quantity - proposal.removal[i];
    });
    lastMoneyAdjustment = {before: proposal.total, target: proposal.target};
    applyMoneyCounter();
};
window.restoreMoneyCounter = function() {
    const context = window.POS_ACTIVE_CONTEXT || {};
    const scope = [context.id_empresa || 1, context.id_sucursal || 1, context.id_almacen || 1].join('_');
    const key = 'pos_money_counter_v1_' + scope;
    if (moneyCounterStorage.key === key) return;
    moneyCounterStorage.key = key;
    moneyCounterStorage.counts = {};
    try {
        const saved = JSON.parse(localStorage.getItem(key) || '{}');
        if (saved && typeof saved === 'object' && !Array.isArray(saved)) moneyCounterStorage.counts = saved;
    } catch (error) {
        // El contador sigue funcionando si el almacenamiento no está disponible.
    }
    document.querySelectorAll('#moneyCounterModal .money-count').forEach(input => {
        const saved = moneyCounterStorage.counts[input.dataset.denomination];
        const quantity = Number(saved);
        input.value = saved !== undefined && saved !== '' && Number.isSafeInteger(quantity) && quantity >= 0 && quantity <= Number(input.max) ? String(quantity) : '';
    });
};

// Se alternan los modales para conservar el foco y el fondo de Bootstrap.
window.openMoneyCounter = function() {
    const closeElement = document.getElementById('closeRegisterModal');
    closeElement.addEventListener('hidden.bs.modal', () => {
        updateMoneyCounter();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('moneyCounterModal')).show();
    }, {once: true});
    bootstrap.Modal.getOrCreateInstance(closeElement).hide();
};

window.updateMoneyCounter = function() {
    restoreMoneyCounter();
    let total = 0;
    let valid = true;
    document.querySelectorAll('#moneyCounterModal .money-count').forEach(input => {
        const quantity = input.value === '' ? 0 : input.valueAsNumber;
        const rowValid = input.validity.valid && Number.isSafeInteger(quantity) && quantity >= 0;
        if (rowValid) moneyCounterStorage.counts[input.dataset.denomination] = input.value;
        const subtotal = rowValid ? quantity * Number(input.dataset.denomination) : 0;
        valid = valid && rowValid;
        input.classList.toggle('is-invalid', !rowValid);
        document.getElementById('money-subtotal-' + input.dataset.denomination).textContent = '$' + subtotal.toFixed(2);
        total += subtotal;
    });
    try {
        localStorage.setItem(moneyCounterStorage.key, JSON.stringify(moneyCounterStorage.counts));
    } catch (error) {
        // No interrumpir el cierre si el navegador bloquea o llena el almacenamiento.
    }
    valid = valid && Number.isSafeInteger(total) && total <= 9999999999.99;
    document.getElementById('moneyCounterTotal').textContent = '$' + total.toFixed(2);
    document.getElementById('moneyCounterError').hidden = valid;
    document.getElementById('applyMoneyCounter').disabled = !valid;
    updateMoneySummary(valid ? total : null);
    const proposedSnapshot = moneyAdjustmentProposal?.snapshot || moneyAdjustmentSearchSnapshot;
    if (proposedSnapshot && proposedSnapshot !== JSON.stringify(moneyCountSnapshot())) clearMoneyProposal();
    return valid ? total : null;
};

window.updateMoneySummary = function(total) {
    const lines = ['DESGLOSE DE BILLETES (CUP)'];
    const date = document.getElementById('closeDateDisplay').textContent.trim();
    if (date && date !== '...') lines.push('Fecha contable: ' + date);
    if (typeof currentCashier !== 'undefined' && currentCashier) lines.push('Cajero: ' + currentCashier);
    lines.push('');
    let count = 0;
    if (total !== null) {
        document.querySelectorAll('#moneyCounterModal .money-count').forEach(input => {
            const quantity = input.valueAsNumber || 0;
            if (quantity <= 0) return;
            const denomination = Number(input.dataset.denomination);
            lines.push('$' + denomination + ' x ' + quantity + ' = $' + (denomination * quantity).toFixed(2));
            count += quantity;
        });
        if (count === 0) lines.push('Sin billetes contados.');
        lines.push('', 'Cantidad de billetes: ' + count, 'TOTAL: $' + total.toFixed(2) + ' CUP');
    }
    const text = total === null ? 'Corrige las cantidades para generar el resumen.' : lines.join('\n');
    document.getElementById('moneyCounterSummaryText').value = text;
    document.getElementById('copy-money-summary').disabled = total === null;
    document.getElementById('download-money-summary').disabled = total === null;
    const share = document.getElementById('share-money-summary');
    share.disabled = total === null;
    document.getElementById('send-money-whatsapp').disabled = total === null || moneyWhatsappSending;
    document.getElementById('moneyCounterSummaryStatus').textContent = '';
};

window.toggleMoneySummary = function() {
    updateMoneyCounter();
    const summary = document.getElementById('moneyCounterSummary');
    summary.hidden = !summary.hidden;
    document.getElementById('show-money-summary').setAttribute('aria-expanded', String(!summary.hidden));
    if (!summary.hidden) summary.scrollIntoView({block: 'nearest', behavior: 'smooth'});
};

let moneyWhatsappSending = false;
window.openMoneyWhatsapp = async function() {
    if (updateMoneyCounter() === null) return;
    const panel = document.getElementById('moneyWhatsappPanel');
    panel.hidden = !panel.hidden;
    document.getElementById('share-money-summary').setAttribute('aria-expanded', String(!panel.hidden));
    if (panel.hidden) return;
    panel.scrollIntoView({block: 'nearest', behavior: 'smooth'});
    const status = document.getElementById('moneyWhatsappStatus');
    status.textContent = 'Cargando contactos...';
    try {
        const response = await fetch('whatsapp_contacts.php', {cache: 'no-store', credentials: 'same-origin'});
        const data = await response.json();
        if (!response.ok || !Array.isArray(data.contactos)) throw new Error('No se pudieron cargar los contactos. Puedes introducir el número.');
        const select = document.getElementById('moneyWhatsappContact');
        const selected = select.value;
        select.replaceChildren(new Option('Selecciona un contacto...', ''));
        data.contactos.forEach(contact => {
            const phone = String(contact.whatsapp || '');
            if (phone) select.add(new Option(String(contact.nombre || 'Cliente') + ' (' + phone + ')', phone));
        });
        select.value = selected;
        status.textContent = '';
    } catch (error) {
        status.textContent = error.message || 'No se pudieron cargar los contactos. Puedes introducir el número.';
    }
};

window.sendMoneyWhatsapp = async function() {
    if (moneyWhatsappSending || updateMoneyCounter() === null) return;
    const status = document.getElementById('moneyWhatsappStatus');
    const phone = document.getElementById('moneyWhatsappPhone').value.trim();
    if (!/^\+?[\d\s()-]+$/.test(phone) || !/^\d{8,15}$/.test(phone.replace(/\D/g, ''))) {
        status.textContent = 'Introduce un número válido con código de país.';
        return;
    }
    const message = document.getElementById('moneyCounterSummaryText').value;
    moneyWhatsappSending = true;
    document.getElementById('send-money-whatsapp').disabled = true;
    status.textContent = 'Enviando resumen...';
    try {
        const response = await fetch('pos_money_whatsapp.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: (window.posJsonHeaders ? window.posJsonHeaders() : {'Content-Type': 'application/json'}),
            body: JSON.stringify({whatsapp: phone, mensaje: message})
        });
        const data = await response.json();
        if (!response.ok || data.status !== 'success') throw new Error(data.msg || 'No se pudo enviar el resumen.');
        status.textContent = data.msg;
        if (data.job_id) {
            for (let attempt = 0; attempt < 30; attempt++) {
                await new Promise(resolve => setTimeout(resolve, 2000));
                const check = await fetch('pos_money_whatsapp.php', {
                    method: 'POST', credentials: 'same-origin',
                    headers: (window.posJsonHeaders ? window.posJsonHeaders() : {'Content-Type': 'application/json'}),
                    body: JSON.stringify({action: 'status', job_id: data.job_id})
                });
                const result = await check.json();
                if (!check.ok || result.status !== 'success') throw new Error(result.msg || 'No se pudo consultar el envío.');
                status.textContent = result.msg;
                if (result.delivery === 'error') throw new Error(result.msg);
                if (result.delivery === 'sent') return;
            }
            status.textContent = 'El envío sigue pendiente de confirmación. No reenvíes todavía para evitar duplicados.';
        }
    } catch (error) {
        status.textContent = error.message || 'No se pudo enviar el resumen.';
    } finally {
        moneyWhatsappSending = false;
        document.getElementById('send-money-whatsapp').disabled = document.getElementById('applyMoneyCounter').disabled;
    }
};

window.copyMoneySummary = async function() {
    if (updateMoneyCounter() === null) return;
    const field = document.getElementById('moneyCounterSummaryText');
    const status = document.getElementById('moneyCounterSummaryStatus');
    try {
        await navigator.clipboard.writeText(field.value);
        status.textContent = 'Resumen copiado.';
    } catch (error) {
        field.focus();
        field.select();
        status.textContent = 'Selecciona y copia el texto del resumen.';
    }
};

window.downloadMoneySummary = function() {
    if (updateMoneyCounter() === null) return;
    const blob = new Blob([document.getElementById('moneyCounterSummaryText').value], {type: 'text/plain;charset=utf-8'});
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'desglose-billetes.txt';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
};

window.importMoneySummary = async function(input) {
    const file = input.files && input.files[0];
    if (!file) return;
    const status = document.getElementById('moneyCounterImportStatus');
    try {
        if (file.size > 20000) throw new Error('El TXT supera el tamaño permitido (20 KB).');
        const lines = (await file.text()).replace(/^\uFEFF/, '').split(/\r?\n/).map(line => line.trim()).filter(Boolean);
        if (lines.shift() !== 'DESGLOSE DE BILLETES (CUP)') throw new Error('El archivo no tiene el formato del desglose exportado.');
        const counts = {};
        let total = 0, count = 0, expectedTotal = null, expectedCount = null;
        for (const line of lines) {
            if (/^(Fecha contable|Cajero):/.test(line)) continue;
            if (line === 'Sin billetes contados.') continue;
            let match = line.match(/^\$(\d+) x (\d+) = \$(\d+\.\d{2})$/);
            if (match) {
                const denomination = Number(match[1]), quantity = Number(match[2]);
                const field = document.getElementById('money-count-' + denomination);
                if (!field || Object.hasOwn(counts, denomination) || !Number.isSafeInteger(quantity) || quantity > Number(field.max)) throw new Error('Hay billetes o cantidades inválidas o repetidas.');
                const subtotal = denomination * quantity;
                if (subtotal.toFixed(2) !== match[3]) throw new Error('Un subtotal no coincide con la cantidad de billetes.');
                counts[denomination] = quantity;
                total += subtotal;
                count += quantity;
                continue;
            }
            match = line.match(/^Cantidad de billetes: (\d+)$/);
            if (match && expectedCount === null) { expectedCount = Number(match[1]); continue; }
            match = line.match(/^TOTAL: \$(\d+\.\d{2}) CUP$/);
            if (match && expectedTotal === null) { expectedTotal = match[1]; continue; }
            throw new Error('El archivo contiene una línea con formato inválido.');
        }
        if (expectedCount !== count || expectedTotal !== total.toFixed(2) || total > 9999999999.99) throw new Error('El total o la cantidad de billetes no coincide con el desglose.');
        restoreMoneyCounter();
        document.querySelectorAll('#moneyCounterModal .money-count').forEach(field => {
            field.value = counts[field.dataset.denomination] || '';
        });
        updateMoneyCounter();
        status.textContent = 'Desglose importado. Total: $' + total.toFixed(2) + ' CUP. Pulsa «Usar total» para llevarlo al cierre.';
    } catch (error) {
        status.textContent = error.message || 'No se pudo importar el TXT.';
    } finally {
        input.value = '';
    }
};

window.changeMoneyCount = function(denomination, change) {
    restoreMoneyCounter();
    const input = document.getElementById('money-count-' + denomination);
    const quantity = Number.isFinite(input.valueAsNumber) ? Math.trunc(input.valueAsNumber) : 0;
    input.value = Math.min(Number(input.max), Math.max(0, quantity + change));
    updateMoneyCounter();
};

window.resetMoneyCounter = function() {
    restoreMoneyCounter();
    document.querySelectorAll('#moneyCounterModal .money-count').forEach(input => { input.value = ''; });
    updateMoneyCounter();
};

window.applyMoneyCounter = function() {
    const total = updateMoneyCounter();
    if (total === null) return;
    document.getElementById('final-cash').value = total.toFixed(2);
    updateCloseDifference();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('moneyCounterModal')).hide();
};

document.getElementById('moneyCounterModal').addEventListener('shown.bs.modal', () => {
    document.getElementById('money-count-20000').focus();
});
document.getElementById('moneyCounterModal').addEventListener('hidden.bs.modal', () => {
    const closeElement = document.getElementById('closeRegisterModal');
    closeElement.addEventListener('shown.bs.modal', () => document.getElementById('open-money-counter').focus(), {once: true});
    bootstrap.Modal.getOrCreateInstance(closeElement).show();
});

window.handleCashPermissionError = async function(res, retryFn, fallbackMessage) {
    const msg = String(res?.msg || res?.message || fallbackMessage || 'Inicio de sesion requerido');
    const needsAuth = /sesion requerida|sesion invalida|no autenticado|no autorizado|csrf/i.test(msg);
    if (!needsAuth) return false;

    if (typeof showToast === 'function') showToast(msg, 'warning');

    const openModal = bootstrap.Modal.getInstance(document.getElementById('cashModal'));
    if (openModal) openModal.hide();
    const closeModal = bootstrap.Modal.getInstance(document.getElementById('closeRegisterModal'));
    if (closeModal) closeModal.hide();

    if (typeof openSessionLoginModal === 'function') {
        openSessionLoginModal(msg, retryFn);
        return true;
    }

    if (typeof pinEntryMode !== 'undefined') pinEntryMode = 'overlay';
    if (typeof enteredPin !== 'undefined') enteredPin = '';
    if (typeof updatePinDisplay === 'function') updatePinDisplay();
    const overlay = document.getElementById('pinOverlay');
    if (overlay) overlay.style.display = 'flex';
    return true;
};

window.showOpenCashModal = function() {
    const body = document.getElementById('cashModalBody');
    const today = new Date().toISOString().split('T')[0];
    
    body.innerHTML = `
        <div class="text-center mb-3">
            <i class="fas fa-user-circle fa-3x text-success mb-2"></i>
            <h5 class="fw-bold">¡Hola, ${escHtml(currentCashier)}!</h5>
            <p class="text-muted small">Inicia tu turno de trabajo</p>
        </div>
        <div class="mb-3">
            <label class="form-label small fw-bold">Fecha Contable</label>
            <input type="date" id="startOpenDate" class="form-control" value="${today}">
        </div>
        <div class="mb-3">
            <label class="form-label small fw-bold">Monto Inicial en Caja</label>
            <div class="input-group">
                <span class="input-group-text">$</span>
                <input type="number" id="startAmount" class="form-control fw-bold" placeholder="0.00" value="0">
            </div>
        </div>
        <button onclick="doOpen()" class="btn btn-success w-100 py-2 fw-bold">
            <i class="fas fa-lock-open me-2"></i> ABRIR TURNO
        </button>
    `;
    new bootstrap.Modal(document.getElementById('cashModal')).show();
};

window.doOpen = async function(usarExistente = false) {
    const m = document.getElementById('startAmount').value;
    const f = document.getElementById('startOpenDate').value;
    
    if(!f) return alert("Seleccione la fecha contable");

    try {
        const resp = await fetch('pos_cash.php?action=open', {
            method: 'POST', 
            headers: (window.posJsonHeaders ? window.posJsonHeaders() : {'Content-Type': 'application/json'}),
            body: JSON.stringify({
                monto: m, 
                fecha: f,
                cajero: currentCashier,
                usar_existente: usarExistente
            })
        });
        const res = await resp.json();
        
        if(res.status === 'success') {
            bootstrap.Modal.getInstance(document.getElementById('cashModal')).hide();
            checkCashStatusSilent(); 
            if(typeof Synth !== 'undefined') Synth.openCash();
            showToast(res.reused ? "Caja existente activada" : "Turno abierto correctamente");
        } else if(res.status === 'already_open') {
            const sesion = res.data || {};
            const detalle = `Caja #${sesion.id || ''} abierta desde ${sesion.fecha_apertura || 'fecha no disponible'} por ${sesion.nombre_cajero || 'otro cajero'}.`;
            if (confirm(`${detalle}\n\nYa existe una sesion abierta para esta sucursal y almacen. ¿Continuar usando esa caja?`)) {
                await window.doOpen(true);
            }
        } else {
            if (await handleCashPermissionError(res, () => { window.showOpenCashModal(); setTimeout(() => { const amt=document.getElementById('startAmount'); const dt=document.getElementById('startOpenDate'); if(amt) amt.value = m; if(dt) dt.value = f; doOpen(); }, 120); }, 'Inicio de sesion requerido para abrir caja.')) {
                return;
            }
            alert("Error: " + res.msg);
        }
    } catch(e){ 
        console.error(e);
        alert('Error de conexión al abrir caja'); 
    }
};
window.checkCashRegister = async function() {
    if(!cashOpen) { if(typeof showOpenCashModal === 'function') showOpenCashModal(); return; }
    const modal = new bootstrap.Modal(document.getElementById('closeRegisterModal'));
    try {
        const r=await fetch('pos_cash.php?action=status'); const d=await r.json();
        if(d.status==='open') {
            document.getElementById('closeDateDisplay').innerText = d.data.fecha_contable;
            let tot=0, c=0, tr=0, tj=0;
            
            // RECTIFICACIÓN: Usar el desglose real enviado por el servidor
            if(d.ventas) {
                d.ventas.forEach(v => {
                    const m = parseFloat(v.total) || 0;
                    const mp = (v.metodo_pago || '').toLowerCase();
                    
                    if (mp.includes('efectivo')) c += m;
                    else if (mp.includes('transferencia')) tr += m;
                    else if (mp.includes('tarjeta') || mp.includes('gasto')) tj += m;
                    // Los métodos desconocidos no representan necesariamente efectivo.
                    
                    tot += m;
                });
            }
            
            const fondo = parseFloat(d.data.monto_inicial||0); 
            theoreticalTotal = fondo + c;
            
            document.getElementById('sysCash').innerText = '$'+c.toFixed(2); 
            document.getElementById('sysTransfer').innerText = '$'+tr.toFixed(2); 
            document.getElementById('sysCard').innerText = '$'+tj.toFixed(2); 
            document.getElementById('summaryTotalSales').innerText = '$'+tot.toFixed(2); 
            document.getElementById('summaryInitialFund').innerText = '$'+fondo.toFixed(2); 
            document.getElementById('summaryTheoreticalTotal').innerText = '$'+theoreticalTotal.toFixed(2);
            
            document.getElementById('final-cash').value = ''; 
            lastMoneyAdjustment = null;
            document.getElementById('cashAdjustmentDisplay').hidden = true;
            updateMoneyCounter();
            document.getElementById('diffDisplay').innerText = 'Diferencia: $0.00';
            modal.show();
        }
    } catch(e){ console.error("Error al verificar caja:", e); }
};
window.updateCloseDifference = function() {
    const r = parseFloat(document.getElementById('final-cash').value) || 0;
    const d = r - theoreticalTotal;
    const el = document.getElementById('diffDisplay');
    el.innerText = 'Diferencia: $' + d.toFixed(2);
    el.className = 'text-end fw-bold ' + (d < 0 ? 'text-danger' : (d > 0 ? 'text-success' : 'text-muted'));
    const adjustment = document.getElementById('cashAdjustmentDisplay');
    adjustment.hidden = !lastMoneyAdjustment || r !== lastMoneyAdjustment.target;
    adjustment.textContent = adjustment.hidden ? '' : 'Retirado: $' + (lastMoneyAdjustment.before - r).toFixed(2) + ' (antes: $' + lastMoneyAdjustment.before.toFixed(2) + ')';
};
window.validateAndCloseCash = async function() { const r=parseFloat(document.getElementById('final-cash').value); const n=document.getElementById('close-note').value; if(isNaN(r)) return alert("Ingrese efectivo"); if(!confirm('Cerrar?')) return; try{ const resp=await fetch('pos_cash.php?action=close',{method:'POST',headers:(window.posJsonHeaders ? window.posJsonHeaders() : {'Content-Type':'application/json'}),body:JSON.stringify({id:cashId,sistema:theoreticalTotal,real:r,nota:n})}); const res=await resp.json(); if(res.status==='success'){ bootstrap.Modal.getInstance(document.getElementById('closeRegisterModal')).hide(); Synth.closeCash(); checkCashStatusSilent(); showToast('Cerrado','success'); setTimeout(()=>location.reload(),1500); } else if (await handleCashPermissionError(res, () => { const input=document.getElementById('final-cash'); const note=document.getElementById('close-note'); const cachedR = input ? input.value : ''; const cachedN = note ? note.value : ''; const closeM = bootstrap.Modal.getOrCreateInstance(document.getElementById('closeRegisterModal')); closeM.show(); setTimeout(() => { if(input) input.value = cachedR; if(note) note.value = cachedN; validateAndCloseCash(); }, 120); }, 'Inicio de sesion requerido para cerrar caja.')) { return; } else alert(res.msg); } catch(e){ alert("Error"); } };
</script>
