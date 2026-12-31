<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/pos_security.php';
if (($_SESSION['admin_logged_in'] ?? false) !== true) pos_security_error('Sesión requerida.', 401);
$input = pos_security_json_input();
pos_security_require_csrf($input);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/cakes_admin.php';
$id = (int)($input['id'] ?? 0);
$empresa = (int)$config['id_empresa'];
$sucursal = (int)$config['id_sucursal'];
try {
    $stmt = $pdo->prepare("SELECT canal_origen, COALESCE(estado_reserva,'PENDIENTE') AS estado FROM ventas_cabecera WHERE id=? AND id_empresa=? AND id_sucursal=? AND tipo_servicio='reserva'");
    $stmt->execute([$id, $empresa, $sucursal]);
    $reserva = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$reserva) throw new RuntimeException('Reserva no encontrada.');
    $action = (string)($input['action'] ?? '');
    // Repetir una confirmación ya aplicada no debe producir un error.
    if ($action === 'estado' && (string)($input['estado'] ?? '') === $reserva['estado']) {
        echo json_encode(['status' => 'success']);
        exit;
    }
    if (($input['estado_actual'] ?? '') !== $reserva['estado']) throw new RuntimeException('El estado cambió. Actualice la reserva.');
    if ($action === 'estado') {
        $estado = (string)($input['estado'] ?? '');
        if ($reserva['canal_origen'] === 'Web Cakes') {
            cakes_change_status($pdo, $id, $empresa, $sucursal, $estado);
        } elseif ($estado === 'ENTREGADO') {
            require_once __DIR__ . '/reservas_movil_entrega.php';
            reservas_movil_entregar($pdo,$id,$empresa,$sucursal,(int)$config['id_almacen'],$reserva['estado'],(string)($_SESSION['admin_user'] ?? 'reservas_movil'));
        } else {
            $validos = ['PENDIENTE', 'CONFIRMADO', 'EN_PREPARACION', 'LISTO', 'EN_CAMINO', 'CANCELADO'];
            if (!in_array($estado, $validos, true) || in_array($reserva['estado'], ['CANCELADO','ENTREGADO'], true)) throw new RuntimeException('Cambio de estado no permitido.');
            $update = $pdo->prepare("UPDATE ventas_cabecera SET estado_reserva=? WHERE id=? AND id_empresa=? AND id_sucursal=? AND tipo_servicio='reserva' AND COALESCE(estado_reserva,'PENDIENTE')=?");
            $update->execute([$estado, $id, $empresa, $sucursal, $reserva['estado']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('El estado cambió o no se modificó.');
        }
    } elseif ($action === 'abono') {
        if ($reserva['canal_origen'] !== 'Web Cakes') throw new RuntimeException('Los abonos de esta reserva se registran en PalWeb.');
        cakes_add_deposit($pdo, $id, $empresa, $sucursal, (string)($input['monto'] ?? ''));
    } else throw new RuntimeException('Acción no válida.');
    echo json_encode(['status' => 'success']);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
