<?php
// Sincronización incremental para la aplicación móvil, limitada a la sucursal activa.
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SESSION['admin_logged_in'] ?? false) !== true) {
    http_response_code(401);
    echo json_encode(['error' => 'Sesión requerida']);
    exit;
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
$empresa = (int)$config['id_empresa'];
$sucursal = (int)$config['id_sucursal'];
if (!isset($_GET['desde'])) {
    $stmt = $pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM ventas_cabecera WHERE tipo_servicio='reserva' AND id_empresa=? AND id_sucursal=?");
    $stmt->execute([$empresa, $sucursal]);
    echo json_encode(['cursor' => (int)$stmt->fetchColumn(), 'reservas' => []]);
    exit;
}
$desde = filter_input(INPUT_GET, 'desde', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($desde === false || $desde === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Cursor inválido']);
    exit;
}
$stmt = $pdo->prepare("SELECT id, cliente_nombre, fecha_reserva, COALESCE(estado_reserva,'PENDIENTE') AS estado_reserva FROM ventas_cabecera WHERE tipo_servicio='reserva' AND id_empresa=? AND id_sucursal=? AND id>? ORDER BY id ASC LIMIT 100");
$stmt->execute([$empresa, $sucursal, $desde]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(['cursor' => $rows ? (int)end($rows)['id'] : $desde, 'reservas' => $rows]);
