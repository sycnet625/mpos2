<?php
require_once __DIR__ . '/proveedores_helper.php';

// El importe corresponde al detalle; no distribuye descuentos globales ni pagos.
function informe_proveedores_agrupar(array $detalles, array $tickets, string $filtro = ''): array {
    $ticketsValidos = [];
    foreach ($tickets as $ticket) {
        if (!ticket_es_gasto_casa($ticket)) $ticketsValidos[(string)$ticket['id']] = true;
    }
    $grupos = [];
    foreach ($detalles as $d) {
        if (!isset($ticketsValidos[(string)$d['id_venta_cabecera']])) continue;
        $proveedor = trim((string)($d['proveedor'] ?? ''));
        if ($filtro !== '' && $proveedor !== $filtro) continue;
        $clave = $proveedor === '' ? "\0" : $proveedor;
        $sku = (string)($d['codigo'] ?? $d['id_producto'] ?? '');
        if (!isset($grupos[$clave])) $grupos[$clave] = ['nombre' => $proveedor === '' ? 'Sin proveedor' : $proveedor, 'cantidad' => 0.0, 'venta' => 0.0, 'costo' => 0.0, 'productos' => []];
        if (!isset($grupos[$clave]['productos'][$sku])) $grupos[$clave]['productos'][$sku] = ['codigo' => $sku, 'nombre' => (string)($d['nombre'] ?? $d['nombre_producto'] ?? $sku), 'cantidad' => 0.0, 'venta' => 0.0, 'costo' => 0.0];
        $cantidad = (float)$d['cantidad'];
        $venta = $cantidad * (float)$d['precio'];
        $costo = $cantidad * (float)($d['costo_unitario'] ?? $d['costo'] ?? 0);
        foreach (['cantidad' => $cantidad, 'venta' => $venta, 'costo' => $costo] as $campo => $valor) {
            $grupos[$clave][$campo] += $valor;
            $grupos[$clave]['productos'][$sku][$campo] += $valor;
        }
    }
    uasort($grupos, static fn($a, $b) => $b['venta'] <=> $a['venta']);
    foreach ($grupos as &$grupo) uasort($grupo['productos'], static fn($a, $b) => $b['venta'] <=> $a['venta']);
    unset($grupo);
    return $grupos;
}
function informe_proveedores_render(array $grupos, string $titulo = 'Ventas por proveedor'): void {
    $total = array_sum(array_column($grupos, 'venta'));
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <section class="card shadow-sm border-0 mb-4"><div class="card-body">
    <h5 class="fw-bold"><?= $h($titulo) ?></h5>
    <p class="small text-muted">Importes de productos: cantidad × precio del detalle, menos devoluciones. Excluye gastos de casa y reservas sin confirmar. No distribuye descuentos globales ni pagos. El proveedor corresponde al asignado actualmente al producto.</p>
    <p class="fw-bold">Total de productos mostrados: $<?= number_format($total, 2) ?></p>
    <?php if (!$grupos): ?><p class="text-muted mb-0">No hay ventas de productos para esta selección.</p><?php endif; ?>
    <?php foreach ($grupos as $g): ?>
    <div class="border rounded p-3 mb-3"><div class="d-flex justify-content-between flex-wrap gap-2"><strong><?= $h($g['nombre']) ?></strong><span>Venta: <strong>$<?= number_format($g['venta'], 2) ?></strong> · Costo: $<?= number_format($g['costo'], 2) ?> · Ganancia: $<?= number_format($g['venta'] - $g['costo'], 2) ?></span></div>
    <div class="table-responsive"><table class="table table-sm mt-2 mb-0"><thead><tr><th>Producto</th><th class="text-end">Cantidad neta</th><th class="text-end">Venta</th><th class="text-end">Costo</th><th class="text-end">Ganancia</th></tr></thead><tbody>
    <?php foreach ($g['productos'] as $p): ?><tr><td><?= $h($p['nombre']) ?> <small class="text-muted"><?= $h($p['codigo']) ?></small></td><td class="text-end"><?= number_format($p['cantidad'], 2) ?></td><td class="text-end">$<?= number_format($p['venta'], 2) ?></td><td class="text-end">$<?= number_format($p['costo'], 2) ?></td><td class="text-end">$<?= number_format($p['venta'] - $p['costo'], 2) ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div><?php endforeach; ?>
    </div></section><?php
}
