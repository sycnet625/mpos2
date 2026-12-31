<?php
declare(strict_types=1);
// Todas las tablas son temporales de esta conexión; no toca reservas ni existencias reales.
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../reservas_movil_entrega.php';
$pdo->exec("CREATE TEMPORARY TABLE ventas_cabecera (id INT PRIMARY KEY, id_empresa INT, id_sucursal INT, id_almacen INT, tipo_servicio VARCHAR(20), canal_origen VARCHAR(30), estado_reserva VARCHAR(20), sincronizado INT) ENGINE=InnoDB");
$pdo->exec('CREATE TEMPORARY TABLE ventas_detalle (id_venta_cabecera INT, id_producto VARCHAR(30), cantidad DECIMAL(12,2)) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE productos (codigo VARCHAR(30), id_empresa INT, activo INT, es_servicio INT, costo DECIMAL(12,2), precio DECIMAL(12,2), PRIMARY KEY(codigo,id_empresa)) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE almacenes (id INT PRIMARY KEY, id_sucursal INT) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE kardex (id INT AUTO_INCREMENT PRIMARY KEY, id_producto VARCHAR(30), id_almacen INT, fecha DATETIME, tipo_movimiento VARCHAR(20), cantidad DECIMAL(12,2), saldo_anterior DECIMAL(12,2), saldo_actual DECIMAL(12,2), referencia VARCHAR(100), costo_unitario DECIMAL(12,2), id_sucursal INT, id_empresa INT, usuario VARCHAR(100)) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE stock_almacen (id_almacen INT, id_producto VARCHAR(30), cantidad DECIMAL(12,2), id_sucursal INT, ultima_actualizacion DATETIME, PRIMARY KEY(id_almacen,id_producto)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO ventas_cabecera VALUES (1,10,6,7,'reserva','POS','CONFIRMADO',1),(2,10,6,7,'reserva','POS','CANCELADO',1),(3,10,6,7,'reserva','POS','PENDIENTE',1)");
$pdo->exec("INSERT INTO productos VALUES ('P1',10,1,0,50,100),('P1',11,1,0,999,999),('S1',10,1,1,0,100)");
$pdo->exec("INSERT INTO ventas_detalle VALUES (1,'P1',2),(1,'S1',1),(3,'P1',1),(3,'INEXISTENTE',1)");
$pdo->exec('INSERT INTO almacenes VALUES (7,6)');
$pdo->exec("INSERT INTO kardex (id_producto,id_almacen,id_sucursal,id_empresa,saldo_actual) VALUES ('P1',7,6,10,10)");
$pdo->exec("INSERT INTO stock_almacen VALUES (7,'P1',10,6,NOW())");
function verify_delivery(bool $condition, string $label): void { if (!$condition) throw new RuntimeException($label); }
function reject_delivery(callable $fn): void { try { $fn(); } catch (RuntimeException $e) { return; } throw new RuntimeException('Debía rechazar la entrega.'); }
reject_delivery(fn()=>reservas_movil_entregar($pdo,1,11,6,7,'CONFIRMADO','prueba'));
reject_delivery(fn()=>reservas_movil_entregar($pdo,1,10,8,7,'CONFIRMADO','prueba'));
reject_delivery(fn()=>reservas_movil_entregar($pdo,1,10,6,7,'PENDIENTE','prueba'));
reject_delivery(fn()=>reservas_movil_entregar($pdo,2,10,6,7,'CANCELADO','prueba'));
reservas_movil_entregar($pdo,1,10,6,7,'CONFIRMADO','prueba');
verify_delivery($pdo->query('SELECT estado_reserva FROM ventas_cabecera WHERE id=1')->fetchColumn()==='ENTREGADO','Estado incorrecto.');
verify_delivery((float)$pdo->query('SELECT cantidad FROM stock_almacen')->fetchColumn()===8.0,'Existencia incorrecta.');
verify_delivery((int)$pdo->query('SELECT COUNT(*) FROM kardex')->fetchColumn()===2,'Servicio descontado del inventario.');
verify_delivery((float)$pdo->query('SELECT costo_unitario FROM kardex ORDER BY id DESC LIMIT 1')->fetchColumn()===50.0,'Costo de otra empresa.');
reservas_movil_entregar($pdo,1,10,6,7,'CONFIRMADO','prueba');
verify_delivery((int)$pdo->query('SELECT COUNT(*) FROM kardex')->fetchColumn()===2,'Entrega repetida descontó de nuevo.');
reject_delivery(fn()=>reservas_movil_entregar($pdo,3,10,6,7,'PENDIENTE','prueba'));
verify_delivery($pdo->query('SELECT estado_reserva FROM ventas_cabecera WHERE id=3')->fetchColumn()==='PENDIENTE','Entrega parcial no revertida.');
verify_delivery((float)$pdo->query('SELECT cantidad FROM stock_almacen')->fetchColumn()===8.0,'Inventario parcial no revertido.');
verify_delivery((int)$pdo->query('SELECT COUNT(*) FROM kardex')->fetchColumn()===2,'Kardex parcial no revertido.');
echo "OK: entrega e inventario atómicos, repetición sin duplicados, servicios, empresa/sucursal, canceladas y reversión ante errores.\n";
