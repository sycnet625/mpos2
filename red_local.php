<?php
// Política para instalaciones sin salida a internet. No abre conexiones externas.
function palweb_solo_lan(): bool
{
    // La elección guardada en Configuración manda sobre el valor inicial de
    // Nginx, para poder activar y desactivar el modo desde la aplicación.
    $archivo = __DIR__ . '/pos.cfg';
    $ajustes = is_readable($archivo) ? json_decode(file_get_contents($archivo), true) : [];
    if (is_array($ajustes) && array_key_exists('solo_lan', $ajustes)) {
        return filter_var($ajustes['solo_lan'], FILTER_VALIDATE_BOOLEAN);
    }
    global $config;
    if (is_array($config ?? null) && array_key_exists('solo_lan', $config)) {
        return filter_var($config['solo_lan'], FILTER_VALIDATE_BOOLEAN);
    }
    $indicador = $_SERVER['PALWEB_SOLO_LAN'] ?? getenv('PALWEB_SOLO_LAN');
    return filter_var($indicador, FILTER_VALIDATE_BOOLEAN);
}
