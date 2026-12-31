<?php
declare(strict_types=1);
require_once __DIR__.'/../reservas_movil_notificaciones.php';
function avisos_check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$input=['terminal_id'=>'12345678-1234-1234-1234-123456789abc','nombre'=>'Prueba Android','activa'=>true,'eventos'=>['purchase_new']];
foreach ([['terminal_id'=>'x'],['eventos'=>['a\' OR 1=1']],['eventos'=>'todos'],['activa'=>'false'],['cursor'=>-1],['cursor'=>'3'],['eventos'=>[null]]] as $bad) {
    try { rm_notificaciones_validar(array_merge($input,$bad)); throw new RuntimeException('Se aceptó una entrada inválida.'); }
    catch (InvalidArgumentException $expected) {}
}
echo "Validación de terminal, eventos y cursor: OK.\n";
if (!in_array('--db',$argv,true)) exit;
require_once __DIR__.'/../db.php';
// Tablas temporales que ocultan las reales; no se cambia el historial ni se envían notificaciones.
$pdo->exec('CREATE TEMPORARY TABLE push_notifications (id INT AUTO_INCREMENT PRIMARY KEY,tipo VARCHAR(30),event_key VARCHAR(80),titulo VARCHAR(200),cuerpo TEXT,url VARCHAR(500),leida TINYINT DEFAULT 0,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,id_empresa INT,id_sucursal INT) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE reservas_movil_suscripciones (id BIGINT AUTO_INCREMENT PRIMARY KEY,id_empresa INT,id_sucursal INT,usuario_id INT,terminal_id CHAR(36),nombre VARCHAR(150),activa TINYINT,eventos TEXT,desde_id BIGINT,ultima_consulta DATETIME,UNIQUE KEY(id_empresa,id_sucursal,usuario_id,terminal_id)) ENGINE=InnoDB');
$insert=$pdo->prepare('INSERT INTO push_notifications (tipo,event_key,titulo,cuerpo,url,id_empresa,id_sucursal) VALUES (?,?,?,?,?,?,?)');
$add=static function(string $key,int $empresa=10,int $sucursal=6,string $tipo='operador') use ($insert,$pdo): int {
    $insert->execute([$tipo,$key,'Prueba','Contenido','/pos.php',$empresa,$sucursal]); return (int)$pdo->lastInsertId();
};
$send=static fn(array $data): array=>rm_notificaciones_consultar($pdo,10,6,3,$data);
$old=$add('purchase_new'); $first=$send($input);
avisos_check($first['notificaciones']===[] && $first['cursor']===$old,'La inscripción anunció el historial.');
$secondDevice=array_merge($input,['terminal_id'=>'87654321-4321-4321-4321-cba987654321']);
$second=$send($secondDevice);
$sale=$add('purchase_new'); $kitchen=$add('kitchen_new_ticket',10,6,'cocina');
$add('purchase_new',11); $add('purchase_new',10,7);
$data=$send($input+['cursor'=>$first['cursor']]);
avisos_check(array_column($data['notificaciones'],'id')===[$sale],'Filtro de evento o ámbito incorrecto.');
avisos_check($data['cursor']===$kitchen,'No avanzó sobre eventos descartados.');
avisos_check(array_column($send($secondDevice+['cursor'=>$second['cursor']])['notificaciones'],'id')===[$sale],'Un teléfono consumió los avisos del otro.');
avisos_check(array_column($send($input+['cursor'=>$first['cursor']])['notificaciones'],'id')===[$sale],'El reintento perdió el aviso.');
avisos_check((int)$pdo->query('SELECT SUM(leida) FROM push_notifications')->fetchColumn()===0,'Cambió la lectura global de los navegadores.');
avisos_check(count($send(array_merge($input,['eventos'=>['kitchen_new_ticket'],'cursor'=>$old]))['notificaciones'])===1,'No entregó la comanda seleccionada.');
$unclassified=$add('',10,6,'todos');
avisos_check(array_column($send(array_merge($input,['eventos'=>['__sin_evento__'],'cursor'=>$kitchen]))['notificaciones'],'id')===[$unclassified],'Perdió un aviso sin clasificar/todos.');
avisos_check($send(array_merge($input,['activa'=>false,'cursor'=>$old]))['notificaciones']===[],'Envió avisos con la suscripción desactivada.');
avisos_check($send(array_merge($input,['eventos'=>[],'cursor'=>$old]))['notificaciones']===[],'Envió avisos sin eventos elegidos.');
$baseline=$send($input)['cursor'];
for ($i=0;$i<65;$i++) $add('purchase_new');
$page=$send($input+['cursor'=>$baseline]);
avisos_check(count($page['notificaciones'])===50 && $page['hay_mas'],'Primera página incorrecta.');
$next=$send($input+['cursor'=>$page['cursor']]);
avisos_check(count($next['notificaciones'])===15 && !$next['hay_mas'],'Se perdieron avisos de la segunda página.');
avisos_check($send($input+['cursor'=>$next['cursor']])['notificaciones']===[],'Repitió avisos ya confirmados.');
avisos_check((int)$pdo->query('SELECT COUNT(*) FROM reservas_movil_suscripciones')->fetchColumn()===2,'Duplicó suscriptores al consultar.');
$catalog=rm_notificaciones_catalogo($pdo,10,6);
avisos_check(isset($catalog['purchase_new'],$catalog['kitchen_new_ticket']),'Catálogo incompleto.');
echo "Suscripción independiente, sin historial, reintentos, filtros, empresa/sucursal, desactivación y paginación: OK.\n";
// Comprobar también la escritura del productor sobre las tablas temporales, sin dispositivos destino.
$pdo->exec('CREATE TEMPORARY TABLE push_subscriptions (id INT AUTO_INCREMENT PRIMARY KEY,endpoint TEXT,p256dh VARCHAR(500),auth VARCHAR(200),tipo VARCHAR(30)) ENGINE=InnoDB');
require_once __DIR__.'/../push_notify.php';
$GLOBALS['config']=['id_empresa'=>44,'id_sucursal'=>55];
push_notify($pdo,'operador','Prueba de ámbito','Solo tabla temporal','/pos.php');
$written=$pdo->query('SELECT id_empresa,id_sucursal FROM push_notifications ORDER BY id DESC LIMIT 1')->fetch();
avisos_check((int)$written['id_empresa']===44 && (int)$written['id_sucursal']===55,'El productor perdió el ámbito.');
echo "Productor push y ampliación de esquema en tablas temporales: OK.\n";
