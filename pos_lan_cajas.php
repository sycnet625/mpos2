<?php

function pos_lan_preparar_cajas(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_lan_cajas (
        id_empresa INT UNSIGNED NOT NULL,
        dispositivo CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        nombre VARCHAR(48) NOT NULL DEFAULT '',
        ip VARCHAR(45) NOT NULL,
        ultimo_acceso DATETIME NOT NULL,
        PRIMARY KEY (id_empresa, dispositivo),
        KEY acceso (id_empresa, ultimo_acceso)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function pos_lan_registrar_caja(PDO $pdo, int $empresa, string $dispositivo, string $nombre, string $ip): void
{
    pos_lan_preparar_cajas($pdo);
    $stmt = $pdo->prepare('INSERT INTO pos_lan_cajas (id_empresa, dispositivo, nombre, ip, ultimo_acceso)
        VALUES (?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), ip = VALUES(ip), ultimo_acceso = NOW()');
    $stmt->execute([$empresa, $dispositivo, $nombre, $ip]);
}

function pos_lan_listar_cajas(PDO $pdo, int $empresa): array
{
    pos_lan_preparar_cajas($pdo);
    $stmt = $pdo->prepare('SELECT dispositivo, nombre, ip, ultimo_acceso,
        ultimo_acceso >= NOW() - INTERVAL 3 MINUTE AS reciente
        FROM pos_lan_cajas WHERE id_empresa = ?
        ORDER BY ultimo_acceso DESC, dispositivo LIMIT 200');
    $stmt->execute([$empresa]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
