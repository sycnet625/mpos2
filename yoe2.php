<?php
declare(strict_types=1);

ini_set('display_errors', '0');
define('PALWEB_DB_ERROR_FORMAT', 'html');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/accounting_helpers.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$sesionActual = null;
$sesionAnterior = null;
$inversionSesiones = [];
$ventasDiarias = [];
$productosTurnos = [];
$alertasTurnos = [];
$inventario = 0.0;
$costosInventarioFaltantes = 0;
$error = false;
try {
    $empresa = (int)($config['id_empresa'] ?? 1);
    $hoy = new DateTimeImmutable('today');
    $inicioDiario = $hoy->sub(new DateInterval('P6D'));
    $inicioComparacion = $hoy->sub(new DateInterval('P15D'));
    // La inversión utiliza el costo histórico de cada venta y, si falta, el costo actual.
    $stmtDiario = $pdo->prepare('SELECT DATE(v.fecha) AS dia,
        SUM(d.cantidad * d.precio) AS venta,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(p.proveedor, ""))) = "YOE" THEN d.cantidad * COALESCE(d.costo_unitario, p.costo, 0) ELSE 0 END) AS yoe,
        SUM(d.cantidad * COALESCE(d.costo_unitario, p.costo, 0)) AS costo,
        SUM(CASE WHEN COALESCE(d.costo_unitario, p.costo) IS NULL AND d.cantidad <> 0 THEN 1 ELSE 0 END) AS sin_costo
        FROM ventas_detalle d JOIN ventas_cabecera v ON v.id = d.id_venta_cabecera
        LEFT JOIN productos p ON p.codigo = d.id_producto AND p.id_empresa = v.id_empresa
        WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
          AND UPPER(TRIM(COALESCE(p.proveedor, ""))) = "YOE"
          AND v.fecha >= ? AND v.fecha < ? AND ' . ventas_ingresos_where_clause('v') . '
        GROUP BY DATE(v.fecha)');
    $stmtDiario->execute([$empresa, 6, 7, $inicioComparacion->format('Y-m-d H:i:s'), $hoy->modify('+1 day')->format('Y-m-d H:i:s')]);
    $totalesDiarios = []; $desgloseDiario = [];
    foreach ($stmtDiario->fetchAll(PDO::FETCH_ASSOC) as $fila) {
        $totalesDiarios[$fila['dia']] = (float)$fila['venta'];
        $desgloseDiario[$fila['dia']] = $fila;
    }
    // Quince días completos anteriores a hoy, incluyendo días sin ventas.
    $historicoComparacion = [];
    for ($fecha = $inicioComparacion; $fecha < $hoy; $fecha = $fecha->modify('+1 day')) {
        $historicoComparacion[$fecha->format('Y-m-d')] = $totalesDiarios[$fecha->format('Y-m-d')] ?? 0.0;
    }
    $ventaHoy = $totalesDiarios[$hoy->format('Y-m-d')] ?? 0.0;
    $ventaAyer = $historicoComparacion[$hoy->modify('-1 day')->format('Y-m-d')];
    $promedio15 = array_sum($historicoComparacion) / count($historicoComparacion);
    $mejor15 = max($historicoComparacion);
    $fechaMejor15 = array_search($mejor15, $historicoComparacion, true);
    for ($dia = $inicioDiario; $dia <= $hoy; $dia = $dia->modify('+1 day')) {
        $fila = $desgloseDiario[$dia->format('Y-m-d')] ?? [];
        $ventasDiarias[] = ['fecha' => $dia->format('d/m'), 'total' => (float)($fila['venta'] ?? 0),
            'yoe' => (float)($fila['yoe'] ?? 0),
            'ganancia' => (float)($fila['venta'] ?? 0) - (float)($fila['costo'] ?? 0), 'sin_costo' => (int)($fila['sin_costo'] ?? 0)];
    }
    $stmtSesion = $pdo->prepare("SELECT id, fecha_apertura FROM caja_sesiones
        WHERE id_empresa = ? AND id_sucursal = ? AND id_almacen = ? AND estado = 'ABIERTA'
        ORDER BY id DESC LIMIT 1");
    $stmtSesion->execute([$empresa, 6, 7]);
    $sesionActual = $stmtSesion->fetch(PDO::FETCH_ASSOC) ?: null;

    $sqlAnterior = "SELECT id, fecha_apertura FROM caja_sesiones
        WHERE id_empresa = ? AND id_sucursal = ? AND id_almacen = ? AND estado = 'CERRADA'";
    $parametrosAnterior = [$empresa, 6, 7];
    if ($sesionActual !== null) {
        $sqlAnterior .= ' AND id < ?';
        $parametrosAnterior[] = $sesionActual['id'];
    }
    $stmtAnterior = $pdo->prepare($sqlAnterior . ' ORDER BY id DESC LIMIT 1');
    $stmtAnterior->execute($parametrosAnterior);
    $sesionAnterior = $stmtAnterior->fetch(PDO::FETCH_ASSOC) ?: null;

    $idsSesiones = array_column(array_filter([$sesionActual, $sesionAnterior]), 'id');
    if ($idsSesiones) {
        $marcadores = implode(', ', array_fill(0, count($idsSesiones), '?'));
        // Inversión y ganancia de los productos vendidos, netos de devoluciones.
        $stmtInversion = $pdo->prepare('SELECT
                COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) AS id_sesion,
                COALESCE(NULLIF(TRIM(p.proveedor), ""), "Sin proveedor") AS proveedor,
                SUM(d.cantidad * d.precio) AS venta,
                SUM(d.cantidad * COALESCE(d.costo_unitario, p.costo, 0)) AS inversion,
                SUM(CASE WHEN COALESCE(d.costo_unitario, p.costo) IS NULL AND d.cantidad <> 0 THEN 1 ELSE 0 END) AS sin_costo
            FROM ventas_detalle d
            JOIN ventas_cabecera v ON v.id = d.id_venta_cabecera
            LEFT JOIN productos p ON p.codigo = d.id_producto AND p.id_empresa = v.id_empresa
            WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
              AND COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) IN (' . $marcadores . ')
              AND ' . ventas_ingresos_where_clause('v') . '
            GROUP BY id_sesion, proveedor ORDER BY proveedor');
        $stmtInversion->execute(array_merge([$empresa, 6, 7], $idsSesiones));
        foreach ($stmtInversion->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $inversionSesiones[$fila['id_sesion']][] = $fila;
        }
        // Ventas e incidencias por producto para ambos turnos, incluyendo productos sin ficha.
        $stmtDetalle = $pdo->prepare('SELECT COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) AS id_sesion,
                d.id_producto AS codigo, COALESCE(p.nombre, d.id_producto) AS nombre,
                COALESCE(TRIM(p.proveedor), "") AS proveedor,
                SUM(d.cantidad) AS cantidad, SUM(d.cantidad * d.precio) AS venta,
                SUM(d.cantidad * COALESCE(d.costo_unitario, p.costo, 0)) AS costo,
                SUM(CASE WHEN COALESCE(d.costo_unitario, p.costo) IS NULL AND d.cantidad <> 0 THEN 1 ELSE 0 END) AS sin_costo
            FROM ventas_detalle d JOIN ventas_cabecera v ON v.id = d.id_venta_cabecera
            LEFT JOIN productos p ON p.codigo = d.id_producto AND p.id_empresa = v.id_empresa
            WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
              AND COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) IN (' . $marcadores . ')
              AND UPPER(TRIM(COALESCE(p.proveedor, ""))) = "YOE"
              AND ' . ventas_ingresos_where_clause('v') . '
            GROUP BY id_sesion, d.id_producto, p.nombre, p.proveedor');
        $stmtDetalle->execute(array_merge([$empresa, 6, 7], $idsSesiones));
        foreach ($stmtDetalle->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $idTurno = (int)$fila['id_sesion'];
            $proveedor = trim((string)$fila['proveedor']);
            $faltaProveedor = $proveedor === '' || strcasecmp($proveedor, 'Sin proveedor') === 0;
            if ($faltaProveedor || (int)$fila['sin_costo'] > 0) {
                $alertasTurnos[$idTurno][] = ['codigo' => (string)$fila['codigo'], 'nombre' => (string)$fila['nombre'],
                    'sin_proveedor' => $faltaProveedor, 'sin_costo' => (int)$fila['sin_costo']];
            }
            if (strcasecmp($proveedor, 'YOE') === 0) {
                $productosTurnos[$idTurno][] = ['codigo' => (string)$fila['codigo'], 'nombre' => (string)$fila['nombre'],
                    'cantidad' => (float)$fila['cantidad'], 'venta' => (float)$fila['venta'],
                    'ganancia' => (int)$fila['sin_costo'] ? null : (float)$fila['venta'] - (float)$fila['costo']];
            }
        }

    }
    // Solo se necesita el valor agregado del inventario YOE, no el catálogo completo.
    $stmtInventario = $pdo->prepare('SELECT
        COALESCE(SUM(s.existencia * COALESCE(ps.precio_costo, p.costo, 0)), 0) AS valor,
        SUM(CASE WHEN COALESCE(ps.precio_costo, p.costo) IS NULL THEN 1 ELSE 0 END) AS sin_costo
        FROM productos p
        JOIN (SELECT id_producto, SUM(cantidad) AS existencia FROM stock_almacen
              WHERE id_sucursal = ? AND id_almacen = ? GROUP BY id_producto HAVING SUM(cantidad) > 0) s ON s.id_producto = p.codigo
        LEFT JOIN productos_precios_sucursal ps ON ps.codigo_producto = p.codigo AND ps.id_sucursal = ?
        WHERE p.id_empresa = ? AND UPPER(TRIM(COALESCE(p.proveedor, ""))) = ?');
    $stmtInventario->execute([6, 7, 6, $empresa, 'YOE']);
    $resumenInventario = $stmtInventario->fetch(PDO::FETCH_ASSOC);
    $inventario = (float)($resumenInventario['valor'] ?? 0);
    $costosInventarioFaltantes = (int)($resumenInventario['sin_costo'] ?? 0);

} catch (Throwable $e) {
    error_log('yoe2: ' . $e->getMessage());
    http_response_code(500);
    $error = true;
}
function inventario_escape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function inventario_numero($value, int $decimales = 2): string {
    return number_format((float)$value, $decimales, '.', ',');
}
function comparacion_diaria(float $hoy, float $base): array {
    $diferencia = $hoy - $base;
    $clase = $diferencia > 0 ? 'up' : ($diferencia < 0 ? 'down' : 'equal');
    $flecha = $diferencia > 0 ? '↑' : ($diferencia < 0 ? '↓' : '→');
    $porcentaje = abs($base) > 0.00001 ? number_format(abs($diferencia) / abs($base) * 100, 1) . '%' : ($diferencia == 0.0 ? '0.0%' : 'sin base porcentual');
    return [$clase, $flecha, $porcentaje, $diferencia];
}
function inventario_encabezado_sesion(?array $sesion, string $titulo): string {
    if ($sesion === null) return $titulo . ' — no disponible';
    $fecha = strtotime((string)$sesion['fecha_apertura']);
    return $titulo . ' #' . $sesion['id'] . ' · Apertura: ' . ($fecha === false ? 'no disponible' : date('d/m/Y H:i', $fecha));
}

$datos = [];
foreach (['actual' => $sesionActual, 'anterior' => $sesionAnterior] as $clave => $sesion) {
    $filas = $sesion ? ($inversionSesiones[$sesion['id']] ?? []) : [];
    $venta = 0.0; $ventaGlobal = 0.0; $inversion = 0.0; $inversionIde = 0.0; $sinCosto = 0; $sinCostoIde = 0;
    foreach ($filas as $fila) {
        $ventaGlobal += (float)$fila['venta'];
        $inversion += (float)$fila['inversion'];
        $sinCosto += (int)$fila['sin_costo'];
        if (strcasecmp(trim((string)$fila['proveedor']), 'YOE') === 0) {
            $venta += (float)$fila['venta'];
            $inversionIde += (float)$fila['inversion'];
            $sinCostoIde += (int)$fila['sin_costo'];
        }
    }
    $datos[$clave] = [
        'disponible' => $sesion !== null,
        'titulo' => inventario_encabezado_sesion($sesion, $clave === 'actual' ? 'Turno actual' : 'Turno anterior'),
        'venta' => $venta,
        'inversion' => $sinCostoIde ? null : $inversionIde,
        'ganancia' => $sinCosto ? null : $ventaGlobal - $inversion,
        'sinCosto' => $sinCosto,
        'productos' => $sesion ? ($productosTurnos[$sesion['id']] ?? []) : [],
        'alertas' => $sesion ? ($alertasTurnos[$sesion['id']] ?? []) : [],
    ];
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>YOE · Dashboard</title>
<style>
:root{color-scheme:light;--ink:#242424;--muted:#666666;--blue:#ae4900;--line:#e2e0dc;--bg:#f3f2f0}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,sans-serif}main{max-width:1350px;margin:auto;padding:32px 22px 55px}.top{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;margin-bottom:26px}.eyebrow{text-transform:uppercase;letter-spacing:.16em;font-size:11px;font-weight:800;color:var(--blue);margin:0}h1{font-size:clamp(28px,4vw,42px);letter-spacing:-.04em;margin:3px 0}h2{font-size:18px;margin:0 0 4px}.sub,.note{color:var(--muted);margin:0}.link{color:var(--blue);font-weight:700;text-decoration:none;white-space:nowrap}.tabs{display:flex;gap:8px;flex-wrap:wrap;margin:24px 0}.tabs button{border:1px solid #d3d0cb;border-radius:10px;background:white;padding:10px 18px;color:var(--ink);cursor:pointer;font:inherit;font-weight:700}.tabs button[aria-pressed=true]{background:var(--blue);color:#fff;border-color:var(--blue)}.session{margin-bottom:16px;color:var(--muted);font-weight:600}.cards{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:14px}.card,.panel{background:white;border:1px solid var(--line);border-radius:16px;box-shadow:0 5px 22px #2021240d}.card{padding:20px;min-width:0}.label{color:var(--muted);font-size:13px;font-weight:700}.value{font-size:clamp(21px,2.2vw,30px);font-weight:800;letter-spacing:-.04em;margin:9px 0 4px;overflow-wrap:anywhere}.hint{font-size:12px;color:var(--muted)}.accent{background:#262626;color:white;border-color:#262626}.accent .label,.accent .hint{color:#f2e1d2}.panels{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:18px}.panel{padding:23px;min-width:0}.chart{min-height:240px;display:flex;align-items:center;justify-content:center;margin-top:14px}.bar-area{width:100%;display:grid;gap:18px}.bar-row{display:grid;grid-template-columns:105px 1fr auto;gap:10px;align-items:center;font-size:13px}.track{height:25px;background:#eeece9;border-radius:6px;overflow:hidden}.bar{height:100%;background:#df710e;border-radius:6px;min-width:0}.bar.previous{background:#a4a19d}.pie-layout{display:flex;align-items:center;justify-content:center;gap:30px;flex-wrap:wrap}.pie{width:185px;height:185px;border-radius:50%;flex:none}.legend{display:grid;gap:8px;min-width:150px}.legend-item{display:flex;gap:8px;align-items:baseline;justify-content:space-between}.legend-name{display:flex;gap:7px;align-items:center;overflow-wrap:anywhere}.dot{height:10px;width:10px;border-radius:50%;flex:none}.empty{color:var(--muted);text-align:center}.details{margin-top:18px}.details summary{cursor:pointer;color:var(--blue);font-weight:700}table{width:100%;border-collapse:collapse;margin-top:12px}th,td{text-align:left;padding:9px;border-bottom:1px solid var(--line)}td:last-child,th:last-child{text-align:right}.notice{padding:14px 17px;border-radius:12px;background:#fff6df;color:#72571c;margin-top:18px}.error{background:#fff0ed;color:#943d30}@media(max-width:1050px){.cards{grid-template-columns:repeat(3,1fr)}}@media(max-width:700px){main{padding:22px 14px}.top{display:block}.link{display:inline-block;margin-top:12px}.cards{grid-template-columns:repeat(2,minmax(0,1fr))}.panels{grid-template-columns:1fr}.bar-row{grid-template-columns:80px 1fr auto}.card{padding:16px}}
.card {
    position: relative;
    box-shadow: 0 5px 0 #ddd9d3, 0 10px 18px rgba(35, 35, 35, .13), 0 18px 28px rgba(35, 35, 35, .06);
}
.card.accent {
    box-shadow: 0 5px 0 #171717, 0 10px 18px rgba(20, 20, 20, .23), 0 18px 28px rgba(35, 35, 35, .09);
}
.cards { gap: 20px 16px; }
.panels { margin-top: 25px; }
.pie-3d { width:220px; max-width:100%; height:auto; flex:none; filter:drop-shadow(0 7px 5px #20212433); }
.comparaciones { display:grid; gap:9px; margin-top:18px; }
.comparacion { padding:11px 13px; border:1px solid var(--line); border-radius:10px; background:#f8f7f5; display:flex; justify-content:space-between; gap:12px; align-items:center; }
.comparacion .base { color:var(--muted); font-size:12px; }
.comparacion .variacion { text-align:right; font-weight:800; white-space:nowrap; }
.comparacion .up { color:#16834d; } .comparacion .down { color:#c03936; } .comparacion .equal { color:#666666; }
.comparacion .variacion small { display:block; font-weight:500; font-size:11px; color:var(--muted); }
.report-links { display:flex; gap:12px; align-items:center; flex-wrap:wrap; }
.print-button { background:var(--blue); border:0; color:white; padding:9px 12px; border-radius:8px; font:inherit; cursor:pointer; }
.product-panel { margin-top:20px; } .top-products { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:14px; margin-top:14px; }
.top-products h3 { font-size:14px; margin:0 0 8px; } .top-products ol { margin:0; padding-left:20px; } .top-products li { margin:5px 0; } .top-products li span { font-weight:700; }
.alert-list { padding-left:20px; } .alert-list li { margin:5px 0; } .thermal-summary { display:none; }
@media(max-width:700px) {
    .top-products { grid-template-columns:1fr; }
    .top { margin-bottom:16px; } .report-links { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; margin-top:16px; }
    .report-links .link, .print-button { display:flex; justify-content:center; align-items:center; text-align:center; min-height:44px; margin:0; padding:8px; border-radius:8px; white-space:normal; }
    .report-links .link { background:#fff; border:1px solid var(--line); } .print-button { grid-column:1 / -1; }
    .cards { gap:12px; } .card { padding:13px; } .value { font-size:clamp(19px,5vw,25px); }
    .daily-row { grid-template-columns:44px minmax(0,1fr); gap:8px; } .daily-values { gap:3px 10px; }
    .daily-legend { gap:8px 12px; } .comparacion { align-items:flex-start; } .comparacion .variacion { white-space:normal; }
    .top-products li, .alert-list li { overflow-wrap:anywhere; } .details { overflow-x:auto; }
}

@media print {
    @page { size:58mm auto; margin:0; }
    html, body { width:48mm; max-width:48mm; margin:0; padding:0; background:#fff; color:#000; }
    main { width:48mm; max-width:48mm; padding:1mm 1mm 2mm; margin:0 0 0 3mm; }
    main > :not(.thermal-summary) { display:none !important; }
    .thermal-summary { display:block; width:100%; max-width:46mm; margin:0; padding:0; font:9px/1.1 monospace; color:#000; overflow-wrap:anywhere; }
    .thermal-summary h1 { font:700 12px/1.1 monospace; margin:0; text-align:center; }
    .thermal-summary p { margin:1px 0; }
    .thermal-summary .thermal-rule { border:0; border-top:1px dashed #000; margin:3px 0; }
    .thermal-row { display:grid; grid-template-columns:minmax(0,1fr) auto; column-gap:2px; align-items:start; margin:0; }
    .thermal-row span:first-child { min-width:0; overflow-wrap:anywhere; }
    .thermal-row span:last-child { max-width:25mm; overflow-wrap:anywhere; text-align:right; font-weight:700; }
    .thermal-session, .thermal-date, .thermal-number { font-weight:700; }
    .thermal-row.thermal-highlight span:last-child { max-width:28mm; font-family:Arial, sans-serif; font-size:14px; line-height:1.05; font-weight:800; }
}

.daily-panel { margin-top: 20px; }
.daily-chart { display:grid; gap:20px; margin-top:20px; }
.daily-row { display:grid; grid-template-columns:50px minmax(0,1fr); gap:12px; font-size:13px; align-items:start; }
.daily-series { display:grid; gap:5px; min-width:0; }
.daily-track { height:24px; background:#eeece9; border-radius:5px; overflow:hidden; display:flex; }
.daily-bar { height:100%; flex:none; }
.daily-values { color:var(--muted); font-size:12px; display:flex; flex-wrap:wrap; gap:2px 14px; }
.daily-total { color:var(--ink); font-weight:700; }
.daily-ide { background:#b75a16; } .daily-yoe { background:#df710e; } .daily-desconocido { background:#98938d; } .daily-otros { background:#6e6b67; } .daily-ganancia { background:#353535; }
.daily-negative { background-image:repeating-linear-gradient(135deg, transparent 0 5px, #0005 5px 9px); }
.daily-legend { display:flex; gap:10px 18px; flex-wrap:wrap; margin-top:16px; font-size:12px; }
.daily-legend span { display:inline-flex; align-items:center; gap:6px; }
.daily-legend i { width:12px; height:12px; border-radius:3px; display:inline-block; }
.legend, .legend-item, .legend-name { min-width: 0; }
.legend-name span:last-child { overflow-wrap: anywhere; }
@media (max-width: 700px) {
    .tabs { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .tabs button { min-height: 48px; padding: 10px 8px; }
    .panel { padding: 18px; }
    .chart { min-height: 200px; }
    .pie-layout { width: 100%; gap: 20px; }
    .legend { width: 100%; }
    .bar-row { grid-template-columns: minmax(55px, 75px) minmax(25px, 1fr) auto; gap: 7px; }
    th, td { overflow-wrap: anywhere; }
}
@media (max-width: 380px) {
    main { padding-left: 12px; padding-right: 12px; }
    .cards { grid-template-columns: 1fr; }
    .value { font-size: 25px; }
    .pie { width: 160px; height: 160px; }
}
</style>
</head>
<body><main>
<header class="top"><div><p class="eyebrow">YOE · Inventario y ventas</p><h1>Panel de turnos</h1><p class="sub">Un vistazo a la actividad del almacén y sus últimos turnos.</p></div><nav class="report-links" aria-label="Informes"><button type="button" class="print-button" onclick="window.print()">Imprimir resumen 58 mm</button></nav></header>
<?php if ($error): ?>
<div class="notice error" role="alert">No se pudieron cargar los datos. Inténtelo de nuevo más tarde.</div>
<?php else: ?>
<div class="tabs" role="group" aria-label="Seleccionar turno"><button type="button" data-session="actual" aria-pressed="true">Turno actual</button><button type="button" data-session="anterior" aria-pressed="false">Turno anterior</button></div>
<p class="session" id="session-title"></p>
<section class="cards" aria-label="Indicadores del turno">
<div class="card"><div class="label">Inventario YOE actual a costo</div><div class="value">$<?= inventario_escape(inventario_numero($inventario)) ?></div><div class="hint"><?= $costosInventarioFaltantes ? 'Sin costo: ' . $costosInventarioFaltantes . ' productos YOE' : 'Productos del proveedor YOE' ?></div></div>
<div class="card"><div class="label">Venta total del turno</div><div class="value" id="sales">—</div><div class="hint">Turno seleccionado · neta de devoluciones</div></div>
<div class="card"><div class="label">Inversión de YOE</div><div class="value" id="cost">—</div><div class="hint">Costo de productos YOE vendidos</div></div>
<div class="card accent"><div class="label">Ganancia bruta global</div><div class="value" id="profit">—</div><div class="hint">Venta menos costo de todos los proveedores</div></div>
<div class="card"><div class="label">Ganancia ÷ 2</div><div class="value" id="half">—</div><div class="hint">Mitad de la ganancia bruta</div></div>
</section>
<div id="cost-warning" class="notice" hidden></div>
<section class="panel product-panel" aria-labelledby="top-title"><h2 id="top-title">Productos YOE más vendidos</h2><p class="note">Cinco primeros del turno seleccionado, netos de devoluciones.</p><div id="top-products" class="top-products"></div></section>
<section class="panel product-panel" aria-labelledby="alerts-title"><h2 id="alerts-title">Datos incompletos del turno</h2><p class="note">Productos Yoe vendidos con líneas sin costo registrado ni costo actual.</p><div id="product-alerts"></div></section>
<section class="panels"><div class="panel"><h2>Ventas por turno</h2><p class="note">Venta de productos, neta de devoluciones.</p><div id="sales-chart" class="chart"></div>
<div class="comparaciones" aria-label="Comparativas de ventas de hoy">
<?php foreach ([['Ayer', $ventaAyer, 'Ayer'], ['Promedio de 15 días', $promedio15, 'Promedio diario'], ['Mejor día de 15 días', $mejor15, date('d/m/Y', strtotime($fechaMejor15))]] as [$etiqueta, $base, $detalle]): [$clase, $flecha, $porcentaje, $diferencia] = comparacion_diaria($ventaHoy, (float)$base); ?>
<div class="comparacion"><div><strong>Hoy frente a <?= inventario_escape($etiqueta) ?></strong><div class="base"><?= inventario_escape($detalle) ?>: $<?= inventario_escape(inventario_numero($base)) ?></div></div><div class="variacion <?= $clase ?>" aria-label="<?= $diferencia > 0 ? 'Aumentó' : ($diferencia < 0 ? 'Disminuyó' : 'Sin cambios') ?> <?= inventario_escape($porcentaje) ?>"><?= $flecha ?> <?= inventario_escape($porcentaje) ?><small><?= $diferencia < 0 ? '−' : ($diferencia > 0 ? '+' : '') ?>$<?= inventario_escape(inventario_numero(abs($diferencia))) ?></small></div></div>
<?php endforeach; ?></div><p class="hint">Hoy es parcial. Las referencias usan días completos: ayer y los 15 días anteriores, incluidos los días sin ventas.</p>
</div></section>
<section class="panel daily-panel" aria-labelledby="daily-title">
<h2 id="daily-title">Ventas diarias · últimos 7 días</h2>
<p class="note">Inversión y ganancia bruta de Yoe, netas de devoluciones. Incluye hoy.</p>
<?php
$seriesDiarias = ['yoe' => 'Inversión Yoe', 'ganancia' => 'Ganancia bruta Yoe'];
$maximoDiario = 0.0;
foreach ($ventasDiarias as $dia) {
    $segmentos = array_map(static fn($clave) => $dia[$clave], array_keys($seriesDiarias));
    if (!$dia['sin_costo'] && min($segmentos) >= 0) $maximoDiario = max($maximoDiario, array_sum($segmentos));
}
?>
<div class="daily-legend" aria-label="Leyenda"><?php foreach ($seriesDiarias as $clave => $etiqueta): ?><span><i class="daily-<?= inventario_escape($clave) ?>"></i><?= inventario_escape($etiqueta) ?></span><?php endforeach; ?></div>
<div class="daily-chart"><?php foreach ($ventasDiarias as $dia): ?>
<div class="daily-row"><strong><?= inventario_escape($dia['fecha']) ?></strong><div class="daily-series">
<?php if ($dia['sin_costo']): ?><span class="hint">Desglose no disponible: faltan costos en <?= (int)$dia['sin_costo'] ?> líneas.</span>
<?php else: ?>
<?php $negativos = count(array_filter(array_keys($seriesDiarias), static fn($clave) => $dia[$clave] < 0)) > 0; ?>
<?php if ($negativos): ?><span class="hint">Barra no disponible: hay valores negativos; consulte el detalle.</span>
<?php else: ?><div class="daily-track" role="img" aria-label="<?= inventario_escape('Venta total: $' . inventario_numero($dia['total'])) ?>">
<?php foreach ($seriesDiarias as $clave => $etiqueta): $valor = $dia[$clave]; ?><div class="daily-bar daily-<?= inventario_escape($clave) ?>" title="<?= inventario_escape($etiqueta . ': $' . inventario_numero($valor)) ?>" style="width:<?= $maximoDiario > 0 ? round($valor / $maximoDiario * 100, 4) : 0 ?>%"></div><?php endforeach; ?>
</div><?php endif; ?>
<div class="daily-values"><?php foreach ($seriesDiarias as $clave => $etiqueta): ?><span><?= inventario_escape($etiqueta) ?>: $<?= inventario_escape(inventario_numero($dia[$clave])) ?></span><?php endforeach; ?><span class="daily-total">Venta total: $<?= inventario_escape(inventario_numero($dia['total'])) ?></span></div>
<?php endif; ?></div></div><?php endforeach; ?></div>
<p class="hint">Los segmentos suman la venta de productos de cada día. Si hay valores negativos, se muestra el detalle sin apilarlo. La ganancia es venta menos costo de Yoe, sin gastos generales. Se usa el proveedor actual y el costo de venta; si falta, el costo actual.</p>
</section>
<section class="thermal-summary" aria-label="Resumen para impresión"><h1>RESUMEN YOE</h1><p>Sucursal 6 · Almacén 7</p><p>Impreso: <strong class="thermal-date"><?= inventario_escape(date('d/m/Y H:i')) ?></strong></p><div id="thermal-body"></div></section>
<p class="note" style="margin-top:20px">El inventario corresponde a las existencias actuales; no hay una instantánea histórica por turno. La ganancia es bruta: no incluye gastos ni descuentos generales.</p>
<?php endif; ?>
</main>
<?php if (!$error): ?>
<script>
const data = <?= json_encode($datos, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const money = n => n === null ? '—' : '$' + Number(n).toLocaleString('en-US', {minimumFractionDigits:2,maximumFractionDigits:2});
const el = id => document.getElementById(id);
function node(tag, text, cls) { const e = document.createElement(tag); if (text !== null) e.textContent = text; if (cls) e.className = cls; return e; }
function renderBars() {
    const target = el('sales-chart'); target.replaceChildren();
    const sessions = [['Actual',data.actual],['Anterior',data.anterior]];
    const max = Math.max(0, ...sessions.filter(x => x[1].disponible).map(x => Math.abs(x[1].venta)));
    const area = node('div',null,'bar-area');
    sessions.forEach(([label,s],i) => { const row=node('div',null,'bar-row'); row.append(node('span',label)); const track=node('div',null,'track'); const bar=node('div',null,'bar'+(i?' previous':'')); bar.style.width=(s.disponible && max ? Math.abs(s.venta)/max*100 : 0)+'%'; track.append(bar); row.append(track,node('strong',s.disponible?money(s.venta):'—')); area.append(row); });
    target.append(area);
}
function renderProductPanels(s) {
    const target=el('top-products'), alerts=el('product-alerts'); target.replaceChildren(); alerts.replaceChildren();
    if (!s.disponible) { target.textContent='Turno no disponible.'; alerts.textContent='Turno no disponible.'; return; }
    const columns=[['Por cantidad','cantidad'],['Por venta','venta'],['Por ganancia bruta','ganancia']];
    columns.forEach(([label,key])=>{
        const section=node('div',null), heading=node('h3',label), list=node('ol',null);
        const sorted=s.productos.filter(p=>p[key]!==null).slice().sort((a,b)=>b[key]-a[key] || a.nombre.localeCompare(b.nombre)).slice(0,5);
        section.append(heading);
        if (!sorted.length) section.append(node('p','Sin datos disponibles.','hint'));
        else { sorted.forEach(p=>{ const li=node('li',p.nombre+' · '); li.append(node('span',key==='cantidad'?Number(p[key]).toLocaleString('es-ES',{maximumFractionDigits:3}):money(p[key]))); list.append(li); }); section.append(list); }
        target.append(section);
    });
    if (!s.alertas.length) { alerts.append(node('p','No se detectaron productos con datos incompletos en este turno.','hint')); return; }
    const list=node('ul',null,'alert-list');
    s.alertas.forEach(p=>{const li=node('li',p.nombre+' ['+p.codigo+'] · '+[p.sin_proveedor?'sin proveedor':'',p.sin_costo?'sin costo en '+p.sin_costo+' línea(s)':''].filter(Boolean).join(' · ')); const link=node('a',' Buscar producto'); link.href='products_table.php?code='+encodeURIComponent(p.codigo); li.append(link); list.append(li);});
    alerts.append(list);
}
function renderThermal(s) {
    const target=el('thermal-body'); target.replaceChildren(); target.append(node('p',s.titulo,'thermal-session'),node('hr',null,'thermal-rule'));
    if (!s.disponible) { target.append(node('p','Turno no disponible.')); return; }
    const lines=[['Venta turno',money(s.venta)],['Inversión YOE',money(s.inversion)],['Ganancia',money(s.ganancia)],['Ganancia / 2',s.ganancia===null?'—':money(s.ganancia/2)]];
    lines.forEach(([label,value])=>{const row=node('div',null,'thermal-row'+(['Inversión YOE','Ganancia / 2'].includes(label)?' thermal-highlight':'')); row.append(node('span',label),node('span',value)); target.append(row);});
    target.append(node('hr',null,'thermal-rule'),node('p','VENTA HOY: '+money(ventaHoyThermal),'thermal-number'),node('p','PRODUCTOS YOE (CANT.)'));
    const top=s.productos.slice().sort((a,b)=>b.cantidad-a.cantidad || a.nombre.localeCompare(b.nombre)).slice(0,5);
    if (!top.length) target.append(node('p','Sin productos vendidos.'));
    top.forEach(p=>{const row=node('div',null,'thermal-row'); row.append(node('span',p.nombre),node('span',String(p.cantidad))); target.append(row);});
    target.append(node('hr',null,'thermal-rule'),node('p','Datos incompletos: '+s.alertas.length,'thermal-number'),node('p','Importes netos de devoluciones.'));
}
const ventaHoyThermal = <?= json_encode($ventaHoy, JSON_INVALID_UTF8_SUBSTITUTE) ?>;
function render(key) { const s=data[key]; document.querySelectorAll('[data-session]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.session===key))); el('session-title').textContent=s.titulo; el('sales').textContent=s.disponible?money(s.venta):'—'; el('cost').textContent=s.disponible?money(s.inversion):'—'; el('profit').textContent=s.disponible?money(s.ganancia):'—'; el('half').textContent=s.disponible && s.ganancia!==null?money(s.ganancia/2):'—'; const warning=el('cost-warning'); warning.hidden=!s.sinCosto; warning.textContent='No se puede calcular la ganancia completa: faltan costos en '+s.sinCosto+' líneas de venta.'; renderProductPanels(s); renderThermal(s); }
document.querySelectorAll('[data-session]').forEach(b=>b.addEventListener('click',()=>render(b.dataset.session))); renderBars(); render('actual');
</script>
<?php endif; ?>
<?php include_once __DIR__ . '/lan_footer.php'; ?>
</body></html>
