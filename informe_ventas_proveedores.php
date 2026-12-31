<?php
ini_set('display_errors', '0');
require_once __DIR__ . '/admin_security.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/accounting_helpers.php';
require_once __DIR__ . '/informe_proveedores_helper.php';
$empresa = (int)($config['id_empresa'] ?? 1);
$sucursal = (int)($config['id_sucursal'] ?? 1);
$proveedores = proveedores_listar($pdo, $empresa);
$hoy = date('Y-m-d');
$desde = (string)($_GET['desde'] ?? $hoy);
$hasta = (string)($_GET['hasta'] ?? $hoy);
$validaFecha = static function (string $fecha): bool { $d = DateTime::createFromFormat('!Y-m-d', $fecha); return $d && $d->format('Y-m-d') === $fecha; };
$error = '';
if (!$validaFecha($desde) || !$validaFecha($hasta) || $desde > $hasta) { $error = 'Seleccione un intervalo de fechas válido.'; $desde = $hoy; $hasta = $hoy; }
$filtro = trim((string)($_GET['proveedor'] ?? ''));
if ($filtro !== '' && !in_array($filtro, array_column($proveedores, 'nombre'), true)) $filtro = '';
$stmt = $pdo->prepare('SELECT id, total, metodo_pago FROM ventas_cabecera v WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.fecha >= ? AND v.fecha < DATE_ADD(?, INTERVAL 1 DAY) AND ' . ventas_reales_where_clause('v'));
$stmt->execute([$empresa, $sucursal, $desde, $hasta]);
$tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt = $pdo->prepare('SELECT d.*, p.nombre, p.codigo, p.proveedor, p.costo FROM ventas_detalle d JOIN ventas_cabecera v ON v.id = d.id_venta_cabecera JOIN productos p ON p.codigo = d.id_producto AND p.id_empresa = v.id_empresa WHERE v.id_empresa = ? AND v.id_sucursal = ? AND v.fecha >= ? AND v.fecha < DATE_ADD(?, INTERVAL 1 DAY) AND ' . ventas_reales_where_clause('v'));
$stmt->execute([$empresa, $sucursal, $desde, $hasta]);
$detalles = $stmt->fetchAll(PDO::FETCH_ASSOC);
$todos = informe_proveedores_agrupar($detalles, $tickets);
$total = array_sum(array_column($todos, 'venta'));
$stmt = $pdo->prepare('SELECT proveedor, COUNT(*) AS cantidad FROM productos WHERE id_empresa = ? AND activo = 1 AND proveedor IS NOT NULL AND proveedor <> ? GROUP BY proveedor');
$stmt->execute([$empresa, '']);
$activos = [];
foreach ($stmt as $row) $activos[$row['proveedor']] = (int)$row['cantidad'];
$mostrar = $filtro === '' ? $todos : informe_proveedores_agrupar($detalles, $tickets, $filtro);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Ventas por proveedor</title><link rel="stylesheet" href="assets/css/bootstrap.min.css"><link rel="stylesheet" href="assets/css/all.min.css"><script src="assets/js/bootstrap.bundle.min.js" defer></script></head><body class="bg-light"><main class="container-fluid p-3 p-md-4">
<h1 class="h3 fw-bold">Informe de ventas por proveedor</h1><p class="text-muted">Sucursal <?= $sucursal ?> · Fechas de venta</p>
<?php if ($error): ?><div class="alert alert-danger"><?= $h($error) ?></div><?php endif; ?>
<form method="get" class="card card-body mb-4"><div class="row g-2 align-items-end"><div class="col-sm-3 col-lg-2"><label for="desde" class="form-label">Desde</label><input class="form-control" type="date" id="desde" name="desde" value="<?= $h($desde) ?>" required></div><div class="col-sm-3 col-lg-2"><label for="hasta" class="form-label">Hasta</label><input class="form-control" type="date" id="hasta" name="hasta" value="<?= $h($hasta) ?>" required></div><div class="col-sm-4 col-lg-3"><label for="proveedor" class="form-label">Proveedor</label><select id="proveedor" class="form-select" name="proveedor"><option value="">Todos los proveedores</option><?php foreach ($proveedores as $prov): ?><option value="<?= $h($prov['nombre']) ?>" <?= $filtro === $prov['nombre'] ? 'selected' : '' ?>><?= $h($prov['nombre']) ?></option><?php endforeach; ?></select></div><div class="col-auto"><button class="btn btn-primary">Consultar</button></div><div class="col-auto"><button type="button" class="btn btn-outline-secondary" onclick="window.print()">Imprimir</button></div></div></form>
<section class="card border-0 shadow-sm mb-4"><div class="card-body"><h2 class="h5">Comparación de proveedores</h2><p class="small text-muted">Participación sobre $<?= number_format($total, 2) ?> de venta neta de productos de la sucursal. Productos activos: catálogo completo de la empresa.</p><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Proveedor</th><th class="text-end">Productos activos</th><th class="text-end">Productos con movimiento</th><th class="text-end">Cantidad neta</th><th class="text-end">Venta neta</th><th class="text-end">Participación</th><th class="text-end">Costo</th><th class="text-end">Ganancia</th></tr></thead><tbody>
<?php foreach ($proveedores as $prov): $nombre = $prov['nombre']; if ($filtro !== '' && $filtro !== $nombre) continue; $g = $todos[$nombre] ?? ['cantidad'=>0,'venta'=>0,'costo'=>0,'productos'=>[]]; ?><tr><td><?= $h($nombre) ?></td><td class="text-end"><?= $activos[$nombre] ?? 0 ?></td><td class="text-end"><?= count($g['productos']) ?></td><td class="text-end"><?= number_format($g['cantidad'], 2) ?></td><td class="text-end">$<?= number_format($g['venta'], 2) ?></td><td class="text-end"><?= $total != 0 ? number_format($g['venta'] / $total * 100, 1) : '0.0' ?>%</td><td class="text-end">$<?= number_format($g['costo'], 2) ?></td><td class="text-end">$<?= number_format($g['venta'] - $g['costo'], 2) ?></td></tr><?php endforeach; ?>
<?php if ($filtro === '' && isset($todos["\0"])): $g = $todos["\0"]; ?><tr><td>Sin proveedor</td><td class="text-end">—</td><td class="text-end"><?= count($g['productos']) ?></td><td class="text-end"><?= number_format($g['cantidad'], 2) ?></td><td class="text-end">$<?= number_format($g['venta'], 2) ?></td><td class="text-end"><?= $total != 0 ? number_format($g['venta'] / $total * 100, 1) : '0.0' ?>%</td><td class="text-end">$<?= number_format($g['costo'], 2) ?></td><td class="text-end">$<?= number_format($g['venta'] - $g['costo'], 2) ?></td></tr><?php endif; ?>
</tbody></table></div></div></section>
<?php informe_proveedores_render($mostrar, 'Detalle de productos vendidos'); ?>
</main><?php include __DIR__ . '/menu_master.php'; ?></body></html>
