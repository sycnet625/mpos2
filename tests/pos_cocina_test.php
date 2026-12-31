<?php
declare(strict_types=1);
require_once __DIR__.'/../pos_cocina_config.php';
require_once __DIR__.'/../push_notify.php';
function cocina_check(bool $ok,string $msg): void { if (!$ok) throw new RuntimeException($msg); }
class CocinaSinConsultas extends PDO
{
    public int $consultas=0;
    public function __construct() {}
    public function prepare(string $query, array $options=[]): PDOStatement|false { $this->consultas++; throw new RuntimeException('No debe preparar SQL.'); }
    public function exec(string $statement): int|false { $this->consultas++; throw new RuntimeException('No debe ejecutar SQL.'); }
}
$items=[['qty'=>2,'name'=>'Producto de prueba','note'=>'']];
$sinDb=new CocinaSinConsultas();
foreach ([[],['comandas_cocina_activas'=>false],['comandas_cocina_activas'=>0],['comandas_cocina_activas'=>'false']] as $disabled) {
    cocina_check(!pos_comandas_cocina_activas($disabled),'No quedó desactivado por defecto.');
    cocina_check(!pos_crear_comanda($sinDb,$disabled,1,$items,'2026-12-28 12:00:00'),'Creó una comanda desactivada.');
    $GLOBALS['config']=$disabled;
    push_notify($sinDb,'cocina','No enviar','Comanda desactivada');
    push_notify($sinDb,'operador','No enviar','','','kitchen_new_ticket');
}
cocina_check($sinDb->consultas===0,'La cocina desactivada accedió a la BD desde el creador o el push.');
cocina_check(pos_comandas_cocina_activas(['comandas_cocina_activas'=>true]),'No permite activar las comandas.');
echo "Cocina apagada por defecto: cero SQL, cero comandas y cero registros/envíos push. OK.\n";
if (!in_array('--db',$argv,true)) exit;
require_once __DIR__.'/../db.php';
// Solo tablas temporales; no se alteran ventas ni comandas reales.
$pdo->exec('CREATE TEMPORARY TABLE comandas (id INT AUTO_INCREMENT PRIMARY KEY,id_venta INT,items_json LONGTEXT,estado VARCHAR(20),fecha_creacion DATETIME) ENGINE=InnoDB');
$off=['comandas_cocina_activas'=>false]; $on=['comandas_cocina_activas'=>true];
pos_crear_comanda($pdo,$off,1,$items,'2026-12-28 12:00:00');
cocina_check((int)$pdo->query('SELECT COUNT(*) FROM comandas')->fetchColumn()===0,'Hay comandas estando apagado.');
cocina_check(pos_crear_comanda($pdo,$on,1,$items,'2026-12-28 12:00:00'),'No creó una comanda al activar.');
$row=$pdo->query('SELECT * FROM comandas')->fetch();
cocina_check((int)$row['id_venta']===1 && $row['estado']==='pendiente' && json_decode($row['items_json'],true)===$items,'Comanda incorrecta al activar.');
pos_crear_comanda($pdo,$off,2,$items,'2026-12-28 12:01:00');
cocina_check((int)$pdo->query('SELECT COUNT(*) FROM comandas')->fetchColumn()===1,'La desactivación no detuvo nuevas comandas.');
cocina_check(!pos_crear_comanda($pdo,$on,3,[],'2026-12-28 12:02:00'),'Creó una comanda vacía.');
echo "Activar/desactivar: persistencia correcta en tabla temporal y sin comandas vacías. OK.\n";
