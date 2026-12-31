<?php
// Avisos internos y resúmenes programados. No envía mensajes a terceros.
function pos_ai_automation_schema(PDO $pdo, bool $temporary=false): void
{
    $create=$temporary?'CREATE TEMPORARY TABLE':'CREATE TABLE';
    $pdo->exec("$create IF NOT EXISTS pos_ai_operaciones (
        id_empresa INT NOT NULL,id_sucursal INT NOT NULL,id_almacen INT NOT NULL,
        alertas_activas TINYINT NOT NULL DEFAULT 1,resumen_activo TINYINT NOT NULL DEFAULT 1,
        dias_entrega INT NOT NULL DEFAULT 3,dias_cobertura INT NOT NULL DEFAULT 7,
        umbral_caida_pct INT NOT NULL DEFAULT 30,ultima_ejecucion DATETIME NULL,ultimo_error VARCHAR(100) NULL,
        PRIMARY KEY(id_empresa,id_sucursal,id_almacen)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("$create IF NOT EXISTS pos_ai_alertas (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,id_empresa INT NOT NULL,id_sucursal INT NOT NULL,id_almacen INT NOT NULL,
        huella CHAR(64) NOT NULL,fecha DATE NOT NULL,tipo VARCHAR(50) NOT NULL,nivel VARCHAR(12) NOT NULL,
        titulo VARCHAR(200) NOT NULL,datos MEDIUMTEXT NOT NULL,activa TINYINT NOT NULL DEFAULT 1,
        creada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,actualizada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        leida_en DATETIME NULL,leida_por INT NULL,UNIQUE KEY alerta_huella(huella),
        INDEX alertas_contexto(id_empresa,id_sucursal,id_almacen,activa,fecha)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("$create IF NOT EXISTS pos_ai_resumenes (
        id_empresa INT NOT NULL,id_sucursal INT NOT NULL,id_almacen INT NOT NULL,fecha DATE NOT NULL,
        generado DATETIME NOT NULL,datos MEDIUMTEXT NOT NULL,
        PRIMARY KEY(id_empresa,id_sucursal,id_almacen,fecha)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function pos_ai_operations(PDO $pdo, array $ctx, bool $ensure=false): array
{
    $binds=[$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen']];
    if ($ensure) $pdo->prepare('INSERT IGNORE INTO pos_ai_operaciones (id_empresa,id_sucursal,id_almacen) VALUES (?,?,?)')->execute($binds);
    $st=$pdo->prepare('SELECT * FROM pos_ai_operaciones WHERE id_empresa=? AND id_sucursal=? AND id_almacen=?'); $st->execute($binds);
    return $st->fetch() ?: ['alertas_activas'=>1,'resumen_activo'=>1,'dias_entrega'=>3,'dias_cobertura'=>7,'umbral_caida_pct'=>30,'ultima_ejecucion'=>null,'ultimo_error'=>null];
}

function pos_ai_save_operations(PDO $pdo, array $ctx, array $args): void
{
    $lead=pos_ai_integer($args['dias_entrega']??null,0,60,'Días de entrega');
    $cover=pos_ai_integer($args['dias_cobertura']??null,1,90,'Días de cobertura');
    $threshold=pos_ai_integer($args['umbral_caida_pct']??null,1,100,'Umbral de caída');
    foreach (['alertas_activas','resumen_activo'] as $field) if (!is_bool($args[$field]??null)) throw new InvalidArgumentException('Configuración automática no válida.');
    $pdo->prepare('INSERT INTO pos_ai_operaciones (id_empresa,id_sucursal,id_almacen,alertas_activas,resumen_activo,dias_entrega,dias_cobertura,umbral_caida_pct)
        VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE alertas_activas=VALUES(alertas_activas),resumen_activo=VALUES(resumen_activo),
        dias_entrega=VALUES(dias_entrega),dias_cobertura=VALUES(dias_cobertura),umbral_caida_pct=VALUES(umbral_caida_pct)')
        ->execute([$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen'],$args['alertas_activas']?1:0,$args['resumen_activo']?1:0,$lead,$cover,$threshold]);
}

function pos_ai_automation_status(PDO $pdo, array $ctx): array
{
    $binds=[$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen']];
    $st=$pdo->prepare('SELECT id,fecha,tipo,nivel,titulo,datos,leida_en,actualizada FROM pos_ai_alertas WHERE id_empresa=? AND id_sucursal=? AND id_almacen=? AND activa=1 AND fecha>=DATE_SUB(CURDATE(),INTERVAL 7 DAY)
        ORDER BY (leida_en IS NULL) DESC,FIELD(nivel,\'alta\',\'media\',\'info\'),fecha DESC,id DESC LIMIT 51');
    $st->execute($binds); $alerts=$st->fetchAll();
    foreach ($alerts as &$alert) $alert['datos']=json_decode($alert['datos'],true); unset($alert);
    $st=$pdo->prepare('SELECT COUNT(*) FROM pos_ai_alertas WHERE id_empresa=? AND id_sucursal=? AND id_almacen=? AND activa=1 AND leida_en IS NULL AND fecha>=DATE_SUB(CURDATE(),INTERVAL 7 DAY)');
    $st->execute($binds); $unread=(int)$st->fetchColumn();
    $st=$pdo->prepare('SELECT datos FROM pos_ai_resumenes WHERE id_empresa=? AND id_sucursal=? AND id_almacen=? ORDER BY fecha DESC LIMIT 1');
    $st->execute($binds); $raw=$st->fetchColumn();
    return ['contexto'=>pos_ai_scope($ctx),'configuracion'=>pos_ai_operations($pdo,$ctx),'sin_revisar'=>$unread,'alertas'=>array_slice($alerts,0,50),
        'hay_mas'=>count($alerts)>50,'resumen'=>$raw?json_decode($raw,true):null,
        'nota'=>'Avisos internos de los últimos siete días. Indican datos que conviene comprobar, no prueban errores o fraude. Las alertas se recalculan automáticamente sin consumir IA.'];
}

function pos_ai_acknowledge(PDO $pdo, array $ctx, int $id): void
{
    $pdo->prepare('UPDATE pos_ai_alertas SET leida_en=COALESCE(leida_en,NOW()),leida_por=COALESCE(leida_por,?) WHERE id=? AND id_empresa=? AND id_sucursal=? AND id_almacen=?')
        ->execute([$ctx['id_usuario'],$id,$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen']]);
}

function pos_ai_detect_alerts(array $review, array $audit, ?array $daily, int $threshold): array
{
    $events=[];
    foreach ($review['detalle'] as $row) {
        $type=null; $level='media'; $title='';
        if ($row['costo']===null) { $type='costo_faltante'; $level='alta'; $title='Producto vendido sin costo disponible'; }
        elseif ((float)$row['costo']<=0) { $type='costo_cero'; $level='alta'; $title='Venta con costo cero o negativo'; }
        elseif ((float)$row['precio']<(float)$row['costo']) { $type='venta_perdida'; $level='alta'; $title='Venta por debajo del costo registrado'; }
        elseif ($row['precio_actual']!==null && (float)$row['precio_actual']>0 && abs((float)$row['precio']/(float)$row['precio_actual']-1)>=0.2) { $type='precio_atipico'; $title='Precio de venta al menos 20 % distinto al catálogo actual'; }
        if ($type!==null) $events[]=['fecha'=>$row['fecha_contable'],'tipo'=>$type,'nivel'=>$level,'titulo'=>$title,'referencia'=>$row['ticket'].':'.$row['codigo'],'datos'=>$row];
    }
    foreach ($audit['cajas'] as $row) {
        if (($row['diferencia_calculada']!==null && abs($row['diferencia_calculada'])>0.01) || $row['diferencia_inconsistente']) {
            $events[]=['fecha'=>$row['fecha_contable'],'tipo'=>'diferencia_caja','nivel'=>'alta','titulo'=>'Cierre de caja con diferencia para revisar','referencia'=>(string)$row['id'],'datos'=>$row];
        }
    }
    foreach ($audit['incidencias'] as $row) $events[]=['fecha'=>$review['fecha_fin'],'tipo'=>'revisar_pago','nivel'=>'media','titulo'=>'Pago de ticket para revisar','referencia'=>(string)$row['ticket'],'datos'=>$row];
    if ($daily && !$daily['provisional'] && $daily['comparacion_anterior']['ganancia']>0) {
        $drop=-$daily['comparacion_anterior']['diferencia_ganancia']/$daily['comparacion_anterior']['ganancia']*100;
        if ($drop>=$threshold) $events[]=['fecha'=>$daily['fecha_inicio'],'tipo'=>'caida_ganancia','nivel'=>'media','titulo'=>'Caída de ganancia frente al día anterior','referencia'=>$daily['fecha_inicio'],
            'datos'=>['caida_pct'=>round($drop,2),'ganancia'=>$daily['ventas']['ganancia_bruta'],'ganancia_anterior'=>$daily['comparacion_anterior']['ganancia']]];
    }
    if (($review['total_incidencias']??0)>count($review['detalle'])) $events[]=['fecha'=>$review['fecha_fin'],'tipo'=>'revision_limitada','nivel'=>'info','titulo'=>'Hay más incidencias: consulta un período más corto','referencia'=>'limite',
        'datos'=>['total_incidencias'=>$review['total_incidencias'],'lineas_revisadas'=>count($review['detalle'])]];
    return $events;
}

function pos_ai_refresh(PDO $pdo, array $ctx, ?string $today=null): array
{
    $today=$today??date('Y-m-d'); pos_ai_dates(['fecha_inicio'=>$today,'fecha_fin'=>$today]);
    $lock='pw_ai_'.$ctx['id_empresa'].'_'.$ctx['id_sucursal'].'_'.$ctx['id_almacen'];
    $st=$pdo->prepare('SELECT GET_LOCK(?,0)'); $st->execute([$lock]);
    if (!(int)$st->fetchColumn()) return ['actualizado'=>false,'motivo'=>'Ya hay una revisión en curso.'];
    try {
        $settings=pos_ai_operations($pdo,$ctx,true);
        $yesterday=(new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $events=[]; $daily=null;
        $pdo->exec('SET TRANSACTION READ ONLY'); $pdo->beginTransaction();
        try {
            if ($settings['resumen_activo'] || $settings['alertas_activas']) $daily=pos_ai_daily($pdo,$ctx,['fecha_inicio'=>$yesterday,'fecha_fin'=>$yesterday]);
            if ($settings['alertas_activas']) {
                foreach ([$yesterday,$today] as $date) {
                    $args=['fecha_inicio'=>$date,'fecha_fin'=>$date];
                    $review=pos_ai_lines($pdo,$ctx,$args,false,200); $audit=pos_ai_cash_audit($pdo,$ctx,$args);
                    $events=array_merge($events,pos_ai_detect_alerts($review,$audit,$date===$yesterday?$daily:null,(int)$settings['umbral_caida_pct']));
                }
            }
        } finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
        $pdo->beginTransaction();
        try {
            $scope=[$ctx['id_empresa'],$ctx['id_sucursal'],$ctx['id_almacen']];
            if ($settings['alertas_activas']) {
                $pdo->prepare('UPDATE pos_ai_alertas SET activa=0 WHERE id_empresa=? AND id_sucursal=? AND id_almacen=? AND fecha BETWEEN ? AND ?')->execute(array_merge($scope,[$yesterday,$today]));
                $insert=$pdo->prepare('INSERT INTO pos_ai_alertas (id_empresa,id_sucursal,id_almacen,huella,fecha,tipo,nivel,titulo,datos)
                    VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE nivel=VALUES(nivel),titulo=VALUES(titulo),datos=VALUES(datos),activa=1,actualizada=NOW()');
                foreach ($events as $event) {
                    $hash=hash('sha256',implode(':',array_merge($scope,[$event['fecha'],$event['tipo'],$event['referencia']])));
                    $insert->execute(array_merge($scope,[$hash,$event['fecha'],$event['tipo'],$event['nivel'],$event['titulo'],json_encode($event['datos'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]));
                }
            }
            if ($settings['resumen_activo'] && $daily) $pdo->prepare('INSERT INTO pos_ai_resumenes (id_empresa,id_sucursal,id_almacen,fecha,generado,datos) VALUES (?,?,?,?,NOW(),?)
                ON DUPLICATE KEY UPDATE generado=NOW(),datos=VALUES(datos)')->execute(array_merge($scope,[$yesterday,json_encode($daily,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]));
            $pdo->prepare('UPDATE pos_ai_operaciones SET ultima_ejecucion=NOW(),ultimo_error=NULL WHERE id_empresa=? AND id_sucursal=? AND id_almacen=?')->execute($scope);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return ['actualizado'=>true,'alertas_detectadas'=>count($events),'resumen_fecha'=>$settings['resumen_activo']?$yesterday:null];
    } finally { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
}
