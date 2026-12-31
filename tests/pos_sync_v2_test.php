<?php
// Ejecutar sobre un MariaDB temporal. Usa tres bases desechables ya creadas.
if (!getenv('SYNC_TEST_SOCKET') || !is_file(__DIR__ . '/../.sync-test-fixture')) {
    fwrite(STDERR, "Ejecute tests/pos_sync_v2_test.py.\n");
    exit(2);
}
require_once __DIR__ . '/../pos_sync_cliente.php';
require_once __DIR__ . '/../pos_sync_central.php';
require_once __DIR__ . '/../pos_sync_configuracion.php';
require_once __DIR__ . '/../kardex_engine.php';

function syncAssert(bool $value, string $mensaje): void
{
    if (!$value) throw new RuntimeException($mensaje);
}

function syncTestDb(string $nombre): PDO
{
    return new PDO('mysql:unix_socket=' . getenv('SYNC_TEST_SOCKET') . ';dbname=' . $nombre . ';charset=utf8mb4','root','',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
    ]);
}

$origen = syncTestDb('sucursal_a');
$destino = syncTestDb('sucursal_b');
$central = syncTestDb('central');
$cfgCentral = ['empresa'=>1,'sucursales'=>[2=>['almacenes'=>[7]],3=>['almacenes'=>[9]]]];
$fase = $argv[1] ?? '';
$operacion = static function (int $sucursal, array $cuerpo) use ($central,$cfgCentral): array {
    if ($cuerpo['accion'] === 'confirmar') {
        return ['confirmados'=>pos_sync_central_confirmados($central,1,$sucursal,$cuerpo['eventos'])];
    }
    if ($cuerpo['accion'] === 'revisar') {
        pos_sync_informar_contacto($central,1,$sucursal,$cuerpo['cursor'],$cuerpo['pendientes_lan']);
        return pos_sync_revisar_central($central,1,$sucursal,$cuerpo['cursor'],$cuerpo['pendientes'],$cuerpo['confirmados_locales']);
    }
    $confirmados = [];
    foreach ($cuerpo['eventos'] as $evento) $confirmados[] = pos_sync_central_guardar($central,$cfgCentral,$sucursal,$evento);
    return compact('confirmados') + (isset($cuerpo['cursor'])
        ? pos_sync_central_publicaciones($central,1,$sucursal,$cuerpo['cursor'],$cuerpo['limite_descarga']) : []);
};

if ($fase === 'origen') {
    foreach ([$central,$origen,$destino] as $db) {
        syncAssert(!$db->query('SHOW TABLES')->fetchAll(), 'La base de pruebas debe estar vacía');
        pos_sync_instalar($db);
    }
    foreach ([7=>$origen,9=>$destino] as $alm=>$db) {
        $db->exec("CREATE TABLE almacenes (id INT PRIMARY KEY,id_empresa INT,id_sucursal INT,activo INT,nombre VARCHAR(100))");
        $db->exec("INSERT INTO almacenes VALUES (" . $alm . ",1," . ($alm === 7 ? 2 : 3) . ",1,'Principal')");
        $db->exec("CREATE TABLE productos (codigo VARCHAR(50) PRIMARY KEY,id_empresa INT,nombre VARCHAR(200),
            precio DECIMAL(12,2),costo DECIMAL(12,2),precio_mayorista DECIMAL(12,2),categoria VARCHAR(100),
            activo INT,es_pos INT,es_servicio INT,es_cocina INT,es_materia_prima INT,es_combo INT DEFAULT 0,
            es_elaborado INT DEFAULT 0,unidad_medida VARCHAR(20),codigo_barra_1 VARCHAR(64),codigo_barra_2 VARCHAR(64),
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
        $db->exec("CREATE TABLE productos_precios_sucursal (codigo_producto VARCHAR(50),id_sucursal INT,
            precio_costo DECIMAL(12,2),precio_venta DECIMAL(12,2),precio_mayorista DECIMAL(12,2),PRIMARY KEY (codigo_producto,id_sucursal))");
        $db->exec('CREATE TABLE kardex (id INT AUTO_INCREMENT PRIMARY KEY,id_producto VARCHAR(50),id_almacen INT,fecha DATETIME,
            tipo_movimiento VARCHAR(20),cantidad DECIMAL(12,3),saldo_anterior DECIMAL(12,3),saldo_actual DECIMAL(12,3),
            referencia VARCHAR(100),costo_unitario DECIMAL(12,2),id_sucursal INT,id_empresa INT,usuario VARCHAR(100))');
        $db->exec('CREATE TABLE stock_almacen (id_almacen INT,id_producto VARCHAR(50),cantidad DECIMAL(12,3),
            id_sucursal INT,ultima_actualizacion DATETIME,PRIMARY KEY (id_almacen,id_producto))');
    }
    $origen->exec("INSERT INTO productos (codigo,id_empresa,nombre,precio,costo,activo) VALUES ('AZ',1,'Azúcar',10,4,1)");
    $origen->exec('CREATE TABLE ventas_cabecera (id INT AUTO_INCREMENT PRIMARY KEY,id_empresa INT,id_sucursal INT,
        id_almacen INT,uuid_venta VARCHAR(80),fecha DATETIME,total DECIMAL(12,2))');
    $origen->exec('CREATE TABLE ventas_detalle (id INT AUTO_INCREMENT PRIMARY KEY,id_venta_cabecera INT,cantidad INT)');
    $origen->exec('CREATE TABLE ventas_pagos (id INT AUTO_INCREMENT PRIMARY KEY,id_venta_cabecera INT,monto DECIMAL(12,2))');
    $ke = new KardexEngine($origen);
    $ke->registrarMovimiento('AZ',7,2,'ENTRADA',10,'Inicial',4,'prueba','2026-01-01 09:00:00',1);
    pos_sync_operar($origen,function () use ($origen,$ke) {
        $origen->exec("INSERT INTO ventas_cabecera (id_empresa,id_sucursal,id_almacen,uuid_venta,fecha,total)
            VALUES (1,2,7,'ticket-a','2026-01-01 10:00:00',20)");
        $origen->exec('INSERT INTO ventas_detalle (id_venta_cabecera,cantidad) VALUES (1,2)');
        $origen->exec('INSERT INTO ventas_pagos (id_venta_cabecera,monto) VALUES (1,20)');
        $movs = [];
        $ke->registrarVenta('AZ',2,1,'prueba','2026-01-01 10:00:00',7,2,1,
            function (array $mov) use (&$movs) { $movs[] = $mov; });
        pos_sync_venta($origen,1,2,1,$movs);
    });
    syncAssert(count(pos_sync_lote($origen,1,2)) === 2,'La venta y su Kardex deben viajar juntos en un evento');
    $origen->beginTransaction();
    pos_sync_outbox($origen,1,2,'kardex',['id'=>100]);
    $origen->rollBack();
    syncAssert(count(pos_sync_lote($origen,1,2)) === 2,'La reversión de la transacción conserva la cola anterior');

    $sinEspera = static fn() => null;
    $offline = pos_sync_ejecutar($origen,pos_sync_config(),static function () { throw new PosSyncCorteRed('WAN caída'); },$sinEspera);
    syncAssert($offline['error'] !== null && $offline['reintentos'] === 2 && count(pos_sync_lote($origen,1,2)) === 2,'Caída WAN y reintentos acotados');
    $pendientes = array_keys(pos_sync_lote($origen,1,2));
    $parcial = false;
    $perdida = pos_sync_ejecutar($origen,pos_sync_config(),function (array $cuerpo) use ($operacion,&$parcial) {
        if ($cuerpo['accion'] === 'confirmar' && !$parcial) return $operacion(2,$cuerpo);
        if (!$parcial) {
            $cuerpo['eventos'] = array_slice($cuerpo['eventos'],0,1);
            $operacion(2,$cuerpo);
            $parcial = true;
        }
        throw new PosSyncCorteRed('Se cortó tras completar solo el primer evento');
    },$sinEspera);
    syncAssert($perdida['error'] !== null && count(pos_sync_lote($origen,1,2)) === 2,'Una confirmación perdida no vacía la cola');
    syncAssert((int)$central->query('SELECT COUNT(*) FROM pos_sync_recibos')->fetchColumn() === 1,'El central guardó una parte del lote');
    $llamadas = [];
    $corte = false;
    $ok = pos_sync_ejecutar($origen,pos_sync_config(),function (array $cuerpo) use ($operacion,&$llamadas,&$corte) {
        $llamadas[] = $cuerpo;
        $respuesta = $operacion(2,$cuerpo);
        if (!$corte && $cuerpo['accion'] === 'intercambiar') {
            $corte = true;
            throw new PosSyncCorteRed('Respuesta perdida después de aplicar el ticket');
        }
        return $respuesta;
    },$sinEspera);
    syncAssert($ok['error'] === null && !pos_sync_lote($origen,1,2),'El reintento reconoce todos los eventos');
    syncAssert($llamadas[0] === ['accion'=>'confirmar','eventos'=>$pendientes],'Tras reiniciar se consultan solo identificadores');
    syncAssert(array_column($llamadas[1]['eventos'],'evento') === [$pendientes[1]],'Se reenvía únicamente la parte faltante');
    syncAssert($llamadas[2] === ['accion'=>'confirmar','eventos'=>[$pendientes[1]]]
        && $llamadas[3]['eventos'] === [] && $llamadas[3]['limite_descarga'] < $llamadas[1]['limite_descarga'],
        'Se pierde la respuesta: confirma sin reenviar y reduce el tamaño del lote');
    syncAssert((int)$central->query('SELECT COUNT(*) FROM pos_sync_ventas')->fetchColumn() === 1,'Sin duplicados');
    syncAssert((float)$central->query('SELECT saldo FROM pos_sync_saldos')->fetchColumn() === 8.0,'Saldo central de la venta');
    pos_sync_central_guardar($central,$cfgCentral,2,['evento'=>str_repeat('c',32),'tipo'=>'kardex',
        'datos'=>['id'=>1,'id_almacen'=>7,'id_producto'=>'AZ','saldo_actual'=>'10.000']]);
    syncAssert((float)$central->query('SELECT saldo FROM pos_sync_saldos')->fetchColumn() === 8.0,'Un saldo atrasado no pisa al más reciente');
    try {
        pos_sync_central_guardar($central,$cfgCentral,3,['evento'=>str_repeat('d',32),'tipo'=>'kardex',
            'datos'=>['id'=>999,'id_almacen'=>7,'id_producto'=>'AZ','saldo_actual'=>'99.000']]);
        throw new RuntimeException('Una sucursal no puede enviar stock de otra');
    } catch (DomainException $e) {
        syncAssert((int)$central->query("SELECT COUNT(*) FROM pos_sync_recibos WHERE sucursal=3")->fetchColumn() === 0,
            'La recepción fuera de alcance debe revertirse');
    }

    $producto = $origen->query("SELECT * FROM productos WHERE codigo='AZ'")->fetch();
    pos_sync_operar($central,function () use ($central,$producto) {
        pos_sync_publicar($central,1,0,'catalogo',$producto);
        pos_sync_publicar($central,1,3,'precio',['codigo'=>'AZ','precio'=>['precio_costo'=>4,'precio_venta'=>12,'precio_mayorista'=>11]]);
        // Dos cambios para el mismo producto en una sola transacción deben llegar ambos.
        pos_sync_publicar($central,1,3,'precio',['codigo'=>'AZ','precio'=>['precio_costo'=>4,'precio_venta'=>13,'precio_mayorista'=>12]]);
    });
    pos_sync_operar($origen,fn()=>pos_sync_despachar($origen,1,2,[
        'referencia'=>str_repeat('a',32),'almacen_origen'=>7,'destino'=>3,'almacen_destino'=>9,'sku'=>'AZ','cantidad'=>'3.000',
        'csrf_token'=>'no-debe-sincronizarse'
    ],'prueba'));
    syncAssert((float)$origen->query('SELECT cantidad FROM stock_almacen')->fetchColumn() === 5.0,'Descuento al despachar');
    $ok = pos_sync_ejecutar($origen,pos_sync_config(),fn($p)=>$operacion(2,$p));
    syncAssert($ok['error'] === null,'Despacho enviado');
    syncAssert(!str_contains($central->query("SELECT datos FROM pos_sync_recibos WHERE tipo='despacho'")->fetchColumn(),'csrf_token'),
        'La sincronización no debe incluir tokens de formularios');
    syncAssert((float)$destino->query('SELECT COALESCE(SUM(cantidad),0) FROM stock_almacen')->fetchColumn() === 0.0,'En tránsito no aumenta stock');
} elseif ($fase === 'destino') {
    $cursores = [];
    $ok = pos_sync_ejecutar($destino,pos_sync_config(),function (array $cuerpo) use ($operacion,&$cursores) {
        $cursores[] = $cuerpo['cursor'];
        $respuesta = $operacion(3,$cuerpo);
        if (count($cursores) === 1) throw new PosSyncCorteRed('Descarga truncada');
        return $respuesta;
    },static fn()=>null);
    syncAssert($ok['error'] === null && $ok['recibidos'] === 4,'Descarga ordenada por secuencia');
    syncAssert($cursores === [0,0],'Una descarga interrumpida mantiene el último cursor confirmado');
    syncAssert((float)$destino->query('SELECT precio_venta FROM productos_precios_sucursal')->fetchColumn() === 13.0,'Último precio publicado');
    syncAssert((float)$destino->query('SELECT COALESCE(SUM(cantidad),0) FROM stock_almacen')->fetchColumn() === 0.0,'Descargar aviso no afecta stock');
    for ($i = 0; $i < 2; $i++) {
        pos_sync_operar($destino,fn()=>pos_sync_recibir_traslado($destino,1,3,str_repeat('a',32),'prueba'));
    }
    syncAssert((float)$destino->query('SELECT cantidad FROM stock_almacen')->fetchColumn() === 3.0,'Recepción no duplica el stock');
    $ok = pos_sync_ejecutar($destino,pos_sync_config(),fn($p)=>$operacion(3,$p));
    syncAssert($ok['error'] === null && $ok['enviados'] === 2,'La recepción y su movimiento se confirmaron');
    syncAssert((float)$central->query('SELECT saldo FROM pos_sync_saldos WHERE sucursal=3')->fetchColumn() === 3.0,'Saldo remoto por almacén');
    $cursor = (int)$destino->query('SELECT cursor_remoto FROM pos_sync_estado')->fetchColumn();
    pos_sync_operar($central,fn()=>pos_sync_publicar($central,1,3,'precio',['codigo'=>'FALTANTE','precio'=>null]));
    $fallo = pos_sync_ejecutar($destino,pos_sync_config(),fn($p)=>$operacion(3,$p));
    syncAssert($fallo['error'] !== null && (int)$destino->query('SELECT cursor_remoto FROM pos_sync_estado')->fetchColumn() === $cursor,
        'Una publicación inválida no debe mover el cursor');
} elseif ($fase === 'confirmacion') {
    $ok = pos_sync_ejecutar($origen,pos_sync_config(),fn($p)=>$operacion(2,$p));
    syncAssert($ok['error'] === null && $ok['recibidos'] === 1,'Confirmación vuelve al origen');
    syncAssert((bool)$origen->query('SELECT recibido FROM pos_sync_traslados')->fetchColumn(),'Traslado cerrado en origen');
    $faltante = $origen->query("SELECT evento FROM pos_sync_envios WHERE tipo='kardex' ORDER BY id LIMIT 1")->fetchColumn();
    $central->prepare('DELETE FROM pos_sync_recibos WHERE empresa=1 AND sucursal=2 AND evento=?')->execute([$faltante]);
    $revision = pos_sync_revisar_lan($origen,pos_sync_config(),fn($p)=>$operacion(2,$p));
    syncAssert($revision['ausentes_en_central'] === [$faltante] && $revision['descarga'] === [],'La revisión detecta el recibo ausente');
    syncAssert(!pos_sync_lote($origen,1,2),'La revisión no modifica la cola');
    $fallida = pos_sync_revisar_lan($origen,pos_sync_config(),static function () { throw new PosSyncCorteRed('Sin WAN'); });
    syncAssert($fallida['descarga'] === null && $fallida['error'] !== null,'Sin WAN no se informa erróneamente cero descargas');
    pos_sync_revisar_lan($origen,pos_sync_config(),fn($p)=>$operacion(2,$p));
    $recuperados = pos_sync_operar($origen,static function () use ($origen) {
        $n = pos_sync_recuperar_muestra($origen,1,2);
        pos_sync_solicitar($origen,1,2);
        return $n;
    });
    pos_sync_solicitar($origen,1,2);
    $control = pos_sync_control($origen,1,2);
    syncAssert($recuperados === 1 && array_keys(pos_sync_lote($origen,1,2)) === [$faltante],'Se reencola el mismo identificador');
    syncAssert((int)$control['solicitud'] === 1,'Dos clics coalescen en la misma solicitud');
    syncAssert(pos_sync_debe_ejecutar(['edad_intento'=>2,'ciclo_completo'=>1],$control),'La solicitud evita esperar el ciclo horario');
    $ok = pos_sync_ejecutar($origen,pos_sync_config(),fn($p)=>$operacion(2,$p));
    pos_sync_atender($origen,1,2,(int)$control['solicitud']);
    $control = pos_sync_control($origen,1,2);
    syncAssert($ok['enviados'] === 1 && (int)$control['atendida'] === 1 && !pos_sync_debe_ejecutar(['edad_intento'=>2,'ciclo_completo'=>1],$control),
        'El ciclo recupera el original y marca atendida la solicitud');
    syncAssert(!pos_sync_debe_ejecutar(['edad_intento'=>60,'ciclo_completo'=>0],$control)
        && pos_sync_debe_ejecutar(['edad_intento'=>301,'ciclo_completo'=>0],$control),'Los reintentos automáticos esperan cinco minutos');
    $central->exec('CREATE TABLE productos LIKE sucursal_a.productos');
    $central->exec('CREATE TABLE productos_precios_sucursal LIKE sucursal_a.productos_precios_sucursal');
    $origen->exec("INSERT INTO productos (codigo,id_empresa,nombre,precio,costo,activo) VALUES ('NUEVO',1,'Nuevo de LAN',15,4,1)");
    $central->exec("INSERT INTO productos (codigo,id_empresa,nombre,precio,costo,activo) VALUES ('AZ',1,'Nombre del maestro',20,4,1)");
    $origen->exec("INSERT INTO productos_precios_sucursal VALUES ('NUEVO',2,4,16,14)");
    $origen->exec("CREATE TABLE caja_sesiones (id INT PRIMARY KEY,id_empresa INT,id_sucursal INT,id_almacen INT,
        nombre_cajero VARCHAR(100),fecha_apertura DATETIME,fecha_cierre DATETIME,fecha_contable DATE,
        monto_inicial DECIMAL(12,2),monto_final_sistema DECIMAL(12,2),monto_final_real DECIMAL(12,2),
        diferencia DECIMAL(12,2),nota TEXT,estado VARCHAR(20))");
    $origen->exec("INSERT INTO caja_sesiones VALUES (1,1,2,7,'Cajera',NOW(),NOW(),CURDATE(),10,30,31,1,'Cierre','CERRADA'),
        (2,1,2,7,'Otra',NOW(),NULL,CURDATE(),10,0,0,0,'Abierta','ABIERTA')");
    $origen->exec("INSERT INTO ventas_cabecera (id_empresa,id_sucursal,id_almacen,uuid_venta,fecha,total)
        VALUES (1,2,7,'estadistica-a',NOW(),15),(1,2,7,'estadistica-dev',NOW(),-5)");
    $origen->exec("ALTER TABLE ventas_pagos ADD metodo_pago VARCHAR(50) DEFAULT 'Efectivo'");
    $origen->exec("INSERT INTO ventas_pagos (id_venta_cabecera,monto) VALUES (2,15)");
    mkdir(PRODUCT_IMAGE_PIPELINE_DIR,0755,true);
    $bloquePng = static fn($tipo,$bytes) => pack('N',strlen($bytes)) . $tipo . $bytes . pack('N',crc32($tipo . $bytes));
    $pixeles = '';
    for ($fila = 0; $fila < 256; $fila++) $pixeles .= "\0" . random_bytes(256 * 3);
    $png = "\x89PNG\r\n\x1a\n" . $bloquePng('IHDR',pack('NNCCCCC',256,256,8,2,0,0,0))
        . $bloquePng('IDAT',gzcompress($pixeles)) . $bloquePng('IEND','');
    file_put_contents(PRODUCT_IMAGE_PIPELINE_DIR . 'NUEVO.png',$png);
    file_put_contents(PRODUCT_IMAGE_PIPELINE_DIR . 'NUEVO_extra1.png',$png);
    $cfg = pos_sync_config();
    $avisos = [];
    pos_sync_recoger_aportes($origen,$cfg,$avisos);
    syncAssert((int)$origen->query('SELECT COUNT(*) FROM pos_sync_envios WHERE confirmado IS NULL')->fetchColumn() === 0,
        'Las opciones empiezan desactivadas');
    $cfg['subidas'] = array_fill_keys(array_keys(pos_sync_opciones_subida()),true);
    pos_sync_recoger_aportes($origen,$cfg,$avisos);
    syncAssert(!$avisos && !pos_sync_lote($origen,1,2),'Los aportes pendientes quedan pausados al desmarcar opciones');
    $corteFoto = false;
    $ok = pos_sync_ejecutar($origen,$cfg,function (array $p) use ($operacion,&$corteFoto) {
        if (!$corteFoto && $p['accion'] === 'intercambiar' && in_array('imagen_parte',array_column($p['eventos'],'tipo'),true)) {
            $first = array_search('imagen_parte',array_column($p['eventos'],'tipo'),true);
            $p['eventos'] = array_slice($p['eventos'],0,$first+1);
            $operacion(2,$p);
            $corteFoto = true;
            throw new PosSyncCorteRed('Corte durante la foto');
        }
        return $operacion(2,$p);
    },static fn()=>null);
    syncAssert($ok['error'] === null && $corteFoto && (int)$ok['reintentos'] === 1,'La foto continúa por bloques tras el corte');
    syncAssert($central->query("SELECT nombre FROM productos WHERE codigo='NUEVO'")->fetchColumn() === 'Nuevo de LAN','Alta sin colisión');
    syncAssert($central->query("SELECT nombre FROM productos WHERE codigo='AZ'")->fetchColumn() === 'Nombre del maestro','El catálogo en conflicto no se pisa');
    syncAssert((float)$central->query("SELECT precio_venta FROM productos_precios_sucursal WHERE codigo_producto='NUEVO'")->fetchColumn() === 16.0,
        'El precio específico llega a su sucursal');
    syncAssert((int)$central->query("SELECT COUNT(*) FROM pos_sync_aportes WHERE tipo='cierre_lan'")->fetchColumn() === 1,
        'Se respalda el cierre y queda fuera el turno abierto');
    $stats = json_decode($central->query("SELECT datos FROM pos_sync_aportes WHERE tipo='estadistica_lan' ORDER BY referencia DESC LIMIT 1")->fetchColumn(),true);
    syncAssert((int)$stats['tickets'] === 2 && (float)$stats['neto'] === 10.0 && (float)$stats['pagos'][0]['importe'] === 15.0,
        'Estadísticas incluyen ventas, devoluciones y pagos');
    $huella = hash('sha256',$png);
    syncAssert($central->query("SELECT contenido FROM pos_sync_imagenes WHERE huella='$huella'")->fetchColumn() === $png,'Foto íntegra en el máster');
    syncAssert((int)$origen->query("SELECT COUNT(*) FROM pos_sync_envios WHERE tipo='imagen_parte'")->fetchColumn()
        === (int)ceil(strlen($png)/POS_SYNC_TAMANO_PARTE),'Fotos idénticas se envían una sola vez');
    pos_sync_operar($central,static fn()=>pos_sync_resolver_aporte($central,1,2,'imagen_lan','NUEVO',1,true));
    pos_sync_operar($central,static fn()=>pos_sync_resolver_aporte($central,1,2,'imagen_lan','NUEVO:extra1',1,true));
    syncAssert(file_get_contents(PRODUCT_IMAGE_PIPELINE_DIR . 'sync-aprobadas/NUEVO.img') === $png,'La foto queda disponible tras aprobar');
    syncAssert(file_get_contents(PRODUCT_IMAGE_PIPELINE_DIR . 'sync-aprobadas/NUEVO_extra1.img') === $png,'La foto secundaria se publica en su ranura');
    $origen->exec("UPDATE productos_precios_sucursal SET precio_venta=17 WHERE id_sucursal=2 AND codigo_producto='NUEVO'");
    $central->exec("UPDATE productos_precios_sucursal SET precio_venta=19 WHERE id_sucursal=2 AND codigo_producto='NUEVO'");
    $ciclo = pos_sync_ejecutar($origen,$cfg,fn($p)=>$operacion(2,$p));
    syncAssert($ciclo['error'] === null && (float)$central->query("SELECT precio_venta FROM productos_precios_sucursal WHERE codigo_producto='NUEVO'")->fetchColumn() === 19.0,
        'La escritura concurrente de precio se conserva en el máster');
    syncAssert($central->query("SELECT estado FROM pos_sync_aportes WHERE tipo='precio_lan' AND referencia='NUEVO'")->fetchColumn() === 'revision',
        'El cambio concurrente queda en revisión');
} elseif ($fase === 'central') {
    $url = 'https://central.example/pos_sync_api.php';
    pos_sync_guardar_configuracion($central,1,0,['accion'=>'configurar','rol'=>'central','nombre'=>'Central de prueba','url_central'=>$url]);
    $autorizada = pos_sync_guardar_configuracion($central,1,0,['accion'=>'autorizar_sucursal','sucursal_sync'=>'2',
        'nombre_sucursal'=>'Caja local','almacenes_sync'=>'7']);
    $cfgNueva = pos_sync_config(syncTestDb('central'));
    syncAssert(strlen($autorizada['credencial']) === 64 && !str_contains(pos_sync_json($cfgNueva),$autorizada['credencial']),
        'El central guarda solo la huella de la clave');
    putenv('PALWEB_SYNC_CONFIG=' . getenv('PALWEB_SYNC_CONFIG') . '.sin-fichero');
    pos_sync_guardar_configuracion($origen,1,2,['accion'=>'configurar','rol'=>'lan','nombre'=>'LAN de prueba',
        'url_central'=>$url,'clave'=>$autorizada['credencial'],'destinos'=>'3: 9']);
    $cfgLan = pos_sync_config(syncTestDb('sucursal_a'));
    syncAssert($cfgLan['url_central'] === $url && $cfgLan['destinos'][3] === [9],'El panel configura el origen LAN y su destino');
    pos_sync_guardar_configuracion($origen,1,2,['accion'=>'configurar','rol'=>'lan','nombre'=>'LAN de prueba',
        'url_central'=>$url,'clave'=>'','destinos'=>'3: 9']);
    syncAssert(pos_sync_config(syncTestDb('sucursal_a'))['clave'] === $autorizada['credencial'],'Dejar la clave vacía conserva la guardada');
    pos_sync_guardar_configuracion($origen,1,2,['accion'=>'configurar_subidas','subidas'=>['cierre_lan','imagen_lan','users']]);
    syncAssert(pos_sync_config(syncTestDb('sucursal_a'))['subidas'] === ['imagen_lan'=>true,'cierre_lan'=>true],
        'El Dashboard solo guarda las categorías permitidas y seleccionadas');
}

$_SESSION = ['admin_logged_in'=>true];
$EMP_ID = 1;
$SUC_ID = (int)(pos_sync_config()['sucursal'] ?? 0);
$pdo = $fase === 'central' ? syncTestDb('central') : ($fase === 'destino' ? $destino : $origen);
$syncToken = 'token-de-prueba';
$syncFlash = null;
if ($fase === 'central') $_GET['revisar_sync'] = '1';
ob_start();
require __DIR__ . '/../dashboard_sincronizacion.php';
$html = ob_get_clean();
syncAssert(str_contains($html,$fase === 'central' ? 'ticket-a' : 'Eventos pendientes'),'Sección Dashboard renderizada');
syncAssert(str_contains($html,$fase === 'central' ? 'Revisar pendientes por sucursal' : 'Sincronizar ahora'),'Controles de revisión renderizados');
if ($fase === 'destino') syncAssert(str_contains($html,'Publicación 6'),'El error de descarga aparece en el Dashboard');
echo "Sincronización de prueba completada: $fase.\n";
