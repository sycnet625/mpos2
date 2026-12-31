<?php
// Migración no destructiva: permite hashes de PIN con password_hash().
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/pos_pin_helpers.php';
$pdo->exec('ALTER TABLE pos_cashiers MODIFY pin VARCHAR(255) NOT NULL');
$rows = $pdo->query('SELECT id, pin FROM pos_cashiers')->fetchAll(PDO::FETCH_ASSOC);
$update = $pdo->prepare('UPDATE pos_cashiers SET pin = ? WHERE id = ? AND pin = ?');
$migrated = 0;
foreach ($rows as $row) {
    $stored = (string)$row['pin'];
    if (password_get_info($stored)['algo'] !== null) continue;
    $update->execute([password_hash($stored, PASSWORD_DEFAULT), (int)$row['id'], $stored]);
    $migrated += $update->rowCount();
}
echo "pos_cashiers.pin ampliado; PINes existentes migrados a hash: {$migrated}.\n";

// No crear una copia con credenciales sin proteger. Escribir una nueva versión
// completa y sustituirla conservando propietario, grupo y permisos del original.
$configFile = dirname(__DIR__) . '/pos.cfg';
if (is_file($configFile)) {
    $handle = fopen($configFile, 'rb');
    if (!$handle || !flock($handle, LOCK_EX)) throw new RuntimeException('No se pudo bloquear pos.cfg.');
    $temporary = null;
    try {
        $config = json_decode(stream_get_contents($handle), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($config)) throw new RuntimeException('Configuración inválida; no se modificó.');
        $protected = pos_pin_protect_config($config);
        if ($protected !== $config) {
            $stat = fstat($handle);
            $temporary = tempnam(dirname($configFile), '.pos-pin-');
            if ($temporary === false) throw new RuntimeException('No se pudo preparar la configuración protegida.');
            $encoded = json_encode($protected, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $encoded, LOCK_EX) !== strlen($encoded)) throw new RuntimeException('No se pudo escribir la configuración protegida.');
            if (!chown($temporary, $stat['uid']) || !chgrp($temporary, $stat['gid']) || !chmod($temporary, $stat['mode'] & 0777)) {
                throw new RuntimeException('No se pudieron conservar los permisos de pos.cfg.');
            }
            if (!rename($temporary, $configFile)) throw new RuntimeException('No se pudo reemplazar pos.cfg.');
            $temporary = null;
        }
        echo "Configuración de cajeros protegida; no se cambiaron los PIN ni otros ajustes.\n";
    } finally {
        if (is_string($temporary) && is_file($temporary)) unlink($temporary);
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
