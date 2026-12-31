<?php
declare(strict_types=1);

function rm_punto(array $datos): array
{
    foreach (['lat'=>90,'lon'=>180] as $key=>$max) {
        $v=$datos[$key]??null;
        if (!is_numeric($v) || !is_finite((float)$v) || abs((float)$v)>$max) throw new InvalidArgumentException('Punto fuera del mapa.');
    }
    return [(float)$datos['lat'],(float)$datos['lon']];
}

function rm_rutas(PDO $pdo,int $e,int $s,string $fecha,?int $repartidor=null): array
{
    if (!preg_match('/^\d{4}-\d\d-\d\d$/D',$fecha) || date('Y-m-d',strtotime($fecha)?:0)!==$fecha) throw new InvalidArgumentException('Fecha incorrecta.');
    $q=$pdo->prepare("SELECT c.id,c.fecha_reserva,c.cliente_nombre,c.cliente_telefono,c.cliente_direccion,
        COALESCE(c.estado_reserva,'PENDIENTE') estado_reserva,d.repartidor,
        IF(BINARY c.cliente_direccion=BINARY d.direccion,d.lat,NULL) lat,
        IF(BINARY c.cliente_direccion=BINARY d.direccion,d.lon,NULL) lon
        FROM ventas_cabecera c LEFT JOIN reservas_movil_destinos d ON d.id_empresa=c.id_empresa AND d.id_sucursal=c.id_sucursal AND d.venta=c.id
        WHERE c.id_empresa=? AND c.id_sucursal=? AND c.tipo_servicio='reserva' AND c.fecha_reserva>=? AND c.fecha_reserva<DATE_ADD(?,INTERVAL 1 DAY)
        AND COALESCE(c.estado_reserva,'PENDIENTE') NOT IN ('CANCELADO','ENTREGADO')
        AND (TRIM(COALESCE(c.cliente_direccion,''))<>'' OR d.venta IS NOT NULL)
        ".($repartidor===null?'':'AND d.repartidor=?')." ORDER BY c.fecha_reserva,c.id");
    $args=[$e,$s,$fecha,$fecha];
    if ($repartidor!==null) $args[]=$repartidor;
    $q->execute($args);
    $result=['paradas'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    if ($repartidor===null) {
        $q=$pdo->prepare("SELECT r.id,r.nombre,
            IF(r.visto>=NOW()-INTERVAL 3 MINUTE AND EXISTS(
                SELECT 1 FROM reservas_movil_destinos d JOIN ventas_cabecera c ON c.id=d.venta AND c.id_empresa=d.id_empresa AND c.id_sucursal=d.id_sucursal
                WHERE d.repartidor=r.id AND d.id_empresa=r.id_empresa AND d.id_sucursal=r.id_sucursal AND c.tipo_servicio='reserva'
                AND c.fecha_reserva>=CURDATE() AND c.fecha_reserva<CURDATE()+INTERVAL 1 DAY AND c.estado_reserva='EN_CAMINO'
            ),1,0) activo,r.lat,r.lon,r.visto FROM reservas_movil_repartidores r WHERE r.id_empresa=? AND r.id_sucursal=? ORDER BY r.nombre");
        $q->execute([$e,$s]); $result['equipo']=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!$r['activo'] || $fecha!==date('Y-m-d')) unset($r['lat'],$r['lon'],$r['visto']);
            $result['equipo'][]=$r;
        }
    }
    return $result;
}

function rm_gestion_reparto(PDO $pdo,int $e,int $s,array $in): array
{
    $action=$in['action'];
    $rid=(int)($in['repartidor']??0);
    if ($action==='alta') {
        $clave=bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO reservas_movil_repartidores (id_empresa,id_sucursal,nombre,clave) VALUES (?,?,?,?)')
            ->execute([$e,$s,rm_texto($in,'nombre',80,true),hash('sha256',$clave)]);
        return ['clave'=>$clave];
    }
    $pdo->beginTransaction();
    try {
        if ($rid>0) {
            $q=$pdo->prepare('SELECT id FROM reservas_movil_repartidores WHERE id_empresa=? AND id_sucursal=? AND id=? FOR UPDATE');
            $q->execute([$e,$s,$rid]);
            if (!$q->fetchColumn()) throw new InvalidArgumentException('Repartidor no disponible.');
        }
        if ($action==='baja' && $rid>0) {
            $pdo->prepare('DELETE FROM reservas_movil_repartidores WHERE id_empresa=? AND id_sucursal=? AND id=?')->execute([$e,$s,$rid]);
            $pdo->prepare('UPDATE reservas_movil_destinos SET repartidor=NULL WHERE id_empresa=? AND id_sucursal=? AND repartidor=?')->execute([$e,$s,$rid]);
        } elseif (in_array($action,['asignar','punto'],true) && $rid>=0) {
            $id=(int)($in['id']??0);
            $row=rm_detalle($pdo,$id,$e,$s,true);
            if (in_array($row['estado_reserva'],['ENTREGADO','CANCELADO'],true)) throw new InvalidArgumentException('Reserva finalizada.');
            if ($action==='asignar') {
                $pdo->prepare("INSERT INTO reservas_movil_destinos(id_empresa,id_sucursal,venta,direccion,repartidor) VALUES(?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE repartidor=VALUES(repartidor)")->execute([$e,$s,$id,$row['cliente_direccion']??'',$rid?:null]);
            } else {
                [$lat,$lon]=rm_punto($in);
                if (($row['cliente_direccion']??'')!==($in['direccion']??'')) throw new InvalidArgumentException('La dirección cambió. Actualiza la ruta.');
                $pdo->prepare("INSERT INTO reservas_movil_destinos(id_empresa,id_sucursal,venta,direccion,lat,lon) VALUES(?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE direccion=VALUES(direccion),lat=VALUES(lat),lon=VALUES(lon)")->execute([$e,$s,$id,$in['direccion'],$lat,$lon]);
            }
        } else throw new InvalidArgumentException('Operación de reparto inválida.');
        $pdo->commit();
        return [];
    } catch (Throwable $error) { $pdo->rollBack(); throw $error; }
}

function rm_repartidor(PDO $pdo,int $e,int $s,int $almacen,array $in): array
{
    $key=rm_texto($in,'clave',32,true);
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT id,nombre FROM reservas_movil_repartidores WHERE id_empresa=? AND id_sucursal=? AND clave=? FOR UPDATE');
        $q->execute([$e,$s,hash('sha256',$key)]); $r=$q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new InvalidArgumentException('Acceso de reparto incorrecto o revocado.');
        $rid=(int)$r['id']; $action=$in['action']??'';
        if ($action==='parar') {
            $pdo->prepare('UPDATE reservas_movil_repartidores SET lat=NULL,lon=NULL,visto=NULL WHERE id_empresa=? AND id_sucursal=? AND id=?')->execute([$e,$s,$rid]);
        } elseif ($action==='ubicacion') {
            [$lat,$lon]=rm_punto($in);
            $hoy=rm_rutas($pdo,$e,$s,date('Y-m-d'),$rid);
            if (!in_array('EN_CAMINO',array_column($hoy['paradas'],'estado_reserva'),true)) throw new InvalidArgumentException('No hay entregas en camino hoy.');
            $pdo->prepare('UPDATE reservas_movil_repartidores SET lat=?,lon=?,visto=NOW() WHERE id_empresa=? AND id_sucursal=? AND id=?')->execute([$lat,$lon,$e,$s,$rid]);
        } elseif ($action==='estado') {
            $id=(int)($in['id']??0); $nuevo=$in['estado']??'';
            $q=$pdo->prepare('SELECT venta FROM reservas_movil_destinos WHERE id_empresa=? AND id_sucursal=? AND repartidor=? AND venta=? FOR UPDATE');
            $q->execute([$e,$s,$rid,$id]);
            if (!$q->fetchColumn()) throw new InvalidArgumentException('Pedido no asignado.');
            $row=rm_detalle($pdo,$id,$e,$s,true);
            $actual=$row['estado_reserva'];
            if (!in_array($nuevo,['EN_CAMINO','ENTREGADO'],true) || ($actual!==$nuevo && !(($actual==='LISTO' && $nuevo==='EN_CAMINO') || ($actual==='EN_CAMINO' && $nuevo==='ENTREGADO')))) throw new InvalidArgumentException('Actualiza el estado del reparto.');
            if ($actual!==$nuevo) {
                if ($row['canal_origen']==='Web Cakes') cakes_change_status($pdo,$id,$e,$s,$nuevo);
                elseif ($nuevo==='ENTREGADO') reservas_movil_entregar($pdo,$id,$e,$s,$almacen,$actual,'Reparto '.$rid);
                $pdo->prepare('UPDATE ventas_cabecera SET estado_reserva=?,sincronizado=0 WHERE id=? AND id_empresa=? AND id_sucursal=?')->execute([$nuevo,$id,$e,$s]);
            }
        } elseif ($action!=='ruta') throw new InvalidArgumentException('Acción no disponible.');
        $result=$action==='ruta'?rm_rutas($pdo,$e,$s,rm_texto($in,'fecha',10,true),$rid):[];
        $pdo->commit();
        return $result+['nombre'=>$r['nombre']];
    } catch (Throwable $error) { $pdo->rollBack(); throw $error; }
}
