<?php
// Ejecutar desde CLI durante una ventana de mantenimiento; no modifica datos históricos.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../db.php';
$indexes = $pdo->query('SHOW INDEX FROM ventas_cabecera')->fetchAll(PDO::FETCH_ASSOC);
$groups = [];
foreach ($indexes as $index) {
    if ((int)$index['Non_unique'] === 0) $groups[$index['Key_name']][] = $index['Column_name'];
}
foreach ($groups as $columns) {
    if ($columns === ['uuid_venta']) { echo "Ya existe un índice único de UUID.\n"; exit(0); }
}
$duplicate = $pdo->query("SELECT uuid_venta, COUNT(*) n FROM ventas_cabecera WHERE uuid_venta IS NOT NULL GROUP BY uuid_venta HAVING COUNT(*) > 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($duplicate) {
    fwrite(STDERR, "Existen UUID duplicados; no se modificó la tabla. Revise los datos antes de continuar.\n");
    exit(1);
}
$pdo->exec('ALTER TABLE ventas_cabecera ADD UNIQUE KEY uk_uuid_venta (uuid_venta)');
echo "Índice único de UUID creado.\n";
