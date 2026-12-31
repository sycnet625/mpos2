<?php
// ARCHIVO: /var/www/palweb/api/reportes_caja.php
ini_set('display_errors', 0);
require_once 'db.php';
require_once 'accounting_helpers.php';


// ---------------------------------------------------------
// 🔒 SEGURIDAD: VERIFICACIÓN DE SESIÓN
// ---------------------------------------------------------
session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

// 1. CARGAR CONFIG
require_once 'config_loader.php';
require_once 'informe_proveedores_helper.php';

$empresaID = intval($_SESSION['id_empresa'] ?? $config['id_empresa'] ?? 1);
$sucursalID = intval($_SESSION['id_sucursal'] ?? $config['id_sucursal'] ?? 1);
$almacenID = intval($_SESSION['id_almacen'] ?? $config['id_almacen'] ?? 1);
$proveedoresFiltro = proveedores_listar($pdo, $empresaID);
$fProveedor = trim((string)($_GET['proveedor'] ?? ''));
if ($fProveedor !== '' && !in_array($fProveedor, array_column($proveedoresFiltro, 'nombre'), true)) $fProveedor = '';

// 2. DETERMINAR SESIÓN
$idSesion = isset($_GET['id']) ? intval($_GET['id']) : 0;
$sesion = null;

if ($idSesion > 0) {
    $stmt = $pdo->prepare("SELECT * FROM caja_sesiones WHERE id = ? AND id_empresa = ? AND id_sucursal = ? AND id_almacen = ?");
    $stmt->execute([$idSesion, $empresaID, $sucursalID, $almacenID]);
    $sesion = $stmt->fetch(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo->prepare("SELECT * FROM caja_sesiones WHERE estado = 'ABIERTA' AND id_empresa = ? AND id_sucursal = ? AND id_almacen = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$empresaID, $sucursalID, $almacenID]);
    $sesion = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$sesion) {
    $stmt = $pdo->prepare("SELECT * FROM caja_sesiones WHERE id_empresa = ? AND id_sucursal = ? AND id_almacen = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$empresaID, $sucursalID, $almacenID]);
    $sesion = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$sesion) die("<h1>No hay registros de caja disponibles.</h1>");
$idSesion = $sesion['id'];

$canalMap = [
    'Web'        => ['#0ea5e9', '🌐', 'Web'],
    'POS'        => ['#6366f1', '🖥️', 'POS'],
    'WhatsApp'   => ['#22c55e', '💬', 'WhatsApp'],
    'Teléfono'   => ['#f59e0b', '📞', 'Tel.'],
    'Kiosko'     => ['#8b5cf6', '📱', 'Kiosko'],
    'Presencial' => ['#475569', '🙋', 'Presencial'],
    'ICS'        => ['#94a3b8', '📥', 'ICS'],
    'Otro'       => ['#94a3b8', '❓', 'Otro'],
];
function getCanalBadgeRC($canal, $map) {
    [$bg, $emoji, $label] = $map[$canal] ?? $map['Otro'];
    return "<span style=\"display:inline-flex;align-items:center;gap:4px;"
         . "background-color:{$bg}!important;color:white!important;"
         . "padding:2px 9px;border-radius:20px;font-size:.65rem;font-weight:700;"
         . "white-space:nowrap;print-color-adjust:exact;-webkit-print-color-adjust:exact;\">"
         . "{$emoji} {$label}</span>";
}

// 3. OBTENER DATOS
$sqlTickets = "SELECT * FROM ventas_cabecera WHERE id_caja = ? AND id_empresa = ? AND id_sucursal = ? AND id_almacen = ? AND " . ventas_reales_where_clause() . " ORDER BY id DESC";
$stmtT = $pdo->prepare($sqlTickets);
$stmtT->execute([$idSesion, $empresaID, $sucursalID, $almacenID]);
$tickets = $stmtT->fetchAll(PDO::FETCH_ASSOC);

// Detalles
// CORRECCIÓN: JOIN por p.codigo (El ID numérico ya no existe)
$sqlDetalles = "SELECT d.*, p.nombre, p.codigo, p.costo, p.categoria, p.proveedor
                FROM ventas_detalle d
                JOIN ventas_cabecera v ON d.id_venta_cabecera = v.id
                JOIN productos p ON d.id_producto = p.codigo AND p.id_empresa = v.id_empresa
                WHERE v.id_caja = ? AND v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ? AND " . ventas_reales_where_clause('v');
$stmtD = $pdo->prepare($sqlDetalles);
$stmtD->execute([$idSesion, $empresaID, $sucursalID, $almacenID]);
$allDetalles = $stmtD->fetchAll(PDO::FETCH_ASSOC);

$detallesPorTicket = [];
$totalCosto = 0;
$totalVentaBruta = 0;

foreach ($allDetalles as $d) {
    $detallesPorTicket[$d['id_venta_cabecera']][] = $d;
    $totalCosto += ($d['cantidad'] * ($d['costo_unitario'] ?? $d['costo']));
    $totalVentaBruta += ($d['cantidad'] * $d['precio']);
}

// 4. KPIs
$totalVentaNeta = 0;        // Pagos de ventas, excluyendo gastos de casa
$ventasReales = 0;          // Suma de tickets positivos que sí son ventas
$metodosPago = [];
$conteoTickets = 0;
$cantDevoluciones = 0;
$valorDevoluciones = 0;

$horaInicio = strtotime($sesion['fecha_apertura']);
$horaFin = $sesion['fecha_cierre'] ? strtotime($sesion['fecha_cierre']) : time();
$horasOperacion = max(1, round(($horaFin - $horaInicio) / 3600, 2));

// Calcular pagos de ventas desde ventas_pagos (sin tickets de gasto de casa).
$sqlTotalPagos = "SELECT SUM(vp.monto) as total
                  FROM ventas_pagos vp
                  JOIN ventas_cabecera v ON v.id = vp.id_venta_cabecera
                  WHERE v.id_caja = ? AND v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
                    AND " . ventas_ingresos_where_clause('v');
$stmtTP = $pdo->prepare($sqlTotalPagos);
$stmtTP->execute([$idSesion, $empresaID, $sucursalID, $almacenID]);
$totalVentaNeta = floatval($stmtTP->fetchColumn() ?? 0);

$gastosCasaTicketIds = [];
$ventasPositivasTicketIds = [];
foreach ($tickets as $t) {
    if (ticket_es_gasto_casa($t) && (float)$t['total'] > 0) {
        $gastosCasaTicketIds[(int)$t['id']] = true;
    }
    if ((float)$t['total'] > 0 && !ticket_es_gasto_casa($t)) {
        $ventasPositivasTicketIds[(int)$t['id']] = true;
    }

    // Ventas reales = solo tickets positivos
    if ($t['total'] > 0 && !ticket_es_gasto_casa($t)) {
        $ventasReales += $t['total'];
        $conteoTickets++;
    }

    if ($t['total'] < 0 || $t['cliente_nombre'] === 'DEVOLUCIÓN') {
        $cantDevoluciones++;
        $valorDevoluciones += abs($t['total']);
    }

    if (!isset($metodosPago[$t['metodo_pago']])) $metodosPago[$t['metodo_pago']] = 0;
    $metodosPago[$t['metodo_pago']] += $t['total'];
}

// Total de tickets cobrados con la opción que el POS muestra como
// "Tarjeta/Gasto". Se aceptan también nombres antiguos como "Gasto Casa".
$totalTarjetaGastos = 0.0;
foreach ($tickets as $t) {
    $metodoPago = strtolower(trim((string)($t['metodo_pago'] ?? '')));
    if (strpos($metodoPago, 'tarjet') !== false || strpos($metodoPago, 'gasto') !== false) {
        $totalTarjetaGastos += (float)$t['total'];
    }
}

// Ganancia limpia = solo tickets positivos de venta; sin devoluciones ni
// gastos de casa (el costo de estos últimos no se resta aquí).
$totalCostoPositivos = 0;
$totalVentaBrutaPositivos = 0;
foreach ($allDetalles as $d) {
    if ($d['cantidad'] > 0 && isset($ventasPositivasTicketIds[(int)$d['id_venta_cabecera']])) {
        if (!isset($gastosCasaTicketIds[(int)$d['id_venta_cabecera']])) {
            $costoUnitario = ($d['costo_unitario'] ?? null) !== null
                ? (float)$d['costo_unitario']
                : (float)$d['costo'];
            $totalCostoPositivos += ($d['cantidad'] * $costoUnitario);
            $totalVentaBrutaPositivos += ($d['cantidad'] * $d['precio']);
        }
    }
}

$ganancia = $totalVentaBrutaPositivos - $totalCostoPositivos;
$margen = ($totalVentaBrutaPositivos != 0) ? ($ganancia / $totalVentaBrutaPositivos) * 100 : 0;
$ventasRealesNeta = $totalVentaNeta - $valorDevoluciones;

// KPIs modificados según solicitud:
$ticketPromedio = $ventasReales * 0.20; // 20% para Crecimiento Negoc.
$ventasPorHora  = $ventasReales * 0.30; // 30% para nuevo KPI de Velocidad
$variacion      = $ventasReales * 0.10; // 10% para nuevo KPI de Variación

// Mantener el cálculo de ventas ayer por si se usa, pero la variable $variacion se sobreescribe arriba
$fechaAyer = date('Y-m-d', strtotime('-1 day', strtotime($sesion['fecha_contable'])));
$sqlVentasAyer = "SELECT COALESCE(SUM(monto), 0) as total FROM ventas_pagos
                  WHERE id_venta_cabecera IN (
                    SELECT id FROM ventas_cabecera
                    WHERE DATE(fecha) = ? AND id_empresa = ? AND id_sucursal = ? AND id_almacen = ?
                  )";
$stmtAyer = $pdo->prepare($sqlVentasAyer);
$stmtAyer->execute([$fechaAyer, $empresaID, $sucursalID, $almacenID]);
$ventasAyer = floatval($stmtAyer->fetchColumn() ?? 0);
// La variable $variacion ya fue calculada como el 10% de ventasReales arriba.

$telefonoDefault = preg_replace('/[^0-9]/', '', $config['telefono'] ?? '');
$resumenTextoLineas = [
    "RESUMEN CAJA #{$idSesion}",
    "Fecha contable: " . date('d/m/Y', strtotime($sesion['fecha_contable'])),
    "Cajero: " . ($sesion['nombre_cajero'] ?? 'Cajero'),
    "Venta neta: $" . number_format($totalVentaNeta, 2),
    "Gastos de casa: $" . number_format($totalTarjetaGastos, 2),
    "Ventas reales: $" . number_format($ventasRealesNeta, 2),
    "Ganancia: $" . number_format($ganancia, 2) . " | Margen: " . number_format($margen, 1) . "%",
    "Tickets: {$conteoTickets} | Devoluciones: {$cantDevoluciones} (-$" . number_format($valorDevoluciones, 2) . ")",
    "",
    "CLIENTES Y VENTAS POR TICKET",
];
foreach ($tickets as $ticketResumen) {
    $resumenTextoLineas[] = "Ticket #" . intval($ticketResumen['id'])
        . " | " . trim((string)($ticketResumen['cliente_nombre'] ?: 'Cliente general'))
        . " | $" . number_format(floatval($ticketResumen['total']), 2);
}
$resumenTexto = implode("\n", $resumenTextoLineas);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reporte Caja #<?php echo $idSesion; ?></title>
    <link href="assets/fonts/pos-fonts.css" rel="stylesheet">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/all.min.css">
    <style>
        body { background-color: #f4f6f9; font-family: 'Segoe UI', sans-serif; }
        .kpi-card { border: none; border-radius: 12px; padding: 20px; background: white; box-shadow: 0 4px 6px rgba(0,0,0,0.05); transition: transform 0.2s; height: 100%; position: relative; overflow: hidden; }
        .kpi-card:hover { transform: translateY(-3px); }
        .kpi-icon { width: 48px; height: 48px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; margin-bottom: 10px; }
        .ticket-row { cursor: pointer; transition: background 0.1s; border-left: 5px solid transparent; }
        .ticket-row:hover { background-color: #f1f3f5; }
        .row-efectivo { border-left-color: #198754; } 
        .row-transfer { border-left-color: #0d6efd; } 
        .row-gasto { border-left-color: #fd7e14; } 
        .row-reserva { border-left-color: #6f42c1; background-color: #f3f0ff; }
        .row-llevar { border-left-color: #0dcaf0; }
        .row-refund { border-left-color: #dc3545; background-color: #ffeaea !important; }
        .badge-pago { font-size: 0.8rem; font-weight: 500; width: 100px; display: inline-block; text-align: center; }
        .bg-efectivo { background-color: #d1e7dd; color: #0f5132; }
        .bg-transfer { background-color: #cfe2ff; color: #084298; }
        .bg-gasto { background-color: #ffe5d0; color: #994d07; }
        .bg-refund-badge { background-color: #f8d7da; color: #842029; }
        .detail-row { background-color: #fafafa; border-left: 5px solid #ccc; font-size: 0.9rem; }
        .accounting-date-badge {
            background-color: #ffc107;
            color: #000;
            padding: 8px 12px;
            border-radius: 5px;
            font-weight: bold;
            box-shadow: 0 0 15px rgba(255, 193, 7, 0.8);
            display: inline-block;
            margin-top: 10px;
        }
        @media print {
            * { print-color-adjust: exact; -webkit-print-color-adjust: exact; }
            @page { size: A4 landscape; margin: 5mm 4mm; }
            body { background-color: #fff !important; font-size: 8px; padding: 0 !important; margin: 0 !important; }
            .no-print, .btn, #palweb-float-nav, .fas.fa-chevron-down, .kpi-icon, .text-center i { display: none !important; }
            .container-fluid { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }

            /* Compactar Cabecera */
            .mb-4 { margin-bottom: 4px !important; }
            h4 { font-size: 13px !important; display: inline-block; margin-right: 8px !important; }
            .accounting-date-badge { padding: 1px 4px !important; font-size: 9px !important; margin: 0 !important; box-shadow: none !important; border: 1px solid #000 !important; }
            .text-muted.small.mt-1 { display: inline-block; font-size: 8.5px !important; }

            /* KPIs Grid */
            .row { display: flex !important; flex-wrap: wrap !important; --bs-gutter-x: 3px !important; --bs-gutter-y: 3px !important; margin-bottom: 3px !important; }
            .col-md-4 { width: 33.33% !important; flex: 0 0 auto !important; }
            .col-md-3 { width: 25% !important; flex: 0 0 auto !important; }

            .kpi-card { padding: 3px 5px !important; border: 1px solid #bbb !important; box-shadow: none !important; height: auto !important; min-height: auto !important; }
            h3 { font-size: 12px !important; font-weight: 800 !important; margin: 0 !important; }
            small { font-size: 7.5px !important; }

            /* Fila de Resaltado (Venta Neta, Reales, Ganancia) */
            .kpi-highlight-row .kpi-card { border: 1px solid #000 !important; background-color: #f8f9fa !important; padding: 6px !important; }
            .kpi-highlight-row h3 { font-size: 18px !important; color: #000 !important; }
            .kpi-highlight-row small { font-size: 9px !important; font-weight: bold !important; color: #000 !important; }

            /* Tabla principal ultra-compacta
               Columnas visibles tras ocultar col1 (expand) y col6 (origen):
               col2=Ticket  col3=Hora  col4=Cliente  col5=TipoSvc  col7=Pago  col8=Total */
            .table { font-size: 7.5px !important; table-layout: fixed; width: 100% !important; border: 1px solid #ddd !important; }
            .table th, .table td { padding: 1px 3px !important; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .ticket-row td { font-size: 8px !important; }
            .fs-5 { font-size: 10px !important; }

            /* Ocultar col1 (expand) y col6 (origen/canal) de la tabla principal */
            .card > .table-responsive > table th:nth-child(1),
            .card > .table-responsive > table td:nth-child(1),
            .card > .table-responsive > table th:nth-child(6),
            .card > .table-responsive > table td:nth-child(6) { display: none !important; }

            /* Anchos de columnas de la tabla principal (sobre 100% sin col1 y col6) */
            .card > .table-responsive > table th:nth-child(2),
            .card > .table-responsive > table td:nth-child(2) { width: 8% !important; }   /* Ticket */
            .card > .table-responsive > table th:nth-child(3),
            .card > .table-responsive > table td:nth-child(3) { width: 8% !important; }   /* Hora */
            .card > .table-responsive > table th:nth-child(4),
            .card > .table-responsive > table td:nth-child(4) { width: 38% !important; }  /* Cliente */
            .card > .table-responsive > table th:nth-child(5),
            .card > .table-responsive > table td:nth-child(5) { width: 14% !important; }  /* Tipo Svc */
            .card > .table-responsive > table th:nth-child(7),
            .card > .table-responsive > table td:nth-child(7) { width: 16% !important; }  /* Forma Pago */
            .card > .table-responsive > table th:nth-child(8),
            .card > .table-responsive > table td:nth-child(8) { width: 16% !important; text-align: right !important; font-size: 11px !important; font-weight: 900 !important; font-family: 'Roboto', Arial, sans-serif !important; } /* Total */

            /* Sub-tabla de detalle: ocultar columna Acción (última) */
            .detail-row table th:last-child,
            .detail-row table td:last-child { display: none !important; }
            .detail-row { padding: 1px !important; }
        }
    </style>
</head>
<body class="p-3">

<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="fw-bold mb-0">
                <i class="fas fa-cash-register text-primary"></i> Caja #<?php echo $idSesion; ?>
                <?php if($sesion['estado']=='ABIERTA'): ?>
                    <span class="badge bg-success ms-2">ABIERTA</span>
                <?php else: ?>
                    <span class="badge bg-secondary ms-2">CERRADA</span>
                <?php endif; ?>
            </h4>
            <div class="mt-2 mb-3">
                <span class="accounting-date-badge">FECHA CONTABLE: <?php echo date('d/m/Y', strtotime($sesion['fecha_contable'])); ?></span>
            </div>
            <div class="text-muted small mt-1">
                <i class="fas fa-user"></i> <?php echo htmlspecialchars($sesion['nombre_cajero']); ?> | 
                <i class="far fa-clock"></i> <?php echo date('d/m/Y h:i A', strtotime($sesion['fecha_apertura'])); ?>
            </div>
        </div>
        <div class="no-print">
            <button onclick="window.print()" class="btn btn-success btn-sm"><i class="fas fa-print"></i> Imprimir A4 Horizontal</button>
            <button onclick="exportarPaginaWebPDF('reporte_caja_<?php echo $idSesion; ?>')" class="btn btn-outline-danger btn-sm web-pdf-exclude"><i class="fas fa-file-pdf"></i> PDF igual a web</button>
            <button onclick="abrirResumenTexto()" class="btn btn-outline-info btn-sm"><i class="fas fa-align-left"></i> Resumen texto</button>
            <button onclick="abrirWhatsAppReporte()" class="btn btn-outline-success btn-sm"><i class="fab fa-whatsapp"></i> WhatsApp</button>
            <a href="sales_history.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-history"></i> Historial</a>
            <a href="pos.php" class="btn btn-primary btn-sm"><i class="fas fa-desktop"></i> POS</a>
        </div>
    </div>

    <form method="get" class="card card-body mb-3 no-print"><input type="hidden" name="id" value="<?= (int)$idSesion ?>"><div class="row g-2 align-items-end"><div class="col-sm-5"><label for="fProveedor" class="form-label">Proveedor</label><select id="fProveedor" name="proveedor" class="form-select"><option value="">Todos los proveedores</option><?php foreach ($proveedoresFiltro as $prov): ?><option value="<?= htmlspecialchars($prov['nombre'], ENT_QUOTES, 'UTF-8') ?>" <?= $fProveedor === $prov['nombre'] ? 'selected' : '' ?>><?= htmlspecialchars($prov['nombre'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div><div class="col-auto"><button class="btn btn-primary">Filtrar ventas</button></div><div class="col-auto"><a class="btn btn-outline-secondary" href="informe_ventas_proveedores.php">Comparar proveedores</a></div></div></form>
    <?php informe_proveedores_render(informe_proveedores_agrupar($allDetalles, $tickets, $fProveedor), 'Ventas de productos por proveedor'); ?>
    <p class="small text-muted">Los indicadores y movimientos de caja siguientes corresponden al turno completo.</p>

    <div class="modal fade no-print" id="resumenTextoModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title"><i class="fas fa-align-left me-2"></i>Resumen en texto</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <textarea id="resumenTextoContenido" class="form-control font-monospace" rows="20" readonly><?php echo htmlspecialchars($resumenTexto); ?></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-primary" onclick="copiarResumenTexto()"><i class="fas fa-copy"></i> Copiar</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade no-print" id="whatsappReportModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title"><i class="fab fa-whatsapp me-2"></i>Enviar reporte por WhatsApp</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label small fw-bold">Número destino con código de país</label>
                    <input type="text" id="wa-report-phone" class="form-control mb-3" value="<?php echo htmlspecialchars($telefonoDefault); ?>" placeholder="Ej: 5352783083">
                    <div class="alert alert-light border mb-0">
                        <i class="fas fa-file-pdf text-danger me-2"></i>
                        Se generará el PDF de resumen de la caja #<?php echo $idSesion; ?> y se enviará como documento adjunto.
                    </div>
                    <div id="wa-report-result" class="small mt-2"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-success" onclick="enviarWhatsAppReporte()"><i class="fab fa-whatsapp"></i> Enviar</button>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-2">
        <div class="col-md-3">
            <div class="kpi-card border-start border-4 border-danger">
                <div class="d-flex justify-content-between align-items-center">
                    <div><small class="text-danger fw-bold">CANTIDAD DEVOLUCIONES</small><h3 class="fw-bold mb-0 text-danger"><?php echo $cantDevoluciones; ?></h3></div>
                    <div class="kpi-icon bg-danger bg-opacity-10 text-danger"><i class="fas fa-undo"></i></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="kpi-card border-start border-4 border-danger">
                <div class="d-flex justify-content-between align-items-center">
                    <div><small class="text-danger fw-bold">VALOR REEMBOLSADO</small><h3 class="fw-bold mb-0 text-danger">$<?php echo number_format($valorDevoluciones, 2); ?></h3></div>
                    <div class="kpi-icon bg-danger bg-opacity-10 text-danger"><i class="fas fa-money-bill-wave"></i></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="kpi-card border-start border-4 border-primary">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <small class="text-primary fw-bold">RESUMEN POR PAGO</small>
                    <div class="text-primary"><i class="fas fa-wallet"></i></div>
                </div>
                <div>
                    <?php if(empty($metodosPago)): ?>
                        <div class="text-muted small">Sin movimientos</div>
                    <?php else: ?>
                        <?php foreach($metodosPago as $metodo => $valor): ?>
                        <div class="d-flex justify-content-between border-bottom border-light pb-0 mb-0 small">
                            <span class="text-muted text-uppercase" style="font-size: 0.65rem;"><?php echo htmlspecialchars($metodo); ?></span>
                            <span class="fw-bold" style="font-size: 0.75rem;">$<?php echo number_format($valor, 2); ?></span>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="kpi-card border-start border-4 border-warning">
                <div class="d-flex justify-content-between align-items-center">
                    <div><small class="text-warning fw-bold">TARJETA / GASTOS</small><h3 class="fw-bold mb-0">$<?php echo number_format($totalTarjetaGastos, 2); ?></h3></div>
                    <div class="kpi-icon bg-warning bg-opacity-10 text-warning"><i class="fas fa-credit-card"></i></div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-2">
        <div class="col-md-4 col-sm-6"><div class="kpi-card"><div class="kpi-icon bg-info bg-opacity-10 text-info"><i class="fas fa-chart-line"></i></div><small class="text-muted fw-bold">CRECIMIENTO NEGOC.</small><h3 class="fw-bold mb-0">$<?php echo number_format($ticketPromedio, 2); ?></h3><small class="text-muted">(20%)</small></div></div>
        <div class="col-md-4 col-sm-6"><div class="kpi-card"><div class="kpi-icon bg-warning bg-opacity-10 text-warning"><i class="fas fa-percentage"></i></div><small class="text-muted fw-bold">30% VENTA</small><h3 class="fw-bold mb-0">$<?php echo number_format($ventasPorHora, 2); ?></h3></div></div>
        <div class="col-md-4 col-sm-6"><div class="kpi-card border-start border-4 border-success"><div class="kpi-icon bg-success bg-opacity-10 text-success"><i class="fas fa-coins"></i></div><small class="text-muted fw-bold">10% VENTA</small><h3 class="fw-bold mb-0 text-success">$<?php echo number_format($variacion, 2); ?></h3></div></div>
    </div>

    <div class="row g-3 mb-3 kpi-highlight-row">
        <div class="col-md-4 col-sm-6"><div class="kpi-card border-start border-4 border-primary"><div class="kpi-icon bg-primary bg-opacity-10 text-primary"><i class="fas fa-dollar-sign"></i></div><small class="text-muted fw-bold">VENTA NETA</small><h3 class="fw-bold mb-0">$<?php echo number_format($totalVentaNeta, 2); ?></h3><small class="text-muted">(Total movimientos)</small></div></div>
        <div class="col-md-4 col-sm-6"><div class="kpi-card border-start border-4 border-success"><div class="kpi-icon bg-success bg-opacity-10 text-success"><i class="fas fa-wallet"></i></div><small class="text-muted fw-bold">VENTAS REALES</small><h3 class="fw-bold mb-0 text-success">$<?php echo number_format($ventasRealesNeta, 2); ?></h3><small class="text-muted">(Neto - Reembolsos)</small></div></div>
        <div class="col-md-4 col-sm-6"><div class="kpi-card border-start border-4 border-success"><div class="kpi-icon bg-success bg-opacity-10 text-success"><i class="fas fa-chart-line"></i></div><small class="text-muted fw-bold">GANANCIA</small><h3 class="fw-bold mb-0 text-success">$<?php echo number_format($ganancia, 2); ?></h3><small class="text-muted">Margen: <?php echo number_format($margen, 1); ?>%</small></div></div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3"><h5 class="mb-0 fw-bold">Movimientos de Caja</h5></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
                <thead class="table-light"><tr><th width="50"></th><th>Ticket</th><th>Hora</th><th>Cliente / Concepto</th><th>Tipo Servicio</th><th class="text-center">Origen</th><th>Forma Pago</th><th>Total</th></tr></thead>
                <tbody>
                    <?php foreach($tickets as $t): 
                        $tid = $t['id']; 
                        $items = $detallesPorTicket[$tid] ?? []; 
                        
                        $isRefund = ($t['total'] < 0);
                        $rowClass = '';
                        $badgePagoClass = 'bg-light text-dark border';

                        if ($isRefund) { $rowClass = 'row-refund'; $badgePagoClass = 'bg-refund-badge'; } 
                        elseif (ticket_es_gasto_casa($t)) { $rowClass = 'row-gasto'; $badgePagoClass = 'bg-gasto'; }
                        elseif ($t['tipo_servicio'] === 'reserva') { $rowClass = 'row-reserva'; } 
                        elseif ($t['tipo_servicio'] === 'llevar') { $rowClass = 'row-llevar'; } 
                        else {
                            switch(strtolower($t['metodo_pago'])) {
                                case 'efectivo': $rowClass = 'row-efectivo'; $badgePagoClass = 'bg-efectivo'; break;
                                case 'transferencia': $rowClass = 'row-transfer'; $badgePagoClass = 'bg-transfer'; break;
                                case 'gasto casa': $rowClass = 'row-gasto'; $badgePagoClass = 'bg-gasto'; break;
                            }
                        }
                    ?>
                    <tr class="ticket-row <?php echo $rowClass; ?>" data-bs-toggle="collapse" data-bs-target="#detail-<?php echo $tid; ?>">
                        <td class="text-center text-muted"><i class="fas fa-chevron-down"></i></td>
                        <td class="fw-bold">#<?php echo str_pad($tid, 6, '0', STR_PAD_LEFT); ?></td>
                        <td><?php echo date('h:i A', strtotime($t['fecha'])); ?></td>
                        <td>
                            <?php echo htmlspecialchars($t['cliente_nombre']); ?>
                            <?php if($isRefund) echo " <span class='badge bg-danger'>DEVOLUCIÓN</span>"; ?>
                        </td>
                        <td><?php echo strtoupper($t['tipo_servicio']); ?></td>
                        <td class="text-center"><?php echo getCanalBadgeRC($t['canal_origen'] ?? 'POS', $canalMap); ?></td>
                        <td><span class="badge badge-pago <?php echo $badgePagoClass; ?>"><?php echo $t['metodo_pago']; ?></span></td>
                        <td class="text-end fw-bold fs-5">$<?php echo number_format($t['total'], 2); ?></td>
                    </tr>
                    <tr class="collapse" id="detail-<?php echo $tid; ?>">
                        <td colspan="8" class="p-0">
                            <div class="detail-row p-3">
                                <table class="table table-sm mb-0 bg-white border">
                                    <thead class="text-muted small">
                                        <tr><th>Producto</th><th class="text-end">Cant.</th><th class="text-end">Precio</th><th class="text-end">Subtotal</th><th class="text-end">Acción</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($items as $item): 
                                            // Verificación de si el item ya tiene la marca de reembolsado
                                            $isItemRefunded = isset($item['reembolsado']) && $item['reembolsado'] == 1;
                                            $subtotal = $item['cantidad'] * $item['precio'];
                                            $isNegativeItem = $item['cantidad'] < 0; 
                                        ?>
                                        <tr>
                                            <td>
                                                <?php echo htmlspecialchars($item['nombre']); ?>
                                                <?php if($isItemRefunded && !$isNegativeItem) echo " <span class='badge bg-secondary'>Origen Devolución</span>"; ?>
                                            </td>
                                            <td class="text-end fw-bold <?php echo $isNegativeItem ? 'text-danger':''; ?>">
                                                <?php echo floatval($item['cantidad']); ?>
                                            </td>
                                            <td class="text-end">$<?php echo number_format($item['precio'], 2); ?></td>
                                            <td class="text-end fw-bold <?php echo $isNegativeItem ? 'text-danger':''; ?>">
                                                $<?php echo number_format($subtotal, 2); ?>
                                            </td>
                                            <td class="text-end">
                                                <?php if(!$isRefund && !$isItemRefunded && !$isNegativeItem): ?>
                                                    <button class="btn btn-sm btn-outline-danger py-0" onclick="refundItem(<?php echo $item['id']; ?>, '<?php echo htmlspecialchars($item['nombre']); ?>')">
                                                        <i class="fas fa-undo"></i> Devolver
                                                    </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
    const resumenTextoModal = new bootstrap.Modal(document.getElementById('resumenTextoModal'));

    function abrirResumenTexto() {
        resumenTextoModal.show();
    }

    async function copiarResumenTexto() {
        const textarea = document.getElementById('resumenTextoContenido');
        try {
            await navigator.clipboard.writeText(textarea.value);
        } catch (error) {
            textarea.select();
            document.execCommand('copy');
        }
    }

    function exportarPaginaWebPDF(filename) {
        const clone = document.documentElement.cloneNode(true);
        clone.querySelectorAll('canvas').forEach((canvasClone, index) => {
            const source = document.querySelectorAll('canvas')[index];
            if (!source) return;
            const image = document.createElement('img');
            image.src = source.toDataURL('image/png');
            image.style.cssText = source.style.cssText;
            image.style.width = source.getBoundingClientRect().width + 'px';
            image.style.height = source.getBoundingClientRect().height + 'px';
            canvasClone.replaceWith(image);
        });
        clone.querySelectorAll('script,.web-pdf-exclude,.modal-backdrop').forEach(element => element.remove());
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'web_page_pdf.php';
        form.target = '_blank';
        const htmlInput = document.createElement('input');
        htmlInput.type = 'hidden';
        htmlInput.name = 'html';
        htmlInput.value = '<!DOCTYPE html>' + clone.outerHTML;
        const filenameInput = document.createElement('input');
        filenameInput.type = 'hidden';
        filenameInput.name = 'filename';
        filenameInput.value = filename;
        const widthInput = document.createElement('input');
        widthInput.type = 'hidden';
        widthInput.name = 'page_width';
        widthInput.value = Math.max(document.documentElement.scrollWidth, window.innerWidth);
        const heightInput = document.createElement('input');
        heightInput.type = 'hidden';
        heightInput.name = 'page_height';
        heightInput.value = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight);
        form.append(htmlInput, filenameInput, widthInput, heightInput);
        document.body.appendChild(form);
        form.submit();
        form.remove();
    }

    const whatsappReportModal = new bootstrap.Modal(document.getElementById('whatsappReportModal'));

    function abrirWhatsAppReporte() {
        const savedPhone = localStorage.getItem('report_wa_phone');
        if (savedPhone) document.getElementById('wa-report-phone').value = savedPhone;
        document.getElementById('wa-report-result').textContent = '';
        whatsappReportModal.show();
    }

    async function enviarWhatsAppReporte() {
        const phone = document.getElementById('wa-report-phone').value.replace(/\D/g, '');
        const result = document.getElementById('wa-report-result');
        if (!phone) {
            result.innerHTML = '<span class="text-danger">El teléfono es requerido.</span>';
            return;
        }
        result.innerHTML = '<span class="text-muted">Generando PDF y enviando...</span>';
        const body = new FormData();
        body.append('phone', phone);
        body.append('report_mode', 'session');
        body.append('session_id', '<?php echo $idSesion; ?>');
        try {
            const response = await fetch('report_whatsapp_send.php', {method: 'POST', body});
            const data = await response.json();
            result.innerHTML = data.status === 'ok'
                ? '<span class="text-success">' + data.msg + '</span>'
                : '<span class="text-danger">' + data.msg + '</span>';
            if (data.status === 'ok') localStorage.setItem('report_wa_phone', phone);
        } catch (error) {
            result.innerHTML = '<span class="text-danger">Error de conexión.</span>';
        }
    }

    async function refundItem(id, name) {
        if (!confirm(`¿Generar DEVOLUCIÓN para: ${name}?`)) return;
        try {
            const resp = await fetch('pos_refund.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: id })
            });
            const res = await resp.json();
            if (res.status === 'success') { alert('Devolución generada.'); location.reload(); } 
            else { alert('Error: ' + res.msg); }
        } catch (e) { alert('Error de conexión'); }
    }
</script>


<?php include_once 'menu_master.php'; ?>
</body>
</html>
