<?php
declare(strict_types=1);
require_once __DIR__.'/../db.php'; require_once __DIR__.'/../reservas_movil_sync.php';
require_once __DIR__.'/../reservas_movil_esquema.php';
rm_instalar($pdo,true);
// Tablas temporales InnoDB: sin escrituras sobre reservas, abonos o inventario reales.
$pdo->exec("CREATE TEMPORARY TABLE ventas_cabecera (id INT AUTO_INCREMENT PRIMARY KEY,uuid_venta VARCHAR(100),fecha DATETIME,fecha_reserva DATETIME,cliente_nombre VARCHAR(100),cliente_telefono VARCHAR(50),cliente_direccion VARCHAR(255),notas TEXT,total DECIMAL(12,2),abono DECIMAL(12,2) DEFAULT 0,metodo_pago VARCHAR(50),estado_pago VARCHAR(30),estado_reserva VARCHAR(30),canal_origen VARCHAR(30),sin_existencia INT DEFAULT 0,id_empresa INT,id_sucursal INT,id_almacen INT,tipo_servicio VARCHAR(20),sincronizado INT,id_caja INT,id_cliente INT) ENGINE=InnoDB");
$pdo->exec('CREATE TEMPORARY TABLE ventas_detalle (id INT AUTO_INCREMENT PRIMARY KEY,id_venta_cabecera INT,id_producto VARCHAR(100),codigo_producto VARCHAR(100),nombre_producto VARCHAR(255),categoria_producto VARCHAR(100),cantidad DECIMAL(12,3),precio DECIMAL(12,2),costo_unitario DECIMAL(12,2)) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE productos (codigo VARCHAR(100),id_empresa INT,nombre VARCHAR(100),categoria VARCHAR(100),costo DECIMAL(12,2),activo INT,es_servicio INT,es_materia_prima INT,es_suc6 INT) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE stock_almacen (id_producto VARCHAR(100),id_almacen INT,id_sucursal INT,cantidad DECIMAL(12,2)) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE cakes_web_orders (id_venta INT,id_empresa INT,opciones LONGTEXT) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE reservas_movil_operaciones (id_empresa INT,id_sucursal INT,operacion_id CHAR(36),usuario_id INT,solicitud_hash CHAR(64),resultado LONGTEXT,creado DATETIME,PRIMARY KEY(id_empresa,id_sucursal,operacion_id)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO productos VALUES ('SERV',10,'Servicio','General',50,1,1,0,1),('AJENO',11,'Otro','General',5,1,1,0,1),('FISICO',10,'Producto','General',10,1,0,0,1)");
function rm_test(bool $ok,string $msg): void { if (!$ok) throw new RuntimeException($msg); }
function rm_op(string $action,array $extra=[]): array { return array_merge(['operacion_id'=>sprintf('12345678-1234-1234-1234-%012d',++$GLOBALS['op_counter']),'contexto'=>'10:6:3','action'=>$action],$extra); }
function rm_send(array $body): array { global $pdo; return rm_aplicar($pdo,$body,10,6,7,3,'Prueba'); }
function rm_reject(callable $fn): void { try { $fn(); } catch (InvalidArgumentException $e) { return; } throw new RuntimeException('Debía rechazarse.'); }
$GLOBALS['op_counter']=0;
$data=['cliente_nombre'=>'Cliente','cliente_telefono'=>'00000','cliente_direccion'=>'Dirección','fecha_reserva'=>'2026-12-25 12:00:00','notas'=>'Inicial','items'=>[['codigo'=>'SERV','cantidad'=>2,'precio'=>100]],'costo_mensajeria'=>10,'metodo_pago'=>'Efectivo','abono'=>20];
$create=rm_op('crear',['datos'=>$data]); $first=rm_send($create); $replay=rm_send($create);
rm_test(json_encode($first)===json_encode($replay),'La repetición de crear cambió el resultado.');
rm_test((int)$pdo->query('SELECT COUNT(*) FROM ventas_cabecera')->fetchColumn()===1,'Reserva duplicada.');
rm_test(json_encode(rm_send(array_reverse($create,true)))===json_encode($first),'El orden de las claves impidió un reintento.');
$row=$first['reserva']; rm_test((float)$row['total']===210.0 && (float)$row['abono']===20.0,'Total o abono incorrecto.');
$deposit=rm_op('abono',['id'=>$row['id'],'revision'=>$row['revision'],'monto'=>30]); $paid=rm_send($deposit); rm_send($deposit);
rm_test((float)$paid['reserva']['abono']===50.0,'Abono incorrecto.');
rm_test((float)$pdo->query('SELECT abono FROM ventas_cabecera')->fetchColumn()===50.0,'Abono duplicado.');
rm_reject(fn()=>rm_send(array_merge($deposit,['monto'=>31])));
$update=rm_op('editar',['id'=>$row['id'],'revision'=>$paid['reserva']['revision'],'datos'=>array_merge($data,['cliente_nombre'=>'Cliente editado','fecha_reserva'=>'2026-12-26 15:30:00'])]);
$pdo->exec("UPDATE ventas_cabecera SET notas='Cambio desde la web' WHERE id=1");
try { rm_send($update); throw new RuntimeException('Sobrescribió un cambio simultáneo.'); } catch (ReservasMovilConflicto $e) { rm_test($e->reserva['notas']==='Cambio desde la web','No devolvió el estado remoto.'); $update['revision']=$e->reserva['revision']; }
$changed=rm_send($update); rm_test($changed['reserva']['cliente_nombre']==='Cliente editado','Edición fallida.'); rm_test((float)$changed['reserva']['abono']===50.0,'La edición perdió el abono.');
$deliver=rm_op('estado',['id'=>1,'revision'=>$changed['reserva']['revision'],'estado'=>'ENTREGADO']); rm_send($deliver); rm_send($deliver);
rm_test($pdo->query('SELECT estado_reserva FROM ventas_cabecera WHERE id=1')->fetchColumn()==='ENTREGADO','Entrega fallida dentro de la transacción.');
$invalid=array_merge($data,['items'=>[['codigo'=>'AJENO','cantidad'=>1,'precio'=>10]]]); rm_reject(fn()=>rm_send(rm_op('crear',['datos'=>$invalid])));
rm_test((int)$pdo->query('SELECT COUNT(*) FROM ventas_cabecera')->fetchColumn()===1,'Creación fallida dejó datos parciales.');
rm_reject(fn()=>rm_send(rm_op('crear',['contexto'=>'11:6:3','datos'=>$data])));
rm_reject(fn()=>rm_aplicar($pdo,rm_op('editar',['contexto'=>'11:6:3','id'=>1,'revision'=>$changed['reserva']['revision'],'datos'=>$data]),11,6,7,3,'Prueba'));
$web=rm_send(rm_op('crear',['datos'=>$data])); $id=$web['id']; $pdo->prepare("UPDATE ventas_cabecera SET canal_origen='Web Cakes' WHERE id=?")->execute([$id]);
$pdo->prepare('INSERT INTO cakes_web_orders VALUES (?,10,?)')->execute([$id,json_encode(['items'=>['diseño original'],'fecha_solicitada'=>'2026-12-25'])]);
$web=rm_detalle($pdo,$id,10,6); $edited=rm_send(rm_op('editar',['id'=>$id,'revision'=>$web['revision'],'datos'=>array_merge($data,['fecha_reserva'=>'2026-12-27 12:00:00','items'=>[]]) ]));
rm_test((float)$edited['reserva']['total']===210.0 && count($edited['reserva']['items'])===1,'Se perdió el diseño o el precio Web Cakes.');
$options=json_decode($pdo->query('SELECT opciones FROM cakes_web_orders')->fetchColumn(),true); rm_test($options['fecha_solicitada']==='2026-12-27' && $options['items']===['diseño original'],'Seguimiento Web Cakes inconsistente.');
echo "OK: crear/editar, reintentos sin duplicar reservas ni abonos, conflictos web, cuenta/sucursal, entrega transaccional y diseño Web Cakes conservado.\n";

rm_test(count(rm_mes($pdo,10,6,2026,12))===2,'Lectura mensual incorrecta.');
rm_test(rm_mes($pdo,99,6,2026,12)===[],'El mes mezcló empresas.');
rm_test(rm_mes($pdo,10,99,2026,12)===[],'El mes mezcló sucursales.');
rm_reject(fn()=>rm_mes($pdo,10,6,2026,13));
$pdo->prepare("UPDATE ventas_cabecera SET estado_reserva='CANCELADO' WHERE id=?")->execute([$id]);
$cancelled=rm_detalle($pdo,$id,10,6);
rm_reject(fn()=>rm_send(rm_op('estado',['id'=>$id,'revision'=>$cancelled['revision'],'estado'=>'ENTREGADO'])));
echo "Lectura mensual aislada y rechazo revisable de entrega cancelada: OK.\n";
$recover=rm_op('crear',['datos'=>$invalid]); rm_reject(fn()=>rm_send($recover));
$recover['datos']=$data; $recovered=rm_send($recover); rm_send($recover);
$check=$pdo->prepare('SELECT COUNT(*) FROM ventas_cabecera WHERE uuid_venta=?');$check->execute(['RM-'.$recover['operacion_id']]);rm_test((int)$check->fetchColumn()===1,'No recuperó un borrador rechazado sin duplicados.');
$cheap=array_merge($data,['cliente_nombre'=>'No debe guardarse','items'=>[['codigo'=>'SERV','cantidad'=>1,'precio'=>1]],'costo_mensajeria'=>0]);
rm_reject(fn()=>rm_send(rm_op('editar',['id'=>$recovered['id'],'revision'=>$recovered['reserva']['revision'],'datos'=>$cheap])));
$unchanged=rm_detalle($pdo,$recovered['id'],10,6);rm_test($unchanged['cliente_nombre']===$data['cliente_nombre'] && (float)$unchanged['total']===210.0,'Una edición rechazada dejó cambios parciales.');
echo "Borradores corregidos sin duplicados y edición rechazada sin cambios parciales: OK.\n";

require_once __DIR__.'/../reservas_movil_reparto.php';
$cake=['model'=>'cake22','flavor'=>'Chocolate','coverage'=>'Merengue incluido','meringue_color'=>'Celeste','extra'=>'Nutella + Confituras mixtas','filling'=>'Limón','tema'=>'Flores','dedicatoria'=>'Feliz día'];
$pedido=$data;
$pedido['items']=[['codigo'=>'CAKE-A-MEDIDA','cantidad'=>2,'precio'=>7600,'cake'=>$cake],$data['items'][0]];
$pedido['zona']='Cerro · El Canal'; $pedido['costo_mensajeria']=175;
$pedido['editor_cakes']=true;
$prueba=rm_send(rm_op('crear',['datos'=>$pedido]))['reserva'];
$id=$prueba['id'];
rm_test((float)$prueba['total']===15575.0 && $prueba['items'][0]['cake']['dedicatoria']==='Feliz día','Importe o diseño perdido');
rm_test(count(rm_buscar($pdo,10,6,'Celeste'))===1 && !rm_buscar($pdo,10,2,'Celeste'),'Búsqueda global sin aislamiento');
$delta=rm_delta([$prueba],[$id=>substr($prueba['revision'],0,24),765=>'a']);
rm_test(!$delta['reservas'] && $delta['retiradas']===[765],'Delta reenvía filas o no marca retiros');
foreach (['precio','color','zona','ref'] as $campo) {
    $mal=$pedido;
    if ($campo==='precio') $mal['items'][0]['precio']=1;
    if ($campo==='color') $mal['items'][0]['cake']['meringue_color']='Desconocido';
    if ($campo==='zona') $mal['costo_mensajeria']=0;
    if ($campo==='ref') $mal['items'][0]['cake']['referencia']=str_repeat('a',32);
    rm_reject(fn()=>rm_send(rm_op('crear',['datos'=>$mal])));
}
$pedido['items'][0]['cake']['dedicatoria']='Nuevo texto';
$edit=rm_send(rm_op('editar',['id'=>$id,'revision'=>$prueba['revision'],'datos'=>$pedido]))['reserva'];
rm_test($edit['revision']!==$prueba['revision'] && count(rm_delta([$edit],[$id=>substr($prueba['revision'],0,24)])['reservas'])===1,'No detectó cambio de diseño');
$hoy=date('Y-m-d');
$pdo->prepare('UPDATE ventas_cabecera SET fecha_reserva=?,estado_reserva="LISTO" WHERE id=?')->execute([$hoy.' 10:00:00',$id]);
$a=rm_gestion_reparto($pdo,10,6,['action'=>'alta','nombre'=>'A']);
$b=rm_gestion_reparto($pdo,10,6,['action'=>'alta','nombre'=>'B']);
$asigna=['action'=>'asignar','id'=>$id,'repartidor'=>1];
rm_reject(fn()=>rm_gestion_reparto($pdo,10,5,$asigna));
rm_gestion_reparto($pdo,10,6,$asigna);
rm_gestion_reparto($pdo,10,6,['action'=>'punto','id'=>$id,'lat'=>23,'lon'=>-82,'direccion'=>'Dirección']);
rm_test(count(rm_repartidor($pdo,10,6,7,$a+['action'=>'ruta','fecha'=>$hoy])['paradas'])===1,'Falta asignación');
rm_test(!rm_repartidor($pdo,10,6,7,$b+['action'=>'ruta','fecha'=>$hoy])['paradas'],'El repartidor vio otra ruta');
$gps=['action'=>'ubicacion','lat'=>23.1,'lon'=>-82.1];
rm_reject(fn()=>rm_repartidor($pdo,10,6,7,$a+$gps));
$salida=['action'=>'estado','id'=>$id,'estado'=>'EN_CAMINO'];
rm_reject(fn()=>rm_repartidor($pdo,10,6,7,$b+$salida));
rm_repartidor($pdo,10,6,7,$a+$salida);
rm_repartidor($pdo,10,6,7,$a+$gps);
rm_test(isset(rm_rutas($pdo,10,6,$hoy)['equipo'][0]['lat']),'No se ve el reparto en curso');
rm_repartidor($pdo,10,6,7,$a+['action'=>'parar']);
rm_test(!isset(rm_rutas($pdo,10,6,$hoy)['equipo'][0]['lat']),'Siguió compartiendo');
rm_repartidor($pdo,10,6,7,$a+['action'=>'estado','id'=>$id,'estado'=>'ENTREGADO']);
rm_test(rm_detalle($pdo,$id,10,6)['estado_reserva']==='ENTREGADO','Fallo en entrega mixta');
rm_gestion_reparto($pdo,10,6,['action'=>'baja','repartidor'=>1]);
rm_reject(fn()=>rm_repartidor($pdo,10,6,7,$a+['action'=>'ruta','fecha'=>$hoy]));
echo "OK: cakes, tarifas, cambios incrementales, buscador, asignación, GPS, entrega y revocación.\n";

// Sustituto local del proveedor. No usa la red, una clave real ni datos del comercio.
$pruebaImagen=rm_generar_cake($pdo,10,6,3,$cake,static function (array $payload): string {
    rm_test(str_contains($payload['prompt'],'Flores') && !str_contains($payload['prompt'],'Feliz día'),'No se aisló el texto del cliente');
    $img=imagecreatetruecolor(8,8);
    ob_start(); imagejpeg($img); return ob_get_clean();
});
$ref=$pruebaImagen['referencia'];
rm_test(rm_imagen($pdo,10,6,$ref,rm_cake($cake))===base64_decode($pruebaImagen['imagen']),'La imagen devuelta no coincide');
rm_reject(fn()=>rm_imagen($pdo,10,5,$ref));
rm_reject(fn()=>rm_imagen($pdo,11,6,$ref));
rm_reject(fn()=>rm_imagen($pdo,10,6,$ref,rm_cake(array_merge($cake,['tema'=>'Cambio']))));
$pedido['items'][0]['cake']=$cake+['referencia'=>$ref];
$adjunto=rm_send(rm_op('crear',['datos'=>$pedido]))['reserva'];
rm_test($adjunto['items'][0]['cake']['referencia']===$ref,'La imagen se perdió al sincronizar.');
echo "OK: propuesta simulada, privacidad, aislamiento y recuperación del diseño.\n";

$panel=rm_panel($pdo,10,6);
rm_test((int)$panel['hoy']>=1 && (int)rm_panel($pdo,11,6)['hoy']===0,'Panel sin aislamiento.');
echo "OK: panel y totales por empresa.\n";
