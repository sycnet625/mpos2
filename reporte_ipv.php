<?php
// ARCHIVO: /var/www/palweb/api/reporte_ipv.php
ini_set('display_errors', 0);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

require_once 'db.php';

// 1. CARGAR CONFIGURACIÓN (Almacén y Sucursal Actuales)
require_once 'config_loader.php';
require_once 'accounting_helpers.php';
require_once 'business_metrics.php';

$id_almacen = intval($config['id_almacen']);
$id_sucursal = intval($config['id_sucursal']);
$id_empresa = intval($config['id_empresa'] ?? 1);
session_write_close();

// 2. PARÁMETROS DE FILTRO
$start = $_GET['start'] ?? date('Y-m-d', strtotime('-7 days'));
$end   = $_GET['end']   ?? date('Y-m-d');
$solo_stock_fisico = isset($_GET['solo_stock_fisico']) && $_GET['solo_stock_fisico'] === '1';
$blank_ipv = isset($_GET['blank_ipv']) && $_GET['blank_ipv'] === '1';

// Ajustar horas para cubrir todo el día
$startDateTime = $start . " 00:00:00";
$endDateTime   = $end . " 23:59:59";

// MODIFICADO: Manejo del filtro (0=Todos, 1=Ventas, 2=Movimientos)
$filter_mode = isset($_GET['sales_only']) ? $_GET['sales_only'] : '0';

try {
    // 3. OBTENER LISTA DE PRODUCTOS ACTIVOS (Filtrado por Sucursal)
    $columnaSucursal = "es_suc" . $id_sucursal;
    
    $sqlProds = "SELECT codigo, nombre, costo, precio 
                 FROM productos 
                 WHERE activo = 1 AND $columnaSucursal = 1 
                 ORDER BY nombre ASC";
    $allProducts = $pdo->query($sqlProds)->fetchAll(PDO::FETCH_ASSOC);

    // 3b. STOCK FÍSICO ACTUAL: se usa para filtrar "en este momento real".
    $stmtStockFisico = $pdo->prepare("
        SELECT id_producto, cantidad
        FROM stock_almacen
        WHERE id_almacen = ?
    ");
    $stmtStockFisico->execute([$id_almacen]);
    $stockFisicoMap = $stmtStockFisico->fetchAll(PDO::FETCH_KEY_PAIR);

    // 4. CONSULTAR KARDEX PARA MOVIMIENTOS EN EL RANGO (Filtrado por Almacén)
    $sqlMovs = "SELECT id_producto, tipo_movimiento, SUM(cantidad) as total_qty, SUM(ABS(cantidad) * costo_unitario) as total_costo
                FROM kardex 
                WHERE fecha BETWEEN ? AND ? AND id_almacen = ?
                GROUP BY id_producto, tipo_movimiento";
    $stmtM = $pdo->prepare($sqlMovs);
    $stmtM->execute([$startDateTime, $endDateTime, $id_almacen]);
    $movs = $stmtM->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC); 

    // 5. CONSULTAR STOCK INICIAL (HISTÓRICO) (Filtrado por Almacén)
    $sqlIni = "SELECT k.id_producto, k.saldo_actual 
               FROM kardex k
               INNER JOIN (
                   SELECT id_producto, MAX(id) as max_id
                   FROM kardex 
                   WHERE fecha < ? AND id_almacen = ?
                   GROUP BY id_producto
               ) max_k ON k.id = max_k.max_id";
    $stmtIni = $pdo->prepare($sqlIni);
    $stmtIni->execute([$startDateTime, $id_almacen]);
    $stockInicialMap = $stmtIni->fetchAll(PDO::FETCH_KEY_PAIR); // [SKU => saldo]

    // 6. OBTENER VENTAS ($ Dinero) REALES (Filtrado por Almacén Y Sucursal)
    // CAMBIO: Usar fecha contable de la sesión. Excluir devoluciones para no
    // distorsionar los totales por producto (la devolución tiene cantidades negativas).
    $sqlVentas = "SELECT d.id_producto, SUM(d.cantidad * d.precio) as monto_venta_real
                  FROM ventas_detalle d
                  JOIN ventas_cabecera v ON d.id_venta_cabecera = v.id
                  LEFT JOIN caja_sesiones sc ON (v.id_caja = sc.id OR v.id_sesion_caja = sc.id)
                  WHERE v.id_empresa = ? AND IFNULL(sc.fecha_contable, DATE(v.fecha)) BETWEEN ? AND ?
                  AND v.id_almacen = ?
                  AND v.id_sucursal = ?
                  AND v.tipo_servicio != 'devolucion'
                  AND " . ventas_ingresos_where_clause('v') . "
                  GROUP BY d.id_producto";
    $stmtV = $pdo->prepare($sqlVentas);
    $stmtV->execute([$id_empresa, $startDateTime, $endDateTime, $id_almacen, $id_sucursal]);
    $ventasDineroMap = $stmtV->fetchAll(PDO::FETCH_KEY_PAIR);

    // Cantidad vendida para la ganancia: solo tickets positivos de venta.
    // El kardex conserva todos los movimientos VENTA, incluidos consumos de
    // casa, para que el stock final siga cuadrando correctamente.
    $sqlVentasQty = "SELECT d.id_producto, SUM(d.cantidad) AS cantidad_venta
                     FROM ventas_detalle d
                     JOIN ventas_cabecera v ON d.id_venta_cabecera = v.id
                     LEFT JOIN caja_sesiones sc ON (v.id_caja = sc.id OR v.id_sesion_caja = sc.id)
                     WHERE v.id_empresa = ? AND IFNULL(sc.fecha_contable, DATE(v.fecha)) BETWEEN ? AND ?
                       AND v.id_almacen = ? AND v.id_sucursal = ? AND v.total > 0
                       AND v.tipo_servicio != 'devolucion'
                       AND " . ventas_ingresos_where_clause('v') . "
                     GROUP BY d.id_producto";
    $stmtVQty = $pdo->prepare($sqlVentasQty);
    $stmtVQty->execute([$id_empresa, $startDateTime, $endDateTime, $id_almacen, $id_sucursal]);
    $ventasQtyIngresoMap = $stmtVQty->fetchAll(PDO::FETCH_KEY_PAIR);

    // 6b. TOTAL GLOBAL DESDE CABECERA (venta neta: incluye devoluciones negativas)
    // Las devoluciones restan automáticamente porque su total es negativo.
    $sqlTotalGlobal = "SELECT SUM(v.total) as total_global, COUNT(*) as count_global
                       FROM ventas_cabecera v
                       LEFT JOIN caja_sesiones sc ON (v.id_caja = sc.id OR v.id_sesion_caja = sc.id)
                       WHERE v.id_empresa = ? AND IFNULL(sc.fecha_contable, DATE(v.fecha)) BETWEEN ? AND ?
                       AND v.id_almacen = ? AND v.id_sucursal = ?
                       AND " . ventas_ingresos_where_clause('v');
    $stmtTg = $pdo->prepare($sqlTotalGlobal);
    $stmtTg->execute([$id_empresa, $startDateTime, $endDateTime, $id_almacen, $id_sucursal]);
    $totalGlobalRow = $stmtTg->fetch(PDO::FETCH_ASSOC);
    $totalGlobalVenta = floatval($totalGlobalRow['total_global'] ?? 0);

    // 7. PROCESAR DATA
    $reportData = [];
    $totales = ['venta' => 0, 'inventario_costo' => 0, 'ganancia' => 0];

    foreach ($allProducts as $p) {
        $sku = $p['codigo'];
        $stock_fisico_actual = floatval($stockFisicoMap[$sku] ?? 0);

        if ($blank_ipv && $stock_fisico_actual <= 0) {
            continue;
        }
        
        // Stock Inicial
        $stk_inic = floatval($stockInicialMap[$sku] ?? 0);

        // Procesar Movimientos del Kardex
        $entras = 0;
        $salidas = 0;
        $ventas_qty_kardex = 0;
        
        if (isset($movs[$sku])) {
            foreach ($movs[$sku] as $m) {
                $qty = floatval($m['total_qty']);
                $tipo = $m['tipo_movimiento'];

                if ($tipo === 'VENTA') {
                    $ventas_qty_kardex += abs($qty);
                } elseif ($qty > 0) {
                    $entras += $qty;
                } else {
                    $salidas += abs($qty);
                }
            }
        }

        // Stock Final Calculado
        $stk_final = $stk_inic + $entras - $salidas - $ventas_qty_kardex;
        $ventas_qty = floatval($ventasQtyIngresoMap[$sku] ?? 0);

        // --- LÓGICA DE FILTRADO ---
        $tiene_movimiento = ($entras > 0 || $salidas > 0 || $ventas_qty_kardex > 0);

        // Modo 1: Solo con Ventas
        if ($filter_mode == '1' && $ventas_qty <= 0) continue;
        
        // Modo 2: Ventas + Movimientos (Cualquier actividad en el periodo)
        if ($filter_mode == '2' && !$tiene_movimiento) continue;

        // Filtro independiente: inventario físico actual mayor que cero.
        if ($solo_stock_fisico && $stock_fisico_actual <= 0) continue;

        // Dinero
        $monto_venta = floatval($ventasDineroMap[$sku] ?? 0);
        $costo_venta = $ventas_qty * $p['costo'];
        $ganancia = $monto_venta - $costo_venta;

        if ($blank_ipv) {
            $reportData[] = [
                'nombre' => $p['nombre'],
                'blank' => true
            ];
            continue;
        }

        $reportData[] = [
            'nombre' => $p['nombre'],
            'costo' => $p['costo'],
            'precio' => $p['precio'],
            'inic' => $stk_inic,
            'entras' => $entras,
            'salidas' => $salidas,
            'ventas' => $ventas_qty,
            'final' => $stk_final,
            'fisico_actual' => $stock_fisico_actual,
            'total_v' => $monto_venta,
            'ganancia' => $ganancia
        ];

        $totales['venta'] += $monto_venta;
        $totales['inventario_costo'] += ($stk_final * $p['costo']);
        $totales['ganancia'] += $ganancia;
    }

    // Margen sobre la venta REAL (desde cabecera, que incluye envíos y netea devoluciones)
    $margen_global = ($totalGlobalVenta > 0) ? ($totales['ganancia'] / $totalGlobalVenta) * 100 : 0;

    // KPIs globales del periodo para comparación (no dependen del filtro filter_mode)
    try {
        $mIpv = bm_calcular($pdo, [
            'fecha_inicio' => $start,
            'fecha_fin'    => $end,
            'id_empresa'   => intval($config['id_empresa']),
            'id_sucursal'  => $id_sucursal,
            'secciones'    => [BM_VENTAS],
        ]);
        $ipv_venta_global   = $mIpv[BM_VENTAS]['total'];
        $ipv_costo_global   = $mIpv[BM_VENTAS]['costo'];
        $ipv_ganancia_global = $mIpv[BM_VENTAS]['ganancia_bruta'];
        $ipv_margen_global  = $mIpv[BM_VENTAS]['margen_bruto_pct'];
    } catch (Throwable $e) {
        $ipv_venta_global = $ipv_costo_global = $ipv_ganancia_global = $ipv_margen_global = null;
    }

} catch (Exception $e) {
    die("Error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte IPV - PalWeb (Kardex)</title>
    <style>
        body { font-family: "Calibri", "Arial", sans-serif; font-size: 12px; color: #000; margin: 20px; background: #fff; }
        h1 { color: #2F75B5; text-align: center; font-size: 18px; margin-bottom: 5px; text-transform: uppercase; }
        .meta { text-align: center; color: #444; margin-bottom: 20px; font-size: 12px; font-weight: bold; }
        .no-print { background: #f8f9fa; padding: 15px; border: 1px solid #ddd; margin-bottom: 20px; border-radius: 5px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { background-color: #2F75B5; color: white; border: 1px solid #9BC2E6; padding: 6px; text-align: center; font-weight: normal; font-size: 13px; }
        td { border: 1px solid #D9D9D9; padding: 5px; vertical-align: middle; }
        .center { text-align: center; } .right { text-align: right; } .left { text-align: left; } .bold { font-weight: bold; }
        .total-section { margin-top: 20px; float: right; width: 320px; }
        .total-table td { border: 1px solid #D9D9D9; padding: 8px; }
        .label-cell { font-weight: bold; text-align: right; background-color: #f2f2f2; width: 60%; }
        .blank-cell { height: 24px; background: #fff; }
        body.blank-ipv table,
        body.blank-ipv th,
        body.blank-ipv td {
            border-color: #000;
        }
        body.blank-ipv th,
        body.blank-ipv td {
            border-width: 1px;
            border-style: solid;
        }
        @media print {
            .no-print { display: none; }
            body { margin: 0; }
            body.blank-ipv,
            body.blank-ipv table,
            body.blank-ipv th,
            body.blank-ipv td {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            body.blank-ipv table,
            body.blank-ipv th,
            body.blank-ipv td {
                border: 1px solid #000 !important;
            }
            @page { size: landscape; margin: 8mm; }
        }
    </style>
</head>
<body class="<?php echo $blank_ipv ? 'blank-ipv' : ''; ?>">

<div class="no-print">
    <form method="GET" class="row g-3 align-items-center">
        <strong>Rango: </strong>
        <input type="date" name="start" value="<?php echo $start; ?>">
        <input type="date" name="end" value="<?php echo $end; ?>">
        
        <select name="sales_only">
            <option value="0" <?php echo $filter_mode == '0' ? 'selected':''; ?>>Todos los productos</option>
            <option value="1" <?php echo $filter_mode == '1' ? 'selected':''; ?>>Solo con ventas</option>
            <option value="2" <?php echo $filter_mode == '2' ? 'selected':''; ?>>Ventas + Movimientos</option>
        </select>

        <label style="display:inline-flex; align-items:center; gap:4px; margin-left:8px;">
            <input type="checkbox" name="solo_stock_fisico" value="1" <?php echo $solo_stock_fisico ? 'checked' : ''; ?>>
            Solo inventario físico &gt; 0 ahora
        </label>
        
        <button type="submit">Generar Reporte Kardex</button>
        <?php if (!$solo_stock_fisico): ?>
            <button type="submit" name="solo_stock_fisico" value="1">Mostrar solo físico &gt; 0</button>
        <?php else: ?>
            <a href="?start=<?php echo urlencode($start); ?>&end=<?php echo urlencode($end); ?>&sales_only=<?php echo urlencode($filter_mode); ?>" style="display:inline-block; padding:3px 8px; border:1px solid #999; background:#fff; color:#333; text-decoration:none; border-radius:3px;">Quitar filtro físico</a>
        <?php endif; ?>
        <button type="button" onclick="window.print()"><?php echo $blank_ipv ? 'Imprimir IPV en blanco' : 'Imprimir PDF'; ?></button>
        <a href="?blank_ipv=1" target="_blank" style="display:inline-block; padding:3px 8px; border:1px solid #2F75B5; background:#2F75B5; color:#fff; text-decoration:none; border-radius:3px;">Imprimir IPV en blanco</a>
    </form>
</div>

<h1><?php echo $blank_ipv ? 'IPV EN BLANCO PARA CONTEO MANUAL' : 'IPV - BALANCE DE INVENTARIO Y VENTAS (KARDEX)'; ?></h1>
<div class="meta">
    <?php if ($blank_ipv): ?>
        Productos con existencia física actual &gt; 0
    <?php else: ?>
        Periodo: <?php echo date('d/m/Y', strtotime($start)); ?> al <?php echo date('d/m/Y', strtotime($end)); ?>
    <?php endif; ?>
</div>
<div class="meta" style="margin-top:-15px; font-size:11px; color:#666;">
    Sucursal: <?php echo $id_sucursal; ?> | Almacén: <?php echo $id_almacen; ?>
    <?php if ($solo_stock_fisico): ?> | Filtro activo: inventario físico actual &gt; 0<?php endif; ?>
    <?php if ($blank_ipv): ?> | Columnas en blanco para llenar a mano<?php endif; ?>
</div>

<table>
    <thead>
        <tr>
            <th style="width:3%">No</th>
            <th style="width:22%" class="left">Producto</th>
            <th style="width:7%">Costo</th>
            <th style="width:7%">Precio</th>
            <th style="width:7%; background-color:#E2EFDA; color:#000;">Inic.</th>
            <th style="width:7%; color:green;">Entras</th>
            <th style="width:7%; color:#CC0000;">Salidas</th>
            <th style="width:7%; font-weight:bold;">Ventas</th>
            <th style="width:7%; background-color:#FCE4D6; color:#000;">Final</th>
            <th style="width:7%; background-color:#DDEBF7; color:#000;">Físico ahora</th>
            <th style="width:10%">Total Venta</th>
            <th style="width:10%">Ganancia</th>
        </tr>
    </thead>
    <tbody>
        <?php $i=1; foreach($reportData as $row): ?>
        <tr>
            <td class="center"><?php echo $i++; ?></td>
            <td class="left"><?php echo htmlspecialchars($row['nombre']); ?></td>
            <?php if (!empty($row['blank'])): ?>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <td class="blank-cell">&nbsp;</td>
            <?php else: ?>
            <td class="right" style="color:#666"><?php echo number_format($row['costo'], 2); ?></td>
            <td class="right"><?php echo number_format($row['precio'], 2); ?></td>
            <td class="center" style="background-color:#F2F2F2;"><?php echo $row['inic']; ?></td>
            <td class="center bold" style="color:green;"><?php echo $row['entras'] > 0 ? '+'.$row['entras'] : '-'; ?></td>
            <td class="center bold" style="color:#CC0000;"><?php echo $row['salidas'] > 0 ? '-'.$row['salidas'] : '-'; ?></td>
            <td class="center bold"><?php echo $row['ventas'] > 0 ? $row['ventas'] : '0'; ?></td>
            <td class="center bold" style="background-color:#FFF2CC;"><?php echo $row['final']; ?></td>
            <td class="center bold" style="background-color:#EAF3F8;"><?php echo $row['fisico_actual']; ?></td>
            <td class="right">$ <?php echo number_format($row['total_v'], 2); ?></td>
            <td class="right bold" style="color:<?php echo $row['ganancia'] >= 0 ? 'green':'red'; ?>">
                <?php echo $row['ganancia'] > 0 ? number_format($row['ganancia'], 2) : '-'; ?>
            </td>
            <?php endif; ?>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<?php if (!$blank_ipv): ?>
<div class="total-section">
    <table class="total-table">
        <tr>
            <td class="label-cell">💰 VENTA TOTAL</td>
            <td class="right bold" style="font-size:14px">$ <?php echo number_format($totalGlobalVenta, 2); ?></td>
        </tr>
        <tr>
            <td class="label-cell">🏷️ VALOR PRODUCTOS</td>
            <td class="right bold" style="font-size:14px">$ <?php echo number_format($totales['venta'], 2); ?></td>
        </tr>
        <tr>
            <td class="label-cell" style="color:#2F75B5;">📦 Valor Inv. Final (Costo)</td>
            <td class="right bold" style="color:#2F75B5;">$ <?php echo number_format($totales['inventario_costo'], 2); ?></td>
        </tr>
        <tr>
            <td class="label-cell">Margen Global</td>
            <td class="right"><?php echo number_format($margen_global, 2); ?> %</td>
        </tr>
        <tr style="background-color:#dff0d8">
            <td class="label-cell" style="color:green; font-size:15px">GANANCIA NETA</td>
            <td class="right bold" style="color:green; font-size:15px">$ <?php echo number_format($totales['ganancia'], 2); ?></td>
        </tr>
        <?php if ($ipv_venta_global !== null): ?>
        <tr style="background-color:#e8f4fd; border-top:2px solid #2F75B5;">
            <td class="label-cell" style="color:#2F75B5; font-size:11px;">📊 Venta real periodo (todos)</td>
            <td class="right" style="color:#2F75B5; font-size:11px;">$ <?php echo number_format($ipv_venta_global, 2); ?></td>
        </tr>
        <tr style="background-color:#e8f4fd;">
            <td class="label-cell" style="color:#2F75B5; font-size:11px;">📊 Ganancia real periodo (todos)</td>
            <td class="right" style="color:#2F75B5; font-size:11px;">$ <?php echo number_format($ipv_ganancia_global, 2); ?> (<?php echo number_format($ipv_margen_global, 1); ?>%)</td>
        </tr>
        <?php endif; ?>
    </table>
</div>
<?php endif; ?>

<div style="clear:both; font-size:10px; color:#999; margin-top:10px;">
    * <?php echo $blank_ipv ? 'Plantilla manual basada en productos activos con existencia física actual.' : 'Datos basados en movimientos históricos del Kardex.'; ?>
</div>
<div style="margin-top:20px; font-size:10px; color:#999; text-align:center;">
    Generado por <?= htmlspecialchars(config_loader_system_name()) ?> v2.1 (Kardex Engine) - <?php echo date('d/m/Y H:i'); ?>
</div>



<?php if ($blank_ipv): ?>
<script>
// Abrir la impresión después de cargar la plantilla; el botón permite reintentar
// si el navegador bloquea el diálogo automático.
window.addEventListener('load', function () {
    window.setTimeout(function () { window.print(); }, 250);
}, { once: true });
</script>
<?php endif; ?>

<?php define('DISABLE_MENU_MASTER', true); include_once 'menu_master.php'; ?>
</body>
</html>
