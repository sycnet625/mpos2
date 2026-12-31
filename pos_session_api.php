<?php
// Bloqueo y actividad de sesión independientes de la base de datos.
require_once __DIR__ . '/pos_security.php';
pos_security_bootstrap_session();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pos_security_error('Se requiere POST.', 405);
$action = (string)($_GET['action'] ?? '');
if (!in_array($action, ['lock', 'activity'], true)) pos_security_error('Acción no válida.', 400);
pos_security_enforce_session(false);
$input = pos_security_json_input();
pos_security_require_csrf($input);
if ($action === 'lock') pos_canon_clear_authentication();
session_write_close();
echo json_encode(['status' => 'success']);
