<?php
// Helper único de sesión para todo el POS.
// Tener UNA fuente de verdad evita que cada archivo derive su propio
// algoritmo de fingerprint y rompa la sesión cuando los hashes no coinciden.
//
// Usado por: pos.php, pos_cash.php, pos_security.php, pin_auth.php.

// Las consultas periódicas no prolongan la sesión. Solo la actividad real y los
// POST autenticados con CSRF actualizan este reloj; el límite absoluto es fijo.
function pos_canon_touch_activity(bool $newLogin = false): void
{
    $now = time();
    if ($newLogin || empty($_SESSION['pos_authenticated_at'])) {
        $_SESSION['pos_authenticated_at'] = $now;
    }
    $_SESSION['pos_last_activity_at'] = $now;
}

function pos_canon_session_expired(): bool
{
    $now = time();
    $started = (int)($_SESSION['pos_authenticated_at'] ?? $now);
    $lastActivity = (int)($_SESSION['pos_last_activity_at'] ?? $now);
    if ($now - $lastActivity >= 900 || $now - $started >= 43200) {
        return true;
    }
    // Adoptar sesiones anteriores a esta actualización sin cerrarlas de golpe.
    if (!isset($_SESSION['pos_authenticated_at'], $_SESSION['pos_last_activity_at'])) {
        pos_canon_touch_activity();
    }
    return false;
}

function pos_canon_clear_authentication(): void
{
    // Mantener únicamente el contexto para volver a identificar el PIN en su
    // empresa. No conservar permisos, credenciales, tokens ni identidad anterior.
    $context = array_intersect_key($_SESSION, array_flip(['id_empresa', 'id_sucursal', 'id_almacen']));
    $_SESSION = $context;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

if (!function_exists('pos_canon_client_ip_fragment')) {
    function pos_canon_client_ip_fragment(): string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            return implode('.', array_slice($parts, 0, 3));
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = explode(':', $ip);
            return implode(':', array_slice($parts, 0, 4));
        }
        return $ip;
    }
}

if (!function_exists('pos_canon_session_fingerprint')) {
    function pos_canon_session_fingerprint(): string
    {
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 180);
        return hash('sha256', pos_canon_client_ip_fragment() . '|' . $ua);
    }
}
