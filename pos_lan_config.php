<?php
// Configuración compartida por el panel del POS y el instalador del servidor LAN.
require_once __DIR__ . '/red_local.php';

function pos_lan_validar_url(string $url): string
{
    $url = rtrim(trim($url), '/');
    $partes = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($partes)
        || ($partes['scheme'] ?? '') !== 'https' || empty($partes['host'])
        || isset($partes['user']) || isset($partes['pass'])
        || isset($partes['query']) || isset($partes['fragment']) || !empty($partes['path'])) {
        throw new InvalidArgumentException('Usa la dirección HTTPS del servidor LAN, sin rutas ni parámetros. Ejemplo: https://pos.lan');
    }
    $host = strtolower(trim($partes['host'], '[]'));
    if ($host === 'localhost' || $host === '::1' || str_starts_with($host, '127.') || $host === '0.0.0.0') {
        throw new InvalidArgumentException('Usa el nombre o la IP del servidor accesible desde las cajas; localhost apunta a cada PC.');
    }
    return $url;
}

function pos_lan_aplicar_config(array $actual, bool $activar, string $url = 'https://pos.lan'): array
{
    $resultado = $actual;
    $estabaActiva = filter_var($actual['solo_lan'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($activar) {
        $url = pos_lan_validar_url($url);
        if (!$estabaActiva || !is_array($actual['lan_enlaces_anteriores'] ?? null)) {
            $resultado['lan_enlaces_anteriores'] = [
                'website' => $actual['website'] ?? '',
                'ticket_qr_url_base' => $actual['ticket_qr_url_base'] ?? '',
            ];
        }
        $resultado['solo_lan'] = true;
        $resultado['lan_url_base'] = $url;
        $resultado['website'] = $url;
        $resultado['ticket_qr_url_base'] = $url;
    } else {
        $urlAnterior = rtrim((string)($actual['lan_url_base'] ?? 'https://pos.lan'), '/');
        if ($estabaActiva && is_array($actual['lan_enlaces_anteriores'] ?? null)) {
            foreach (['website', 'ticket_qr_url_base'] as $campo) {
                if (rtrim((string)($actual[$campo] ?? ''), '/') === $urlAnterior) {
                    $resultado[$campo] = $actual['lan_enlaces_anteriores'][$campo] ?? '';
                }
            }
        }
        $resultado['solo_lan'] = false;
        unset($resultado['lan_enlaces_anteriores']);
    }
    return $resultado;
}

function pos_lan_guardar_config(string $archivo, bool $activar, string $url): array
{
    // El usuario PHP puede escribir pos.cfg sin tener permisos para crear
    // archivos nuevos en el directorio raíz de la aplicación.
    $handle = @fopen($archivo, 'r+');
    if ($handle === false) throw new RuntimeException('No se puede escribir la configuración del servidor. Revisa los permisos de pos.cfg.');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('No se pudo bloquear la configuración para guardar.');
        $anterior = stream_get_contents($handle);
        $actual = json_decode($anterior, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($actual)) throw new RuntimeException('La configuración del servidor no es válida.');
        $nueva = pos_lan_aplicar_config($actual, $activar, $url);
        $contenido = json_encode($nueva, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        rewind($handle);
        if (fwrite($handle, $contenido) !== strlen($contenido) || !ftruncate($handle, strlen($contenido)) || !fflush($handle)) {
            rewind($handle);
            fwrite($handle, $anterior);
            ftruncate($handle, strlen($anterior));
            fflush($handle);
            throw new RuntimeException('No se pudo guardar el modo LAN. Se intentó conservar la configuración anterior.');
        }
        return $nueva;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
