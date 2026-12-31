<?php
// Ajustar exclusivamente la copia local, conservando los demás datos de pos.cfg.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$archivo = $argv[1] ?? '';
if (!is_file($archivo)) throw new RuntimeException('Falta pos.cfg en la instalación local.');
$configLocal = json_decode(file_get_contents($archivo), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($configLocal)) throw new RuntimeException('pos.cfg no contiene un objeto de configuración.');
require_once __DIR__ . '/../../pos_lan_config.php';
$configLocal = pos_lan_aplicar_config($configLocal, true, 'https://pos.lan');
$temporal = tempnam(dirname($archivo), '.pos-lan-');
if ($temporal === false) throw new RuntimeException('No se pudo preparar la configuración local.');
try {
    $contenido = json_encode($configLocal, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($temporal, $contenido, LOCK_EX) !== strlen($contenido)) {
        throw new RuntimeException('No se pudo escribir la configuración local.');
    }
    if (!chown($temporal, fileowner($archivo)) || !chgrp($temporal, filegroup($archivo))
        || !chmod($temporal, fileperms($archivo) & 0777) || !rename($temporal, $archivo)) {
        throw new RuntimeException('No se pudo conservar la configuración y sus permisos.');
    }
} finally {
    if (is_file($temporal)) unlink($temporal);
}
echo "Modo solo LAN y enlaces de pos.lan configurados.\n";
