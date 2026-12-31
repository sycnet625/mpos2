<?php
// No cargar pos.cfg ni conectar a la BD: probar solamente el origen de las URLs.
$config = [];
require_once __DIR__ . '/../config_loader.php';
$casos = [
    [['HTTP_HOST' => '192.168.10.20:8080'], 'http://192.168.10.20:8080'],
    [['HTTP_HOST' => 'localhost:8080'], 'http://localhost:8080'],
    [['HTTP_HOST' => '127.0.0.1'], 'http://127.0.0.1'],
    [['HTTP_HOST' => '[fd00::20]:8443', 'HTTPS' => 'on'], 'https://[fd00::20]:8443'],
    [['HTTP_HOST' => 'pos.lan', 'SERVER_PORT' => 443], 'https://pos.lan'],
    [['HTTP_HOST' => 'pos.lan', 'HTTP_X_FORWARDED_PROTO' => 'https'], 'https://pos.lan'],
    [[], 'https://publico.example:9443'],
];
foreach ($casos as [$servidor, $esperado]) {
    $_SERVER = $servidor;
    $real = config_loader_public_origin(['website' => 'https://publico.example:9443/ruta']);
    if ($real !== $esperado) {
        throw new RuntimeException('Origen incorrecto: ' . $real . ' (esperado ' . $esperado . ')');
    }
}
echo "7 casos de URLs correctos: IP, puerto LAN, localhost, IPv6, HTTPS y fallback CLI.\n";
