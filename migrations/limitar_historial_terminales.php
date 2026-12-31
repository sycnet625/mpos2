<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo CLI.'); }
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../config_loader.php';
require_once __DIR__ . '/../reservas_movil_telemetria.php';
reservas_movil_asegurar_log($pdo);
$empresa = (int)$config['id_empresa'];
$sucursal = (int)$config['id_sucursal'];
try {
    $pdo->beginTransaction();
    $lock = $pdo->prepare('SELECT id FROM reservas_movil_terminal_log WHERE id_empresa=? AND id_sucursal=? FOR UPDATE');
    $lock->execute([$empresa,$sucursal]);
    $lock->fetchAll(PDO::FETCH_COLUMN);
    $terminals = reservas_movil_resumen_terminales($pdo,$empresa,$sucursal);
    $backupRows = [];
    $older = $pdo->prepare('SELECT * FROM reservas_movil_terminal_log WHERE id_empresa=? AND id_sucursal=? AND terminal_id=? ORDER BY hora DESC,id DESC');
    $expiration = date('Y-m-d H:i:s',time()-RMT_HISTORIAL_DIAS*86400);
    foreach ($terminals as $terminal) {
        $older->execute([$empresa,$sucursal,$terminal['terminal_id']]);
        foreach ($older->fetchAll(PDO::FETCH_ASSOC) as $index=>$row) {
            if ($index>=RMT_HISTORIAL_MAXIMO || $row['hora']<$expiration) $backupRows[]=$row;
        }
    }
    $backupPath = null;
    if ($backupRows) {
        $backupPath = tempnam('/tmp','rmt-historial-anterior-');
        if ($backupPath===false || !chmod($backupPath,0600) || file_put_contents($backupPath,json_encode($backupRows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))===false) throw new RuntimeException('No se pudo guardar el respaldo privado.');
    }
    $deleted = 0;
    foreach ($terminals as $terminal) $deleted += reservas_movil_limitar_historial($pdo,$empresa,$sucursal,$terminal['terminal_id']);
    $pdo->commit();
    echo 'Terminales revisados: ',count($terminals),'. Registros anteriores retirados: ',$deleted,'.',PHP_EOL;
    if ($backupPath) echo 'Respaldo privado: ',$backupPath,PHP_EOL;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
