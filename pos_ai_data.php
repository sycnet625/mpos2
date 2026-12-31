<?php
// Consultas permitidas. Ningún argumento del modelo se ejecuta como SQL.
require_once __DIR__ . '/business_metrics.php';
require_once __DIR__ . '/pos_ai_insights.php';

function pos_ai_dates(array $args, string $suffix = ''): array
{
    $dates = [];
    foreach (['fecha_inicio', 'fecha_fin'] as $field) {
        $value = $args[$field . $suffix] ?? null;
        if (!is_string($value)) throw new InvalidArgumentException('Indica las fechas del período.');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Fecha no válida; usa AAAA-MM-DD.');
        $dates[] = $date;
    }
    $days = (int)$dates[0]->diff($dates[1])->format('%r%a');
    if ($days < 0 || $days > 30) throw new InvalidArgumentException('Cada período debe abarcar entre 1 y 31 días.');
    return [$dates[0]->format('Y-m-d'), $dates[1]->format('Y-m-d')];
}

function pos_ai_tools(): array
{
    $date = ['type'=>'string', 'description'=>'Fecha AAAA-MM-DD, máximo 31 días por período.'];
    $range = ['fecha_inicio'=>$date, 'fecha_fin'=>$date];
    $search = ['type'=>['string','null'], 'description'=>'Nombre o código de producto, o null para todos.'];
    $defs = [
        ['resumen_periodo','Ventas, costo y ganancia bruta oficiales, devoluciones y gastos de casa excluidos. Usa fecha contable.', $range],
        ['comparar_periodos','Compara ventas, ganancias y productos que explican la diferencia entre dos períodos.', array_merge($range,['fecha_inicio_comparacion'=>$date,'fecha_fin_comparacion'=>$date])],
        ['revisar_productos','Ranking y alertas: costo faltante/cero, pérdidas, precios o costos distintos al catálogo actual. Incluye tickets para verificar.', array_merge($range,['buscar'=>$search])],
        ['gastos_casa','Productos de tickets Tarjeta/Gasto excluidos de ventas y ganancia. Devuelve valor, costo y margen excluido.', $range],
        ['inventario_actual','Existencias actuales, productos agotados y mínimos. No es inventario histórico ni predicción de demanda.', ['buscar'=>$search]],
        ['consultar_ticket','Detalle de un ticket de esta sucursal y almacén, sin datos personales del cliente.', ['id_ticket'=>['type'=>'integer','description'=>'Número de ticket positivo.']]],
        ['resumen_diario','Resumen de un solo día frente al anterior, productos destacados y estado provisional.', $range],
        ['recomendar_compras','Estima reposición con ventas netas, existencias actuales, mínimos y plazo de entrega. No crea pedidos.',array_merge($range,['buscar'=>$search,'dias_entrega'=>['type'=>'integer','minimum'=>0,'maximum'=>60],'dias_cobertura'=>['type'=>'integer','minimum'=>1,'maximum'=>90]])],
        ['auditar_caja','Revisa cierres de caja, diferencias, pagos repetidos/desajustados y reversiones; son indicios para verificar.', $range],
        ['simular_precio','Calcula escenarios de ganancia bruta a igual cantidad, sin cambiar precios ni predecir demanda.', ['codigo'=>['type'=>'string'],'precio_propuesto'=>['type'=>'number','minimum'=>0,'maximum'=>100000000],'cantidad'=>['type'=>'number','exclusiveMinimum'=>0,'maximum'=>1000000]]],
        ['comparar_sucursales','Compara sucursales activas de la misma empresa, todos sus almacenes, y sugiere transferencias por mínimos. Requiere permiso administrativo.', $range],
        ['consultar_alertas','Consulta alertas automáticas y el último resumen guardado de la sucursal actual.', []],
    ];
    $tools = [];
    foreach ($defs as [$name,$description,$properties]) {
        $tools[] = ['type'=>'function','name'=>$name,'description'=>$description,'strict'=>true,
            'parameters'=>['type'=>'object','properties'=>$properties?:new stdClass(),'required'=>array_keys($properties),'additionalProperties'=>false]];
    }
    return $tools;
}

function pos_ai_params(array $ctx, array $args): array
{
    [$start,$end] = pos_ai_dates($args);
    return _bm_normalize_params(['fecha_inicio'=>$start,'fecha_fin'=>$end,'id_empresa'=>$ctx['id_empresa'],
        'id_sucursal'=>$ctx['id_sucursal'],'id_almacen'=>$ctx['id_almacen'],'secciones'=>[BM_VENTAS,BM_PRODUCTOS],'limite_top'=>10]);
}

function pos_ai_scope(array $ctx): array
{
    return ['id_empresa'=>$ctx['id_empresa'],'id_sucursal'=>$ctx['id_sucursal'],'id_almacen'=>$ctx['id_almacen']];
}

function pos_ai_check_volume(PDO $pdo, array $p): void
{
    [$where,$binds] = _bm_build_where($p);
    $st = $pdo->prepare("SELECT COUNT(*) FROM ventas_cabecera v LEFT JOIN caja_sesiones cs ON cs.id=COALESCE(NULLIF(v.id_sesion_caja,0),NULLIF(v.id_caja,0)) WHERE $where");
    $st->execute($binds);
    if ((int)$st->fetchColumn() > 3000) throw new InvalidArgumentException('Hay más de 3.000 tickets; selecciona un período más corto.');
}

function pos_ai_summary(PDO $pdo, array $ctx, array $args): array
{
    $p = pos_ai_params($ctx, $args);
    pos_ai_check_volume($pdo,$p);
    $m = bm_calcular($pdo,$p);
    [$where,$binds] = _bm_build_where($p);
    $st = $pdo->prepare("SELECT COUNT(*) lineas,
        COALESCE(SUM(p.codigo IS NULL),0) productos_sin_ficha,
        COALESCE(SUM(COALESCE(d.costo_unitario,p.costo) IS NULL),0) costos_faltantes,
        COALESCE(SUM(COALESCE(d.costo_unitario,p.costo)=0),0) costos_cero
        FROM ventas_cabecera v LEFT JOIN caja_sesiones cs ON cs.id=COALESCE(NULLIF(v.id_sesion_caja,0),NULLIF(v.id_caja,0))
        JOIN ventas_detalle d ON d.id_venta_cabecera=v.id LEFT JOIN productos p ON p.codigo=d.id_producto AND p.id_empresa=v.id_empresa
        WHERE $where AND v.total>0 AND NOT " . ventas_gastos_casa_where_clause('v'));
    $st->execute($binds);
    $v = $m[BM_VENTAS];
    return ['contexto'=>pos_ai_scope($ctx),'fecha_inicio'=>$p['fecha_inicio'],'fecha_fin'=>$p['fecha_fin'],'criterio_fecha'=>'contable',
        'moneda'=>'CUP','ventas'=>$v,'top_productos'=>$m[BM_PRODUCTOS]['top_por_ganancia'],'control_costos'=>$st->fetch(),
        'nota'=>'Ganancia bruta del motor central: ventas positivas menos su costo; devoluciones informadas por separado. Gastos de casa excluidos. No descuenta gastos operativos ni mermas. Si faltan costos o fichas, la ganancia puede estar incompleta. Top limitado a 10 productos.'];
}

function pos_ai_comparison(PDO $pdo, array $ctx, array $args): array
{
    [$a,$b] = pos_ai_dates($args,'_comparacion');
    $first = pos_ai_summary($pdo,$ctx,$args);
    $secondArgs = ['fecha_inicio'=>$a,'fecha_fin'=>$b];
    $second = pos_ai_summary($pdo,$ctx,$secondArgs);
    $maps = [];
    foreach ([$args,$secondArgs] as $period) {
        $p = pos_ai_params($ctx,$period);
        [$where,$binds] = _bm_build_where($p);
        $st = $pdo->prepare("SELECT d.id_producto codigo,MAX(COALESCE(p.nombre,d.nombre_producto,d.id_producto)) nombre,
            SUM(d.cantidad) cantidad,SUM(d.cantidad*d.precio) venta,
            SUM(d.cantidad*(d.precio-COALESCE(d.costo_unitario,p.costo,0))) ganancia
            FROM ventas_cabecera v LEFT JOIN caja_sesiones cs ON cs.id=COALESCE(NULLIF(v.id_sesion_caja,0),NULLIF(v.id_caja,0))
            JOIN ventas_detalle d ON d.id_venta_cabecera=v.id LEFT JOIN productos p ON p.codigo=d.id_producto AND p.id_empresa=v.id_empresa
            WHERE $where AND v.total>0 AND d.cantidad>0 AND NOT " . ventas_gastos_casa_where_clause('v') . ' GROUP BY d.id_producto');
        $st->execute($binds); $maps[] = array_column($st->fetchAll(),null,'codigo');
    }
    $changes = [];
    foreach (array_unique(array_merge(array_keys($maps[0]),array_keys($maps[1]))) as $sku) {
        $one = $maps[0][$sku] ?? null; $two = $maps[1][$sku] ?? null;
        $changes[] = ['codigo'=>(string)$sku,'nombre'=>$one['nombre']??$two['nombre'],'periodo_principal'=>$one,'comparacion'=>$two,
            'cambio_ganancia'=>(float)($one['ganancia']??0)-(float)($two['ganancia']??0)];
    }
    usort($changes,fn($a,$b)=>abs($b['cambio_ganancia'])<=>abs($a['cambio_ganancia']));
    return ['principal'=>$first,'comparacion'=>$second,'diferencia_ventas'=>$first['ventas']['total']-$second['ventas']['total'],
        'diferencia_ganancia'=>$first['ventas']['ganancia_bruta']-$second['ventas']['ganancia_bruta'],
        'productos_mayor_cambio'=>array_slice($changes,0,15),'nota'=>'Diferencias = período principal menos comparación. Productos calculados por detalle; pueden diferir del total por descuentos generales o fichas faltantes.'];
}

function pos_ai_search(array $args): string
{
    $value = $args['buscar'] ?? '';
    if ($value === null) return '';
    if (!is_string($value) || mb_strlen($value) > 80) throw new InvalidArgumentException('La búsqueda admite hasta 80 caracteres.');
    return trim($value);
}

function pos_ai_lines(PDO $pdo, array $ctx, array $args, bool $expenses, int $detailLimit=30): array
{
    $p = pos_ai_params($ctx,$args);
    pos_ai_check_volume($pdo,$p);
    [$where,$binds] = _bm_build_where($p);
    $where .= $expenses ? ' AND ' . ventas_gastos_casa_where_clause('v') : ' AND v.total>0 AND NOT ' . ventas_gastos_casa_where_clause('v');
    $search = pos_ai_search($args);
    if ($search !== '') {
        $where .= ' AND (LOCATE(?,COALESCE(p.nombre,d.nombre_producto,\'\'))>0 OR d.id_producto=?)';
        array_push($binds,$search,$search);
    }
    $st = $pdo->prepare("SELECT v.id ticket,v.fecha,COALESCE(cs.fecha_contable,DATE(v.fecha)) fecha_contable,v.metodo_pago,
        d.id_producto codigo,COALESCE(p.nombre,d.nombre_producto,d.id_producto) nombre,d.cantidad,d.precio,
        COALESCE(d.costo_unitario,p.costo) costo,d.costo_unitario costo_historico,p.costo costo_actual,p.precio precio_actual,
        d.cantidad*d.precio importe,d.cantidad*COALESCE(d.costo_unitario,p.costo,0) costo_total,
        d.cantidad*(d.precio-COALESCE(d.costo_unitario,p.costo,0)) margen,
        (p.codigo IS NULL) sin_ficha
        FROM ventas_cabecera v LEFT JOIN caja_sesiones cs ON cs.id=COALESCE(NULLIF(v.id_sesion_caja,0),NULLIF(v.id_caja,0))
        JOIN ventas_detalle d ON d.id_venta_cabecera=v.id LEFT JOIN productos p ON p.codigo=d.id_producto AND p.id_empresa=v.id_empresa
        WHERE $where ORDER BY v.fecha DESC,d.id DESC");
    $st->execute($binds);
    $products = []; $alerts = []; $tickets = []; $total = 0.0; $cost = 0.0; $missing = 0; $count = 0; $incidentCount=0;
    while ($r = $st->fetch()) {
        $count++; $tickets[$r['ticket']] = true;
        $total += (float)$r['importe']; $cost += (float)$r['costo_total'];
        if ($r['costo'] === null) $missing++;
        $sku = $r['codigo'];
        if (!isset($products[$sku])) $products[$sku] = ['codigo'=>$sku,'nombre'=>$r['nombre'],'cantidad'=>0,'importe'=>0,'costo'=>0,'margen'=>0];
        foreach (['cantidad','importe','margen'] as $field) $products[$sku][$field] += (float)$r[$field];
        $products[$sku]['costo'] += (float)$r['costo_total'];
        $reasons = [];
        if ($r['costo'] === null) $reasons[] = 'Costo faltante';
        elseif ((float)$r['costo'] <= 0) $reasons[] = 'Costo cero o negativo';
        elseif ((float)$r['precio'] < (float)$r['costo']) $reasons[] = 'Venta por debajo del costo';
        if ($r['precio_actual'] !== null && abs((float)$r['precio']-(float)$r['precio_actual'])>0.01) $reasons[] = 'Precio distinto al catálogo actual';
        if ($r['costo_historico'] !== null && $r['costo_actual'] !== null && abs((float)$r['costo_historico']-(float)$r['costo_actual'])>0.01) $reasons[] = 'Costo histórico distinto al actual';
        if ($r['sin_ficha']) $reasons[] = 'Producto sin ficha actual';
        if ($expenses || $reasons) { $incidentCount++; if (count($alerts)<$detailLimit) { $r['observaciones']=$reasons; $alerts[]=$r; } }
    }
    $products = array_values($products);
    usort($products,fn($a,$b)=>$b['margen']<=>$a['margen']);
    return ['contexto'=>pos_ai_scope($ctx),'fecha_inicio'=>$p['fecha_inicio'],'fecha_fin'=>$p['fecha_fin'],'criterio_fecha'=>'contable',
        'tipo'=>$expenses?'gastos_casa_excluidos':'ventas_sin_gastos_casa','tickets'=>count($tickets),'lineas'=>$count,'importe'=>$total,'costo'=>$cost,
        'margen'=>$missing?null:$total-$cost,'lineas_sin_costo'=>$missing,'total_incidencias'=>$incidentCount,'productos'=>array_slice($products,0,15),'detalle'=> $alerts,
        'nota'=>$expenses?'Estos productos NO generan ventas ni ganancia; margen indica el importe excluido. Máximo 15 productos y 30 líneas mostradas; totales incluyen todas las líneas.':
        'Máximo 15 productos y 30 incidencias mostradas. Cambios frente al catálogo actual requieren revisión; no demuestran un error histórico. Totales por detalle sin descuentos generales.'];
}

function pos_ai_inventory(PDO $pdo, array $ctx, array $args): array
{
    $search = pos_ai_search($args);
    $where = 'p.id_empresa=? AND s.id_almacen=? AND COALESCE(p.activo,1)=1';
    $binds = [$ctx['id_empresa'],$ctx['id_almacen']];
    if ($search !== '') { $where .= ' AND (LOCATE(?,p.nombre)>0 OR p.codigo=?)'; array_push($binds,$search,$search); }
    $st = $pdo->prepare("SELECT p.codigo,p.nombre,s.cantidad,p.stock_minimo,
        COALESCE(ps.precio_costo,p.costo) costo,COALESCE(ps.precio_venta,p.precio) precio
        FROM stock_almacen s JOIN productos p ON p.codigo=s.id_producto
        LEFT JOIN productos_precios_sucursal ps ON ps.codigo_producto=p.codigo AND ps.id_sucursal=?
        WHERE $where ORDER BY (s.cantidad<=COALESCE(p.stock_minimo,0)) DESC,s.cantidad ASC,p.nombre LIMIT 31");
    $st->execute(array_merge([$ctx['id_sucursal']],$binds)); $rows=$st->fetchAll();
    return ['contexto'=>pos_ai_scope($ctx),'fecha_consulta'=>date('Y-m-d H:i:s'),'productos'=>array_slice($rows,0,30),
        'hay_mas'=>count($rows)>30,'nota'=>'Inventario actual. Prioriza existencias por debajo del mínimo. Máximo 30 resultados; afina la búsqueda si hay más. No es una predicción ni inventario histórico.'];
}

function pos_ai_ticket(PDO $pdo, array $ctx, array $args): array
{
    $id = $args['id_ticket'] ?? null;
    if (!is_int($id) || $id <= 0) throw new InvalidArgumentException('Número de ticket no válido.');
    $st = $pdo->prepare('SELECT v.id,v.fecha,v.total,v.metodo_pago,v.tipo_servicio,v.estado_pago,
        COALESCE(cs.fecha_contable,DATE(v.fecha)) fecha_contable FROM ventas_cabecera v
        LEFT JOIN caja_sesiones cs ON cs.id=COALESCE(NULLIF(v.id_sesion_caja,0),NULLIF(v.id_caja,0))
        WHERE v.id=? AND v.id_empresa=? AND v.id_sucursal=? AND v.id_almacen=?');
    $st->execute([$id,$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen']]); $ticket=$st->fetch();
    if (!$ticket) throw new InvalidArgumentException('Ticket no encontrado en esta sucursal y almacén.');
    $st = $pdo->prepare('SELECT d.id_producto codigo,COALESCE(p.nombre,d.nombre_producto,d.id_producto) nombre,d.cantidad,d.precio,
        COALESCE(d.costo_unitario,p.costo) costo,d.cantidad*d.precio importe FROM ventas_detalle d
        LEFT JOIN productos p ON p.codigo=d.id_producto AND p.id_empresa=? WHERE d.id_venta_cabecera=? ORDER BY d.id LIMIT 101');
    $st->execute([$ctx['id_empresa'],$id]); $rows=$st->fetchAll();
    return ['contexto'=>pos_ai_scope($ctx),'ticket'=>$ticket,'gasto_casa'=>ticket_es_gasto_casa($ticket),'productos'=>array_slice($rows,0,100),
        'hay_mas'=>count($rows)>100,'nota'=>'Tickets Tarjeta/Gasto y reservas sin confirmar no aportan ganancia. Máximo 100 líneas.'];
}

function pos_ai_query(PDO $pdo, array $ctx, string $name, array $args): array
{
    foreach (['id_empresa','id_sucursal','id_almacen'] as $field) if (($ctx[$field]??0)<=0) throw new InvalidArgumentException('Contexto del administrador incompleto.');
    $definitions = array_column(pos_ai_tools(), null, 'name');
    if (!isset($definitions[$name])) throw new InvalidArgumentException('Consulta no permitida.');
    $allowed = array_keys((array)$definitions[$name]['parameters']['properties']);
    if (array_diff(array_keys($args),$allowed)) throw new InvalidArgumentException('La consulta contiene parámetros no permitidos.');
    return match ($name) {
        'resumen_periodo'=>pos_ai_summary($pdo,$ctx,$args),
        'comparar_periodos'=>pos_ai_comparison($pdo,$ctx,$args),
        'revisar_productos'=>pos_ai_lines($pdo,$ctx,$args,false),
        'gastos_casa'=>pos_ai_lines($pdo,$ctx,$args,true),
        'inventario_actual'=>pos_ai_inventory($pdo,$ctx,$args),
        'consultar_ticket'=>pos_ai_ticket($pdo,$ctx,$args),
        'resumen_diario'=>pos_ai_daily($pdo,$ctx,$args),
        'recomendar_compras'=>pos_ai_restock($pdo,$ctx,$args),
        'auditar_caja'=>pos_ai_cash_audit($pdo,$ctx,$args),
        'simular_precio'=>pos_ai_simulate($pdo,$ctx,$args),
        'comparar_sucursales'=>pos_ai_branches($pdo,$ctx,$args),
        'consultar_alertas'=>pos_ai_automation_status($pdo,$ctx),
    };
}
