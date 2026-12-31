<?php
// Análisis verificables. No modifica ventas, precios, cajas ni inventario.

function pos_ai_integer($value, int $min, int $max, string $label): int
{
    if (!is_int($value) || $value < $min || $value > $max) throw new InvalidArgumentException("$label debe estar entre $min y $max.");
    return $value;
}

function pos_ai_restock_math(float $sold, int $days, float $stock, float $minimum, int $lead, int $cover): array
{
    $daily = max(0,$sold) / max(1,$days);
    $target = max(0,$minimum,$daily*($lead+$cover));
    return ['vendido_neto'=>round($sold,4),'promedio_diario'=>round($daily,4),'existencia'=>$stock,
        'dias_cobertura'=>$daily>0?round(max(0,$stock)/$daily,1):null,
        'objetivo'=>round($target,4),'comprar'=>max(0,(int)ceil(round($target-$stock,6))),
        'riesgo'=>$stock<=0?'agotado':($daily>0 && $stock/$daily<=$lead?'urgente':($stock<$target?'reponer':'cubierto'))];
}

function pos_ai_product(PDO $pdo, array $ctx, string $code): array
{
    if ($code==='' || mb_strlen($code)>50) throw new InvalidArgumentException('Indica un código de producto válido.');
    $st=$pdo->prepare('SELECT p.codigo,p.nombre,COALESCE(ps.precio_costo,p.costo) costo,
        COALESCE(ps.precio_venta,p.precio) precio,p.unidad_medida FROM productos p
        LEFT JOIN productos_precios_sucursal ps ON ps.codigo_producto=p.codigo AND ps.id_sucursal=?
        WHERE p.codigo=? AND p.id_empresa=? AND (p.id_sucursal_origen=? OR EXISTS
        (SELECT 1 FROM stock_almacen s WHERE s.id_producto=p.codigo AND s.id_almacen=?))');
    $st->execute([$ctx['id_sucursal'],$code,$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen']]);
    $row=$st->fetch();
    if (!$row) throw new InvalidArgumentException('Producto no encontrado en esta sucursal y almacén.');
    return $row;
}

function pos_ai_price_math(float $cost, float $current, float $proposed, float $quantity): array
{
    foreach ([$cost,$current,$proposed,$quantity] as $value) if (!is_finite($value)) throw new InvalidArgumentException('Importes no válidos.');
    if ($cost<0 || $proposed<0 || $proposed>100000000 || $quantity<=0 || $quantity>1000000) throw new InvalidArgumentException('Precio o cantidad fuera del rango permitido.');
    $cost=round($cost,2); $current=round($current,2); $proposed=round($proposed,2); $quantity=round($quantity,4);
    if ($quantity<=0) throw new InvalidArgumentException('La cantidad debe ser al menos 0,0001.');
    $scenarios=[];
    foreach (['actual'=>$current,'propuesto'=>$proposed] as $label=>$price) {
        $scenarios[$label]=['precio'=>$price,'cantidad'=>$quantity,'venta'=>round($price*$quantity,2),
            'costo'=>round($cost*$quantity,2),'ganancia'=>round(($price-$cost)*$quantity,2),
            'ganancia_unitaria'=>round($price-$cost,2),'margen_pct'=>$price>0?round(($price-$cost)/$price*100,2):null];
    }
    return $scenarios+['costo_unitario'=>$cost,'diferencia_ganancia'=>round($scenarios['propuesto']['ganancia']-$scenarios['actual']['ganancia'],2),
        'cantidad_para_igualar_ganancia'=>($proposed>$cost && $scenarios['actual']['ganancia']>0)?ceil($scenarios['actual']['ganancia']/($proposed-$cost)):null];
}

function pos_ai_simulate(PDO $pdo, array $ctx, array $args): array
{
    $row=pos_ai_product($pdo,$ctx,is_string($args['codigo']??null)?$args['codigo']:'');
    foreach (['precio_propuesto','cantidad'] as $field) if (!is_int($args[$field]??null) && !is_float($args[$field]??null)) throw new InvalidArgumentException('Precio y cantidad deben ser números.');
    if ($row['costo']===null) throw new InvalidArgumentException('Falta el costo del producto; no se puede simular la ganancia.');
    return ['contexto'=>pos_ai_scope($ctx),'producto'=>$row,'escenarios'=>pos_ai_price_math((float)$row['costo'],(float)$row['precio'],(float)$args['precio_propuesto'],(float)$args['cantidad']),
        'nota'=>'Simulación de ganancia bruta a igual cantidad, sin gastos, impuestos ni descuentos. No predice cambios en la demanda y no modifica el precio. La cantidad equivalente se redondea hacia arriba.'];
}

function pos_ai_demand(PDO $pdo, array $ctx, array $args): array
{
    $p=pos_ai_params($ctx,$args); pos_ai_check_volume($pdo,$p);
    [$where,$binds]=_bm_build_where($p);
    $st=$pdo->prepare("SELECT d.id_producto codigo,SUM(CASE WHEN v.total<0 THEN -ABS(d.cantidad) ELSE GREATEST(d.cantidad,0) END) vendido
        FROM ventas_cabecera v LEFT JOIN caja_sesiones cs ON cs.id=COALESCE(NULLIF(v.id_sesion_caja,0),NULLIF(v.id_caja,0))
        JOIN ventas_detalle d ON d.id_venta_cabecera=v.id
        WHERE $where AND v.total<>0 AND NOT ".ventas_gastos_casa_where_clause('v').' GROUP BY d.id_producto');
    $st->execute($binds); return array_column($st->fetchAll(),'vendido','codigo');
}

function pos_ai_restock(PDO $pdo, array $ctx, array $args): array
{
    [$start,$end]=pos_ai_dates($args);
    $lead=pos_ai_integer($args['dias_entrega']??3,0,60,'Días de entrega');
    $cover=pos_ai_integer($args['dias_cobertura']??7,1,90,'Días de cobertura');
    $search=pos_ai_search($args);
    $days=(int)(new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days+1;
    $demand=pos_ai_demand($pdo,$ctx,$args);
    $where='p.id_empresa=? AND COALESCE(p.activo,1)=1 AND COALESCE(p.es_servicio,0)=0';
    $binds=[$ctx['id_almacen'],$ctx['id_sucursal'],$ctx['id_empresa']];
    $where.=' AND (s.id_producto IS NOT NULL OR p.id_sucursal_origen=?)'; $binds[]=$ctx['id_sucursal'];
    if ($search!=='') { $where.=' AND (LOCATE(?,p.nombre)>0 OR p.codigo=?)'; array_push($binds,$search,$search); }
    $st=$pdo->prepare("SELECT p.codigo,p.nombre,p.unidad_medida,COALESCE(s.cantidad,0) cantidad,COALESCE(p.stock_minimo,0) stock_minimo,
        COALESCE(ps.precio_costo,p.costo) costo FROM productos p
        LEFT JOIN stock_almacen s ON s.id_producto=p.codigo AND s.id_almacen=?
        LEFT JOIN productos_precios_sucursal ps ON ps.codigo_producto=p.codigo AND ps.id_sucursal=?
        WHERE $where ORDER BY p.codigo LIMIT 2001");
    $st->execute($binds); $rows=$st->fetchAll();
    if (count($rows)>2000) throw new InvalidArgumentException('Hay más de 2.000 productos; afina la búsqueda.');
    $products=[]; $investment=0.0; $missing=0; $count=0;
    foreach ($rows as $r) {
        $calc=pos_ai_restock_math((float)($demand[$r['codigo']]??0),$days,(float)$r['cantidad'],(float)$r['stock_minimo'],$lead,$cover);
        if ($calc['comprar']<=0) continue;
        $count++; $amount=$r['costo']===null || (float)$r['costo']<=0?null:round($calc['comprar']*(float)$r['costo'],2);
        if ($amount===null) $missing++; else $investment+=$amount;
        $products[]=['codigo'=>$r['codigo'],'nombre'=>$r['nombre'],'unidad'=>$r['unidad_medida'],'costo_unitario'=>$r['costo'],
            'inversion_estimada'=>$amount,'base'=>$calc['promedio_diario']>0?'ventas recientes y mínimo':'solo mínimo; sin demanda positiva observada']+$calc;
    }
    usort($products,fn($a,$b)=>($a['riesgo']==='agotado'?0:($a['riesgo']==='urgente'?1:2))<=>($b['riesgo']==='agotado'?0:($b['riesgo']==='urgente'?1:2)) ?: $b['comprar']<=>$a['comprar']);
    return ['contexto'=>pos_ai_scope($ctx),'fecha_inicio'=>$start,'fecha_fin'=>$end,'fecha_inventario'=>date('Y-m-d H:i:s'),
        'dias_historial'=>$days,'dias_entrega'=>$lead,'dias_cobertura'=>$cover,'productos'=>array_slice($products,0,30),
        'productos_a_reponer'=>$count,'inversion_con_costos_conocidos'=>round($investment,2),'productos_sin_costo'=>$missing,'hay_mas'=>$count>30,
        'nota'=>'Estimación: promedio de venta neta por día calendario × (entrega + cobertura), con piso en el mínimo, menos existencia actual. Excluye gastos de casa y reservas pendientes; descuenta devoluciones. Cantidades redondeadas hacia arriba. Costos ausentes, cero o negativos se excluyen de la inversión estimada y se cuentan como costo no válido. No considera compras en tránsito, estacionalidad ni días sin stock; no crea pedidos. Historial corto puede ser poco representativo.'];
}

function pos_ai_daily(PDO $pdo, array $ctx, array $args): array
{
    [$start,$end]=pos_ai_dates($args);
    if ($start!==$end) throw new InvalidArgumentException('El resumen diario requiere seleccionar un solo día.');
    $previous=(new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
    $comparison=pos_ai_comparison($pdo,$ctx,$args+['fecha_inicio_comparacion'=>$previous,'fecha_fin_comparacion'=>$previous]);
    $summary=$comparison['principal']; $v=$summary['ventas'];
    $st=$pdo->prepare("SELECT COUNT(*) FROM caja_sesiones WHERE id_empresa=? AND id_sucursal=? AND id_almacen=? AND COALESCE(fecha_contable,DATE(fecha_apertura))=? AND estado='ABIERTA'");
    $st->execute([$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen'],$start]);
    $open=(int)$st->fetchColumn();
    $summary['comparacion_anterior']=['fecha'=>$previous,'ventas'=>$comparison['comparacion']['ventas']['total'],'ganancia'=>$comparison['comparacion']['ventas']['ganancia_bruta'],
        'diferencia_ventas'=>$comparison['diferencia_ventas'],'diferencia_ganancia'=>$comparison['diferencia_ganancia']];
    $summary['productos_mayor_cambio']=$comparison['productos_mayor_cambio'];
    $summary['provisional']=$open>0 || $start>=date('Y-m-d'); $summary['cajas_abiertas']=$open;
    $summary['texto']='Resumen del '.$start.': ventas $'.number_format($v['total'],2,'.',',').', costo $'.number_format($v['costo'],2,'.',',').
        ', ganancia bruta $'.number_format($v['ganancia_bruta'],2,'.',',').'. Gastos de casa excluidos $'.number_format($v['gastos_casa']['valor'],2,'.',',').
        '. Cambio de ganancia frente al '.$previous.': $'.number_format($comparison['diferencia_ganancia'],2,'.',',').'.'.($summary['provisional']?' Resumen provisional; el día o alguna caja sigue abierto.':'');
    $summary['generado']=date('Y-m-d H:i:s');
    return $summary;
}

function pos_ai_cash_audit(PDO $pdo, array $ctx, array $args): array
{
    $p=pos_ai_params($ctx,$args); pos_ai_check_volume($pdo,$p);
    $st=$pdo->prepare('SELECT id,COALESCE(fecha_contable,DATE(fecha_apertura)) fecha_contable,estado,monto_inicial,monto_final_sistema,monto_final_real,diferencia
        FROM caja_sesiones WHERE id_empresa=? AND id_sucursal=? AND id_almacen=? AND COALESCE(fecha_contable,DATE(fecha_apertura)) BETWEEN ? AND ? ORDER BY fecha_contable DESC,id DESC LIMIT 101');
    $st->execute([$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen'],$p['fecha_inicio'],$p['fecha_fin']]); $sessions=$st->fetchAll();
    if (count($sessions)>100) throw new InvalidArgumentException('Hay más de 100 cajas; selecciona un período más corto.');
    $sum=0.0; $mismatch=0;
    foreach ($sessions as &$session) {
        $closed=strtoupper((string)$session['estado'])==='CERRADA';
        $difference=$closed && $session['monto_final_real']!==null && $session['monto_final_sistema']!==null ? round((float)$session['monto_final_real']-(float)$session['monto_final_sistema'],2):null;
        $session['diferencia_calculada']=$difference;
        $session['diferencia_inconsistente']=$difference!==null && $session['diferencia']!==null && abs($difference-(float)$session['diferencia'])>0.01;
        if ($difference!==null && abs($difference)>0.01) $mismatch++;
        $sum+=$difference??0;
    } unset($session);
    [$where,$binds]=_bm_build_where($p);
    $st=$pdo->prepare("SELECT v.id ticket,v.fecha,v.total,v.tipo_servicio,v.id_venta_original,
        CASE WHEN v.total>=0 THEN NULL WHEN v.uuid_venta LIKE 'void\\_%' THEN 'anulacion' ELSE 'devolucion' END tipo_reversion,
        (SELECT COUNT(*) FROM ventas_pagos vp WHERE vp.id_venta_cabecera=v.id) cantidad_pagos,
        (SELECT SUM(vp.monto) FROM ventas_pagos vp WHERE vp.id_venta_cabecera=v.id) total_pagos,
        EXISTS(SELECT 1 FROM ventas_pagos vp WHERE vp.id_venta_cabecera=v.id GROUP BY vp.metodo_pago,vp.monto HAVING COUNT(*)>1) pagos_repetidos
        FROM ventas_cabecera v LEFT JOIN caja_sesiones cs ON cs.id=COALESCE(NULLIF(v.id_sesion_caja,0),NULLIF(v.id_caja,0))
        WHERE $where ORDER BY v.fecha DESC,v.id DESC");
    $st->execute($binds); $issues=[]; $reversals=[]; $counts=['pagos_desajustados'=>0,'tickets_con_pagos_repetidos'=>0,'devoluciones'=>0,'anulaciones'=>0];
    while ($r=$st->fetch()) {
        $reasons=[];
        if ((int)$r['cantidad_pagos']>0 && abs((float)$r['total_pagos']-(float)$r['total'])>0.01) { $counts['pagos_desajustados']++; $reasons[]='Suma de pagos distinta al ticket'; }
        if ($r['pagos_repetidos']) { $counts['tickets_con_pagos_repetidos']++; $reasons[]='Pagos con mismo método e importe; comprobar si son legítimos'; }
        if ((float)$r['total']<0) { $counts[$r['tipo_reversion']==='anulacion'?'anulaciones':'devoluciones']++; if (count($reversals)<30) $reversals[]=$r; }
        if ($reasons && count($issues)<30) { $r['observaciones']=$reasons; $issues[]=$r; }
    }
    return ['contexto'=>pos_ai_scope($ctx),'fecha_inicio'=>$p['fecha_inicio'],'fecha_fin'=>$p['fecha_fin'],'cajas'=>array_slice($sessions,0,100),
        'cajas_con_diferencia'=>$mismatch,'diferencia_neta_cajas'=>round($sum,2),'incidencias'=>$issues,'reversiones'=>$reversals,'conteos'=>$counts,
        'hay_mas_cajas'=>count($sessions)>100,'nota'=>'Revisión de cierres registrados: contado menos sistema. Cajas abiertas no tienen diferencia final. Pagos repetidos son indicios para revisar, no prueba de duplicación. No reconstruye movimientos de efectivo, retiros o gastos. Tickets antiguos sin desglose de pagos no se consideran un error. Máximo 100 cajas y 30 casos por lista. Anulaciones identificadas por el prefijo void_ del registro; otras reversiones se muestran como devoluciones.'];
}

function pos_ai_branches(PDO $pdo, array $ctx, array $args): array
{
    if (empty($ctx['comparar_sucursales'])) throw new InvalidArgumentException('La comparación de sucursales requiere permiso administrativo de empresa.');
    [$start,$end]=pos_ai_dates($args);
    $st=$pdo->prepare('SELECT id,nombre FROM sucursales WHERE id_empresa=? AND COALESCE(activo,1)=1 ORDER BY id LIMIT 21');
    $st->execute([$ctx['id_empresa']]); $branches=$st->fetchAll();
    if (count($branches)>20) throw new InvalidArgumentException('La comparación admite hasta 20 sucursales.');
    $ranking=[]; $stocks=[];
    foreach ($branches as $branch) {
        $p=pos_ai_params($ctx,$args); $p['id_sucursal']=(int)$branch['id']; $p['id_almacen']=null;
        pos_ai_check_volume($pdo,$p); $p['secciones']=[BM_VENTAS]; $v=bm_calcular($pdo,$p)[BM_VENTAS];
        $ranking[]=['id_sucursal'=>(int)$branch['id'],'sucursal'=>$branch['nombre'],'venta'=>$v['total'],'costo'=>$v['costo'],
            'ganancia'=>$v['ganancia_bruta'],'margen_pct'=>$v['margen_bruto_pct'],'tickets'=>$v['count_tickets'],'devoluciones'=>$v['devoluciones']['valor'],'gastos_excluidos'=>$v['gastos_casa']['valor']];
    }
    $st=$pdo->prepare('SELECT a.id_sucursal,p.codigo,p.nombre,COALESCE(p.stock_minimo,0) stock_minimo,SUM(s.cantidad) cantidad
        FROM stock_almacen s JOIN almacenes a ON a.id=s.id_almacen JOIN sucursales su ON su.id=a.id_sucursal AND su.id_empresa=? AND COALESCE(su.activo,1)=1
        JOIN productos p ON p.codigo=s.id_producto AND p.id_empresa=su.id_empresa AND COALESCE(p.activo,1)=1 AND COALESCE(p.es_servicio,0)=0
        WHERE COALESCE(a.activo,1)=1 GROUP BY a.id_sucursal,p.codigo,p.nombre,p.stock_minimo ORDER BY p.codigo,a.id_sucursal LIMIT 4001');
    $st->execute([$ctx['id_empresa']]); $rows=$st->fetchAll();
    if (count($rows)>4000) $rows=[];
    foreach ($rows as $r) $stocks[$r['codigo']][]=$r;
    $suggestions=[];
    foreach ($stocks as $sku=>$locations) {
        $donors=[]; $receivers=[];
        foreach ($locations as $r) {
            $minimum=max(0,(float)$r['stock_minimo']);
            if ((float)$r['cantidad']<$minimum) $receivers[]=$r;
            if ((float)$r['cantidad']>$minimum*2) { $r['disponible']=floor((float)$r['cantidad']-$minimum*2); if ($r['disponible']>0) $donors[]=$r; }
        }
        foreach ($receivers as $r) {
            $needed=max(0,(int)ceil((float)$r['stock_minimo']-(float)$r['cantidad']));
            foreach ($donors as &$donor) {
                if (!$needed || $donor['id_sucursal']===$r['id_sucursal'] || $donor['disponible']<=0) continue;
                $qty=min($needed,$donor['disponible']); $needed-=$qty; $donor['disponible']-=$qty;
                if (count($suggestions)<15) $suggestions[]=['codigo'=>(string)$sku,'nombre'=>$r['nombre'],'sucursal_origen'=>(int)$donor['id_sucursal'],'sucursal_destino'=>(int)$r['id_sucursal'],'cantidad'=>$qty];
            } unset($donor);
        }
    }
    usort($ranking,fn($a,$b)=>$b['ganancia']<=>$a['ganancia']);
    return ['id_empresa'=>$ctx['id_empresa'],'fecha_inicio'=>$start,'fecha_fin'=>$end,'sucursales'=>$ranking,'transferencias_sugeridas'=>$suggestions,
        'nota'=>'Solo sucursales activas de la misma empresa; ventas por fecha contable y todos sus almacenes. Gastos de casa excluidos. Transferencias orientativas con existencias actuales: reponer hasta el mínimo, conservando dos veces el mínimo en el origen. No usa demanda para estas transferencias ni las ejecuta. Máximo 15 sugerencias; si hay más de 4.000 combinaciones de stock, se omiten las sugerencias.'];
}
