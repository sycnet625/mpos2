<?php
// ARCHIVO: menu_master.php
// Menú Flotante v3.0 - FEATURE: Categorías Colapsables & Expand All

global $config, $currentConfig;
require_once __DIR__ . '/pos_security.php';
require_once __DIR__ . '/red_local.php';
require_once __DIR__ . '/lan_mode_badge.php';
$menuLanActivo = palweb_solo_lan();
if (session_status() === PHP_SESSION_ACTIVE) {
    $menuCsrfToken = pos_security_ensure_csrf_token();
} elseif (!headers_sent()) {
    pos_security_bootstrap_session();
    $menuCsrfToken = pos_security_ensure_csrf_token();
} else {
    $menuCsrfToken = is_string($_SESSION['pos_csrf_token'] ?? null) ? $_SESSION['pos_csrf_token'] : '';
}
echo '<script>window.PW_CSRF_TOKEN=' . json_encode($menuCsrfToken) . ';</script>';
$menuNombreUsuario = (string)($_SESSION['cajero'] ?? $_SESSION['admin_user_name'] ?? $_SESSION['user_name'] ?? 'Admin');
?>
<style>
    #pwReportBusy { position: fixed; inset: 0; z-index: 20000; display: grid; place-items: center; padding: 1rem; background: rgba(15, 23, 42, .62); backdrop-filter: blur(3px); }
    #pwReportBusy .pw-report-card { width: min(420px, 100%); padding: 1.5rem; border-radius: 16px; background: #fff; color: #172033; box-shadow: 0 20px 70px rgba(0,0,0,.3); text-align: center; }
    #pwReportBusy .pw-report-track { height: 10px; margin: 1.1rem 0 .75rem; overflow: hidden; border-radius: 99px; background: #e8edf5; }
    #pwReportBusy .pw-report-bar { width: 38%; height: 100%; border-radius: inherit; background: linear-gradient(90deg,#2563eb,#38bdf8); animation: pw-report-progress 1.15s ease-in-out infinite alternate; }
    @keyframes pw-report-progress { from { transform: translateX(-15%); } to { transform: translateX(175%); } }
    @media (prefers-reduced-motion: reduce) { #pwReportBusy .pw-report-bar { animation-duration: 3s; } }
</style>
<script>
(function () {
    'use strict';
    const reportFiles = new Set(['/sales_history.php', '/profit.php']);
    let visible = false;
    let elapsedTimer = null;
    function showReportBusy(path) {
        if (visible) return;
        visible = true;
        const title = path === '/profit.php' ? 'Análisis de rentabilidad' : 'Historial de ventas';
        const overlay = document.createElement('div');
        overlay.id = 'pwReportBusy';
        overlay.setAttribute('role', 'status');
        overlay.setAttribute('aria-live', 'polite');
        overlay.innerHTML = '<div class="pw-report-card"><div style="font-size:1.6rem;color:#2563eb"><i class="fas fa-chart-line" aria-hidden="true"></i></div>'
            + '<h2 style="font-size:1.15rem;margin:.45rem 0">Calculando ' + title + '</h2>'
            + '<p style="margin:0;color:#526078">' + (path === '/profit.php'
                ? 'El servidor agrega ventas, costos y tendencias de los últimos 30 días.'
                : 'El servidor consulta sesiones, ventas, costos e inventario del periodo.') + '</p>'
            + '<div class="pw-report-track" aria-hidden="true"><div class="pw-report-bar"></div></div>'
            + '<div style="font-size:.85rem;color:#526078">Tiempo transcurrido: <span id="pwReportElapsed">0 s</span></div>'
            + '<div style="font-size:.75rem;color:#718096;margin-top:.45rem">La barra indica actividad; no es un porcentaje exacto.</div></div>';
        document.body.appendChild(overlay);
        const startedAt = Date.now();
        elapsedTimer = window.setInterval(function () {
            const counter = document.getElementById('pwReportElapsed');
            if (counter) counter.textContent = Math.floor((Date.now() - startedAt) / 1000) + ' s';
        }, 1000);
    }
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        if (elapsedTimer !== null) window.clearInterval(elapsedTimer);
        document.getElementById('pwReportBusy')?.remove();
        elapsedTimer = null;
        visible = false;
    });
    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || (link.target && link.target !== '_self')) return;
        let target;
        try { target = new URL(link.href, window.location.href); } catch (_) { return; }
        if (target.origin !== window.location.origin || !reportFiles.has(target.pathname)) return;
        event.preventDefault();
        showReportBusy(target.pathname);
        window.setTimeout(function () { window.location.assign(target.href); }, 60);
    });
    document.addEventListener('submit', function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || (form.method || 'get').toLowerCase() !== 'get') return;
        const current = window.location.pathname;
        if (!reportFiles.has(current) || form.dataset.reportProgressSubmitted === '1') return;
        event.preventDefault();
        form.dataset.reportProgressSubmitted = '1';
        showReportBusy(current);
        window.setTimeout(function () { form.submit(); }, 60);
    });
})();
</script>
<?php
$_c = $config ?? $currentConfig ?? [];
$menuSystemName = trim((string)($_c['marca_sistema_nombre'] ?? 'PalWeb POS Marinero')) ?: 'PalWeb POS Marinero';
$menuSystemLogo = trim((string)($_c['marca_sistema_logo'] ?? ''));
if (preg_match('~^/?assets/img/[^/?#]+(?:[?#].*)?$~', $menuSystemLogo)) {
    $logoPath = parse_url($menuSystemLogo, PHP_URL_PATH);
    if (!is_file(__DIR__ . '/' . ltrim($logoPath, '/'))) {
        $menuSystemLogo = '';
    }
}

// --- DEFINICIÓN DE ENLACES ---
$menuCategories = [
    // --- NUEVO: CHAT DE SOPORTE ---
    "💬 Atención al Cliente" => [
        ["icon" => "fa-comments", "name" => "Chat en Vivo", "url" => "#", "onclick" => "openAdminChat()", "id" => "pwChatLink"],
        ["icon" => "fa-robot", "name" => "WhatsApp BOT", "url" => "pos_bot.php"],
        ["icon" => "fa-facebook", "name" => "Facebook BOT", "url" => "fb_bot.php"],
        ["icon" => "fa-sync", "name" => "SYNC GUI", "url" => "sync_panel.php"],

    ],
    "🛒 POS & Venta" => [
        ["icon" => "fa-desktop", "name" => "Terminal POS", "url" => "pos.php"],
        ["icon" => "fa-store", "name" => "Tienda Online", "url" => "shop.php"],
        ["icon" => "fa-calendar-check", "name" => "Reservas", "url" => "reservas.php"],
        ["icon" => "fa-utensils", "name" => "Pantalla Cocina", "url" => "kds.php"],
        ["icon" => "fa-user-plus", "name" => "Clientes CRM", "url" => "crm_clients.php"],
        
        
    ],
    "✨ Compras" => [
        ["icon" => "fa-truck-loading", "name" => "Entrada / Compra", "url" => "pos_purchases.php"],
        ["icon" => "fa-truck", "name" => "Proveedores", "url" => "proveedores.php"],
        ["icon" => "fa-file-excel", "name" => "Importar Compras Excel", "url" => "pos_import_compras_excel.php"],
        ["icon" => "fa-exchange-alt", "name" => "Transferencias", "url" => "branch_transfers.php"],
        ["icon" => "fa-trash-alt", "name" => "Mermas", "url" => "pos_shrinkage.php"],

    ],
    "📦 Inventario" => [
        ["icon" => "fa-boxes", "name" => "Catálogo & Stock", "url" => "products_table.php"],
        ["icon" => "fa-plus-square", "name" => "Nuevo Producto", "url" => "pos_newprod.php"],
        ["icon" => "fa-file-import", "name" => "Importar Excel", "url" => "pos_import.php"],
        ["icon" => "fa-file-export", "name" => "Exportar Datos", "url" => "pos_export.php"],
        ["icon" => "fa-pencil-square", "name" => "Editor WEB", "url" => "web_manager.php"],
        
    ],
    "🏭 Producción" => [
        ["icon" => "fa-cog", "name" => "Producción", "url" => "pos_production.php"],
        ["icon" => "fa-blender", "name" => "Importar Recetas (Excel)", "url" => "importar_recetas_palweb_ok.php"],
    ],
    "💰 Finanzas" => [
        ["icon" => "fa-chart-pie", "name" => "BI & Finanzas", "url" => "profit_analysis.php"],
        ["icon" => "fa-money-bill-wave", "name" => "Flujo de Caja", "url" => "cash_flow.php"],
        ["icon" => "fa-file-invoice-dollar", "name" => "Gastos", "url" => "pos_expenses.php"],
        ["icon" => "fa-file-invoice", "name" => "Facturas", "url" => "invoices.php"],
        ["icon" => "fa-money-bill-wave", "name" => "Contabilidad", "url" => "pos_accounting.php"],
        ["icon" => "fa-coins", "name" => "Libro Diario", "url" => "accounting_journal.php"],
        ["icon" => "fa-landmark", "name" => "Tributos ONAT", "url" => "onat_taxes.php"],
    ],
    "📊 Reportes" => [
        ["icon" => "fa-robot", "name" => "Asistente IA", "url" => "pos_ai.php"],
        ["icon" => "fa-file-invoice-dollar", "name" => "Cierre de Negocio", "url" => "business_closure_report.php"],
        ["icon" => "fa-chart-line", "name" => "Dashboard", "url" => "dashboard.php"],
        ["icon" => "fa-history", "name" => "Historial Ventas", "url" => "sales_history.php"],
        ["icon" => "fa-balance-scale", "name" => "Reporte IPV (Kardex)", "url" => "reporte_ipv.php"],
        ["icon" => "fa-cash-register", "name" => "Cortes de Caja", "url" => "reportes_caja.php"],
        ["icon" => "fa-layer-group", "name" => "Reporte Multi-Sesión", "url" => "reportes_caja_multi.php"],
        ["icon" => "fa-truck", "name" => "Ventas por Proveedor", "url" => "informe_ventas_proveedores.php"],
        ["icon" => "fa-code-branch", "name" => "Dividir Sesión de Caja", "url" => "caja_dividir.php"],
        ["icon" => "fa-chart-pie", "name" => "Análisis Ganancia", "url" => "profit_analysis.php"],
        ["icon" => "fa-chart-bar", "name" => "Análisis Diario", "url" => "profit.php"],
    ],
    "⚙️ Administración" => [
        ["icon" => "fa-cogs", "name" => "Configuración", "url" => "pos_config2.php"],
        ["icon" => "fa-radiation-alt", "name" => "Vaciar Módulos", "url" => "pos_data_wipe.php"],
        ["icon" => "fa-tools", "name" => "Mantenimiento BD", "url" => "pos_admin.php"],
        ["icon" => "fa-server", "name" => "Migración Espejo", "url" => "admin_migracion.php"],
        ["icon" => "fa-heartbeat", "name" => "Estado Salud", "url" => "pos_health.php"],
        ["icon" => "fa-sign-out-alt", "name" => "Cerrar Sesión", "url" => "logout.php"],
    ],
    "🧮 Herramientas" => [
        ["icon" => "fa-calculator", "name" => "Convertir Unidades", "url" => "#", "onclick" => "openUnitConverter()"],
        ["icon" => "fa-search-plus", "name" => "Buscador Inteligente", "url" => "image_smart_hunter.php"],
        ["icon" => "fa-clock", "name" => "Reloj LCD", "url" => "clock.php"],
        ["icon" => "fa-calendar-alt", "name" => "Almanaque", "url" => "almanaque.php"],
    ],
    "🎨 Temas / Skins" => [
        ["icon" => "fa-sun", "name" => "Claro (Original)", "url" => "#", "onclick" => "setTheme('light')"],
        ["icon" => "fa-moon", "name" => "Oscuro", "url" => "#", "onclick" => "setTheme('dark')"],
        ["icon" => "fa-briefcase", "name" => "BizLand Pro", "url" => "#", "onclick" => "setTheme('bizland')"],
        ["icon" => "fa-tint", "name" => "Azul Ocean", "url" => "#", "onclick" => "setTheme('blue')"],
        ["icon" => "fa-gem", "name" => "Modern Violet", "url" => "#", "onclick" => "setTheme('modern')"],
        ["icon" => "fa-industry", "name" => "Scada (Industrial)", "url" => "#", "onclick" => "setTheme('scada')"],
        ["icon" => "fa-leaf", "name" => "Flatly (Turquesa)", "url" => "#", "onclick" => "setTheme('flatly')"],
        ["icon" => "fa-mask", "name" => "Darkly (Elegante)", "url" => "#", "onclick" => "setTheme('darkly')"],
        ["icon" => "fa-robot", "name" => "Cyborg (Retro)", "url" => "#", "onclick" => "setTheme('cyborg')"],
    ]
];
?>

<?php require_once __DIR__ . '/theme.php'; ?>
<?php if (!defined('DISABLE_MENU_MASTER') || $menuLanActivo): ?>
<style>
    /* Estilos del Menú Flotante */
    @media print { #palweb-float-nav { display: none !important; } }

    #palweb-float-nav {
        position: fixed; bottom: 20px; right: 20px; z-index: 9999;
        font-family: 'Segoe UI', system-ui, sans-serif;
    }

    .pw-float-btn {
        width: 40px; height: 40px;
        background: var(--primary-color, #0d6efd);
        color: white; border-radius: 50%;
        display: flex; align-items: center; justify-content: center;
        font-size: 24px; box-shadow: 0 4px 15px rgba(0,0,0,0.3);
        cursor: grab; transition: transform 0.2s; border: 2px solid white;
        position: relative;
    }
    .pw-float-btn:active { cursor: grabbing; transform: scale(0.95); }

    .pw-menu-content {
        position: absolute; bottom: 75px; right: 0;
        width: 260px;
        background: var(--bg-card, #ffffff);
        border-radius: 12px;
        box-shadow: 0 5px 25px rgba(0,0,0,0.25);
        padding: 10px;
        display: none; flex-direction: column;
        max-height: 80vh; overflow-y: auto;
        border: 1px solid var(--border-color, #e0e0e0);
    }
    .pw-menu-content.active { display: flex; animation: pw-pop-in 0.2s ease-out; }

    @keyframes pw-pop-in {
        from { opacity: 0; transform: translateY(10px); }
        to { opacity: 1; transform: translateY(0); }
    }

    /* Modificación Categoría Colapsable */
    .pw-cat-container { border-bottom: 1px solid var(--border-color, #f0f0f0); }

    .pw-cat-title {
        font-size: 11px; text-transform: uppercase; color: var(--text-muted, #6c757d);
        font-weight: 800; padding: 10px 10px;
        cursor: pointer; display: flex; justify-content: space-between; align-items: center;
        transition: background 0.2s;
        user-select: none;
    }
    .pw-cat-title:hover { background: var(--border-color, #f8f9fa); }
    .pw-cat-title i.chevron { transition: transform 0.3s; font-size: 9px; }
    
    .pw-cat-content { display: none; padding-bottom: 5px; }
    .pw-cat-container.open .pw-cat-content { display: block; }
    .pw-cat-container.open i.chevron { transform: rotate(180deg); }

    .pw-link {
        display: flex; align-items: center; padding: 8px 12px;
        color: var(--text-main, #333); text-decoration: none !important;
        border-radius: 6px; font-size: 14px; cursor: pointer;
        position: relative;
    }
    .pw-link:hover {
        background-color: var(--border-color, #f1f5f9);
        color: var(--primary-color, #0d6efd);
    }
    .pw-link i { width: 25px; text-align: center; margin-right: 8px; opacity: 0.8; }

    /* Botón Expandir Todo */
    .pw-expand-all-btn {
        font-size: 10px; border: none; background: none; 
        color: var(--primary-color, #0d6efd); cursor: pointer;
        padding: 2px 8px; text-decoration: underline; opacity: 0.8;
    }
    .pw-expand-all-btn:hover { opacity: 1; }

    /* ESTILOS DE NOTIFICACIÓN Y CHAT */
    @keyframes blink-urgent {
        0% { box-shadow: 0 0 0 0 rgba(220, 53, 69, 0.7); transform: scale(1); }
        50% { box-shadow: 0 0 0 10px rgba(220, 53, 69, 0); transform: scale(1.1); }
        100% { box-shadow: 0 0 0 0 rgba(220, 53, 69, 0); transform: scale(1); }
    }

    .pw-btn-alert {
        animation: blink-urgent 1.5s infinite !important;
        background-color: #dc3545 !important;
        border-color: #dc3545 !important;
    }

    /* Badges Rojos */
    .pw-badge-float {
        position: absolute; top: -5px; right: -5px;
        background: #dc3545; color: white;
        width: 18px; height: 18px; border-radius: 50%;
        font-size: 10px; font-weight: bold;
        display: none; align-items: center; justify-content: center;
        border: 2px solid white;
    }
    .pw-badge-inline {
        background: #dc3545; color: white;
        padding: 2px 6px; border-radius: 10px;
        font-size: 10px; font-weight: bold;
        margin-left: auto; display: none;
    }

    /* MODAL DE CHAT ADMIN (Vanilla CSS) */
    .admin-chat-overlay {
        position: fixed; top: 0; left: 0; width: 100%; height: 100%;
        background: rgba(0,0,0,0.5); z-index: 10000;
        display: none; justify-content: center; align-items: center;
    }
    .admin-chat-box {
        width: 90%; max-width: 900px; height: 80vh;
        background: white; border-radius: 8px;
        display: flex; overflow: hidden;
        box-shadow: 0 10px 30px rgba(0,0,0,0.3);
        font-family: 'Segoe UI', system-ui, sans-serif;
    }
    .chat-list-p { width: 30%; background: #f8f9fa; border-right: 1px solid #ddd; display: flex; flex-direction: column; }
    .chat-view-p { width: 70%; display: flex; flex-direction: column; background: #fff; }
    
    .cl-head { padding: 15px; background: #212529; color: white; font-weight: bold; display: flex; justify-content: space-between; align-items: center; }
    .cl-body { flex: 1; overflow-y: auto; }
    .cl-item { padding: 15px; border-bottom: 1px solid #eee; cursor: pointer; position: relative; }
    .cl-item:hover, .cl-item.active { background: #e9ecef; }
    .cl-badge { position: absolute; top: 10px; right: 10px; background: #dc3545; color: white; font-size: 10px; padding: 2px 6px; border-radius: 10px; }
    
    .cv-head { padding: 10px 15px; border-bottom: 1px solid #eee; background: #f8f9fa; font-weight: bold; display: flex; justify-content: space-between; align-items: center; }
    .cv-main { flex: 1; padding: 20px; overflow-y: auto; display: flex; flex-direction: column; gap: 10px; background: #fff; }
    .cv-foot { padding: 15px; border-top: 1px solid #eee; display: flex; gap: 10px; background: #f8f9fa; }
    
    .chat-bubble { max-width: 75%; padding: 8px 12px; border-radius: 12px; font-size: 14px; word-wrap: break-word; }
    .cb-client { align-self: flex-start; background: #f1f0f0; color: #333; }
    .cb-admin { align-self: flex-end; background: #0d6efd; color: white; }
    
    .btn-close-custom { background: none; border: none; font-size: 1.2rem; cursor: pointer; line-height: 1; color: inherit; opacity: 0.7; }
    .btn-close-custom:hover { opacity: 1; }
    .pw-brand-logo {
        width: 44px; height: 44px; border-radius: 12px; border: 1px solid var(--border-color, #e2e8f0);
        object-fit: contain; background: #fff; padding: 4px; box-shadow: 0 8px 18px rgba(15,23,42,.08);
    }
</style>

<div id="palweb-float-nav">
    <div class="pw-menu-content" id="pwMenuContent">
        <div style="text-align:center; padding-bottom:5px; border-bottom:1px solid var(--border-color); margin-bottom:5px;">
            <?php if ($menuSystemLogo !== ''): ?>
                <div class="mb-2"><img src="<?php echo htmlspecialchars($menuSystemLogo); ?>" alt="<?php echo htmlspecialchars($menuSystemName); ?>" class="pw-brand-logo"></div>
            <?php endif; ?>
            <strong style="color:var(--primary-color);"><?php echo htmlspecialchars($menuSystemName); ?></strong> <small class="text-muted">v3.0</small>
            
            <?php 
            if (!empty($_c['hero_mostrar_usuario'])): ?>
                <div style="font-size: 0.75rem; margin-top: 5px; color: #475569; background: #f1f5f9; padding: 4px; border-radius: 8px;">
                    <i class="fas fa-user-circle"></i> <span data-pos-user-name><?php echo htmlspecialchars($menuNombreUsuario); ?></span>
                </div>
            <?php endif; ?>

            <br>
            <button class="pw-expand-all-btn" onclick="toggleAllCategories(true)">Abrir</button>
            <button class="pw-expand-all-btn" onclick="toggleAllCategories(false)">Cerrar</button>
            <a href="#" class="pw-expand-all-btn text-primary fw-bold" style="text-decoration:none;" onclick="openChangePassModal(event)">
                <i class="fas fa-key"></i> Pass
            </a>
            <a href="logout.php" class="pw-expand-all-btn text-danger fw-bold" style="text-decoration:none;">
                <i class="fas fa-sign-out-alt"></i> Salir (<span data-pos-user-name><?php echo htmlspecialchars($menuNombreUsuario); ?></span>)
            </a>
        </div>
        
        <?php foreach($menuCategories as $catName => $links): ?>
            <div class="pw-cat-container">
                <div class="pw-cat-title" onclick="toggleCategory(this)">
                    <span><?php echo htmlspecialchars($catName); ?></span>
                    <i class="fas fa-chevron-down chevron"></i>
                </div>
                <div class="pw-cat-content">
                    <?php foreach($links as $link): 
                        $onclick = isset($link['onclick']) ? 'onclick="'.$link['onclick'].'"' : '';
                        $idAttr = isset($link['id']) ? 'id="'.$link['id'].'"' : '';
                    ?>
                        <a href="<?php echo $link['url']; ?>" class="pw-link" <?php echo $onclick; ?> <?php echo $idAttr; ?>>
                            <i class="fas <?php echo $link['icon']; ?>"></i> 
                            <?php echo htmlspecialchars($link['name']); ?>
                            <?php if(isset($link['id']) && $link['id'] === 'pwChatLink'): ?>
                                <span class="pw-badge-inline" id="pwChatBadgeInline">0</span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="pw-float-btn" id="pwFloatBtn" data-lan-mode="<?= $menuLanActivo ? '1' : '0' ?>" role="button" tabindex="0" aria-controls="pwMenuContent" aria-expanded="false" aria-label="<?= $menuLanActivo ? 'Modo LAN. Abrir menú del sistema' : 'Abrir menú del sistema' ?>">
        <i class="fas fa-bars" id="pwMainIcon"></i>
        <?php palweb_lan_badge_render(); ?>
        <span class="pw-badge-float" id="pwChatBadgeFloat">0</span>
    </div>
</div>



<div class="admin-chat-overlay" id="adminChatModal">
    <div class="admin-chat-box">
        <div class="chat-list-p">
            <div class="cl-head">
                <span><i class="fas fa-comments me-2"></i> Bandeja</span>
                <button type="button" class="btn-close-custom" style="color:white" onclick="loadChatList()" aria-label="Cerrar"><i class="fas fa-sync"></i></button>
            </div>
            <div class="cl-body" id="chatListItems">
                </div>
        </div>
        <div class="chat-view-p">
            <div class="cv-head">
                <span id="chatUserTitle">Selecciona un chat</span>
                <button type="button" class="btn-close-custom" onclick="closeAdminChat()" aria-label="Cerrar">&times;</button>
            </div>
            <div class="cv-main" id="chatMessages">
                <div class="text-center text-muted mt-5"><i class="fas fa-inbox fa-3x"></i></div>
            </div>
            <div class="cv-foot">
                <input type="text" style="flex:1; padding:8px; border:1px solid #ddd; border-radius:4px;" id="chatInput" aria-label="Mensaje del chat" placeholder="Escribe..." disabled onkeypress="if(event.key==='Enter') sendAdminMsg()">
                <button style="padding:8px 15px; background:#0d6efd; color:white; border:none; border-radius:4px; cursor:pointer;" id="chatSendBtn" aria-label="Enviar mensaje" disabled onclick="sendAdminMsg()"><i class="fas fa-paper-plane"></i></button>
            </div>
        </div>
    </div>
</div>

<script>
// --- CONFIGURACIÓN DE CHAT (RUTA PLANA) ---
const CHAT_API = 'chat_api.php'; 
let currentChatUUID = null;
let chatPollInterval = null;

// --- LÓGICA DE CATEGORÍAS COLAPSABLES ---
function toggleCategory(element) {
    const container = element.parentElement;
    container.classList.toggle('open');
}

function toggleAllCategories(expand) {
    const containers = document.querySelectorAll('.pw-cat-container');
    containers.forEach(c => {
        if(expand) c.classList.add('open');
        else c.classList.remove('open');
    });
}

// 1. FUNCIÓN CALCULADORA
function openUnitConverter() {
    // Cerrar el menú flotante
    document.getElementById('pwMenuContent').classList.remove('active');
    document.getElementById('pwMainIcon').className = 'fas fa-bars';
    document.getElementById('pwFloatBtn')?.setAttribute('aria-expanded', 'false');
    
    const modalEl = document.getElementById('unitConverterModal');
    if(modalEl) {
        if (typeof bootstrap !== 'undefined') {
            const modal = new bootstrap.Modal(modalEl);
            modal.show();
        } else {
            alert("Herramienta requiere Bootstrap cargado.");
        }
    } else {
        alert("Herramienta no disponible.");
    }
}

// 2. LÓGICA DE CHAT (Polling & UI)
function checkUnread() {
    fetch(CHAT_API + '?action=check_unread_global')
        .then(r => r.json())
        .then(data => {
            const count = parseInt(data.total_unread || 0);
            const btn = document.getElementById('pwFloatBtn');
            const badgeFloat = document.getElementById('pwChatBadgeFloat');
            const badgeInline = document.getElementById('pwChatBadgeInline');
            
            if (count > 0) {
                // Activar alertas
                btn.classList.add('pw-btn-alert');
                if(badgeFloat) { badgeFloat.innerText = count; badgeFloat.style.display = 'flex'; }
                if(badgeInline) { badgeInline.innerText = count; badgeInline.style.display = 'inline-block'; }
            } else {
                // Desactivar alertas
                btn.classList.remove('pw-btn-alert');
                if(badgeFloat) badgeFloat.style.display = 'none';
                if(badgeInline) badgeInline.style.display = 'none';
            }
        })
        .catch(e => {}); // Silencio
}

// Polling cada 5s
setInterval(checkUnread, 5000);
checkUnread(); // Check inicial

window.openAdminChat = function() {
    document.getElementById('pwMenuContent').classList.remove('active');
    document.getElementById('pwMainIcon').className = 'fas fa-bars';
    document.getElementById('pwFloatBtn')?.setAttribute('aria-expanded', 'false');
    
    document.getElementById('adminChatModal').style.display = 'flex';
    loadChatList();
    
    chatPollInterval = setInterval(() => {
        loadChatList();
        if(currentChatUUID) loadConversation(currentChatUUID, false);
    }, 3000);
}

window.closeAdminChat = function() {
    document.getElementById('adminChatModal').style.display = 'none';
    clearInterval(chatPollInterval);
    checkUnread();
}

async function loadChatList() {
    try {
        const res = await fetch(CHAT_API + '?action=admin_list');
        const list = await res.json();
        const container = document.getElementById('chatListItems');
        let html = '';
        
        if(list.length === 0) html = '<div style="padding:20px; text-align:center; color:#999;">No hay chats.</div>';
        
        list.forEach(c => {
            const bg = (c.client_uuid === currentChatUUID) ? '#e9ecef' : 'transparent';
            const badge = c.unread > 0 ? `<span class="cl-badge">${c.unread}</span>` : '';
            const time = new Date(c.last_msg_time).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
            
            const safeUuid = String(c.client_uuid || '');
            html += `<div class="cl-item" data-chat-uuid="${safeUuid.replace(/[^a-zA-Z0-9_-]/g, '')}" style="background:${bg}">${badge}<div style="font-weight:bold;">Cliente #${safeUuid.slice(0,6)}</div><div class="chat-preview" style="font-size:12px;color:#666;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"></div><div style="font-size:10px;color:#999;margin-top:2px;">${time}</div></div>`;
        });
        container.innerHTML = html;
        list.forEach(c => {
            const uuid = String(c.client_uuid || '').replace(/[^a-zA-Z0-9_-]/g, '');
            const item = container.querySelector(`[data-chat-uuid="${uuid}"]`);
            if (!item) return;
            item.onclick = () => selectChat(uuid);
            item.querySelector('.chat-preview').textContent = String(c.last_msg || '...');
        });
    } catch(e) {}
}

window.selectChat = function(uuid) {
    currentChatUUID = uuid;
    document.getElementById('chatUserTitle').innerText = 'Cliente #' + uuid.substr(0,6);
    document.getElementById('chatInput').disabled = false;
    document.getElementById('chatSendBtn').disabled = false;
    loadConversation(uuid, true);
}

async function loadConversation(uuid, scroll) {
    if(!uuid) return;
    try {
        const res = await fetch(`${CHAT_API}?action=admin_get_chat`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ uuid, csrf_token: window.PW_CSRF_TOKEN || '' }) });
        const msgs = await res.json();
        const body = document.getElementById('chatMessages');
        let html = '';
        
        msgs.forEach(m => {
            const type = m.sender === 'admin' ? 'cb-admin' : 'cb-client';
            const align = m.sender === 'admin' ? 'flex-end' : 'flex-start';
            html += `<div class="chat-message-row" data-chat-message="1" style="display:flex;justify-content:${align};margin-bottom:5px;"><div class="chat-bubble ${type}"></div></div>`;
        });
        body.innerHTML = html;
        body.querySelectorAll('[data-chat-message="1"] .chat-bubble').forEach((bubble, index) => { bubble.textContent = String(msgs[index]?.message || ''); });
        if(scroll) body.scrollTop = body.scrollHeight;
    } catch(e) {}
}

window.sendAdminMsg = async function() {
    const input = document.getElementById('chatInput');
    const text = input.value.trim();
    if(!text || !currentChatUUID) return;
    
    input.value = '';
    const body = document.getElementById('chatMessages');
    body.innerHTML += `<div style="display:flex; justify-content:flex-end; margin-bottom:5px;"><div class="chat-bubble cb-admin" style="opacity:0.7">${text}</div></div>`;
    body.scrollTop = body.scrollHeight;
    
    await fetch(CHAT_API + '?action=send', {
        method: 'POST',
        body: JSON.stringify({ uuid: currentChatUUID, message: text, sender: 'admin', csrf_token: window.PW_CSRF_TOKEN || '' })
    });
}; 

// 3. INYECTOR DE CSS (Themes) - Original
(function() {
    if (!document.getElementById('theme-css-link')) {
        const link = document.createElement('link');
        link.id = 'theme-css-link'; link.rel = 'stylesheet';
        link.href = 'themes.css?v=' + new Date().getTime(); 
        document.head.appendChild(link);
    }

    window.setTheme = function(themeName) {
        document.documentElement.setAttribute('data-theme', themeName);
        document.documentElement.setAttribute('data-bs-theme', themeName === 'light' || themeName === 'flatly' ? 'light' : 'dark');
        localStorage.setItem('palweb_theme', themeName);
    }

    const savedTheme = localStorage.getItem('palweb_theme') || 'light';
    setTheme(savedTheme);
})();

// 4. LÓGICA DE ARRASTRE Y MENÚ - Original
(function() {
    const floatNav = document.getElementById('palweb-float-nav');
    const btn = document.getElementById('pwFloatBtn');
    const menu = document.getElementById('pwMenuContent');
    const icon = document.getElementById('pwMainIcon');

    let isDragging = false, startX, startY, initialRight, initialBottom, hasMoved = false;

    const startDrag = (e) => {
        isDragging = true; hasMoved = false;
        const clientX = e.type.includes('mouse') ? e.clientX : e.touches[0].clientX;
        const clientY = e.type.includes('mouse') ? e.clientY : e.touches[0].clientY;
        startX = clientX; startY = clientY;
        const style = window.getComputedStyle(floatNav);
        initialRight = parseInt(style.right); initialBottom = parseInt(style.bottom);
        document.addEventListener('mousemove', onDrag); document.addEventListener('touchmove', onDrag, {passive:false});
        document.addEventListener('mouseup', stopDrag); document.addEventListener('touchend', stopDrag);
    };

    const onDrag = (e) => {
        if (!isDragging) return;
        const clientX = e.type.includes('mouse') ? e.clientX : e.touches[0].clientX;
        const clientY = e.type.includes('mouse') ? e.clientY : e.touches[0].clientY;
        const dx = startX - clientX; const dy = startY - clientY;
        if (Math.abs(dx)>3 || Math.abs(dy)>3) {
            hasMoved = true; e.preventDefault();
            floatNav.style.right = `${initialRight + dx}px`;
            floatNav.style.bottom = `${initialBottom + dy}px`;
        }
    };

    const stopDrag = () => {
        isDragging = false;
        document.removeEventListener('mousemove', onDrag); document.removeEventListener('touchmove', onDrag);
        document.removeEventListener('mouseup', stopDrag); document.removeEventListener('touchend', stopDrag);
    };

    btn.addEventListener('mousedown', startDrag);
    btn.addEventListener('touchstart', startDrag, {passive:false});

    btn.addEventListener('click', (e) => {
        if (hasMoved) return;
        menu.classList.toggle('active');
        btn.setAttribute('aria-expanded', String(menu.classList.contains('active')));
        // Mantener ícono acorde
        if(menu.classList.contains('active')) {
            icon.className = 'fas fa-times';
        } else {
            icon.className = 'fas fa-bars';
        }
    });

    btn.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            btn.click();
        }
    });

    document.addEventListener('click', (e) => {
        if (!floatNav.contains(e.target) && menu.classList.contains('active')) {
            menu.classList.remove('active');
            btn.setAttribute('aria-expanded', 'false');
            icon.className = 'fas fa-bars';
        }
    });
})();
</script>

<!-- ═══════════════════════════════════════════════════════════════════════
     PUSH NOTIFICATIONS — Botón campana + lógica de subscripción
     PUSH_TIPO se define en la página que incluye este archivo:
       define('PUSH_TIPO', 'operador');  ← en páginas de admin (default)
       define('PUSH_TIPO', 'cocina');    ← en kds.php
     ═══════════════════════════════════════════════════════════════════════ -->
<div id="pushBellWrap" style="position:fixed;bottom:68px;right:20px;z-index:9998;display:none;">
    <button id="pushBellBtn"
        onclick="handlePushBellClick()"
        title="Activar notificaciones push"
        style="width:36px;height:36px;border-radius:50%;border:none;
               background:#f59e0b;color:#fff;font-size:15px;
               box-shadow:0 2px 8px rgba(0,0,0,0.3);cursor:pointer;
               display:flex;align-items:center;justify-content:center;">
        <i id="pushBellIcon" class="fas fa-bell-slash"></i>
    </button>
</div>

<script>
(function () {
    // Tipo de este dispositivo (se puede sobreescribir con define('PUSH_TIPO','cocina'))
    const PUSH_TIPO = <?= json_encode(defined('PUSH_TIPO') ? constant('PUSH_TIPO') : 'operador') ?>;
    const PUSH_CACHE_NAME = 'push-config-v1';

    // ── Utilidad: convertir VAPID public key a Uint8Array ─────────────────
    function urlB64ToUint8Array(b64) {
        const pad  = '='.repeat((4 - b64.length % 4) % 4);
        const raw  = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
        const arr  = new Uint8Array(raw.length);
        for (let i = 0; i < raw.length; i++) arr[i] = raw.charCodeAt(i);
        return arr;
    }

    // ── Guardar tipo en Cache API (el SW lo lee al recibir un push) ───────
    async function saveTipoToCache(tipo) {
        try {
            const cache = await caches.open(PUSH_CACHE_NAME);
            await cache.put('push-tipo', new Response(tipo));
        } catch (e) {}
    }

    // ── Suscribirse al push ───────────────────────────────────────────────
    async function subscribePush() {
        if (<?= json_encode(palweb_solo_lan()) ?>) return;
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;

        try { await navigator.serviceWorker.register('service-worker.js', { scope: './' }); } catch (e) {}
        const reg = await Promise.race([
            navigator.serviceWorker.ready,
            new Promise((_, rej) => setTimeout(() => rej(new Error('SW timeout')), 6000)),
        ]);

        // Obtener o reutilizar subscripción existente
        let sub = await reg.pushManager.getSubscription();

        if (!sub) {
            const res = await fetch('push_api.php?action=vapid_key');
            const { publicKey } = await res.json();
            if (!publicKey) return;

            sub = await reg.pushManager.subscribe({
                userVisibleOnly:      true,
                applicationServerKey: urlB64ToUint8Array(publicKey),
            });
        }

        // Registrar en servidor
        await fetch('push_api.php', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({
                action:       'subscribe',
                subscription: sub.toJSON(),
                tipo:         PUSH_TIPO,
                device:       navigator.userAgent.slice(0, 150),
            }),
        });

        // Guardar tipo para el SW
        await saveTipoToCache(PUSH_TIPO);

        updateBellUI('active');
        if (typeof showToast === 'function')
            showToast('🔔 Notificaciones push activadas para este dispositivo.', 'success');
    }

    // ── Desuscribirse ─────────────────────────────────────────────────────
    async function unsubscribePush() {
        const reg = await navigator.serviceWorker.ready;
        const sub = await reg.pushManager.getSubscription();
        if (sub) {
            await fetch('push_api.php', {
                method:  'POST',
                headers: { 'Content-Type': 'application/json' },
                body:    JSON.stringify({ action: 'unsubscribe', endpoint: sub.endpoint }),
            });
            await sub.unsubscribe();
        }
        updateBellUI('off');
        if (typeof showToast === 'function')
            showToast('🔕 Notificaciones desactivadas.', 'warning');
    }

    // ── Actualizar ícono de campana ───────────────────────────────────────
    function updateBellUI(state) {
        const btn  = document.getElementById('pushBellBtn');
        const icon = document.getElementById('pushBellIcon');
        if (!btn || !icon) return;
        if (state === 'active') {
            btn.style.background  = '#22c55e';
            btn.title             = 'Notificaciones activas — Click para desactivar';
            icon.className        = 'fas fa-bell';
        } else if (state === 'denied') {
            btn.style.background  = '#ef4444';
            btn.title             = 'Notificaciones bloqueadas en el navegador';
            icon.className        = 'fas fa-bell-slash';
        } else {
            btn.style.background  = '#f59e0b';
            btn.title             = 'Activar notificaciones push';
            icon.className        = 'fas fa-bell-slash';
        }
    }

    // ── Click en la campana ───────────────────────────────────────────────
    window.handlePushBellClick = async function () {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            alert('Este navegador no soporta notificaciones push.');
            return;
        }
        const perm = Notification.permission;
        if (perm === 'denied') {
            alert('Las notificaciones están bloqueadas. Actívalas en la configuración del navegador (ícono de candado en la barra de dirección).');
            return;
        }
        const reg = await navigator.serviceWorker.ready;
        const sub = await reg.pushManager.getSubscription();
        if (sub) {
            if (confirm('¿Desactivar las notificaciones push en este dispositivo?')) {
                await unsubscribePush();
            }
        } else {
            const granted = perm === 'granted'
                ? 'granted'
                : await Notification.requestPermission();
            if (granted === 'granted') {
                await subscribePush();
            } else {
                updateBellUI('denied');
            }
        }
    };

    // ── Inicializar al cargar ─────────────────────────────────────────────
    async function initPush() {
        if (<?= json_encode(palweb_solo_lan()) ?>) return;
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;

        const wrap = document.getElementById('pushBellWrap');
        if (wrap) wrap.style.display = 'block';

        const perm = Notification.permission;
        if (perm === 'denied') { updateBellUI('denied'); return; }

        // Registrar el SW si aún no está registrado en esta página
        try {
            await navigator.serviceWorker.register('service-worker.js', { scope: './' });
        } catch (e) { /* ya registrado o error de scope */ }

        // Esperar a que el SW esté activo (con timeout de 6 s para no bloquear)
        let reg;
        try {
            reg = await Promise.race([
                navigator.serviceWorker.ready,
                new Promise((_, rej) => setTimeout(() => rej(new Error('SW timeout')), 6000)),
            ]);
        } catch (e) {
            console.warn('[Push] SW no disponible:', e.message);
            return;
        }

        const sub = await reg.pushManager.getSubscription();

        if (sub) {
            // Ya suscrito: refrescar tipo en servidor por si cambió
            await saveTipoToCache(PUSH_TIPO);
            await fetch('push_api.php', {
                method:  'POST',
                headers: { 'Content-Type': 'application/json' },
                body:    JSON.stringify({
                    action:       'subscribe',
                    subscription: sub.toJSON(),
                    tipo:         PUSH_TIPO,
                    device:       navigator.userAgent.slice(0, 150),
                }),
            }).catch(() => {});
            updateBellUI('active');
        } else {
            updateBellUI('off');
        }
    }

    window.addEventListener('load', () => { initPush().catch(console.error); });
})();
</script>

<!-- MODAL CAMBIO DE CONTRASEÑA -->
<div class="modal fade" id="changePassModal" tabindex="-1" style="z-index: 9999;">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 15px;">
            <div class="modal-header bg-primary text-white py-2">
                <h6 class="modal-title fw-bold"><i class="fas fa-key me-2"></i>Cambiar Contraseña</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-3">
                <div id="changePassAlert" class="alert d-none py-2 small"></div>
                <form id="formChangePass">
                    <!-- Campo oculto para accesibilidad / gestores de contraseñas -->
                    <input type="text" name="username" aria-label="Nombre de usuario" value="<?php echo htmlspecialchars($_SESSION['admin_user'] ?? 'admin'); ?>" style="display:none;" autocomplete="username">
                    
                    <div class="mb-3">
                        <label for="cp_current" class="small fw-bold text-muted">Contraseña Actual</label>
                        <input type="password" id="cp_current" class="form-control form-control-sm" required autocomplete="current-password">
                    </div>
                    <div class="mb-3">
                        <label for="cp_new" class="small fw-bold text-muted">Nueva Contraseña</label>
                        <input type="password" id="cp_new" class="form-control form-control-sm" required minlength="8" autocomplete="new-password" placeholder="Mín. 8, 1 mayúscula y 1 número">
                    </div>
                    <div class="mb-0">
                        <label for="cp_confirm" class="small fw-bold text-muted">Confirmar Nueva</label>
                        <input type="password" id="cp_confirm" class="form-control form-control-sm" required minlength="8" autocomplete="new-password" placeholder="Repite la nueva contraseña">
                    </div>
                    <div class="form-text mt-2">Usa al menos 8 caracteres, una mayúscula y un número.</div>
                </form>
            </div>
            <div class="modal-footer bg-light p-2 border-0">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="btn btn-primary btn-sm fw-bold" onclick="submitChangePass()">Actualizar</button>
            </div>
        </div>
    </div>
</div>

<script>
function openChangePassModal(e) {
    if(e) e.preventDefault();
    const modalEl = document.getElementById('changePassModal');
    const modal = new bootstrap.Modal(modalEl);
    document.getElementById('formChangePass').reset();
    document.getElementById('changePassAlert').classList.add('d-none');
    modal.show();
}

async function submitChangePass() {
    const current = document.getElementById('cp_current').value;
    const newP = document.getElementById('cp_new').value;
    const confirmP = document.getElementById('cp_confirm').value;
    const alertEl = document.getElementById('changePassAlert');

    if (!current || !newP || !confirmP) {
        alertEl.className = 'alert alert-warning py-2 small';
        alertEl.innerText = 'Llene todos los campos.';
        alertEl.classList.remove('d-none');
        return;
    }

    if (newP !== confirmP) {
        alertEl.className = 'alert alert-danger py-2 small';
        alertEl.innerText = 'Las contraseñas no coinciden.';
        alertEl.classList.remove('d-none');
        return;
    }
    if (newP.length < 8 || !/[A-Z]/.test(newP) || !/\d/.test(newP)) {
        alertEl.className = 'alert alert-danger py-2 small';
        alertEl.innerText = 'La nueva contraseña debe tener al menos 8 caracteres, una mayúscula y un número.';
        alertEl.classList.remove('d-none');
        return;
    }

    try {
        const res = await fetch('profile_api.php?action=change_password', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ current_pass: current, new_pass: newP })
        });
        const data = await res.json();

        if (data.status === 'success') {
            alertEl.className = 'alert alert-success py-2 small';
            alertEl.innerText = data.msg;
            alertEl.classList.remove('d-none');
            setTimeout(() => {
                bootstrap.Modal.getInstance(document.getElementById('changePassModal')).hide();
            }, 1500);
        } else {
            alertEl.className = 'alert alert-danger py-2 small';
            alertEl.innerText = data.msg;
            alertEl.classList.remove('d-none');
        }
    } catch(e) {
        alertEl.className = 'alert alert-danger py-2 small';
        alertEl.innerText = 'Error de conexión.';
        alertEl.classList.remove('d-none');
    }
}
</script>
<?php endif; // DISABLE_MENU_MASTER ?>
