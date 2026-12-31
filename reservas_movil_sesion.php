<?php
// Comprueba la sesión administrativa existente para el cliente móvil.
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SESSION['admin_logged_in'] ?? false) !== true) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit;
}
require_once __DIR__ . '/pos_security.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
echo json_encode(['ok' => true, 'csrf_token' => pos_security_ensure_csrf_token(), 'usuario_id'=>(int)($_SESSION['user_id']??0), 'contexto'=>(int)$config['id_empresa'].':'.(int)$config['id_sucursal'].':'.(int)($_SESSION['user_id']??0)]);
