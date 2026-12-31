<?php
// Actualizar estos valores cuando se publique una nueva versión firmada de res.apk.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$apk = __DIR__ . '/res.apk';
if (!is_file($apk) || !is_readable($apk)) {
    http_response_code(503);
    echo json_encode(['error' => 'Actualización no disponible']);
    exit;
}
echo json_encode([
    'version_code' => 14,
    'version_name' => '2.3',
    'sha256' => hash_file('sha256', $apk),
    'size' => filesize($apk),
]);
