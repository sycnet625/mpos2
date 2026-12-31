<?php
// Envía el resumen del contador mediante la cola interna de WhatsApp.
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/pos_security.php';
pos_security_bootstrap_session();
pos_security_enforce_session(false);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pos_security_error('Método no permitido.', 405);
}
$input = pos_security_json_input();
pos_security_require_csrf($input);

try {
    $consultarEstado = ($input['action'] ?? '') === 'status';
    if (!$consultarEstado) {
        $telefono = $input['whatsapp'] ?? '';
        $mensaje = $input['mensaje'] ?? '';
        if (!is_string($telefono) || !preg_match('/^\+?[\d\s()-]+$/', $telefono)) {
            pos_security_error('Número de WhatsApp inválido.');
        }
        $telefono = preg_replace('/\D+/', '', $telefono);
        if (strlen($telefono) < 8 || strlen($telefono) > 15) {
            pos_security_error('El número debe incluir el código de país.');
        }
        if (!is_string($mensaje) || !str_starts_with($mensaje, 'DESGLOSE DE BILLETES (CUP)') || strlen($mensaje) > 6000) {
            pos_security_error('Resumen de billetes inválido.');
        }
    }

    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/config_loader.php';
    if (!defined('POSBOT_API_ROOT')) define('POSBOT_API_ROOT', __DIR__);
    require_once POSBOT_API_ROOT . '/posbot_api/bootstrap.php';
    require_once POSBOT_API_ROOT . '/posbot_api/repository.php';
    require_once POSBOT_API_ROOT . '/posbot_api/helpers/runtime.php';

    if ($consultarEstado) {
        $jobId = $input['job_id'] ?? '';
        if (!is_string($jobId) || !in_array($jobId, $_SESSION['money_whatsapp_jobs'] ?? [], true)) {
            pos_security_error('Envío no disponible en esta sesión.', 403);
        }
        $delivery = 'unknown';
        $msg = 'No se encuentra el estado del envío. Comprueba WhatsApp antes de reenviar.';
        $queue = bot_repo_read('bridge_outbox_file', ['jobs' => []]);
        foreach ($queue['jobs'] ?? [] as $queuedJob) {
            if (($queuedJob['id'] ?? '') !== $jobId) continue;
            $delivery = (string)($queuedJob['status'] ?? 'queued');
            if ($delivery === 'sent') $msg = 'WhatsApp confirmó el envío al servidor. La entrega depende de la conexión del destinatario.';
            elseif ($delivery === 'error') {
                $errorEnvio = (string)($queuedJob['error'] ?? 'No se pudo enviar el resumen.');
                if (preg_match('/Target closed|Session closed|Connection closed|Execution context was destroyed/i', $errorEnvio)) {
                    $msg = 'WhatsApp se desconectó durante el envío y no se pudo confirmar. Comprueba si el resumen llegó antes de reenviarlo cuando WhatsApp vuelva a estar conectado.';
                } else {
                    $msg = 'Error de WhatsApp: ' . $errorEnvio;
                }
            }
            else $msg = 'Resumen en cola, esperando confirmación de WhatsApp...';
            break;
        }
        echo json_encode(['status' => 'success', 'delivery' => $delivery, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $bridge = bot_validate_bridge_for_campaign();
    if (empty($bridge['ok'])) {
        throw new RuntimeException('WhatsApp Web no está conectado. Estado: ' . ($bridge['state'] ?? 'desconocido') . '.');
    }
    $job = [
        'id' => 'desglose_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)),
        'target_id' => $telefono,
        'type' => 'text',
        'job_kind' => 'money_counter',
        'text' => $mensaje,
    ];
    if (!bot_enqueue_bridge_job($job)) {
        throw new RuntimeException('No se pudo encolar el resumen en WhatsApp.');
    }
    $_SESSION['money_whatsapp_jobs'] = array_slice(array_merge($_SESSION['money_whatsapp_jobs'] ?? [], [$job['id']]), -20);
    echo json_encode(['status' => 'success', 'msg' => 'Resumen en cola para enviar por WhatsApp.', 'job_id' => $job['id']], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'msg' => $error->getMessage()], JSON_UNESCAPED_UNICODE);
}
