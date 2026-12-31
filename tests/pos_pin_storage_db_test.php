<?php
if (PHP_SAPI !== 'cli' || !in_array('--db', $argv, true)) { echo "Uso: php tests/pos_pin_storage_db_test.php --db\n"; exit; }
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/pos_cashier_helpers.php';
// Solo comprobar el estado persistente. Nunca imprimir credenciales o identidades.
foreach ($pdo->query('SELECT pin FROM pos_cashiers')->fetchAll(PDO::FETCH_COLUMN) as $stored) {
    if (!pos_pin_is_hash((string)$stored)) throw new RuntimeException('Quedan PIN sin migrar en la base de datos.');
}
$config = json_decode(file_get_contents(dirname(__DIR__) . '/pos.cfg'), true, 512, JSON_THROW_ON_ERROR);
foreach (($config['cajeros'] ?? []) as $cashier) {
    if (!pos_pin_is_hash((string)($cashier['pin'] ?? ''))) throw new RuntimeException('Quedan PIN sin migrar en la configuración.');
}
// La tabla temporal oculta la tabla real solo en esta conexión y se elimina al salir.
$pdo->exec("CREATE TEMPORARY TABLE pos_cashiers (id INT AUTO_INCREMENT PRIMARY KEY, nombre VARCHAR(100) NOT NULL, pin VARCHAR(255) NOT NULL, rol VARCHAR(20) NOT NULL, id_empresa INT NOT NULL, id_sucursal INT NOT NULL, id_almacen INT NOT NULL, activo TINYINT NOT NULL, UNIQUE KEY uniq_pin(pin))");
$cashier = ['id' => 0, 'nombre' => 'Prueba temporal', 'pin' => '0031', 'rol' => 'cajero', 'id_empresa' => 1, 'id_sucursal' => 1, 'id_almacen' => 1, 'activo' => 1];
pos_cashier_save($pdo, $cashier);
$row = $pdo->query('SELECT id, pin FROM pos_cashiers LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!pos_pin_matches('0031', $row['pin']) || $row['pin'] === '0031') throw new RuntimeException('El alta no protegió el PIN.');
try {
    pos_cashier_save($pdo, $cashier);
    throw new LogicException('Se aceptó un PIN repetido.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'ya está asignado')) throw $e;
}
pos_cashier_save($pdo, array_replace($cashier, ['id' => (int)$row['id'], 'nombre' => 'Prueba editada']));
if ((int)$pdo->query('SELECT COUNT(*) FROM pos_cashiers')->fetchColumn() !== 1) throw new RuntimeException('La edición creó otro cajero.');
if ((int)$pdo->query("SELECT IS_FREE_LOCK('palweb_cashier_pin_save')")->fetchColumn() !== 1) throw new RuntimeException('El bloqueo de alta no se liberó.');
$pdo->exec('DROP TEMPORARY TABLE pos_cashiers');
echo "Almacenamiento persistente protegido; alta, duplicados y edición verificados en tabla temporal.\n";
