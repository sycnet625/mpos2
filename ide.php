<?php
declare(strict_types=1);

ini_set('display_errors', '0');
define('PALWEB_DB_ERROR_FORMAT', 'html');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/accounting_helpers.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$productos = [];
$productosSinExistencia = [];
$mostrarSinExistencia = isset($_GET['mostrar_sin_existencia']) && $_GET['mostrar_sin_existencia'] === '1';
$sesionActual = null;
$sesionAnterior = null;
$ventasSesiones = [];
$pagosSesiones = [];
$inversionSesiones = [];
$error = false;
try {
    $empresa = (int)($config['id_empresa'] ?? 1);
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
        $stmtVentas = $pdo->prepare('SELECT COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) AS id_sesion,
                d.id_producto, SUM(d.cantidad) AS cantidad
            FROM ventas_detalle d
            JOIN ventas_cabecera v ON v.id = d.id_venta_cabecera
            WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
              AND COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) IN (' . $marcadores . ')
              AND ' . ventas_ingresos_where_clause('v') . '
            GROUP BY id_sesion, d.id_producto');
        $stmtVentas->execute(array_merge([$empresa, 6, 7], $idsSesiones));
        foreach ($stmtVentas->fetchAll(PDO::FETCH_ASSOC) as $venta) {
            $ventasSesiones[$venta['id_sesion']][$venta['id_producto']] = $venta['cantidad'];
        }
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
        // Usar los pagos desglosados y, para tickets antiguos sin desglose, la cabecera.
        $filtroPagos = ' v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
            AND COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) IN (' . $marcadores . ')
            AND ' . ventas_reales_where_clause('v');
        $stmtPagos = $pdo->prepare('SELECT pagos.id_sesion, pagos.metodo, SUM(pagos.monto) AS total FROM (
            SELECT COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) AS id_sesion,
                COALESCE(NULLIF(TRIM(vp.metodo_pago), ""), "Sin especificar") AS metodo, vp.monto
            FROM ventas_cabecera v JOIN ventas_pagos vp ON vp.id_venta_cabecera = v.id
            WHERE ' . $filtroPagos . '
            UNION ALL
            SELECT COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) AS id_sesion,
                COALESCE(NULLIF(TRIM(v.metodo_pago), ""), "Sin especificar") AS metodo, v.total AS monto
            FROM ventas_cabecera v
            WHERE ' . $filtroPagos . '
                AND NOT EXISTS (SELECT 1 FROM ventas_pagos vp WHERE vp.id_venta_cabecera = v.id)
        ) pagos GROUP BY pagos.id_sesion, pagos.metodo ORDER BY pagos.metodo');
        $parametrosPagos = array_merge([$empresa, 6, 7], $idsSesiones);
        $stmtPagos->execute(array_merge($parametrosPagos, $parametrosPagos));
        foreach ($stmtPagos->fetchAll(PDO::FETCH_ASSOC) as $pago) {
            $pagosSesiones[$pago['id_sesion']][$pago['metodo']] = (float)$pago['total'];
        }
    }
    $stmt = $pdo->prepare('SELECT p.codigo, p.nombre, p.proveedor, COALESCE(s.existencia, 0) AS existencia,
            COALESCE(vendidos.cantidad, 0) AS ventas_7_dias,
            COALESCE(ps.precio_costo, p.costo) AS costo,
            COALESCE(ps.precio_venta, p.precio) AS precio
        FROM productos p
        LEFT JOIN (
            SELECT id_producto, SUM(cantidad) AS existencia
            FROM stock_almacen
            WHERE id_sucursal = ? AND id_almacen = ?
            GROUP BY id_producto
        ) s ON s.id_producto = p.codigo
        LEFT JOIN productos_precios_sucursal ps
            ON ps.codigo_producto = p.codigo AND ps.id_sucursal = ?
        LEFT JOIN (
            SELECT d.id_producto, SUM(d.cantidad) AS cantidad
            FROM ventas_detalle d
            JOIN ventas_cabecera v ON v.id = d.id_venta_cabecera
            WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
              AND v.fecha >= ? AND v.fecha <= ?
              AND ' . ventas_ingresos_where_clause('v') . '
            GROUP BY d.id_producto
        ) vendidos ON vendidos.id_producto = p.codigo
        WHERE p.id_empresa = ? AND ' . ($mostrarSinExistencia ? 'COALESCE(s.existencia, 0) >= 0' : 's.existencia > 0') . '
        ORDER BY CASE WHEN TRIM(COALESCE(p.proveedor, "")) = "" THEN 1 ELSE 0 END, p.proveedor, p.nombre');
    // Usar la misma zona horaria de PHP con la que el POS registra las ventas.
    $ahora = new DateTimeImmutable('now');
    $inicio = $ahora->sub(new DateInterval('PT168H'));
    $stmt->execute([6, 7, 6, $empresa, 6, 7, $inicio->format('Y-m-d H:i:s'), $ahora->format('Y-m-d H:i:s'), $empresa]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $producto) {
        $proveedor = trim((string)($producto['proveedor'] ?? ''));
        $clave = $proveedor === '' ? "\0" : $proveedor;
        if ((float)$producto['existencia'] === 0.0) {
            if (!isset($productosSinExistencia[$clave])) $productosSinExistencia[$clave] = ['nombre' => $proveedor === '' ? 'Sin proveedor' : $proveedor, 'filas' => []];
            $productosSinExistencia[$clave]['filas'][] = $producto;
        } else {
            if (!isset($productos[$clave])) $productos[$clave] = ['nombre' => $proveedor === '' ? 'Sin proveedor' : $proveedor, 'filas' => []];
            $productos[$clave]['filas'][] = $producto;
        }
    }
} catch (Throwable $e) {
    error_log('inventario_publico: ' . $e->getMessage());
    http_response_code(500);
    $error = true;
}
function inventario_escape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function inventario_numero($value, int $decimales = 2): string {
    return number_format((float)$value, $decimales, '.', ',');
}
function inventario_encabezado_sesion(?array $sesion, string $titulo): string {
    if ($sesion === null) return $titulo . ' — no disponible';
    $fecha = strtotime((string)$sesion['fecha_apertura']);
    return $titulo . ' #' . $sesion['id'] . ' · Apertura: ' . ($fecha === false ? 'no disponible' : date('d/m/Y H:i', $fecha));
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Existencias disponibles</title>
    <script>
        try { if (localStorage.getItem('ide_modo_oscuro') === '1') document.documentElement.classList.add('dark'); } catch (e) {}
    </script>
    <style>
        :root { color-scheme: light; --ink: #172b43; --muted: #52667c; --line: #d7e1eb; --navy: #173552; --accent: #087d80; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef3f7; color: var(--ink); font-family: system-ui, -apple-system, "Segoe UI", sans-serif; line-height: 1.5; }
        main { max-width: 1440px; margin: auto; padding: 32px 24px 64px; }
        .report-header { padding: 32px 36px; border-radius: 16px; background: linear-gradient(120deg, #102c47, #1e5264); color: #fff; box-shadow: 0 12px 28px rgba(17, 45, 68, .16); }
        .eyebrow { margin: 0 0 8px; color: #a8e6df; font-size: .75rem; font-weight: 750; letter-spacing: .13em; text-transform: uppercase; }
        h1 { font-size: clamp(1.7rem, 4vw, 2.5rem); line-height: 1.15; margin: 0 0 12px; letter-spacing: -.03em; }
        .subtitle { color: #e2eef4; margin: 4px 0; }
        .report-controls { display: flex; align-items: center; gap: 12px; margin: 20px 0 32px; padding: 16px 20px; background: #fff; border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 3px 12px rgba(23, 43, 67, .04); }
        .report-controls label { display: flex; align-items: center; gap: 10px; font-weight: 600; cursor: pointer; }
        input[type="checkbox"] { width: 18px; height: 18px; accent-color: var(--accent); }
        button { padding: 8px 14px; color: white; background: var(--navy); border: 0; border-radius: 6px; font: inherit; cursor: pointer; }
        input:focus-visible, button:focus-visible { outline: 3px solid #19a6a0; outline-offset: 3px; }
        .section-title { margin: 38px 0 8px; padding-bottom: 10px; border-bottom: 2px solid #b8cbd8; font-size: 1.3rem; letter-spacing: -.02em; }
        .proveedor { margin: 24px 0 10px; display: flex; align-items: center; gap: 10px; font-size: 1.05rem; }
        .proveedor::before { content: ""; width: 4px; height: 1.2em; border-radius: 4px; background: var(--accent); }
        .table-wrap { background: #fff; border: 1px solid var(--line); border-radius: 12px; overflow-x: auto; box-shadow: 0 4px 16px rgba(23, 43, 67, .05); }
        table { border-collapse: separate; border-spacing: 0; width: 100%; min-width: 850px; }
        th, td { padding: 13px 16px; border-bottom: 1px solid #e4ebf1; text-align: left; }
        thead th { background: #e5edf3; color: #263f56; font-size: .73rem; font-weight: 750; letter-spacing: .035em; text-transform: uppercase; }
        tbody tr:nth-child(even) td { background: #f7fafc; }
        tbody tr:hover td { background: #eaf6f5; }
        thead th:first-child, tbody td:first-child { position: sticky; left: 0; z-index: 1; background: #fff; box-shadow: 2px 0 3px rgba(23, 43, 67, .04); }
        thead th:first-child { z-index: 2; background: #e5edf3; }
        tbody tr:nth-child(even) td:first-child { background: #f7fafc; }
        tbody tr:hover td:first-child { background: #eaf6f5; }
        tbody td:first-child { font-weight: 600; }
        th:not(:first-child), td:not(:first-child) { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        th.col-turno, td.col-turno { width: 130px; min-width: 130px; max-width: 130px; }
        th.col-turno { white-space: normal; overflow-wrap: anywhere; }
        tfoot th, tfoot td { background: #e9f3f2; border-bottom: 0; color: #174b4b; }
        tfoot th { font-size: .87rem; }
        .message { padding: 22px; color: var(--muted); margin: 0; }
        .dark { color-scheme: dark; --ink: #e7eff7; --muted: #b6c7d6; --line: #3d5266; --navy: #214b67; --accent: #58d5ca; }
        .dark body { background: #101d2a; }
        .dark .report-header { background: linear-gradient(120deg, #122b43, #174b50); }
        .dark .report-controls, .dark .table-wrap { background: #1b2e40; }
        .dark .section-title { border-color: #4c6478; }
        .dark th, .dark td { border-color: #344b5e; }
        .dark thead th, .dark thead th:first-child { background: #294156; color: #ecf5fc; }
        .dark tbody td, .dark tbody td:first-child { background: #1b2e40; }
        .dark tbody tr:nth-child(even) td, .dark tbody tr:nth-child(even) td:first-child { background: #213649; }
        .dark tbody tr:hover td, .dark tbody tr:hover td:first-child { background: #285154; }
        .dark tfoot th, .dark tfoot td { background: #204747; color: #d1f7ef; }
        .payment-table { min-width: 560px; }
        .payment-note { color: var(--muted); margin: 0 0 14px; }
        @media (max-width: 600px) { main { padding: 16px 12px 40px; } .report-header { padding: 24px 20px; } .report-controls { margin-bottom: 24px; } th, td { padding: 11px 12px; font-size: .85rem; } }
        @media print { .dark { color-scheme: light; --ink: #111; --muted: #333; --line: #aaa; } .dark body { background: #fff; color: #111; } .dark .report-header { background: none; } .dark .report-controls { display: none; } .dark .table-wrap, .dark tbody td, .dark tbody td:first-child, .dark tbody tr:nth-child(even) td, .dark tbody tr:nth-child(even) td:first-child { background: #fff; color: #111; } .dark thead th, .dark thead th:first-child, .dark tfoot th, .dark tfoot td { background: #eee; color: #111; } body { background: #fff; color: #111; } main { max-width: none; padding: 0; } .report-header { padding: 0 0 16px; color: #111; background: none; border-bottom: 2px solid #333; border-radius: 0; box-shadow: none; } .eyebrow, .subtitle { color: #333; } .report-controls { display: none; } .table-wrap { overflow: visible; border-radius: 0; box-shadow: none; } table { min-width: 0; font-size: 8pt; } th, td { padding: 6px; } thead th:first-child, tbody td:first-child { position: static; box-shadow: none; } .proveedor { break-after: avoid; } tr { break-inside: avoid; } }
    </style>
</head>
<body>
<main>
    <header class="report-header">
        <p class="eyebrow">Informe de inventario</p>
        <h1>Existencias disponibles</h1>
        <p class="subtitle">Sucursal 6 · Almacén 7</p>
        <p class="subtitle">Ventas netas en unidades durante las últimas 168 horas, descontando devoluciones.</p>
    </header>
    <div class="report-controls">
        <label><input type="checkbox" id="modo-oscuro"> Modo oscuro</label>
    </div>
    <form method="get" class="report-controls">
        <label><input type="checkbox" name="mostrar_sin_existencia" value="1" <?= $mostrarSinExistencia ? 'checked' : '' ?> onchange="this.form.requestSubmit()"> Mostrar productos con existencia 0</label>
        <noscript><button type="submit">Aplicar</button></noscript>
    </form>
        <?php if ($error): ?>
            <div class="table-wrap">
            <p class="message">No se pudo cargar el inventario. Inténtelo de nuevo más tarde.</p></div>
        <?php else: ?>
            <?php foreach ([['titulo' => 'Productos con existencias', 'grupos' => $productos], ['titulo' => 'Productos con existencia 0', 'grupos' => $productosSinExistencia]] as $indice => $seccion): ?>
            <?php if ($indice === 1 && !$mostrarSinExistencia) continue; ?>
            <h2 class="section-title"><?= inventario_escape($seccion['titulo']) ?></h2>
            <?php if (!$seccion['grupos']): ?>
                <div class="table-wrap"><p class="message">No hay productos en esta sección.</p></div>
            <?php endif; ?>
            <?php foreach ($seccion['grupos'] as $grupo):
                $valorInventario = array_sum(array_map(static fn($fila) => (float)$fila['existencia'] * (float)($fila['costo'] ?? 0), $grupo['filas']));
                $faltanCostos = count(array_filter($grupo['filas'], static fn($fila) => $fila['costo'] === null));
            ?>
            <h3 class="proveedor"><?= inventario_escape($grupo['nombre']) ?></h3>
            <div class="table-wrap"><table>
                <thead><tr><th scope="col">Producto</th><th scope="col">Existencia</th><th scope="col">Precio de costo</th><th scope="col">Precio de venta</th><th scope="col" class="col-turno">Ventas 7 días (unidades)</th><th scope="col" class="col-turno"><?= inventario_escape(inventario_encabezado_sesion($sesionActual, 'Turno actual')) ?></th><th scope="col" class="col-turno"><?= inventario_escape(inventario_encabezado_sesion($sesionAnterior, 'Turno anterior')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($grupo['filas'] as $producto): ?>
                    <tr>
                        <td><?= inventario_escape($producto['nombre']) ?></td>
                        <td><?= inventario_escape(rtrim(rtrim(inventario_numero($producto['existencia'], 3), '0'), '.')) ?></td>
                        <td><?= $producto['costo'] === null ? '—' : inventario_escape(inventario_numero($producto['costo'])) ?></td>
                        <td><?= $producto['precio'] === null ? '—' : inventario_escape(inventario_numero($producto['precio'])) ?></td>
                        <td class="col-turno"><?= inventario_escape(rtrim(rtrim(inventario_numero($producto['ventas_7_dias'], 3), '0'), '.')) ?></td>
                        <td class="col-turno"><?= $sesionActual === null ? '—' : inventario_escape(rtrim(rtrim(inventario_numero($ventasSesiones[$sesionActual['id']][$producto['codigo']] ?? 0, 3), '0'), '.')) ?></td>
                        <td class="col-turno"><?= $sesionAnterior === null ? '—' : inventario_escape(rtrim(rtrim(inventario_numero($ventasSesiones[$sesionAnterior['id']][$producto['codigo']] ?? 0, 3), '0'), '.')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row" colspan="4">Valor de inventario a costo<?= $faltanCostos ? ' (sin costo: ' . $faltanCostos . ')' : '' ?></th>
                        <td><strong>$<?= inventario_escape(inventario_numero($valorInventario)) ?></strong></td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table></div>
            <?php endforeach; ?>
            <?php endforeach; ?>
            <?php
            $metodos = array_unique(array_merge(array_keys($pagosSesiones[$sesionActual['id'] ?? 0] ?? []), array_keys($pagosSesiones[$sesionAnterior['id'] ?? 0] ?? [])));
            natcasesort($metodos);
            ?>
            <section aria-labelledby="titulo-pagos">
                <h2 class="section-title" id="titulo-pagos">Pagos por tipo y sesión</h2>
                <p class="payment-note">Importes registrados por tipo de pago, incluidas las devoluciones y los gastos de casa. Se excluyen las reservas pendientes de cobro.</p>
                <div class="table-wrap"><table class="payment-table">
                    <thead><tr><th scope="col">Tipo de pago</th><th scope="col"><?= inventario_escape(inventario_encabezado_sesion($sesionActual, 'Turno actual')) ?></th><th scope="col"><?= inventario_escape(inventario_encabezado_sesion($sesionAnterior, 'Turno anterior')) ?></th></tr></thead>
                    <tbody>
                    <?php if (!$metodos): ?>
                        <tr><td colspan="3">No hay pagos registrados en estas sesiones.</td></tr>
                    <?php else: foreach ($metodos as $metodo): ?>
                        <tr><td><?= inventario_escape($metodo) ?></td>
                        <?php foreach ([$sesionActual, $sesionAnterior] as $sesion): ?>
                            <td><?= $sesion === null ? '—' : '$' . inventario_escape(inventario_numero($pagosSesiones[$sesion['id']][$metodo] ?? 0)) ?></td>
                        <?php endforeach; ?></tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                    <tfoot><tr><th scope="row">Total</th>
                        <?php foreach ([$sesionActual, $sesionAnterior] as $sesion): ?>
                            <td><strong><?= $sesion === null ? '—' : '$' . inventario_escape(inventario_numero(array_sum($pagosSesiones[$sesion['id']] ?? []))) ?></strong></td>
                        <?php endforeach; ?></tr></tfoot>
                </table></div>
            </section>
            <section aria-labelledby="titulo-inversion">
                <h2 class="section-title" id="titulo-inversion">Inversión y ganancia por proveedor</h2>
                <p class="payment-note">Inversión: costo de los productos vendidos, descontando devoluciones. Ganancia bruta: venta de productos menos inversión; no incluye gastos ni descuentos generales. Se excluyen gastos de casa y reservas pendientes. Se utiliza el proveedor actual y, si falta el costo de la venta, el costo actual del producto.</p>
                <?php foreach ([['sesion' => $sesionActual, 'titulo' => 'Turno actual'], ['sesion' => $sesionAnterior, 'titulo' => 'Turno anterior']] as $resumen):
                    $sesion = $resumen['sesion'];
                    $filas = $sesion === null ? [] : ($inversionSesiones[$sesion['id']] ?? []);
                    $totalVenta = 0.0; $totalInversion = 0.0; $faltanCostosSesion = 0;
                ?>
                <h3 class="proveedor"><?= inventario_escape(inventario_encabezado_sesion($sesion, $resumen['titulo'])) ?></h3>
                <?php if ($sesion === null): ?>
                    <div class="table-wrap"><p class="message">Sesión no disponible.</p></div>
                <?php else: ?>
                <div class="table-wrap"><table class="payment-table">
                    <thead><tr><th scope="col">Proveedor</th><th scope="col">Venta de productos</th><th scope="col">Inversión</th><th scope="col">Ganancia bruta</th><th scope="col">Ganancia ÷ 2</th></tr></thead>
                    <tbody>
                    <?php if (!$filas): ?><tr><td colspan="5">No hay ventas de productos en esta sesión.</td></tr><?php endif; ?>
                    <?php foreach ($filas as $fila):
                        $venta = (float)$fila['venta']; $inversion = (float)$fila['inversion'];
                        $sinCosto = (int)$fila['sin_costo']; $ganancia = $venta - $inversion;
                        $totalVenta += $venta; $totalInversion += $inversion; $faltanCostosSesion += $sinCosto;
                    ?>
                    <tr><td><?= inventario_escape($fila['proveedor']) ?><?= $sinCosto ? ' (costo incompleto)' : '' ?></td>
                        <td>$<?= inventario_escape(inventario_numero($venta)) ?></td>
                        <td><?= $sinCosto ? '—' : '$' . inventario_escape(inventario_numero($inversion)) ?></td>
                        <td><?= $sinCosto ? '—' : '$' . inventario_escape(inventario_numero($ganancia)) ?></td>
                        <td><?= $sinCosto ? '—' : '$' . inventario_escape(inventario_numero($ganancia / 2)) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th scope="row">Total de la sesión<?= $faltanCostosSesion ? ' (costo incompleto)' : '' ?></th>
                        <td>$<?= inventario_escape(inventario_numero($totalVenta)) ?></td>
                        <td><?= $faltanCostosSesion ? '—' : '$' . inventario_escape(inventario_numero($totalInversion)) ?></td>
                        <td><?= $faltanCostosSesion ? '—' : '$' . inventario_escape(inventario_numero($totalVenta - $totalInversion)) ?></td>
                        <td><?= $faltanCostosSesion ? '—' : '$' . inventario_escape(inventario_numero(($totalVenta - $totalInversion) / 2)) ?></td></tr></tfoot>
                </table></div>
                <?php endif; endforeach; ?>
            </section>
        <?php endif; ?>
</main>
<script>
    const modoOscuro = document.getElementById('modo-oscuro');
    modoOscuro.checked = document.documentElement.classList.contains('dark');
    modoOscuro.addEventListener('change', function () {
        document.documentElement.classList.toggle('dark', this.checked);
        try { localStorage.setItem('ide_modo_oscuro', this.checked ? '1' : '0'); } catch (e) {}
    });
</script>
<?php include_once __DIR__ . '/lan_footer.php'; ?>
</body>
</html>
