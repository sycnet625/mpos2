<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/pos_security.php';
if (($_SESSION['admin_logged_in'] ?? false) !== true) pos_security_error('Sesión requerida.',401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pos_security_error('Se requiere POST.',405);
$input = pos_security_json_input();
pos_security_require_csrf($input);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/reservas_movil_telemetria.php';
try {
    $empresa = (int)$config['id_empresa'];
    $sucursal = (int)$config['id_sucursal'];
    if (isset($input['muestras']) && ($input['contexto'] ?? '') !== $empresa.':'.$sucursal.':'.(int)($_SESSION['user_id'] ?? 0)) {
        throw new InvalidArgumentException('La cuenta o sucursal cambió.');
    }
    $batch = reservas_movil_validar_lote_terminal($input);
    reservas_movil_asegurar_log($pdo);
    reservas_movil_guardar_lote_terminal($pdo,$empresa,$sucursal,$batch);
    echo json_encode(['status'=>'success','recibidas'=>count($batch)]);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['status'=>'error','msg'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Registro de terminal móvil: '.$e->getMessage());
    http_response_code(500);
    echo json_encode(['status'=>'error','msg'=>'No se pudo guardar el registro.']);
}
