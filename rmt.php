<?php
declare(strict_types=1);
session_start();
if (($_SESSION['admin_logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
header('Cache-Control: no-store');
header('Referrer-Policy: strict-origin-when-cross-origin');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/reservas_movil_telemetria.php';
reservas_movil_asegurar_log($pdo);
$empresa = (int)$config['id_empresa'];
$sucursal = (int)$config['id_sucursal'];
$terminales = reservas_movil_resumen_terminales($pdo,$empresa,$sucursal);
$terminal = is_string($_GET['terminal'] ?? null) ? $_GET['terminal'] : ($terminales[0]['terminal_id'] ?? '');
$terminalActual = null;
foreach ($terminales as $item) {
    if ($item['terminal_id'] === $terminal) { $terminalActual = $item; break; }
}
$aviso = '';
if ($terminal !== '' && !$terminalActual) { http_response_code(404); $aviso = 'El terminal no está disponible en esta sucursal.'; }
try { [$desde,$hasta] = reservas_movil_rango_historial($_GET); }
catch (InvalidArgumentException $e) {
    http_response_code(422);
    $aviso = $e->getMessage();
    [$desde,$hasta] = reservas_movil_rango_historial([]);
    $terminalActual = null;
}
$rows = $terminalActual ? reservas_movil_historial_terminal($pdo,$empresa,$sucursal,$terminal,$desde,$hasta) : [];
$ubicacionElegida = filter_var($_GET['ubicacion'] ?? '',FILTER_VALIDATE_INT) ?: null;
require __DIR__ . '/rmt_vista.php';
