<?php
declare(strict_types=1);
ini_set('display_errors', '0');
define('PALWEB_DB_ERROR_FORMAT', 'html');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/accounting_helpers.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$turno = ($_GET['turno'] ?? '') === 'anterior' ? 'anterior' : 'actual';
$sesion = null; $filas = []; $error = false; $total = 0.0; $sinCosto = 0;
try {
    $empresa = (int)($config['id_empresa'] ?? 1);
    $stmt = $pdo->prepare("SELECT id, fecha_apertura FROM caja_sesiones WHERE id_empresa = ? AND id_sucursal = ? AND id_almacen = ? AND estado = 'ABIERTA' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$empresa, 6, 7]);
    $actual = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($turno === 'actual') {
        $sesion = $actual;
    } else {
        $sql = "SELECT id, fecha_apertura FROM caja_sesiones WHERE id_empresa = ? AND id_sucursal = ? AND id_almacen = ? AND estado = 'CERRADA'";
        $params = [$empresa, 6, 7];
        if ($actual !== null) { $sql .= ' AND id < ?'; $params[] = $actual['id']; }
        $stmt = $pdo->prepare($sql . ' ORDER BY id DESC LIMIT 1');
        $stmt->execute($params);
        $sesion = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($sesion !== null) {
        // Una fila por producto y costo histórico: una venta puede tener varios costos.
        $sql = 'SELECT p.codigo, p.nombre, COALESCE(d.costo_unitario, p.costo) AS costo,
                SUM(d.cantidad) AS cantidad,
                SUM(d.cantidad * COALESCE(d.costo_unitario, p.costo)) AS importe
            FROM ventas_detalle d
            JOIN ventas_cabecera v ON v.id = d.id_venta_cabecera
            JOIN productos p ON p.codigo = d.id_producto AND p.id_empresa = v.id_empresa
            WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.id_almacen = ?
              AND COALESCE(NULLIF(v.id_sesion_caja, 0), NULLIF(v.id_caja, 0)) = ?
              AND UPPER(TRIM(p.proveedor)) = ? AND ' . ventas_ingresos_where_clause('v') . '
            GROUP BY p.codigo, p.nombre, COALESCE(d.costo_unitario, p.costo)
            ORDER BY p.nombre, p.codigo, costo';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$empresa, 6, 7, $sesion['id'], 'IDE']);
        $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($filas as $fila) {
            if ($fila['costo'] === null && (float)$fila['cantidad'] != 0.0) $sinCosto++;
            else $total += (float)$fila['importe'];
        }
    }
} catch (Throwable $e) {
    error_log('ide1: ' . $e->getMessage()); http_response_code(500); $error = true;
}
function esc($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function num($v, int $n = 2): string { return number_format((float)$v, $n, '.', ','); }
function cantidad($v): string { return rtrim(rtrim(num($v, 3), '0'), '.'); }
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>IDE · Costo de productos vendidos</title>
<script>try { if (localStorage.getItem('ide_modo_oscuro') === '1') document.documentElement.classList.add('dark'); } catch (e) {}</script>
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
</head><body><main>
<header class="report-header"><p class="eyebrow">Informe de inventario · proveedor IDE</p><h1>Productos vendidos a costo</h1><p class="subtitle">Sucursal 6 · Almacén 7</p><p class="subtitle">Cantidades netas de devoluciones. Se excluyen gastos de casa y reservas pendientes.</p></header>
<div class="report-controls"><label><input type="checkbox" id="modo-oscuro"> Modo oscuro</label><form method="get"><button type="submit" name="turno" value="<?= $turno === 'actual' ? 'anterior' : 'actual' ?>">Ver turno <?= $turno === 'actual' ? 'anterior' : 'actual' ?></button></form><a href="ide.php">Ver informe de inventario</a></div>
<?php if ($error): ?><div class="table-wrap"><p class="message">No se pudo cargar el informe. Inténtelo de nuevo más tarde.</p></div>
<?php else: ?>
<h2 class="section-title"><?= $turno === 'actual' ? 'Turno actual' : 'Turno anterior' ?><?= $sesion ? ' #' . esc($sesion['id']) . ' · Apertura: ' . esc(date('d/m/Y H:i', strtotime($sesion['fecha_apertura']))) : ' — no disponible' ?></h2>
<p class="payment-note">Se usa el costo registrado en cada venta; si falta, se usa el costo actual del producto. Un producto puede aparecer varias veces si se vendió con costos distintos.</p>
<div class="table-wrap"><table class="payment-table"><thead><tr><th scope="col">Producto</th><th scope="col">Precio de costo</th><th scope="col">Cantidad vendida</th><th scope="col">Importe de costo</th></tr></thead><tbody>
<?php if (!$sesion): ?><tr><td colspan="4">Sesión no disponible.</td></tr>
<?php elseif (!$filas): ?><tr><td colspan="4">No hay ventas de productos IDE en esta sesión.</td></tr>
<?php else: foreach ($filas as $fila): ?><tr><td><?= esc($fila['nombre']) ?></td><td><?= $fila['costo'] === null ? '—' : '$' . esc(num($fila['costo'])) ?></td><td><?= esc(cantidad($fila['cantidad'])) ?></td><td><?= $fila['costo'] === null ? '—' : '$' . esc(num($fila['importe'])) ?></td></tr><?php endforeach; endif; ?>
</tbody><tfoot><tr><th scope="row" colspan="3">Total de costo<?= $sinCosto ? ' (costos incompletos)' : '' ?></th><td><strong><?= !$sesion || $sinCosto ? '—' : '$' . esc(num($total)) ?></strong></td></tr></tfoot></table></div>
<?php if ($sinCosto): ?><p class="payment-note">Falta el costo de <?= $sinCosto ?> producto(s); el total no está disponible hasta completar esos costos.</p><?php endif; ?>
<?php endif; ?></main>
<script>const modoOscuro = document.getElementById('modo-oscuro'); modoOscuro.checked = document.documentElement.classList.contains('dark'); modoOscuro.addEventListener('change', function () { document.documentElement.classList.toggle('dark', this.checked); try { localStorage.setItem('ide_modo_oscuro', this.checked ? '1' : '0'); } catch (e) {} });</script><?php include_once __DIR__ . '/lan_footer.php'; ?>
</body></html>
