<?php
require_once __DIR__ . '/../pos_ai_helpers.php';
require_once __DIR__ . '/../pos_ai_data.php';
function ai_assert(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function ai_reject(callable $fn, string $message): void {
    try { $fn(); } catch (InvalidArgumentException | RuntimeException $e) { return; }
    throw new RuntimeException($message);
}
ai_assert(pos_ai_dates(['fecha_inicio'=>'2026-12-01','fecha_fin'=>'2026-12-31'])===['2026-12-01','2026-12-31'],'Rango mensual válido');
foreach ([['2026-02-29','2026-03-01'],['2026-12-27','2026-12-26'],['2026-11-01','2026-12-31'],['2026-12-01 OR 1=1','2026-12-02']] as [$a,$b]) {
    ai_reject(fn()=>pos_ai_dates(['fecha_inicio'=>$a,'fecha_fin'=>$b]),'Se aceptó un período inválido');
}
ai_assert(pos_ai_search(['buscar'=>null])==='','Búsqueda opcional');
ai_reject(fn()=>pos_ai_search(['buscar'=>str_repeat('a',81)]),'Búsqueda sin límite');
ai_assert(pos_ai_response_text(['output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'Respuesta segura']]]]])==='Respuesta segura','Extracción de texto');
foreach (pos_ai_tools() as $tool) ai_assert($tool['strict'] && !$tool['parameters']['additionalProperties'],'Esquema de herramientas abierto');
echo "OK: fechas, límites de entrada y contrato de herramientas.\n";
if (!in_array('--db',$argv,true)) exit;
require_once __DIR__ . '/../db.php';
date_default_timezone_set('America/Havana');
// Solo tablas temporales de esta conexión. Nunca modificar registros reales.
$tables = [
    'ventas_cabecera'=>"id INT PRIMARY KEY,total DECIMAL(12,2),fecha DATETIME,metodo_pago VARCHAR(50),tipo_servicio VARCHAR(50),estado_pago VARCHAR(20),cliente_nombre VARCHAR(100),id_sesion_caja INT,id_caja INT,id_empresa INT,id_sucursal INT,id_almacen INT",
    'ventas_detalle'=>"id INT PRIMARY KEY,id_venta_cabecera INT,id_producto VARCHAR(50),nombre_producto VARCHAR(200),cantidad DECIMAL(12,4),precio DECIMAL(12,2),costo_unitario DECIMAL(12,2) NULL",
    'productos'=>"codigo VARCHAR(50) PRIMARY KEY,nombre VARCHAR(200),categoria VARCHAR(100),costo DECIMAL(12,2) NULL,precio DECIMAL(12,2),es_elaborado INT,id_empresa INT,activo INT,stock_minimo DECIMAL(12,2)",
    'caja_sesiones'=>"id INT PRIMARY KEY,fecha_contable DATE NULL",
    'ventas_pagos'=>"id_venta_cabecera INT,metodo_pago VARCHAR(50),monto DECIMAL(12,2)",
    'stock_almacen'=>"id_producto VARCHAR(50),id_almacen INT,cantidad DECIMAL(12,2)",
    'productos_precios_sucursal'=>"codigo_producto VARCHAR(50),id_sucursal INT,precio_costo DECIMAL(12,2),precio_venta DECIMAL(12,2)",
    'pos_ai_config'=>"id_empresa INT PRIMARY KEY,habilitado INT,modelo VARCHAR(100),limite_tokens INT,clave_cifrada TEXT NULL,actualizado DATETIME DEFAULT CURRENT_TIMESTAMP",
    'pos_ai_consumo'=>"id BIGINT AUTO_INCREMENT PRIMARY KEY,id_empresa INT,id_sucursal INT,id_usuario INT,creado DATETIME DEFAULT CURRENT_TIMESTAMP,tokens INT,estado VARCHAR(20) DEFAULT 'reservado'",
];
foreach ($tables as $table=>$columns) $pdo->exec("CREATE TEMPORARY TABLE $table ($columns) ENGINE=InnoDB");
pos_ai_automation_schema($pdo,true);
$pdo->exec("INSERT INTO productos VALUES ('A','Maicena','BODEGON',1200,1200,0,1,1,2),('B','Cerveza','BEBIDAS',640,750,0,1,1,3),('C','Sin costo','OTROS',NULL,300,0,1,1,0)");
$pdo->exec("INSERT INTO caja_sesiones VALUES (101,'2026-12-27'),(102,'2026-12-26'),(103,'2026-12-25')");
$insert=$pdo->prepare('INSERT INTO ventas_cabecera VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
foreach ([
    [1,2200,'2026-12-28 00:15:00','Efectivo','mostrador','confirmado','PERSONA PRIVADA',101,101,1,6,7],
    [2,750,'2026-12-27 12:00:00','Tarjeta','mostrador','confirmado','PRIVADO',101,101,1,6,7],
    [3,5000,'2026-12-27 12:01:00','Efectivo','reserva','pendiente','PRIVADO',101,101,1,6,7],
    [4,9000,'2026-12-27 12:02:00','Efectivo','mostrador','confirmado','PRIVADO',101,101,1,5,7],
    [5,9000,'2026-12-27 12:03:00','Efectivo','mostrador','confirmado','PRIVADO',101,101,1,6,8],
    [6,9000,'2026-12-27 12:04:00','Efectivo','mostrador','confirmado','PRIVADO',101,101,2,6,7],
    [7,-750,'2026-12-27 12:05:00','Efectivo','mostrador','confirmado','PRIVADO',101,101,1,6,7],
    [8,1000,'2026-12-26 12:00:00','Efectivo','mostrador','confirmado','PRIVADO',102,102,1,6,7],
    [9,300,'2026-12-25 12:00:00','Efectivo','mostrador','confirmado','PRIVADO',103,103,1,6,7],
] as $r) $insert->execute($r);
$pdo->exec("INSERT INTO ventas_detalle VALUES (1,1,'A','Maicena',1,2200,1200),(2,2,'B','Cerveza',1,750,640),(3,3,'A','Maicena',1,5000,1200),(4,4,'A','Maicena',1,9000,1200),(5,5,'A','Maicena',1,9000,1200),(6,6,'A','Maicena',1,9000,1200),(7,7,'B','Cerveza',-1,750,640),(8,8,'A','Maicena',1,1000,1400),(9,9,'C','Sin costo',1,300,NULL)");
$pdo->exec("INSERT INTO stock_almacen VALUES ('A',7,1),('B',7,10),('A',8,500)");
$ctx=['id_empresa'=>1,'id_sucursal'=>6,'id_almacen'=>7,'id_usuario'=>99];
$dates=['fecha_inicio'=>'2026-12-27','fecha_fin'=>'2026-12-27'];
$summary=pos_ai_query($pdo,$ctx,'resumen_periodo',$dates);
ai_assert($summary['ventas']['total']===2200.0 && $summary['ventas']['ganancia_bruta']===1000.0,'Aislamiento/fecha contable/ganancia incorrectos');
ai_assert($summary['ventas']['gastos_casa']['valor']===750.0 && $summary['ventas']['devoluciones']['valor']===750.0,'Gastos o devolución incorrectos');
$expenses=pos_ai_query($pdo,$ctx,'gastos_casa',$dates);
ai_assert($expenses['importe']===750.0 && $expenses['margen']===110.0 && $expenses['tickets']===1,'Gastos incluidos indebidamente');
$comparison=pos_ai_query($pdo,$ctx,'comparar_periodos',$dates+['fecha_inicio_comparacion'=>'2026-12-26','fecha_fin_comparacion'=>'2026-12-26']);
ai_assert($comparison['diferencia_ganancia']===1400.0,'Comparación incorrecta');
$alerts=pos_ai_query($pdo,$ctx,'revisar_productos',$dates+['buscar'=>'Maicena']);
ai_assert(count($alerts['detalle'])===1 && $alerts['detalle'][0]['ticket']===1,'Alertas fuera de contexto');
$missing=pos_ai_query($pdo,$ctx,'resumen_periodo',['fecha_inicio'=>'2026-12-25','fecha_fin'=>'2026-12-25']);
ai_assert((int)$missing['control_costos']['costos_faltantes']===1,'No se informó costo faltante');
$inventory=pos_ai_query($pdo,$ctx,'inventario_actual',['buscar'=>null]);
ai_assert(count($inventory['productos'])===2 && (float)$inventory['productos'][0]['cantidad']===1.0,'Inventario de otro almacén');
$ticket=pos_ai_query($pdo,$ctx,'consultar_ticket',['id_ticket'=>1]);
ai_assert(!str_contains(json_encode($ticket),'PRIVADA'),'Datos personales en el contexto de IA');
ai_reject(fn()=>pos_ai_query($pdo,$ctx,'consultar_ticket',['id_ticket'=>4]),'Acceso a otra sucursal');
ai_reject(fn()=>pos_ai_query($pdo,$ctx,'consultar_ticket',['id_ticket'=>6]),'Acceso a otra empresa');
ai_reject(fn()=>pos_ai_query($pdo,$ctx,'ejecutar_sql',['sql'=>'DELETE FROM productos']),'Consulta no autorizada');
ai_reject(fn()=>pos_ai_query($pdo,$ctx,'resumen_periodo',$dates+['id_empresa'=>2]),'Contexto manipulado');
echo "OK: ganancias, exclusión de gastos, devoluciones, fecha contable, alertas y aislamiento por empresa/sucursal/almacén.\n";

$previous=getenv('OPENAI_API_KEY'); putenv('OPENAI_API_KEY');
try {
    $encrypted=pos_ai_encrypt_key('sk-prueba-sin-acceso-real-123456789');
    ai_assert(!str_contains($encrypted,'sk-prueba'),'Clave sin cifrar');
    ai_assert(pos_ai_api_key(['clave_cifrada'=>$encrypted])==='sk-prueba-sin-acceso-real-123456789','Cifrado no reversible');
    pos_ai_save_settings($pdo,1,['modelo'=>'gpt-6.1-terra','limite_tokens'=>200000,'clave'=>'sk-prueba-sin-acceso-real-123456789','habilitado'=>true]);
    $public=pos_ai_public_settings($pdo,1);
    ai_assert($public['clave_configurada'] && !str_contains(json_encode($public),'sk-prueba'),'Filtración de clave');
    $disabled=pos_ai_settings($pdo,1); $disabled['habilitado']=0; $disabled['clave_cifrada']='clave-no-valida';
    $disabledCalls=0;
    try {
        pos_ai_chat($pdo,$ctx,$disabled,$dates+['pregunta'=>'No enviar'],function() use (&$disabledCalls) { $disabledCalls++; throw new RuntimeException('No debe llamar al proveedor.'); });
        throw new RuntimeException('Permitió consultar con IA desactivada.');
    } catch (RuntimeException $e) { ai_assert(str_contains($e->getMessage(),'desactivada'),'Intentó descifrar la clave antes de comprobar la activación'); }
    ai_assert($disabledCalls===0 && pos_ai_usage($pdo,1)===0,'La IA desactivada llamó al proveedor o reservó cuota');
    $calls=0;
    $transport=function($payload,$key,$timeout) use (&$calls) {
        $calls++;
        ai_assert($payload['store']===false && $timeout<=25,'Parámetros de transporte incorrectos');
        if ($calls===1) return ['status'=>'completed','usage'=>['total_tokens'=>100],'output'=>[['type'=>'function_call','call_id'=>'call_test','name'=>'resumen_periodo','arguments'=>'{"fecha_inicio":"2026-12-27","fecha_fin":"2026-12-27"}']]];
        ai_assert(str_contains(json_encode($payload['input']),'ganancia_bruta'),'No se devolvieron resultados de herramienta');
        ai_assert(!str_contains(json_encode($payload),'PERSONA PRIVADA'),'Se enviaron datos personales');
        return ['status'=>'completed','usage'=>['total_tokens'=>120],'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'Ganancia bruta: $1.000. Gastos excluidos.']]]]];
    };
    $result=pos_ai_chat($pdo,$ctx,pos_ai_settings($pdo,1),$dates+['pregunta'=>'Revisa la ganancia'],$transport);
    ai_assert($calls===2 && $result['tokens']===220 && count($result['fuentes'])===1,'Ciclo de herramientas incorrecto');
    ai_assert(pos_ai_usage($pdo,1)===220,'Cuota sin reconciliar');
    $pdo->exec('UPDATE pos_ai_config SET limite_tokens=10000 WHERE id_empresa=1');
    ai_reject(fn()=>pos_ai_reserve($pdo,$ctx,11000),'No se aplicó cuota mensual');
    ai_assert(pos_ai_usage($pdo,1)===220,'Reserva fallida consumió cuota');
    $pdo->exec('UPDATE pos_ai_config SET limite_tokens=200000 WHERE id_empresa=1');
    ai_reject(fn()=>pos_ai_chat($pdo,$ctx,pos_ai_settings($pdo,1),$dates+['pregunta'=>'Prueba'],function(){throw new RuntimeException('Sin conexión');}),'Fallo de red no controlado');
    ai_assert(pos_ai_usage($pdo,1)>220,'No se conservó reserva ante incertidumbre del proveedor');
    echo "OK: clave cifrada, respuesta con herramientas simulada, conciliación de tokens, cuota y fallos de red. Sin llamadas externas.\n";
} finally { if ($previous===false) putenv('OPENAI_API_KEY'); else putenv('OPENAI_API_KEY='.$previous); }
