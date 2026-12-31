<?php
declare(strict_types=1);
require_once __DIR__ . '/cakes_admin.php';
require_once __DIR__ . '/reservas_movil_cakes.php';
require_once __DIR__ . '/reservas_movil_entrega.php';

class ReservasMovilConflicto extends RuntimeException
{
    public array $reserva;
    public function __construct(array $reserva) { parent::__construct('La reserva cambió en otro equipo. Revisa los datos antes de volver a enviar.'); $this->reserva=$reserva; }
}
function rm_contexto(int $empresa,int $sucursal,int $usuario): string { return $empresa.':'.$sucursal.':'.$usuario; }
function rm_asegurar_operaciones(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS reservas_movil_operaciones (id_empresa INT NOT NULL,id_sucursal INT NOT NULL,operacion_id CHAR(36) NOT NULL,usuario_id INT NOT NULL,solicitud_hash CHAR(64) NOT NULL,resultado LONGTEXT NULL,creado DATETIME NOT NULL,PRIMARY KEY(id_empresa,id_sucursal,operacion_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function rm_detalle(PDO $pdo,int $id,int $empresa,int $sucursal,bool $lock=false): array
{
    $query=$pdo->prepare("SELECT id,uuid_venta,fecha,fecha_reserva,cliente_nombre,cliente_telefono,cliente_direccion,notas,total,COALESCE(abono,0) AS abono,metodo_pago,estado_pago,COALESCE(estado_reserva,'PENDIENTE') AS estado_reserva,canal_origen,COALESCE(sin_existencia,0) AS sin_existencia FROM ventas_cabecera WHERE id=? AND id_empresa=? AND id_sucursal=? AND tipo_servicio='reserva'".($lock?' FOR UPDATE':''));
    $query->execute([$id,$empresa,$sucursal]); $row=$query->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('Reserva no encontrada en esta sucursal.');
    $items=$pdo->prepare('SELECT id_producto AS codigo,nombre_producto AS nombre,categoria_producto AS categoria,cantidad,precio FROM ventas_detalle WHERE id_venta_cabecera=? ORDER BY id');
    $items->execute([$id]); $row['items']=$items->fetchAll(PDO::FETCH_ASSOC);
    $detalles=$pdo->prepare('SELECT opciones FROM reservas_movil_cakes WHERE id_empresa=? AND id_sucursal=? AND venta=?');
    $detalles->execute([$empresa,$sucursal,$id]);
    $extras=json_decode($detalles->fetchColumn()?:'{}',true,512,JSON_THROW_ON_ERROR);
    $canonical=[];
    if ($extras) $canonical['personalizacion']=$extras;
    foreach ($row as $key=>$value) {
        if ($key==='items') { $canonical[$key]=array_map(static fn($item)=>array_map(static fn($v)=>(string)$v,$item),$value); }
        else $canonical[$key]=(string)$value;
    }
    // Huella de contenido para detectar cambios de cualquier cliente, incluida la web.
    $row['revision']=hash('sha256',json_encode($canonical,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    foreach (($extras['cakes']??[]) as $i=>$cake) {
        if (isset($row['items'][$i])) $row['items'][$i]['cake']=$cake;
    }
    if (isset($extras['zona'])) $row['zona']=$extras['zona'];
    $sum=0.0; foreach ($row['items'] as $item) $sum+=(float)$item['cantidad']*(float)$item['precio'];
    $row['costo_mensajeria']=round(max(0,(float)$row['total']-$sum),2);
    return $row;
}
function rm_catalogo(PDO $pdo,int $empresa,int $sucursal,int $almacen): array
{
    $branch=$sucursal>=1 && $sucursal<=6?' AND p.es_suc'.$sucursal.'=1':'';
    $query=$pdo->prepare('SELECT p.codigo,p.nombre,p.categoria,p.precio,p.es_servicio,p.es_reservable,COALESCE(SUM(s.cantidad),0) AS stock FROM productos p LEFT JOIN stock_almacen s ON s.id_producto=p.codigo AND s.id_almacen=? AND s.id_sucursal=? WHERE p.id_empresa=? AND p.activo=1 AND p.es_materia_prima=0'.$branch.' GROUP BY p.codigo,p.nombre,p.categoria,p.precio,p.es_servicio,p.es_reservable HAVING stock>0 OR p.es_servicio=1 OR p.es_reservable=1 ORDER BY p.nombre');
    $query->execute([$almacen,$sucursal,$empresa]); return $query->fetchAll(PDO::FETCH_ASSOC);
}
function rm_mes(PDO $pdo,int $empresa,int $sucursal,int $year,int $month): array
{
    if ($year<2000 || $year>2200 || $month<1 || $month>12) throw new InvalidArgumentException('Mes inválido.');
    $start=sprintf('%04d-%02d-01 00:00:00',$year,$month); $end=(new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d H:i:s');
    $ownTransaction=!$pdo->inTransaction(); if ($ownTransaction) $pdo->beginTransaction();
    try {
        $query=$pdo->prepare("SELECT id FROM ventas_cabecera WHERE id_empresa=? AND id_sucursal=? AND tipo_servicio='reserva' AND fecha_reserva>=? AND fecha_reserva<? ORDER BY fecha_reserva,id"); $query->execute([$empresa,$sucursal,$start,$end]);
        $rows=[]; foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) $rows[]=rm_detalle($pdo,(int)$id,$empresa,$sucursal);
        if ($ownTransaction) $pdo->commit(); return $rows;
    } catch (Throwable $e) { if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function rm_texto(array $data,string $key,int $max,bool $required=false): string
{
    $value=$data[$key]??'';
    if (!is_string($value) && !is_numeric($value)) throw new InvalidArgumentException('Dato inválido: '.$key);
    $value=trim((string)$value);
    if (($required && $value==='') || mb_strlen($value)>$max) throw new InvalidArgumentException('Revisa el campo '.$key.'.');
    return $value;
}
function rm_numero($value,float $max=1000000000): float
{
    if (!is_numeric($value) || !is_finite((float)$value) || (float)$value<0 || (float)$value>$max) throw new InvalidArgumentException('Cantidad o importe inválido.');
    return (float)$value;
}
function rm_datos(array $data): array
{
    $date=rm_texto($data,'fecha_reserva',19,true);
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$date);
    if (!$parsed || $parsed->format('Y-m-d H:i:s')!==$date) throw new InvalidArgumentException('Fecha de reserva inválida.');
    return ['cliente_nombre'=>rm_texto($data,'cliente_nombre',100,true),'cliente_telefono'=>rm_texto($data,'cliente_telefono',50),'cliente_direccion'=>rm_texto($data,'cliente_direccion',255),'fecha_reserva'=>$date,'notas'=>rm_texto($data,'notas',1000)];
}
function rm_productos(PDO $pdo,array $data,int $empresa,int $sucursal,int $almacen): array
{
    $raw=$data['items']??[];
    if (!is_array($raw) || !array_is_list($raw) || count($raw)<1 || count($raw)>200) throw new InvalidArgumentException('Agrega entre 1 y 200 productos.');
    $branch=$sucursal>=1 && $sucursal<=6?' AND es_suc'.$sucursal.'=1':'';
    $query=$pdo->prepare('SELECT codigo,nombre,categoria,costo,es_servicio FROM productos WHERE codigo=? AND id_empresa=? AND activo=1 AND es_materia_prima=0'.$branch.' LIMIT 1');
    if (!empty($data['zona'])) {
        $zona=rm_texto($data,'zona',120);
        $tarifas=rm_zonas($GLOBALS['config']??[]);
        if (!isset($tarifas[$zona]) || $tarifas[$zona]!==round(rm_numero($data['costo_mensajeria']??0),2)) throw new InvalidArgumentException('La tarifa cambió. Vuelve a seleccionar el barrio.');
    }
    $items=[]; $quantities=[]; $total=round(rm_numero($data['costo_mensajeria']??0),2);
    foreach ($raw as $item) {
        if (!is_array($item)) throw new InvalidArgumentException('Producto inválido.');
        $code=rm_texto($item,'codigo',100,true); $quantity=round(rm_numero($item['cantidad']??0,1000000),3); $price=round(rm_numero($item['precio']??0),2);
        if ($quantity<=0) throw new InvalidArgumentException('La cantidad debe ser mayor que cero.');
        $cake=null;
        if (isset($item['cake'])) {
            if (!is_array($item['cake']) || floor($quantity)!==$quantity) throw new InvalidArgumentException('Indica una cantidad entera de cakes.');
            $cake=rm_cake($item['cake']);
            if (abs($cake['precio']-$price)>0.001) throw new InvalidArgumentException('Precio de cake desactualizado. Revisa el diseño y vuelve a guardarlo.');
            $ref=rm_texto($item['cake'],'referencia',32);
            if ($ref!=='') {
                rm_imagen($pdo,$empresa,$sucursal,$ref,$cake);
                $cake['referencia']=$ref;
            }
        }
        if ($code==='CAKE-A-MEDIDA') {
            if (!$cake) throw new InvalidArgumentException('Debes personalizar el cake.');
            $product=['costo'=>0,'categoria'=>'Cakes','es_servicio'=>1];
        } else {
            $query->execute([$code,$empresa]); $product=$query->fetch(PDO::FETCH_ASSOC);
        }
        if (!$product) throw new InvalidArgumentException('Producto no disponible en esta sucursal: '.$code);
        $nombre=$cake ? mb_substr($cake['descripcion'],0,200) : $product['nombre'];
        $items[]=['codigo'=>$code,'cake'=>$cake,'nombre'=>$nombre,'categoria'=>$product['categoria']??'General','cantidad'=>$quantity,'precio'=>$price,'costo'=>$product['costo']];
        $total+=round($quantity*$price,2);
        if (!(int)$product['es_servicio']) $quantities[$code]=($quantities[$code]??0)+$quantity;
    }
    $total=round(rm_numero($total),2); $sinStock=0;
    $stock=$pdo->prepare('SELECT COALESCE(SUM(cantidad),0) FROM stock_almacen WHERE id_producto=? AND id_almacen=? AND id_sucursal=?');
    foreach ($quantities as $code=>$qty) { $stock->execute([$code,$almacen,$sucursal]); if ((float)$stock->fetchColumn()<$qty) $sinStock=1; }
    return [$items,$total,$sinStock];
}
function rm_guardar_items(PDO $pdo,int $id,array $items,int $empresa,int $sucursal,array $data): void
{
    $extras=[];
    foreach ($items as $i=>$item) if ($item['cake']) $extras['cakes'][$i]=$item['cake'];
    if (!empty($data['zona'])) $extras['zona']=$data['zona'];
    $pdo->prepare('DELETE FROM reservas_movil_cakes WHERE id_empresa=? AND id_sucursal=? AND venta=?')->execute([$empresa,$sucursal,$id]);
    if ($extras) $pdo->prepare('INSERT INTO reservas_movil_cakes (id_empresa,id_sucursal,venta,opciones) VALUES (?,?,?,?)')
        ->execute([$empresa,$sucursal,$id,json_encode($extras,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    $insert=$pdo->prepare('INSERT INTO ventas_detalle (id_venta_cabecera,id_producto,codigo_producto,nombre_producto,categoria_producto,cantidad,precio,costo_unitario) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($items as $item) $insert->execute([$id,$item['codigo'],$item['codigo'],$item['nombre'],$item['categoria'],$item['cantidad'],$item['precio'],$item['costo']]);
}
function rm_crear(PDO $pdo,array $data,int $empresa,int $sucursal,int $almacen,string $op): int
{
    $fields=rm_datos($data); [$items,$total,$sinStock]=rm_productos($pdo,$data,$empresa,$sucursal,$almacen);
    $abono=round(rm_numero($data['abono']??0),2); if ($abono>$total) throw new InvalidArgumentException('El abono supera el total.');
    $method=rm_texto($data,'metodo_pago',50)?:'Efectivo';
    $insert=$pdo->prepare("INSERT INTO ventas_cabecera (uuid_venta,fecha,total,metodo_pago,id_sucursal,id_almacen,tipo_servicio,fecha_reserva,notas,cliente_nombre,cliente_telefono,cliente_direccion,abono,estado_pago,id_empresa,estado_reserva,sincronizado,id_caja,id_cliente,canal_origen,sin_existencia) VALUES (?,NOW(),?,?,?,?, 'reserva',?,?,?,?,?,?, 'pendiente',?,'PENDIENTE',0,1,0,'Presencial',?)");
    $insert->execute(array_merge(['RM-'.$op,$total,$method,$sucursal,$almacen],[$fields['fecha_reserva'],$fields['notas'],$fields['cliente_nombre'],$fields['cliente_telefono'],$fields['cliente_direccion'],$abono,$empresa,$sinStock]));
    $id=(int)$pdo->lastInsertId(); rm_guardar_items($pdo,$id,$items,$empresa,$sucursal,$data); return $id;
}
function rm_editar(PDO $pdo,array $row,array $data,int $empresa,int $sucursal,int $almacen): void
{
    if (in_array($row['estado_reserva'],['ENTREGADO','CANCELADO'],true)) throw new InvalidArgumentException('Una reserva finalizada no se puede editar.');
    $fields=rm_datos($data); $id=(int)$row['id'];
    if (array_filter($row['items'],static fn($i)=>isset($i['cake'])) && !isset($data['editor_cakes'])) throw new InvalidArgumentException('Actualiza la aplicación antes de editar este diseño.');
    $query=$pdo->prepare('UPDATE ventas_cabecera SET cliente_nombre=?,cliente_telefono=?,cliente_direccion=?,fecha_reserva=?,notas=?,sincronizado=0 WHERE id=? AND id_empresa=? AND id_sucursal=?');
    $query->execute(array_merge(array_values($fields),[$id,$empresa,$sucursal]));
    if ($row['canal_origen']==='Web Cakes') {
        // Se conserva el diseño y el precio originales del pedido web.
        $options=$pdo->prepare('SELECT opciones FROM cakes_web_orders WHERE id_venta=? AND id_empresa=? FOR UPDATE'); $options->execute([$id,$empresa]);
        $raw=$options->fetchColumn();
        if ($raw!==false) { $value=json_decode($raw,true,512,JSON_THROW_ON_ERROR); $value['fecha_solicitada']=substr($fields['fecha_reserva'],0,10); $pdo->prepare('UPDATE cakes_web_orders SET opciones=? WHERE id_venta=? AND id_empresa=?')->execute([json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$id,$empresa]); }
    } else {
        [$items,$total,$sinStock]=rm_productos($pdo,$data,$empresa,$sucursal,$almacen);
        if ((float)$row['abono']>$total) throw new InvalidArgumentException('El total nuevo no puede ser inferior al abono registrado.');
        $method=rm_texto($data,'metodo_pago',50)?:$row['metodo_pago'];
        $pdo->prepare('UPDATE ventas_cabecera SET total=?,metodo_pago=?,sin_existencia=? WHERE id=? AND id_empresa=? AND id_sucursal=?')->execute([$total,$method,$sinStock,$id,$empresa,$sucursal]);
        $pdo->prepare('DELETE FROM ventas_detalle WHERE id_venta_cabecera=?')->execute([$id]); rm_guardar_items($pdo,$id,$items,$empresa,$sucursal,$data);
    }
}
function rm_canonico($value)
{
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value);
    foreach ($value as $key=>$item) $value[$key]=rm_canonico($item);
    return $value;
}
function rm_aplicar(PDO $pdo,array $input,int $empresa,int $sucursal,int $almacen,int $usuario,string $nombreUsuario): array
{
    $op=(string)($input['operacion_id']??'');
    if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',$op)) throw new InvalidArgumentException('Identificador de operación inválido.');
    if (($input['contexto']??'')!==rm_contexto($empresa,$sucursal,$usuario)) throw new InvalidArgumentException('La cuenta o sucursal cambió. Inicia sesión con la cuenta original para enviar estos cambios.');
    $action=(string)($input['action']??''); if (!in_array($action,['crear','editar','estado','abono'],true)) throw new InvalidArgumentException('Operación no válida.');
    $forHash=$input; unset($forHash['csrf_token']); $hash=hash('sha256',json_encode(rm_canonico($forHash),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $pdo->beginTransaction();
    try {
        try { $pdo->prepare('INSERT INTO reservas_movil_operaciones (id_empresa,id_sucursal,operacion_id,usuario_id,solicitud_hash,creado) VALUES (?,?,?,?,?,NOW())')->execute([$empresa,$sucursal,$op,$usuario,$hash]); }
        catch (PDOException $e) {
            if ((string)$e->getCode()!=='23000') throw $e;
            $pdo->rollBack();
            $previous=$pdo->prepare('SELECT usuario_id,solicitud_hash,resultado FROM reservas_movil_operaciones WHERE id_empresa=? AND id_sucursal=? AND operacion_id=?'); $previous->execute([$empresa,$sucursal,$op]); $saved=$previous->fetch(PDO::FETCH_ASSOC);
            if (!$saved || (int)$saved['usuario_id']!==$usuario || !hash_equals($saved['solicitud_hash'],$hash) || !$saved['resultado']) throw new InvalidArgumentException('Este identificador ya se usó para otro cambio.');
            return json_decode($saved['resultado'],true,512,JSON_THROW_ON_ERROR);
        }
        if ($action==='crear') $id=rm_crear($pdo,$input['datos']??[],$empresa,$sucursal,$almacen,$op);
        else {
            $id=(int)($input['id']??0); $row=rm_detalle($pdo,$id,$empresa,$sucursal,true);
            $sameState=$action==='estado' && ($input['estado']??'')===$row['estado_reserva'];
            if (!$sameState && !hash_equals($row['revision'],(string)($input['revision']??''))) throw new ReservasMovilConflicto($row);
            if ($action==='editar') rm_editar($pdo,$row,$input['datos']??[],$empresa,$sucursal,$almacen);
            elseif ($action==='abono') {
                $amount=round(rm_numero($input['monto']??0),2);
                if ($amount<=0 || $row['estado_reserva']==='CANCELADO' || (float)$row['abono']+$amount>(float)$row['total']+0.0001) throw new InvalidArgumentException('Abono no válido o superior al saldo pendiente.');
                $pdo->prepare('UPDATE ventas_cabecera SET abono=COALESCE(abono,0)+?,sincronizado=0 WHERE id=? AND id_empresa=? AND id_sucursal=?')->execute([$amount,$id,$empresa,$sucursal]);
            } elseif ($action==='estado' && !$sameState) {
                $state=(string)($input['estado']??'');
                if (in_array($row['estado_reserva'],['ENTREGADO','CANCELADO'],true)) throw new InvalidArgumentException('Una reserva finalizada no admite ese cambio de estado.');
                if ($row['canal_origen']==='Web Cakes') {
                    try { cakes_change_status($pdo,$id,$empresa,$sucursal,$state); }
                    catch (PDOException $e) { throw $e; }
                    catch (RuntimeException $e) { throw new InvalidArgumentException($e->getMessage(),0,$e); }
                    $pdo->prepare('UPDATE ventas_cabecera SET sincronizado=0 WHERE id=? AND id_empresa=? AND id_sucursal=?')->execute([$id,$empresa,$sucursal]);
                }
                elseif ($state==='ENTREGADO') {
                    try { reservas_movil_entregar($pdo,$id,$empresa,$sucursal,$almacen,$row['estado_reserva'],$nombreUsuario); }
                    catch (PDOException $e) { throw $e; }
                    catch (RuntimeException $e) { throw new InvalidArgumentException($e->getMessage(),0,$e); }
                }
                else {
                    if (in_array($row['estado_reserva'],['ENTREGADO','CANCELADO'],true) || !in_array($state,['PENDIENTE','CONFIRMADO','EN_PREPARACION','LISTO','EN_CAMINO','CANCELADO'],true)) throw new InvalidArgumentException('Cambio de estado no permitido.');
                    $pdo->prepare('UPDATE ventas_cabecera SET estado_reserva=?,sincronizado=0 WHERE id=? AND id_empresa=? AND id_sucursal=?')->execute([$state,$id,$empresa,$sucursal]);
                }
            }
        }
        $result=['status'=>'success','id'=>$id,'reserva'=>rm_detalle($pdo,$id,$empresa,$sucursal)];
        $pdo->prepare('UPDATE reservas_movil_operaciones SET resultado=? WHERE id_empresa=? AND id_sucursal=? AND operacion_id=?')->execute([json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$empresa,$sucursal,$op]);
        $pdo->commit(); return $result;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function rm_delta(array $mes,array $conocidas): array
{
    $cambios=[];
    foreach ($mes as $fila) {
        $id=(int)$fila['id'];
        if (($conocidas[$id]??'')!==substr($fila['revision'],0,24)) $cambios[]=$fila;
        unset($conocidas[$id]);
    }
    return ['reservas'=>$cambios,'retiradas'=>array_map('intval',array_keys($conocidas))];
}

function rm_buscar(PDO $pdo,int $empresa,int $sucursal,string $texto): array
{
    $busqueda='%'.strtr($texto,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    $q=$pdo->prepare("SELECT c.id,c.fecha_reserva,c.cliente_nombre,c.estado_reserva FROM ventas_cabecera c
        WHERE c.id_empresa=? AND c.id_sucursal=? AND c.tipo_servicio='reserva' AND (
            c.id=? OR c.cliente_nombre LIKE ? ESCAPE '!' OR c.cliente_telefono LIKE ? ESCAPE '!' OR c.cliente_direccion LIKE ? ESCAPE '!'
            OR EXISTS(SELECT 1 FROM ventas_detalle d WHERE d.id_venta_cabecera=c.id AND (d.nombre_producto LIKE ? ESCAPE '!' OR d.id_producto LIKE ? ESCAPE '!')))
        ORDER BY c.fecha_reserva DESC,c.id DESC LIMIT 100");
    $q->execute([$empresa,$sucursal,ctype_digit(ltrim($texto,'#'))?(int)ltrim($texto,'#'):0,$busqueda,$busqueda,$busqueda,$busqueda,$busqueda]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function rm_panel(PDO $pdo,int $empresa,int $sucursal): array
{
    $sql="SELECT COUNT(CASE WHEN fecha_reserva>=? AND fecha_reserva<? THEN 1 END) hoy,
        COUNT(CASE WHEN fecha_reserva>=? AND fecha_reserva<? THEN 1 END) manana,
        COUNT(CASE WHEN COALESCE(estado_reserva,'PENDIENTE')='PENDIENTE' THEN 1 END) pendientes,
        COUNT(CASE WHEN fecha_reserva<? AND COALESCE(estado_reserva,'PENDIENTE')<>'ENTREGADO' THEN 1 END) atrasadas,
        COALESCE(SUM(CASE WHEN fecha_reserva>=? AND fecha_reserva<? THEN total ELSE 0 END),0) pedidos,
        COALESCE(SUM(CASE WHEN fecha_reserva>=? AND fecha_reserva<? THEN
            CASE WHEN estado_pago IN ('pagado','confirmado') THEN total ELSE COALESCE(abono,0) END ELSE 0 END),0) pagos
        FROM ventas_cabecera WHERE id_empresa=? AND id_sucursal=? AND tipo_servicio='reserva'
            AND COALESCE(estado_reserva,'PENDIENTE')<>'CANCELADO'";
    $hoy=date('Y-m-d'); $manana=date('Y-m-d',strtotime('+1 day'));
    $q=$pdo->prepare($sql);
    $q->execute([$hoy,$manana,$manana,date('Y-m-d',strtotime('+2 days')),date('Y-m-d H:i:s'),$hoy,$manana,$hoy,$manana,$empresa,$sucursal]);
    return $q->fetch(PDO::FETCH_ASSOC);
}
