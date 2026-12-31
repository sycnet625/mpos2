<?php
// Estructura compartida: los avisos antiguos sin ámbito se conservan sin atribuirlos a una sucursal.
function push_notifications_asegurar(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS push_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY, tipo VARCHAR(30) NOT NULL,
        event_key VARCHAR(80) NOT NULL DEFAULT '', titulo VARCHAR(200) NOT NULL,
        cuerpo TEXT, url VARCHAR(500), acciones TEXT, leida TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        id_empresa INT NULL, id_sucursal INT NULL,
        KEY idx_tipo_leida (tipo,leida), KEY idx_push_ambito (id_empresa,id_sucursal,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("ALTER TABLE push_notifications
        ADD COLUMN IF NOT EXISTS event_key VARCHAR(80) NOT NULL DEFAULT '',
        ADD COLUMN IF NOT EXISTS acciones TEXT NULL,
        ADD COLUMN IF NOT EXISTS id_empresa INT NULL,
        ADD COLUMN IF NOT EXISTS id_sucursal INT NULL,
        ADD INDEX IF NOT EXISTS idx_push_ambito (id_empresa,id_sucursal,id)");
}
