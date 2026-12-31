<?php
require_once __DIR__ . '/../db.php';
$pdo->exec("CREATE TABLE IF NOT EXISTS proveedores_productos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_empresa INT NOT NULL,
    nombre VARCHAR(200) NOT NULL,
    UNIQUE KEY uq_proveedor_empresa (id_empresa, nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$column = $pdo->query("SHOW COLUMNS FROM productos LIKE 'proveedor'")->fetch();
if (!$column) {
    $pdo->exec("ALTER TABLE productos ADD COLUMN proveedor VARCHAR(200) NULL");
}
echo "Esquema de proveedores listo.\n";
