<?php
// ARCHIVO: /var/www/palweb/api/ticket_view.php
header('Content-Type: text/html; charset=utf-8');
ini_set('display_errors', 0);
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/pos_security.php';
pos_security_bootstrap_session();
require_once __DIR__ . '/cakes_storage.php';

require_once 'db.php';

require_once 'config_loader.php';

$idVenta = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($idVenta <= 0) die("ID inválido.");

// ── Preferencias persistidas en localStorage ──────────────────────────────────
// Se leen de GET (explícito) o se cargan desde localStorage (recuerda entre sesiones)
$priceView = strtolower(trim((string)($_GET['price_view'] ?? '')));
if (!in_array($priceView, ['venta', 'mayorista'], true)) {
    $priceView = ''; // vacío = usar localStorage
}
$markupPct = isset($_GET['markup_pct']) ? round(floatval($_GET['markup_pct']), 2) : 0.0;
if ($markupPct < -99.99) $markupPct = -99.99;
$markupFactor = 1 + ($markupPct / 100);
$autoPrint = isset($_GET['autoprint']) && $_GET['autoprint'] === '1';
$printFormat = strtolower(trim((string)($_GET['format'] ?? '')));
if (!in_array($printFormat, ['58mm', '80mm', 'a4'], true)) {
    $printFormat = ''; // vacío = usar localStorage
}

try {
    $stmtHead = $pdo->prepare("SELECT * FROM ventas_cabecera WHERE id = ?");
    $stmtHead->execute([$idVenta]);
    $venta = $stmtHead->fetch(PDO::FETCH_ASSOC);
    if (!$venta) die("No existe.");

    $cakeTrackingToken = '';
    $cakeOptions = null;
    if (($venta['canal_origen'] ?? '') === 'Web Cakes') {
        try {
            $cakeStmt = $pdo->prepare('SELECT token_hash, opciones FROM cakes_web_orders WHERE id_venta=? AND id_empresa=?');
            $cakeStmt->execute([$idVenta, (int)$venta['id_empresa']]);
            $cakeOrder = $cakeStmt->fetch(PDO::FETCH_ASSOC);
            if ($cakeOrder !== false) {
                $cakeTokenHash = $cakeOrder['token_hash'];
                $cakeOptions = json_decode($cakeOrder['opciones'], true) ?: [];
                $candidate = (string)($_GET['token'] ?? '');
                $validToken = preg_match('/\A[a-f0-9]{32}\z/', $candidate) && hash_equals($cakeTokenHash, cakes_token_hash($candidate));
                if (!$validToken && !pos_security_is_authenticated()) { http_response_code(404); exit('Ticket no disponible.'); }
                if ($validToken) $cakeTrackingToken = $candidate;
                header('Cache-Control: no-store');
            }
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e;
        }
    }

    // Obtener banner dinámico de la sucursal de la venta
    $branchBanner = '';
    if (!empty($venta['id_sucursal'])) {
        $stmtS = $pdo->prepare("SELECT imagen_banner FROM sucursales WHERE id = ? LIMIT 1");
        $stmtS->execute([$venta['id_sucursal']]);
        $branchBanner = $stmtS->fetchColumn();
    }

    $hasNotaCocina = false;
    try {
        $stmtCol = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas_detalle' AND COLUMN_NAME = 'nota_cocina'");
        $stmtCol->execute();
        $hasNotaCocina = (bool)$stmtCol->fetchColumn();
    } catch (Throwable $e) {
        $hasNotaCocina = false;
    }

    $sqlDet = "SELECT d.cantidad, d.precio, d.id_producto" . ($hasNotaCocina ? ", d.nota_cocina" : "") . ",
                      COALESCE(NULLIF(d.nombre_producto, ''), p.nombre, CONCAT('Art: ', d.id_producto)) AS nombre_producto,
                      COALESCE(p.precio_mayorista, ps.precio_mayorista, d.precio) AS precio_mayorista_visual
               FROM ventas_detalle d
               LEFT JOIN productos p ON d.id_producto = p.codigo
               LEFT JOIN productos_precios_sucursal ps
                      ON ps.codigo_producto = d.id_producto AND ps.id_sucursal = ?
               WHERE d.id_venta_cabecera = ?";
    $stmtDet = $pdo->prepare($sqlDet); $stmtDet->execute([(int)($venta['id_sucursal'] ?? 0), $idVenta]);
    $items = $stmtDet->fetchAll(PDO::FETCH_ASSOC);

    $subtotalItems = 0;
    foreach ($items as $it) $subtotalItems += $it['cantidad'] * $it['precio'];
    $costoEnvio = max(0, round($venta['total'] - $subtotalItems, 2));
    $tiposConEnvio = ['mensajeria', 'domicilio', 'delivery'];
    $tipoServicioVenta = strtolower(trim((string)($venta['tipo_servicio'] ?? '')));
    $esDelivery = in_array($tipoServicioVenta, $tiposConEnvio, true)
               || strpos($venta['cliente_direccion'] ?? '', '[MENSAJERÍA:') !== false;
    // En mensajería se imprime siempre el renglón, incluso si el costo es 0.
    $hayEnvio = $esDelivery;

    $cajero = "Cajero";
    if (isset($venta['id_caja']) && $venta['id_caja'] > 0) {
        $stmtCaj = $pdo->prepare("SELECT nombre_cajero FROM caja_sesiones WHERE id = ?");
        $stmtCaj->execute([$venta['id_caja']]);
        $cajero = $stmtCaj->fetchColumn() ?: "Cajero";
    }

    $paymentBreakdown = [];
    try {
        $stmtPay = $pdo->prepare("
            SELECT metodo_pago, SUM(monto) AS monto
            FROM ventas_pagos
            WHERE id_venta_cabecera = ?
            GROUP BY metodo_pago
            ORDER BY SUM(monto) DESC, metodo_pago ASC
        ");
        $stmtPay->execute([$idVenta]);
        $paymentBreakdown = $stmtPay->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $paymentBreakdown = [];
    }
} catch (Exception $e) { die("Error DB."); }

$subtotalItemsOriginal = $subtotalItems;
$subtotalItemsDisplay = 0.0;
foreach ($items as &$item) {
    $precioOriginal = floatval($item['precio']);
    $precioMayorista = floatval($item['precio_mayorista_visual'] ?? $precioOriginal);
    if ($priceView === 'mayorista') {
        $precioDisplay = round($precioMayorista, 2);
    } else {
        $precioDisplay = round($precioOriginal * $markupFactor, 2);
    }
    $item['precio_original'] = $precioOriginal;
    $item['precio_mayorista'] = $precioMayorista;
    $item['precio_display'] = $precioDisplay;
    $item['subtotal_display'] = round(floatval($item['cantidad']) * $precioDisplay, 2);
    $subtotalItemsDisplay += $item['subtotal_display'];
}
unset($item);

$totalDisplay = round($subtotalItemsDisplay + $costoEnvio, 2);
$abonoDisplay = floatval($venta['abono'] ?? 0);
$pendienteDisplay = round($totalDisplay - $abonoDisplay, 2);

$viaQr = ($_GET['source'] ?? '') === 'qr';

$tiposServicio = [ 'consumir_aqui' => 'COMER AQUÍ', 'mostrador' => 'COMER AQUÍ', 'llevar' => 'PARA LLEVAR', 'mensajeria' => 'MENSAJERÍA / DOMICILIO', 'delivery' => 'MENSAJERÍA / DOMICILIO', 'reserva' => 'RESERVA' ];
$tipoServicioDisplay = $tiposServicio[$venta['tipo_servicio']] ?? strtoupper($venta['tipo_servicio']);
$esMensajeria = in_array($tipoServicioVenta, ['mensajeria', 'domicilio', 'delivery'], true);

$canalOrigen = $venta['canal_origen'] ?? 'POS';
$canalMap = [
    'Web'        => ['#0ea5e9', '🌐', 'Web'],
    'POS'        => ['#6366f1', '🖥️', 'POS'],
    'WhatsApp'   => ['#22c55e', '💬', 'WhatsApp'],
    'Teléfono'   => ['#f59e0b', '📞', 'Teléfono'],
    'Kiosko'     => ['#8b5cf6', '📱', 'Kiosko'],
    'Presencial' => ['#475569', '🙋', 'Presencial'],
    'ICS'        => ['#94a3b8', '📥', 'Importado'],
    'Otro'       => ['#94a3b8', '❓', 'Otro'],
];
[$canalColor, $canalEmoji, $canalLabel] = $canalMap[$canalOrigen] ?? $canalMap['Otro'];
$pricePreset = 'normal';
if ($priceView === 'mayorista') {
    $pricePreset = 'mayorista';
} elseif (abs($markupPct + 10) < 0.001) {
    $pricePreset = 'minus10';
} elseif (abs($markupPct - 10) < 0.001) {
    $pricePreset = 'plus10';
} elseif (abs($markupPct - 20) < 0.001) {
    $pricePreset = 'plus20';
} elseif (abs($markupPct - 50) < 0.001) {
    $pricePreset = 'plus50';
}
$priceNoticeTitle = '';
$priceNoticeBody = '';
if ($priceView === 'mayorista') {
    $priceNoticeTitle = 'IMPRESION ESPECIAL: PRECIO MAYORISTA';
    $priceNoticeBody = 'Solo visual. La venta y la contabilidad conservan el precio original del POS.';
} elseif (abs($markupPct) > 0.001) {
    $sign = $markupPct > 0 ? '+' : '';
    $priceNoticeTitle = 'IMPRESION ESPECIAL: PRECIOS CON ' . $sign . number_format($markupPct, 0) . '%';
    $priceNoticeBody = 'Solo visual. La venta y la contabilidad conservan el precio original del POS.';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ticket #<?php echo $idVenta; ?></title>
    <script src="assets/js/qrcode.min.js"></script>
    <style>
        :root {
            --ticket-58-content-width: 46mm;
            --ticket-58-font-size: 10px;
            --ticket-58-line-height: 1.08;
            --ticket-58-title-size: 16px;
            --ticket-58-meta-size: 10px;
            --ticket-58-logo-max-width: 42mm;
            --ticket-58-logo-max-height: 18mm;
            --ticket-58-desc-size: 10px;
            --ticket-58-total-title-size: 14px;
            --ticket-58-total-value-size: 16px;
        }
        body { font-family: 'Courier New', monospace; font-size: 12px; padding: 10px; width: 300px; color: #000; background: #fff; }
        .text-center { text-align: center; } 
        .text-right { text-align: right; } 
        .fw-bold { font-weight: bold; }
        .border-top { border-top: 1px dashed #000; margin-top: 5px; padding-top: 5px; }
        .border-bottom { border-bottom: 1px dashed #000; margin-bottom: 5px; padding-bottom: 5px; }
        table { width: 100%; border-collapse: collapse; }
        table td { padding: 2px 0; }
        .delivery-highlight { 
            background: #fff3cd; 
            padding: 6px; 
            border: 2px solid #856404; 
            display: block; 
            margin: 5px 0; 
            font-size: 13px; 
            border-radius: 3px;
            text-align: center;
        }
        .items-table { margin: 8px 0; }
        .items-table th { 
            border-bottom: 2px solid #000; 
            padding: 3px 0; 
            font-weight: bold;
        }
        .items-table th:nth-child(3),
        .items-table td:nth-child(3) {
            padding-right: 10px;
            width: 24%;
            white-space: nowrap;
            font-weight: 400;
        }
        .items-table th:nth-child(4),
        .items-table td:nth-child(4) {
            padding-left: 10px;
            width: 22%;
            white-space: nowrap;
            font-weight: 700;
        }
        .items-table td { 
            padding: 3px 0; 
            border-bottom: 1px dotted #ccc;
        }
        .items-table td.desc-item {
            font-size: 13px;
            line-height: 1.25;
            font-weight: 700;
        }
        .items-table td.qty-item,
        .items-table td.money-item {
            font-weight: 700;
        }
        .total-section td.label-item,
        .total-section td.value-item {
            font-weight: 700;
        }
        .total-pay-row {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 4px;
            width: 100%;
        }
        .total-pay-row .total-pay-label { font-size: 14px; }
        .total-pay-row .total-pay-value { font-size: 20px; }
        .total-section { 
            background: #f8f9fa; 
            padding: 8px; 
            margin-top: 5px;
            border: 2px solid #000;
        }
        .canal-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            color: white !important;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .toolbar-shell { padding: 8px 10px; background:#f8f9fa; text-align:center; border-bottom:1px solid #e5e7eb; }
        .toolbar-grid { display:flex; gap:8px; justify-content:center; flex-wrap:wrap; align-items:end; }
        .toolbar-group { display:flex; flex-direction:column; gap:4px; min-width: 150px; text-align:left; }
        .toolbar-group label { font-size:10px; color:#6b7280; font-weight:700; text-transform:uppercase; letter-spacing:.04em; }
        .toolbar-group select, .toolbar-actions button {
            padding:7px 10px; font-size:11px; border-radius:6px; border:1px solid #cbd5e1; background:#fff; font-family:monospace;
        }
        .toolbar-actions { display:flex; gap:8px; align-items:center; flex-wrap:wrap; justify-content:center; }
        .btn-print-main { background:#0d6efd !important; color:#fff; border-color:#0d6efd !important; font-weight:700; }
        .btn-wa { background:#25d366 !important; color:#fff; border-color:#25d366 !important; font-weight:700; }
        .btn-close-mini { background:#fff !important; color:#333; }
        @media print {
            .no-print { display: none; }
            body { padding: 0; width: 100%; }
            /*
             * Las impresoras de 58 mm suelen disponer de solo 46-48 mm
             * realmente imprimibles. Se mantiene todo el ticket dentro de
             * 46 mm y se reducen los espacios verticales para evitar recortes.
             */
            body.fmt-58 {
                width: var(--ticket-58-content-width) !important;
                max-width: var(--ticket-58-content-width) !important;
                margin: 0 auto !important;
                font-size: var(--ticket-58-font-size);
                line-height: var(--ticket-58-line-height);
            }
            body.fmt-58 .ticket-paper {
                width: var(--ticket-58-content-width) !important;
                max-width: var(--ticket-58-content-width) !important;
                box-sizing: border-box;
                overflow-wrap: anywhere;
                word-break: break-word;
            }
            body.fmt-58 .ticket-paper .ticket-brand-logo {
                max-width: var(--ticket-58-logo-max-width) !important;
                max-height: var(--ticket-58-logo-max-height) !important;
            }
            body.fmt-58 .ticket-paper .ticket-brand-title {
                font-size: var(--ticket-58-title-size);
                line-height: 1.05;
            }
            body.fmt-58 .ticket-paper .ticket-brand-meta {
                font-size: var(--ticket-58-meta-size);
                line-height: 1.1;
            }
            body.fmt-58 table td { padding: 1px 0; }
            body.fmt-58 .border-top { margin-top: 3px; padding-top: 3px; }
            body.fmt-58 .border-bottom { margin-bottom: 3px; padding-bottom: 3px; }
            body.fmt-58 .items-table {
                margin: 3px 0;
                table-layout: fixed;
            }
            body.fmt-58 .items-table th,
            body.fmt-58 .items-table td { padding: 1px 0; }
            body.fmt-58 .items-table th:nth-child(1),
            body.fmt-58 .items-table td:nth-child(1) { width: 10%; }
            body.fmt-58 .items-table th:nth-child(2),
            body.fmt-58 .items-table td:nth-child(2) { width: 42%; }
            body.fmt-58 .items-table th:nth-child(3),
            body.fmt-58 .items-table td:nth-child(3),
            body.fmt-58 .items-table th:nth-child(4),
            body.fmt-58 .items-table td:nth-child(4) {
                width: 24%;
                padding-right: 0;
                padding-left: 1mm;
            }
            body.fmt-58 .items-table td.desc-item {
                font-size: var(--ticket-58-desc-size);
                line-height: 1.08;
            }
            body.fmt-58 .total-section {
                box-sizing: border-box;
                padding: 3px;
                margin-top: 3px;
                border-width: 1px;
            }
            body.fmt-58 .total-pay-row {
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: 1px;
                text-align: center;
            }
            body.fmt-58 .total-pay-row .total-pay-label {
                font-size: var(--ticket-58-total-title-size) !important;
            }
            body.fmt-58 .total-pay-row .total-pay-value {
                font-size: var(--ticket-58-total-value-size) !important;
            }
            body.fmt-58 .delivery-highlight {
                padding: 3px;
                margin: 3px 0;
                font-size: 11px;
            }
            /* A4: ticket centrado, ancho de ticket térmico, no estirado */
            body.fmt-a4 {
                width: 100% !important;
                display: flex !important;
                justify-content: center !important;
                overflow: visible !important;
            }
            body.fmt-a4 .ticket-paper {
                width: 80mm !important;
                max-width: 80mm !important;
            }
            .total-section { background: white; }
            .canal-badge { print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        }

        /* ── Modo QR / Responsive ── */
        body.qr-mode {
            width: 100% !important;
            max-width: 100%;
            padding: 0;
            margin: 0;
            background: #e5e7eb;
            min-height: 100vh;
        }
        body.qr-mode .ticket-paper {
            background: #fff;
            font-size: 14px;
        }
        /* Móvil: pantalla completa */
        @media screen and (max-width: 600px) {
            body.qr-mode .ticket-paper {
                width: 100%;
                min-height: 100vh;
                padding: 16px 14px;
                font-size: 14px;
            }
        }
        /* Tablet: centrado con sombra */
        @media screen and (min-width: 601px) and (max-width: 1023px) {
            body.qr-mode {
                display: flex;
                justify-content: center;
                align-items: flex-start;
                padding: 28px 16px;
            }
            body.qr-mode .ticket-paper {
                width: 500px;
                padding: 24px 20px;
                border-radius: 12px;
                box-shadow: 0 4px 28px rgba(0,0,0,0.18);
                font-size: 14px;
            }
        }
        /* PC: fondo oscuro, ticket centrado con borde */
        @media screen and (min-width: 1024px) {
            body.qr-mode {
                background: #1f2937;
                display: flex;
                justify-content: center;
                align-items: flex-start;
                padding: 52px 24px;
            }
            body.qr-mode .ticket-paper {
                width: 480px;
                padding: 32px 28px;
                border: 2px solid #374151;
                border-radius: 10px;
                box-shadow: 0 16px 56px rgba(0,0,0,0.55), 0 0 0 1px #4b5563;
                font-size: 14px;
            }
        }
    </style>
</head>
<body<?php echo $viaQr ? ' class="qr-mode"' : ''; ?>>
<div class="ticket-paper">
    <div class="no-print border-bottom mb-2" style="padding:8px 10px; background:#f8f9fa; text-align:center;">
        <div style="font-size:10px; color:#888; font-weight:700; text-transform:uppercase; letter-spacing:.05em; margin-bottom:8px;">Opciones de impresión <span id="savedBadge" style="display:none; font-size:9px; background:#dcfce7; color:#166534; padding:2px 6px; border-radius:10px; margin-left:6px; font-weight:700;">✓ Guardado</span></div>
        <div class="toolbar-grid">
            <div class="toolbar-group">
                <label for="printFormatSelect">Tipo de impresora</label>
                <select id="printFormatSelect" data-pref="printFormat">
                    <option value="58mm">Térmica 58mm</option>
                    <option value="80mm">Térmica 80mm</option>
                    <option value="a4">A4 Deskjet</option>
                </select>
            </div>
            <div class="toolbar-group" id="printMarginGroup">
                <label for="printMarginSelect">Margen 58mm</label>
                <select id="printMarginSelect" data-pref="printMargin">
                    <option value="normal">Normal</option>
                    <option value="compacto">Compacto</option>
                    <option value="amplio">Amplio</option>
                </select>
            </div>
            <div class="toolbar-group">
                <label for="printDocumentSelect">Documento</label>
                <select id="printDocumentSelect" data-pref="printDocument">
                    <option value="ticket">Ticket</option>
                    <option value="factura">Factura</option>
                    <option value="factura_eco">Factura ECO A4</option>
                    <option value="comprobante">Comprobante Premium</option>
                </select>
            </div>
            <div class="toolbar-group">
                <label for="printPriceSelect">Precio visual</label>
                <select id="printPriceSelect" data-pref="printPrice">
                    <option value="normal">Precio normal</option>
                    <option value="minus10">Bajar 10%</option>
                    <option value="plus10">Subir 10%</option>
                    <option value="plus20">Subir 20%</option>
                    <option value="plus50">Subir 50%</option>
                    <option value="mayorista">Precio mayorista</option>
                </select>
            </div>
            <div class="toolbar-actions">
                <button class="btn-print-main" onclick="printSelectedDocument()">🖨️ Imprimir</button>
                <button style="background:#6b7280; color:white; border:none; border-radius:6px; padding:7px 10px; font-size:11px; font-weight:bold; cursor:pointer;"
                        onclick="openEcoPrintModal()">🧾 ECO A4</button>
                <button style="background:#2F75B5; color:white; border:none; border-radius:6px; padding:7px 10px; font-size:11px; font-weight:bold; cursor:pointer;"
                        onclick="openDuoPrintModal()">🖨️ Dúplex (2 Tickets)</button>
                <button class="btn-wa" onclick="openWhatsAppModal(<?= $idVenta ?>)">💬 Enviar por WhatsApp</button>
                <button class="btn-close-mini" onclick="window.close()">✕ Cerrar</button>
            </div>
        </div>
    </div>

    <script>
    // ── Preferencias persistidas (localStorage) ───────────────────────────
    const LS_KEY = 'ticket_view_prefs';
    var _savedTimer = null;

    function loadPrefs() {
        try {
            return JSON.parse(localStorage.getItem(LS_KEY) || '{}');
        } catch(e) { return {}; }
    }

    function savePrefs(prefs) {
        try { localStorage.setItem(LS_KEY, JSON.stringify(prefs)); } catch(e) {}
    }

    const PRINT_58_MARGIN_PRESETS = {
        normal: {
            pageMargin: '2mm 7mm 2mm 5mm',
            contentWidth: '46mm',
            fontSize: '10px',
            lineHeight: '1.08',
            titleSize: '16px',
            metaSize: '10px',
            logoMaxWidth: '42mm',
            logoMaxHeight: '18mm',
            descSize: '10px',
            totalTitleSize: '14px',
            totalValueSize: '16px'
        },
        compacto: {
            pageMargin: '2mm 5mm 2mm 4mm',
            contentWidth: '49mm',
            fontSize: '10.5px',
            lineHeight: '1.06',
            titleSize: '17px',
            metaSize: '10.5px',
            logoMaxWidth: '45mm',
            logoMaxHeight: '19mm',
            descSize: '10.5px',
            totalTitleSize: '15px',
            totalValueSize: '17px'
        },
        amplio: {
            pageMargin: '2mm 8mm 2mm 6mm',
            contentWidth: '44mm',
            fontSize: '9.5px',
            lineHeight: '1.05',
            titleSize: '15px',
            metaSize: '9.5px',
            logoMaxWidth: '40mm',
            logoMaxHeight: '17mm',
            descSize: '9.5px',
            totalTitleSize: '13px',
            totalValueSize: '15px'
        }
    };

    function apply58MarginPresetStyles(presetName) {
        const cfg = PRINT_58_MARGIN_PRESETS[presetName] || PRINT_58_MARGIN_PRESETS.normal;
        const root = document.documentElement.style;
        root.setProperty('--ticket-58-content-width', cfg.contentWidth);
        root.setProperty('--ticket-58-font-size', cfg.fontSize);
        root.setProperty('--ticket-58-line-height', cfg.lineHeight);
        root.setProperty('--ticket-58-title-size', cfg.titleSize);
        root.setProperty('--ticket-58-meta-size', cfg.metaSize);
        root.setProperty('--ticket-58-logo-max-width', cfg.logoMaxWidth);
        root.setProperty('--ticket-58-logo-max-height', cfg.logoMaxHeight);
        root.setProperty('--ticket-58-desc-size', cfg.descSize);
        root.setProperty('--ticket-58-total-title-size', cfg.totalTitleSize);
        root.setProperty('--ticket-58-total-value-size', cfg.totalValueSize);
        return cfg;
    }

    function sync58MarginControls() {
        const formatSel = document.getElementById('printFormatSelect');
        const marginSel = document.getElementById('printMarginSelect');
        const marginGroup = document.getElementById('printMarginGroup');
        const is58 = !!formatSel && formatSel.value === '58mm';
        const preset = marginSel && PRINT_58_MARGIN_PRESETS[marginSel.value] ? marginSel.value : 'normal';

        if (marginSel) {
            marginSel.disabled = !is58;
        }
        if (marginGroup) {
            marginGroup.style.display = is58 ? '' : 'none';
            marginGroup.style.opacity = is58 ? '1' : '.6';
        }

        document.body.dataset.printFormat = formatSel ? formatSel.value : '';
        document.body.dataset.printMargin58 = is58 ? preset : '';
        apply58MarginPresetStyles(is58 ? preset : 'normal');
    }

    function getEffectiveValue(el, prefs) {
        // Si el URL tiene parámetro explícito para esta preference, úsalo
        // (viene del GET, ya reflejado en value del select por PHP)
        return el.value;
    }

    function showSavedBadge() {
        const b = document.getElementById('savedBadge');
        if (!b) return;
        b.style.display = 'inline-block';
        clearTimeout(_savedTimer);
        _savedTimer = setTimeout(() => { b.style.display = 'none'; }, 2000);
    }

    function persistSelect(el) {
        if (!el || !el.dataset.pref) return;
        const prefs = loadPrefs();
        prefs[el.dataset.pref] = el.value;
        savePrefs(prefs);
        showSavedBadge();
    }

    function applyPrefsFromStorage() {
        const prefs = loadPrefs();
        const url = new URL(window.location.href);

        // Para cada select con data-pref, restaurar valor desde localStorage
        // solo si NO vino un parámetro GET explícito (el value ya está seteado por PHP)
        document.querySelectorAll('select[data-pref]').forEach(function(el) {
            const key = el.dataset.pref;
            const hasGetParam = (
                (key === 'printFormat' && url.searchParams.has('format')) ||
                (key === 'printMargin' && url.searchParams.has('margin_58')) ||
                (key === 'printPrice' && (url.searchParams.has('price_view') || url.searchParams.has('markup_pct'))) ||
                (key === 'printDocument' && false) // nunca viene por GET
            );
            if (!hasGetParam && prefs[key]) {
                el.value = prefs[key];
            }
        });
    }

    // Al cambiar cualquier select, guardar en localStorage
    document.querySelectorAll('select[data-pref]').forEach(function(el) {
        el.addEventListener('change', function() { persistSelect(el); });
    });

    // Al cargar la página, restaurar prefs desde localStorage si no hay GET
    applyPrefsFromStorage();
    sync58MarginControls();

    // Actualizar el notice de precio según la selección (toolbar ya lista)
    function applyNoticeFromSelect() {
        const sel = document.getElementById('printPriceSelect');
        if (!sel) return;
        const noticeEl = document.getElementById('priceNoticeDynamic');
        if (!noticeEl) return;
        const v = sel.value;
        var title = '', body = '';
        if (v === 'mayorista') {
            title = 'IMPRESION ESPECIAL: PRECIO MAYORISTA';
            body = 'Solo visual. La venta y la contabilidad conservan el precio original del POS.';
        } else if (v === 'minus10') {
            title = 'IMPRESION ESPECIAL: PRECIOS CON -10%';
            body = 'Solo visual. La venta y la contabilidad conservan el precio original del POS.';
        } else if (v === 'plus10') {
            title = 'IMPRESION ESPECIAL: PRECIOS CON +10%';
            body = 'Solo visual. La venta y la contabilidad conservan el precio original del POS.';
        } else if (v === 'plus20') {
            title = 'IMPRESION ESPECIAL: PRECIOS CON +20%';
            body = 'Solo visual. La venta y la contabilidad conservan el precio original del POS.';
        } else if (v === 'plus50') {
            title = 'IMPRESION ESPECIAL: PRECIOS CON +50%';
            body = 'Solo visual. La venta y la contabilidad conservan el precio original del POS.';
        } else {
            title = '';
            body = '';
        }
        if (title) {
            noticeEl.innerHTML = '<div style="margin:8px 0; padding:6px 8px; background:#fff3cd; border:1px dashed #856404; font-size:11px; font-weight:bold;">' + title + '<br><span style="font-weight:normal;">' + body + '</span></div>';
            noticeEl.style.display = 'block';
        } else {
            noticeEl.style.display = 'none';
        }
    }

    // Al cambiar la selección de precio, actualizar notice y guardar
    document.getElementById('printPriceSelect').addEventListener('change', function() {
        persistSelect(this);
        applyNoticeFromSelect();
    });

    const formatSelect = document.getElementById('printFormatSelect');
    if (formatSelect) {
        formatSelect.addEventListener('change', function() {
            persistSelect(this);
            sync58MarginControls();
        });
    }

    const marginSelect = document.getElementById('printMarginSelect');
    if (marginSelect) {
        marginSelect.addEventListener('change', function() {
            persistSelect(this);
            sync58MarginControls();
        });
    }

    // Al cargar, sincronizar notice con lo que se mostró (GET params)
    (function syncNoticeOnLoad() {
        const url = new URL(window.location.href);
        const pricePreset = '<?php echo $pricePreset; ?>';
        if (pricePreset && pricePreset !== 'normal') {
            applyNoticeFromSelect();
        }
    })();
    </script>

    <!-- Script para Dúplex -->
    <script>
    function openDuoPrintModal() {
        const id1 = <?= $idVenta ?>;
        const id2 = prompt("Ingresa el ID del SEGUNDO ticket para imprimir en la misma hoja (o deja vacío para duplicar el actual):", "");
        if (id2 === null) return; // cancelado
        
        let url = `/ticket_duo_invoice.php?id1=${id1}`;
        if (id2.trim() !== "") {
            url += `&id2=${parseInt(id2)}`;
        }
        window.open(url, '_blank', 'width=900,height=800');
    }
    </script>

    <div class="text-center">
        <?php
        // Prioridad: 1. Banner de sucursal, 2. Marca empresa, 3. Logo ticket
        $tLogoPath = $branchBanner ?: ($config['marca_empresa_logo'] ?? $config['ticket_logo'] ?? '');
        if (!empty($tLogoPath) && file_exists(__DIR__ . '/' . $tLogoPath)):
        ?>
        <img class="ticket-brand-logo" src="<?php echo htmlspecialchars($tLogoPath) ?>?v=<?php echo filemtime(__DIR__ . '/' . $tLogoPath) ?>"
             style="max-width:240px; max-height:80px; display:block; margin:0 auto 6px;" alt="Logo">
        <?php endif; ?>
        <h2 class="ticket-brand-title" style="margin:0;"><?php echo htmlspecialchars($config['tienda_nombre']); ?></h2>
        <?php if (!empty($config['ticket_slogan'])): ?>
        <small class="ticket-brand-meta" style="font-style:italic;"><?php echo htmlspecialchars($config['ticket_slogan']); ?></small><br>
        <?php endif; ?>
        <small class="ticket-brand-meta"><?php echo htmlspecialchars($config['direccion']); ?></small><br>
        <small class="ticket-brand-meta">Tel: <?php echo htmlspecialchars($config['telefono']); ?></small>
        <?php if ($priceNoticeTitle !== ''): ?>
        <div id="priceNoticeDynamic" style="margin-top:6px; padding:6px 8px; background:#fff3cd; border:1px dashed #856404; font-size:11px; font-weight:bold;">
            <?php echo htmlspecialchars($priceNoticeTitle); ?><br>
            <span style="font-weight:normal;"><?php echo htmlspecialchars($priceNoticeBody); ?></span>
        </div>
        <?php else: ?>
        <div id="priceNoticeDynamic" style="display:none;"></div>
        <?php endif; ?>
    </div>

    <div class="border-top border-bottom mt-2">
        <table>
            <tr><td>Ticket:</td><td class="text-right fw-bold">#<?php echo str_pad($idVenta, 6, '0', STR_PAD_LEFT); ?></td></tr>
            <?php if ($config['ticket_mostrar_uuid'] ?? false): ?>
            <tr><td>UUID:</td><td class="text-right" style="font-size:9px;"><?php echo htmlspecialchars($venta['uuid_venta']); ?></td></tr>
            <?php endif; ?>
            <tr><td>Fecha:</td><td class="text-right"><?php echo date('d/m/Y H:i', strtotime($venta['fecha'])); ?></td></tr>
            <?php if ($config['ticket_mostrar_cajero'] ?? true): ?>
            <tr><td>Cajero:</td><td class="text-right fw-bold"><?php echo htmlspecialchars($cajero); ?></td></tr>
            <?php endif; ?>
            <?php if ($config['ticket_mostrar_canal'] ?? true): ?>
            <tr><td>Origen:</td><td class="text-right">
                <span class="canal-badge" style="background-color:<?php echo $canalColor; ?>!important;">
                    <?php echo $canalEmoji; ?> <?php echo htmlspecialchars($canalLabel); ?>
                </span>
            </td></tr>
            <?php endif; ?>
            <tr><td>Método Pago:</td><td class="text-right fw-bold"><?php echo htmlspecialchars($venta['metodo_pago']); ?></td></tr>
            
            <?php if (!empty($venta['tipo_servicio'])): ?>
                <tr><td colspan="2" class="text-center">
                    <div style="background: <?php echo $esMensajeria ? '#fff3cd' : '#f0f0f0'; ?>; padding: 5px; margin: 3px 0; border: 1px solid <?php echo $esMensajeria ? '#d39e00' : '#ccc'; ?>; font-weight: bold;">
                        📦 <?php echo $tipoServicioDisplay; ?>
                    </div>
                </td></tr>
            <?php endif; ?>

            <?php if ($esMensajeria): ?>
                <tr><td colspan="2" class="text-center">
                    <div class="delivery-highlight fw-bold">🛵 TICKET POR MENSAJERÍA</div>
                </td></tr>
                <?php if (!empty($venta['mensajero_nombre'])): ?>
                    <tr><td>Mensajero:</td><td class="text-right fw-bold"><?php echo htmlspecialchars($venta['mensajero_nombre']); ?></td></tr>
                <?php endif; ?>
            <?php endif; ?>
            
            <?php if ($cakeOptions !== null): ?>
                <tr><td colspan="2" class="text-center"><div class="delivery-highlight fw-bold">📅 FECHA SOLICITADA: <?php echo !empty($cakeOptions['fecha_solicitada']) ? date('d/m/Y', strtotime($cakeOptions['fecha_solicitada'])) : 'POR CONFIRMAR'; ?></div></td></tr>
            <?php elseif (!empty($venta['fecha_reserva'])): ?>
                <tr><td colspan="2" class="text-center">
                    <div class="delivery-highlight fw-bold">
                        📅 ENTREGA: <?php echo date('d/m/Y h:i A', strtotime($venta['fecha_reserva'])); ?>
                    </div>
                </td></tr>
            <?php endif; ?>

            <?php if (!empty($venta['cliente_nombre']) && !in_array($venta['cliente_nombre'], ['Mostrador', 'Consumidor Final', 'DEVOLUCIÓN'])): ?>
                <tr><td>Cliente:</td><td class="text-right fw-bold"><?php echo htmlspecialchars($venta['cliente_nombre']); ?></td></tr>
            <?php endif; ?>
            <?php if (!empty($venta['cliente_telefono'])): ?>
                <tr><td>Teléfono:</td><td class="text-right"><?php echo htmlspecialchars($venta['cliente_telefono']); ?></td></tr>
            <?php endif; ?>
            <?php if ($cakeOptions !== null): $cakeItems = isset($cakeOptions['items']) && is_array($cakeOptions['items']) ? $cakeOptions['items'] : [$cakeOptions]; foreach ($cakeItems as $cakeIndex=>$cakeItem): ?>
                <tr><td colspan="2"><strong><?php echo ($cakeItem['model'] ?? '') === 'dulce' ? 'Dulce' : 'Cake'; ?> <?php echo (int)$cakeIndex+1; ?></strong></td></tr>
                <?php foreach (['nombre'=>'Modelo','flavor'=>'Panetela o sabor','filling'=>'Relleno','coverage'=>'Cobertura','meringue_color'=>'Color','extra'=>'Extra'] as $key=>$label): if (!empty($cakeItem[$key])): ?>
                <tr><td><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>:</td><td class="text-right"><?php echo htmlspecialchars((string)$cakeItem[$key], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <?php endif; endforeach; endforeach; endif; ?>
            <?php if (!empty($venta['cliente_direccion'])): ?>
                <tr><td colspan="2" style="font-size:11px; padding-top: 3px;">
                    <strong>Dirección:</strong><br>
                    <?php echo htmlspecialchars($venta['cliente_direccion']); ?>
                </td></tr>
            <?php endif; ?>
            <?php if (!empty($venta['notas'])): ?>
                <tr><td colspan="2" style="font-size:11px; padding-top: 3px; border-top: 1px dashed #ccc; margin-top: 3px;">
                    <strong>Notas:</strong><br>
                    <em><?php echo htmlspecialchars($venta['notas']); ?></em>
                </td></tr>
            <?php endif; ?>
        </table>
    </div>

    <table class="items-table">
        <thead>
            <tr>
                <th align="left">Cant</th>
                <th align="left">Descripción</th>
                <th align="right">P.Unit</th>
                <th align="right">Total</th>
            </tr>
        </thead>
        <tbody>
            <?php 
            $itemCount = 0;
            foreach($items as $item): 
                $sub = $item['subtotal_display'];
                $itemCount++;
                $displayName = (string)($item['nombre_producto'] ?? '');
                $note = trim((string)($item['nota_cocina'] ?? ''));
                if ($note !== '') {
                    $displayName .= ' (' . $note . ')';
                }
                $qtyValue = floatval($item['cantidad']);
                $qtyDisplay = (abs($qtyValue - round($qtyValue)) < 0.00001)
                    ? number_format((int)round($qtyValue), 0)
                    : rtrim(rtrim(number_format($qtyValue, 2, '.', ''), '0'), '.');
            ?>
            <tr>
                <td class="qty-item"><?php echo $qtyDisplay; ?></td>
                <td class="desc-item"><?php echo htmlspecialchars($displayName); ?></td>
                <td align="right" class="money-item">$<?php echo number_format($item['precio_display'], 2); ?></td>
                <td align="right" class="money-item">$<?php echo number_format($sub, 2); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <?php if ($config['ticket_mostrar_items_count'] ?? true): ?>
        <tfoot>
            <tr style="border-top: 2px solid #000;">
                <td colspan="3" class="text-right fw-bold">Total Items: <?php echo $itemCount; ?></td>
                <td></td>
            </tr>
        </tfoot>
        <?php endif; ?>
    </table>

    <div class="total-section">
        <table>
            <?php if($venta['tipo_servicio'] === 'reserva' && !empty($venta['abono'])): ?>
                <?php if ($hayEnvio): ?>
                    <tr><td class="label-item">Subtotal productos:</td><td class="text-right value-item">$<?php echo number_format($subtotalItemsDisplay, 2); ?></td></tr>
                    <tr><td class="label-item">Costo mensajería:</td><td class="text-right value-item">$<?php echo number_format($costoEnvio, 2); ?></td></tr>
                    <tr style="border-top: 1px dashed #000;"><td colspan="2"></td></tr>
                <?php endif; ?>
                <tr><td class="label-item"><?php echo $hayEnvio ? 'Total pedido:' : 'Subtotal:'; ?></td><td class="text-right value-item">$<?php echo number_format($totalDisplay, 2); ?></td></tr>
                <tr><td class="label-item">Abono Recibido:</td><td class="text-right value-item" style="color: #28a745;">-$<?php echo number_format($abonoDisplay, 2); ?></td></tr>
                <tr style="border-top: 2px solid #000; padding-top: 5px;">
                    <td class="fw-bold" style="font-size:14px;">PENDIENTE:</td>
                    <td class="text-right fw-bold" style="font-size:18px; color: #dc3545;">
                        $<?php echo number_format($pendienteDisplay, 2); ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php if ($hayEnvio): ?>
                    <tr>
                        <td class="label-item">Subtotal productos:</td>
                        <td class="text-right value-item">$<?php echo number_format($subtotalItemsDisplay, 2); ?></td>
                    </tr>
                    <tr>
                        <td class="label-item">Costo mensajería:</td>
                        <td class="text-right value-item">$<?php echo number_format($costoEnvio, 2); ?></td>
                    </tr>
                    <tr style="border-top: 1px dashed #000;"><td colspan="2"></td></tr>
                <?php endif; ?>
                <tr>
                    <td colspan="2">
                        <div class="total-pay-row">
                            <span class="total-pay-label fw-bold">TOTAL A PAGAR:</span>
                            <span class="total-pay-value fw-bold">$<?php echo number_format($totalDisplay, 2); ?></span>
                        </div>
                    </td>
                </tr>
                <?php if ($priceNoticeTitle !== ''): ?>
                    <tr><td colspan="2" class="text-center" style="font-size:10px; padding-top: 4px; border-top: 1px dashed #000;">
                        Total original POS: <strong>$<?php echo number_format($venta['total'], 2); ?></strong>
                    </td></tr>
                <?php endif; ?>
                <?php if (!empty($venta['metodo_pago'])): ?>
                    <tr><td colspan="2" class="text-center" style="font-size:11px; padding-top: 5px; border-top: 1px dashed #000;">
                        💳 Pagado con: <strong><?php echo htmlspecialchars($venta['metodo_pago']); ?></strong>
                    </td></tr>
                <?php endif; ?>
                <?php if (count($paymentBreakdown) > 1 || strtolower((string)$venta['metodo_pago']) === 'mixto'): ?>
                    <tr><td colspan="2" style="padding-top:4px;">
                        <table style="width:100%; font-size:11px;">
                            <?php foreach ($paymentBreakdown as $payRow): ?>
                            <tr>
                                <td style="padding:1px 0 1px 8px;">- <?php echo htmlspecialchars((string)$payRow['metodo_pago']); ?></td>
                                <td class="text-right fw-bold" style="padding:1px 0;">$<?php echo number_format((float)$payRow['monto'], 2); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </td></tr>
                <?php endif; ?>
                <?php
                $monedaTk = $venta['moneda'] ?? 'CUP';
                $tcTk     = floatval($venta['tipo_cambio'] ?? 1.0);
                $montoOTk = floatval($venta['monto_moneda_original'] ?? 0);
                if ($monedaTk !== 'CUP' && $tcTk > 1.0 && $montoOTk > 0):
                ?>
                <tr><td colspan="2" class="text-center" style="font-size:10px; color:#666; border-top:1px dashed #000; padding-top:3px;">
                    Pagado en <?= htmlspecialchars($monedaTk) ?>: <b><?= htmlspecialchars($monedaTk) ?> <?= number_format($montoOTk, 2) ?></b>
                    (TC: 1 <?= htmlspecialchars($monedaTk) ?> = <?= number_format($tcTk, 2) ?> CUP)
                </td></tr>
                <?php endif; ?>
            <?php endif; ?>
        </table>
    </div>

    <div class="text-center mt-3 border-top pt-2">
        <p class="fw-bold" style="margin:0;"><?php echo htmlspecialchars($config['mensaje_final']); ?></p>
        <small>Sistema <?= htmlspecialchars(config_loader_system_name()) ?> v3.0</small>
    </div>

    <?php if ($config['ticket_mostrar_qr'] ?? true): ?>
    <?php if ($viaQr): ?>
        <?php
        // Determinar estado según tipo de orden
        $esReserva = ($venta['tipo_servicio'] === 'reserva');
        $statusRaw = $esReserva
            ? strtoupper(trim($venta['estado_reserva'] ?? 'PENDIENTE'))
            : strtolower(trim($venta['estado_pago']   ?? 'pendiente'));
        $statusMap = [
            'PENDIENTE'      => ['🕐', 'EN REVISIÓN',         '#92400e', '#fef3c7', '#f59e0b'],
            'CONFIRMADO'     => ['✅', 'CONFIRMADO',           '#14532d', '#dcfce7', '#22c55e'],
            'EN_PREPARACION' => ['👨‍🍳', 'EN PREPARACIÓN',     '#1e3a8a', '#dbeafe', '#3b82f6'],
            'LISTO'          => ['📦', 'LISTO PARA ENTREGAR',  '#4c1d95', '#ede9fe', '#8b5cf6'],
            'ENTREGADO'      => ['🎉', 'ENTREGADO',            '#14532d', '#dcfce7', '#16a34a'],
            'CANCELADO'      => ['❌', 'CANCELADO',            '#7f1d1d', '#fee2e2', '#dc2626'],
            'confirmado'     => ['✅', 'PAGO CONFIRMADO',      '#14532d', '#dcfce7', '#22c55e'],
            'pendiente'      => ['🕐', 'PAGO PENDIENTE',       '#92400e', '#fef3c7', '#f59e0b'],
            'verificando'    => ['🔍', 'VERIFICANDO PAGO',     '#1e3a8a', '#dbeafe', '#3b82f6'],
            'rechazado'      => ['❌', 'PAGO RECHAZADO',       '#7f1d1d', '#fee2e2', '#dc2626'],
        ];
        [$emoji, $label, $textColor, $bgColor, $borderColor] = $statusMap[$statusRaw]
            ?? ['❓', strtoupper($statusRaw), '#374151', '#f3f4f6', '#6b7280'];
        ?>
        <div class="text-center mt-3 border-top pt-3">
            <div style="background:<?php echo $bgColor ?>; border:3px solid <?php echo $borderColor ?>;
                        border-radius:10px; padding:18px 12px; margin:6px 0;
                        print-color-adjust:exact; -webkit-print-color-adjust:exact;">
                <div style="font-size:36px; line-height:1;"><?php echo $emoji; ?></div>
                <div style="font-size:22px; font-weight:bold; color:<?php echo $textColor ?>;
                            margin-top:8px; letter-spacing:1px; line-height:1.2;">
                    <?php echo htmlspecialchars($label); ?>
                </div>
                <div style="font-size:10px; color:#666; margin-top:6px;">
                    Orden #<?php echo str_pad($idVenta, 6, '0', STR_PAD_LEFT); ?>
                    &nbsp;·&nbsp; <?php echo date('d/m/Y', strtotime($venta['fecha'])); ?>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="text-center mt-3 border-top pt-2">
            <small style="font-size:10px; display:block; margin-bottom:4px;">Escanea para ver el estado de tu orden</small>
            <div id="qrcode" style="display:inline-block;"></div>
        </div>
        <script>
            var ticketUrl = '<?php
                $qrBase = rtrim(trim((string)($config['ticket_qr_url_base'] ?? '')), '/');
                if ($qrBase === '') {
                    $scheme   = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $qrBase   = $scheme . '://' . $_SERVER['HTTP_HOST'];
                }
                $scriptPath = strtok($_SERVER['REQUEST_URI'] ?? '/ticket_view.php', '?');
                echo $cakeTrackingToken !== '' ? $qrBase . '/cakes_estado.php?token=' . $cakeTrackingToken : $qrBase . $scriptPath . '?id=' . $idVenta . '&source=qr';
            ?>';
            new QRCode(document.getElementById('qrcode'), {
                text: ticketUrl,
                width: 120,
                height: 120,
                colorDark: '#000000',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });
        </script>
    <?php endif; ?>
    <?php endif; ?>
</div><!-- /ticket-paper -->

<script>
function printWithFormat(fmt, marginPreset) {
    // Eliminar @page previo si existe
    const old = document.getElementById('_pgStyle');
    if (old) old.remove();
    document.body.classList.remove('fmt-58', 'fmt-80', 'fmt-a4');
    document.body.style.width = '';

    const s = document.createElement('style');
    s.id = '_pgStyle';

    if (fmt === '58mm') {
        const marginSel = document.getElementById('printMarginSelect');
        const preset = PRINT_58_MARGIN_PRESETS[marginPreset] ? marginPreset : (marginSel && PRINT_58_MARGIN_PRESETS[marginSel.value] ? marginSel.value : 'normal');
        const cfg = apply58MarginPresetStyles(preset);
        document.body.classList.add('fmt-58');
        document.body.style.width = cfg.contentWidth;
        // El contenido se adapta al preset elegido y evita el recorte del lado derecho
        s.textContent = '@page { size: 58mm auto; margin: ' + cfg.pageMargin + '; }';
    } else if (fmt === 'a4') {
        document.body.classList.add('fmt-a4');
        // Márgenes explícitos: evita que el navegador recorte el último carácter
        s.textContent = '@page { size: A4 portrait; margin: 15mm 20mm; }';
    } else {
        // 80mm (predeterminado)
        document.body.classList.add('fmt-80');
        document.body.style.width = '300px';
        // 80mm - 4mm de márgenes = 76mm de área útil
        s.textContent = '@page { size: 80mm auto; margin: 1mm 2mm; }';
    }

    document.head.appendChild(s);
    window.print();
}

function printWithMarkup(pct) {
    const url = new URL(window.location.href);
    url.searchParams.set('markup_pct', String(pct));
    url.searchParams.set('autoprint', '1');
    window.open(url.toString(), '_blank', 'width=420,height=800');
}

function applyPriceSelectionToUrl(url) {
    const sel = document.getElementById('printPriceSelect');
    const value = sel ? sel.value : 'normal';
    url.searchParams.delete('markup_pct');
    url.searchParams.delete('price_view');
    if (value === 'minus10') {
        url.searchParams.set('markup_pct', '-10');
    } else if (value === 'plus10') {
        url.searchParams.set('markup_pct', '10');
    } else if (value === 'plus20') {
        url.searchParams.set('markup_pct', '20');
    } else if (value === 'plus50') {
        url.searchParams.set('markup_pct', '50');
    } else if (value === 'mayorista') {
        url.searchParams.set('price_view', 'mayorista');
    }
    return url;
}

function printSelectedDocument() {
    const formatSel = document.getElementById('printFormatSelect');
    const marginSel = document.getElementById('printMarginSelect');
    const docSel = document.getElementById('printDocumentSelect');
    const format = formatSel ? formatSel.value : '80mm';
    const doc = docSel ? docSel.value : 'ticket';
    const margin58 = marginSel ? marginSel.value : 'normal';

    if (doc === 'ticket') {
        const url = applyPriceSelectionToUrl(new URL(window.location.href));
        url.searchParams.set('autoprint', '1');
        url.searchParams.set('format', format);
        if (format === '58mm') {
            url.searchParams.set('margin_58', margin58);
        } else {
            url.searchParams.delete('margin_58');
        }
        window.open(url.toString(), '_blank', 'width=420,height=800');
        return;
    }

    if (doc === 'factura' || doc === 'factura_eco') {
        const url = new URL('/ticket_to_invoice.php', window.location.origin);
        url.searchParams.set('id', '<?php echo $idVenta; ?>');
        url.searchParams.set('autoprint', '1');
        if (doc === 'factura_eco') {
            url.searchParams.set('eco', '1');
            url.searchParams.set('format', 'a4');
        } else {
            url.searchParams.set('format', format);
        }
        applyPriceSelectionToUrl(url);
        window.open(url.toString(), '_blank', 'width=960,height=900');
        return;
    }

    const url = new URL('comprobante_ventas.php', window.location.href);
    url.searchParams.set('id', '<?php echo $idVenta; ?>');
    url.searchParams.set('autoprint', '1');
    url.searchParams.set('format', format);
    applyPriceSelectionToUrl(url);
    window.open(url.toString(), '_blank', 'width=960,height=900');
}

function closeEcoPrintModal() {
    const modal = document.getElementById('ecoPrintModal');
    if (modal) modal.remove();
}

function openEcoPrintModal() {
    closeEcoPrintModal();

    const modal = document.createElement('div');
    modal.id = 'ecoPrintModal';
    modal.style.cssText = `
        position: fixed; inset: 0; background: rgba(0,0,0,0.6);
        display: flex; align-items: center; justify-content: center;
        z-index: 100000; padding: 18px;
    `;

    const content = document.createElement('div');
    content.style.cssText = `
        width: min(520px, 100%); background: #fff; border-radius: 14px;
        box-shadow: 0 18px 60px rgba(0,0,0,0.35); padding: 18px;
        font-family: Arial, sans-serif; color: #111;
    `;

    content.innerHTML = `
        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:14px;">
            <div>
                <div style="font-size:18px; font-weight:800; margin-bottom:4px;">Impresión ECO A4</div>
                <div style="font-size:12px; color:#6b7280; line-height:1.4;">
                    Elige si quieres una factura por hoja, dos iguales por hoja o dos tickets distintos en media hoja con corte.
                </div>
            </div>
            <button type="button" onclick="closeEcoPrintModal()" style="border:none; background:#f3f4f6; color:#374151; border-radius:8px; width:32px; height:32px; cursor:pointer; font-size:18px;">×</button>
        </div>

        <div style="display:grid; gap:10px;">
            <button type="button" onclick="ecoPrintSingle()" style="padding:12px 14px; border:none; border-radius:10px; background:#111827; color:#fff; font-weight:700; cursor:pointer; text-align:left;">
                1 vez por hoja
                <div style="font-size:12px; font-weight:400; opacity:.8; margin-top:3px;">Factura A4 minimalista en una sola hoja.</div>
            </button>

            <button type="button" onclick="ecoPrintDoubleSame()" style="padding:12px 14px; border:none; border-radius:10px; background:#374151; color:#fff; font-weight:700; cursor:pointer; text-align:left;">
                2 veces por hoja
                <div style="font-size:12px; font-weight:400; opacity:.8; margin-top:3px;">La misma factura arriba y abajo en una hoja A4 con corte.</div>
            </button>

            <div style="border:1px solid #e5e7eb; border-radius:10px; padding:12px;">
                <div style="font-weight:700; margin-bottom:8px;">Mitad superior + otro ticket en la inferior</div>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <input id="ecoSecondTicketId" type="number" min="1" placeholder="Código del otro ticket" style="flex:1; min-width:180px; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:14px;">
                    <button type="button" onclick="ecoPrintSplit()" style="padding:10px 14px; border:none; border-radius:8px; background:#0d6efd; color:#fff; font-weight:700; cursor:pointer;">Imprimir corte</button>
                </div>
                <div style="font-size:12px; color:#6b7280; margin-top:8px; line-height:1.4;">
                    La primera factura queda en la mitad superior de la hoja y la segunda en la mitad inferior con línea de tijera al centro.
                </div>
            </div>
        </div>
    `;

    modal.appendChild(content);
    modal.addEventListener('click', function (e) {
        if (e.target === modal) closeEcoPrintModal();
    });
    document.body.appendChild(modal);
    const input = document.getElementById('ecoSecondTicketId');
    if (input) setTimeout(() => input.focus(), 50);
}

function ecoPrintSingle() {
    const url = new URL('/ticket_to_invoice.php', window.location.origin);
    url.searchParams.set('id', '<?php echo $idVenta; ?>');
    url.searchParams.set('autoprint', '1');
    url.searchParams.set('eco', '1');
    url.searchParams.set('format', 'a4');
    applyPriceSelectionToUrl(url);
    closeEcoPrintModal();
    window.open(url.toString(), '_blank', 'width=960,height=900');
}

function ecoPrintDoubleSame() {
    const url = new URL('/ticket_duo_invoice.php', window.location.origin);
    url.searchParams.set('id1', '<?php echo $idVenta; ?>');
    closeEcoPrintModal();
    window.open(url.toString(), '_blank', 'width=980,height=900');
}

function ecoPrintSplit() {
    const input = document.getElementById('ecoSecondTicketId');
    const id2 = input ? parseInt(input.value, 10) : 0;
    if (!id2 || id2 === <?php echo (int)$idVenta; ?>) {
        alert('Ingresa un código de ticket diferente.');
        if (input) input.focus();
        return;
    }
    const url = new URL('/ticket_duo_invoice.php', window.location.origin);
    url.searchParams.set('id1', '<?php echo $idVenta; ?>');
    url.searchParams.set('id2', String(id2));
    closeEcoPrintModal();
    window.open(url.toString(), '_blank', 'width=980,height=900');
}

<?php if ($autoPrint): ?>
window.addEventListener('load', function () {
    setTimeout(function () {
        const url = new URL(window.location.href);
        const fmt = url.searchParams.get('format') || '80mm';
        const margin58 = url.searchParams.get('margin_58') || '';
        printWithFormat(fmt, margin58);
    }, 250);
});
<?php endif; ?>

// ===== WHATSAPP MODAL =====
function openWhatsAppModal(idVenta) {
    const currentDocRaw = (document.getElementById('printDocumentSelect') || {}).value || 'ticket';
    const currentDoc = currentDocRaw === 'factura_eco' ? 'factura' : currentDocRaw;
    const currentPrice = (document.getElementById('printPriceSelect') || {}).value || 'normal';
    const ticketPhone = String(<?= json_encode((string)($venta['cliente_telefono'] ?? '')) ?> || '').trim();
    const ticketClientName = String(<?= json_encode((string)($venta['cliente_nombre'] ?? '')) ?> || '').trim();
    const ticketClientId = <?= (int)($venta['id_cliente'] ?? 0) ?>;
    const modal = document.createElement('div');
    modal.id = 'whatsappModal';
    modal.style.cssText = `
        position: fixed; top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(0,0,0,0.6); display: flex; align-items: center;
        justify-content: center; z-index: 99999; padding: 20px;
    `;

    const content = document.createElement('div');
    content.style.cssText = `
        background: white; border-radius: 12px; padding: 25px;
        max-width: 450px; width: 100%; box-shadow: 0 10px 40px rgba(0,0,0,0.3);
        max-height: 90vh; overflow-y: auto;
    `;

    content.innerHTML = `
        <h4 style="margin-top: 0; color: #333;">
            <i class="fab fa-whatsapp" style="color: #25d366; margin-right: 10px;"></i>
            Enviar por WhatsApp
        </h4>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: 600; margin-bottom: 8px; color: #333;">
                Tipo de Documento:
            </label>
            <select id="tipoDocumento" style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px;">
                <option value="comprobante">📄 Comprobante Premium</option>
                <option value="ticket">🎫 Ticket de Venta</option>
                <option value="factura">📋 Factura</option>
            </select>
        </div>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: 600; margin-bottom: 8px; color: #333;">
                Precio visual:
            </label>
            <input id="precioVisualWhatsApp" type="text" readonly value="" style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; background: #f8f9fa; color: #495057;">
            <small style="color: #666; margin-top: 5px; display: block;">Se enviará con el mismo ajuste visual seleccionado arriba</small>
        </div>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: 600; margin-bottom: 8px; color: #333;">
                Enviar a:
            </label>
            <select id="contactoWhatsApp" style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px;">
                <option value="">Cargando contactos...</option>
            </select>
            <small style="color: #666; margin-top: 5px; display: block;">Se cargarán los contactos guardados en el cliente</small>
        </div>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: 600; margin-bottom: 8px; color: #333;">
                Mensaje (Opcional):
            </label>
            <textarea id="mensajeWhatsApp" style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-family: inherit; font-size: 14px; resize: vertical; min-height: 80px;" placeholder="Ej: Aquí está tu comprobante. Gracias por tu compra."></textarea>
        </div>

        <div style="display: flex; gap: 10px;">
            <button onclick="enviarPorWhatsApp(${idVenta})" style="flex: 1; padding: 12px; background: #25d366; color: white; border: none; border-radius: 5px; font-weight: 600; cursor: pointer; font-size: 14px;">
                ✓ Enviar
            </button>
            <button onclick="cerrarWhatsAppModal()" style="flex: 1; padding: 12px; background: #e9ecef; color: #333; border: none; border-radius: 5px; font-weight: 600; cursor: pointer; font-size: 14px;">
                Cancelar
            </button>
        </div>

        <div id="whatsappStatus" style="margin-top: 15px; padding: 12px; border-radius: 5px; display: none; text-align: center; font-size: 14px;"></div>
    `;

    modal.appendChild(content);
    document.body.appendChild(modal);

    const tipoDocumento = document.getElementById('tipoDocumento');
    if (tipoDocumento) {
        tipoDocumento.value = currentDoc;
    }

    const precioVisual = document.getElementById('precioVisualWhatsApp');
    if (precioVisual) {
        precioVisual.value = getPriceSelectionLabel(currentPrice);
    }

    // Cargar contactos
    cargarContactosWhatsApp(idVenta, {
        ticketPhone,
        ticketClientName,
        ticketClientId
    });
}

function cerrarWhatsAppModal() {
    const modal = document.getElementById('whatsappModal');
    if (modal) modal.remove();
}

function cargarContactosWhatsApp(idVenta, ticketInfo = {}) {
    const select = document.getElementById('contactoWhatsApp');
    if (!select) return;

    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 12000);
    const url = new URL('whatsapp_contacts.php', window.location.href);
    if (idVenta) url.searchParams.set('id_venta', String(idVenta));
    if (ticketInfo.ticketClientId) url.searchParams.set('client_id', String(ticketInfo.ticketClientId));

    fetch(url.toString(), { signal: controller.signal })
        .then(async r => {
            const txt = await r.text();
            try {
                return JSON.parse(txt);
            } catch (e) {
                throw new Error('Respuesta inválida del servidor');
            }
        })
        .then(data => {
            clearTimeout(timeout);
            const select = document.getElementById('contactoWhatsApp');
            if (!select) return;
            if (data.status === 'success') {
                select.innerHTML = '<option value="">Selecciona un contacto...</option>';

                const ticketDigits = String(ticketInfo.ticketPhone || '').replace(/\D+/g, '');
                const ticketName = String(ticketInfo.ticketClientName || '').trim();
                const ticketId = parseInt(ticketInfo.ticketClientId || 0, 10) || 0;
                const contactos = Array.isArray(data.contactos) ? data.contactos.slice() : [];
                if (ticketDigits) {
                    contactos.sort((a, b) => {
                        const aDigits = String(a.whatsapp || '').replace(/\D+/g, '');
                        const bDigits = String(b.whatsapp || '').replace(/\D+/g, '');
                        const aMatch = aDigits === ticketDigits ? 0 : 1;
                        const bMatch = bDigits === ticketDigits ? 0 : 1;
                        if (aMatch !== bMatch) return aMatch - bMatch;
                        if (ticketId > 0) {
                            const aName = String(a.nombre || '').toLowerCase();
                            const bName = String(b.nombre || '').toLowerCase();
                            const tName = ticketName.toLowerCase();
                            const aNameMatch = aName.includes(tName) ? 0 : 1;
                            const bNameMatch = bName.includes(tName) ? 0 : 1;
                            if (aNameMatch !== bNameMatch) return aNameMatch - bNameMatch;
                        }
                        return String(a.nombre || '').localeCompare(String(b.nombre || ''), 'es');
                    });
                }

                contactos.forEach(c => {
                    const option = document.createElement('option');
                    option.value = c.whatsapp;
                    option.textContent = `${c.nombre} (${c.whatsapp})`;
                    select.appendChild(option);
                });

                if (!contactos.length) {
                    select.innerHTML = '<option value="">No hay contactos con WhatsApp</option>';
                } else if (ticketDigits) {
                    const preferred = Array.from(select.options).find(opt => {
                        const digits = String(opt.value || '').replace(/\D+/g, '');
                        return digits === ticketDigits;
                    });
                    if (preferred) {
                        select.value = preferred.value;
                    }
                }
            } else {
                select.innerHTML = '<option value="">Error: ' + (data.msg || 'sin contactos') + '</option>';
                console.error('WhatsApp contacts error:', data.msg || data);
            }
        })
        .catch(e => {
            clearTimeout(timeout);
            const select = document.getElementById('contactoWhatsApp');
            if (select) {
                const msg = (e.name === 'AbortError') ? 'Tiempo de espera agotado' : 'Error de conexión';
                select.innerHTML = '<option value="">' + msg + '</option>';
            }
            console.error('Error:', e);
        });
}

function enviarPorWhatsApp(idVenta) {
    const tipoDocRaw = document.getElementById('tipoDocumento').value;
    const tipoDoc = tipoDocRaw === 'factura_eco' ? 'factura' : tipoDocRaw;
    const whatsapp = document.getElementById('contactoWhatsApp').value;
    const mensaje = document.getElementById('mensajeWhatsApp').value;
    const status = document.getElementById('whatsappStatus');
    const priceSelection = (document.getElementById('printPriceSelect') || {}).value || 'normal';

    if (!whatsapp) {
        status.style.display = 'block';
        status.style.background = '#fee';
        status.style.color = '#c33';
        status.textContent = '❌ Selecciona un contacto';
        return;
    }

    status.style.display = 'block';
    status.style.background = '#e3f2fd';
    status.style.color = '#1976d2';
    status.textContent = '⏳ Enviando...';

    const formData = new FormData();
    formData.append('id_venta', idVenta);
    formData.append('tipo_doc', tipoDoc);
    formData.append('source', 'single_ticket');
    formData.append('whatsapp', whatsapp);
    formData.append('mensaje', mensaje);
    if (priceSelection === 'mayorista') {
        formData.append('price_view', 'mayorista');
    } else {
        formData.append('markup_pct', String(mapPriceSelectionToMarkup(priceSelection)));
    }

    fetch('ticket_whatsapp_send.php?action=send', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            status.style.background = '#e8f5e9';
            status.style.color = '#2e7d32';
            status.textContent = '✓ ' + data.msg;
            setTimeout(() => cerrarWhatsAppModal(), 2000);
        } else {
            status.style.background = '#fee';
            status.style.color = '#c33';
            status.textContent = '❌ Error: ' + data.msg;
        }
    })
    .catch(e => {
        status.style.background = '#fee';
        status.style.color = '#c33';
        status.textContent = '❌ Error: ' + e.message;
        console.error('Error:', e);
    });
}

function mapPriceSelectionToMarkup(selection) {
    switch (selection) {
        case 'minus10':
            return -10;
        case 'plus10':
            return 10;
        case 'plus20':
            return 20;
        case 'plus50':
            return 50;
        default:
            return 0;
    }
}

function getPriceSelectionLabel(selection) {
    switch (selection) {
        case 'minus10':
            return 'Bajar 10%';
        case 'plus10':
            return 'Subir 10%';
        case 'plus20':
            return 'Subir 20%';
        case 'plus50':
            return 'Subir 50%';
        case 'mayorista':
            return 'Precio mayorista';
        default:
            return 'Precio normal';
    }
}
</script>
<?php include_once __DIR__ . '/lan_footer.php'; ?>
</body>
</html>
