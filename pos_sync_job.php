<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/pos_sync_cliente.php';
try {
    require_once __DIR__ . '/db.php';
    if (($argv[1] ?? '') === '--instalar') {
        pos_sync_instalar($pdo);
        echo "Tablas de sincronización preparadas.\n";
        exit(0);
    }
    $cfg = pos_sync_config();
    if (($cfg['rol'] ?? '') !== 'lan') {
        echo "Sincronización de sucursal desactivada en este servidor.\n";
        exit(0);
    }
    $empresa = (int)$cfg['empresa'];
    $sucursal = (int)$cfg['sucursal'];
    $control = pos_sync_control($pdo,$empresa,$sucursal);
    if (($argv[1] ?? '') === '--programado') {
        $estado = pos_sync_select($pdo,'SELECT TIMESTAMPDIFF(SECOND,ultimo_intento,NOW()) AS edad_intento,
            (ultimo_error IS NULL AND ultimo_exito>=ultimo_intento) AS ciclo_completo
            FROM pos_sync_estado WHERE empresa=? AND sucursal=?',[$empresa,$sucursal])[0] ?? [];
        if (!pos_sync_debe_ejecutar($estado,$control)) exit(0);
    }
    $solicitud = (int)($control['solicitud'] ?? 0);
    $resultado = pos_sync_ejecutar($pdo,$cfg);
    if (empty($resultado['en_curso']) && $solicitud > (int)($control['atendida'] ?? 0)) {
        pos_sync_atender($pdo,$empresa,$sucursal,$solicitud);
    }
    echo pos_sync_json($resultado) . PHP_EOL;
    exit(!empty($resultado['error']) ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR,'Sincronización: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
