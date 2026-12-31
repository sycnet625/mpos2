<?php
// ARCHIVO: /var/www/palweb/api/pos_cash.php
$isHttps = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
ini_set('display_errors', 0);
require_once 'db.php';
require_once 'push_notify.php';
require_once 'config_loader.php';

function poscash_is_authenticated(): bool {
    return !empty($_SESSION['cajero']) || !empty($_SESSION['admin_logged_in']);
}

require_once 'pos_session_helpers.php';
require_once __DIR__ . '/pos_pin_helpers.php';
function poscash_client_ip_fragment(): string { return pos_canon_client_ip_fragment(); }
function poscash_session_fingerprint(): string { return pos_canon_session_fingerprint(); }

function poscash_json_input(): array {
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function poscash_error(string $msg, int $httpCode = 400): void {
    http_response_code($httpCode);
    echo json_encode(['status' => 'error', 'msg' => $msg]);
    exit;
}

function poscash_context(array $config): array {
    return [
        'id_empresa' => (int)($_SESSION['id_empresa'] ?? $config['id_empresa'] ?? 1),
        'id_sucursal' => (int)($_SESSION['id_sucursal'] ?? $config['id_sucursal'] ?? 1),
        'id_almacen' => (int)($_SESSION['id_almacen'] ?? $config['id_almacen'] ?? 1),
    ];
}

function poscash_find_open_session(PDO $pdo, int $idEmpresa, int $idSucursal, int $idAlmacen): ?array {
    $stmt = $pdo->prepare("
        SELECT *
        FROM caja_sesiones
        WHERE estado = 'ABIERTA'
          AND id_empresa = ?
          AND id_sucursal = ?
          AND id_almacen = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$idEmpresa, $idSucursal, $idAlmacen]);
    $sesion = $stmt->fetch(PDO::FETCH_ASSOC);
    return $sesion ?: null;
}

function poscash_ensure_csrf_token(): string {
    if (empty($_SESSION['pos_csrf_token']) || !is_string($_SESSION['pos_csrf_token'])) {
        $_SESSION['pos_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['pos_csrf_token'];
}

function poscash_enforce_session_security(): void {
    if (!poscash_is_authenticated()) {
        return;
    }

    if (pos_canon_session_expired()) {
        pos_canon_clear_authentication();
        return;
    }

    $expected = (string)($_SESSION['pos_session_fingerprint'] ?? '');
    $current = poscash_session_fingerprint();

    if ($expected === '') {
        $_SESSION['pos_session_fingerprint'] = $current;
        $_SESSION['pos_session_regenerated_at'] = time();
        return;
    }

    if (!hash_equals($expected, $current)) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            session_destroy();
        }
        poscash_error('Sesion invalida. Vuelva a autenticarse.', 403);
    }

    $lastRegeneratedAt = (int)($_SESSION['pos_session_regenerated_at'] ?? 0);
    if ($lastRegeneratedAt <= 0 || (time() - $lastRegeneratedAt) > 1800) {
        // Usar false para no destruir la sesión antigua inmediatamente
        // y evitar race conditions con requests paralelos
        session_regenerate_id(false);
        $_SESSION['pos_session_regenerated_at'] = time();
        $_SESSION['pos_session_fingerprint'] = $current;
    }
}

function poscash_require_auth(): void {
    if (!poscash_is_authenticated()) {
        poscash_error('Sesion requerida.', 401);
    }
}

function poscash_require_csrf(array $input): void {
    $sessionToken = (string)($_SESSION['pos_csrf_token'] ?? '');
    $providedToken = '';

    if (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $providedToken = trim($_SERVER['HTTP_X_CSRF_TOKEN']);
    }
    if ($providedToken === '' && isset($input['csrf_token']) && is_string($input['csrf_token'])) {
        $providedToken = trim($input['csrf_token']);
    }

    if ($sessionToken === '' || $providedToken === '' || !hash_equals($sessionToken, $providedToken)) {
        poscash_error('Token CSRF invalido.', 403);
    }
    if (poscash_is_authenticated()) pos_canon_touch_activity();
}

$action = $_GET['action'] ?? '';
$input = poscash_json_input();
$cashContext = poscash_context($config);
$empresaID = $cashContext['id_empresa'];
$sucursalID = $cashContext['id_sucursal'];
$almacenID = $cashContext['id_almacen'];

// Compatibilidad con bases creadas antes de activar el aislamiento por empresa.
try {
    $pdo->exec("ALTER TABLE caja_sesiones ADD COLUMN IF NOT EXISTS id_empresa INT NOT NULL DEFAULT 1 AFTER id_usuario");
} catch (Throwable $e) {
    error_log('pos_cash schema warning: ' . $e->getMessage());
}

poscash_enforce_session_security();

try {
    if ($action === 'csrf') {
        echo json_encode([
            'status' => 'success',
            'csrf_token' => poscash_ensure_csrf_token(),
            'authenticated' => poscash_is_authenticated(),
        ]);
        exit;
    }

    if ($action === 'login') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') poscash_error('Se requiere POST.', 405);
        poscash_require_csrf($input);
        require_once __DIR__ . '/auth_rate_limit.php';
        auth_rate_limit('cashier_login');

        $pin = preg_replace('/\D+/', '', (string)($input['pin'] ?? ''));
        if ($pin === null || $pin === '' || strlen($pin) < 4 || strlen($pin) > 10) {
            poscash_error('PIN invalido.', 422);
        }

        $foundCajero = null;
        $pinAmbiguous = false;
        $legacyCashiers = false;
        $cashContext = poscash_context($config);

        try {
            // El PIN identifica al cajero y su contexto. Buscar dentro de la empresa
            // permite cambiar de sucursal en la misma terminal sin relajar el límite
            // multiempresa; al autenticar, la sesión adopta sucursal/almacén del cajero.
            $stmtCashier = $pdo->prepare("
                SELECT id, nombre, pin, rol, id_empresa, id_sucursal, id_almacen
                FROM pos_cashiers
                WHERE id_empresa = ? AND COALESCE(activo, 1) = 1
                ORDER BY id ASC
            ");
            $stmtCashier->execute([$cashContext['id_empresa']]);
            foreach ($stmtCashier->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $storedPin = (string)($row['pin'] ?? '');
                $isHash = password_get_info($storedPin)['algo'] !== null;
                $pinMatches = $isHash ? password_verify((string)$pin, $storedPin) : hash_equals($storedPin, (string)$pin);
                if (!$pinMatches) continue;

                // PINes duplicados en distintas sucursales no deben elegir un contexto arbitrario.
                if ($foundCajero !== null) {
                    $pinAmbiguous = true;
                    $foundCajero = null;
                    break;
                }
                $foundCajero = [
                    'id' => (int)$row['id'],
                    'appearance_id' => 'cashier:' . (int)$row['id'],
                    'nombre' => (string)$row['nombre'],
                    'rol' => (string)($row['rol'] ?? 'cajero'),
                    'id_empresa' => (int)($row['id_empresa'] ?? 1),
                    'id_sucursal' => (int)($row['id_sucursal'] ?? 1),
                    'id_almacen' => (int)($row['id_almacen'] ?? 1),
                ];
                $foundPinRow = $row;
                $foundPinIsHash = $isHash;
            }

            // Migrar PIN legacy solo después de confirmar que es único en la empresa.
            if ($foundCajero !== null && !$pinAmbiguous && !$foundPinIsHash) {
                $newPinHash = password_hash((string)$pin, PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE pos_cashiers SET pin = ? WHERE id = ? AND pin = ?')->execute([
                    $newPinHash,
                    (int)$foundPinRow['id'],
                    (string)$foundPinRow['pin'],
                ]);
            }
        } catch (Throwable $e) {
            // Solo instalaciones sin tabla usan PIN legacy; un usuario desactivado no recae en pos.cfg.
            if ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === '42S02') {
                $legacyCashiers = true;
            } else {
                throw $e;
            }
        }

        if (!$foundCajero && $legacyCashiers) {
            $cajeros = $config['cajeros'] ?? [];
            foreach ($cajeros as $cashierConfigIndex => $c) {
                if (pos_pin_matches((string)$pin, (string)($c['pin'] ?? ''))) {
                    $foundCajero = [
                        'id' => 0,
                        'appearance_id' => 'config:' . $cashierConfigIndex,
                        'nombre' => (string)($c['nombre'] ?? 'Cajero'),
                        'rol' => (string)($c['rol'] ?? 'cajero'),
                        'id_empresa' => (int)($config['id_empresa'] ?? 1),
                        'id_sucursal' => (int)($config['id_sucursal'] ?? 1),
                        'id_almacen' => (int)($config['id_almacen'] ?? 1),
                    ];
                    break;
                }
            }
        }

        if ($foundCajero) {
            // El cliente espera esta respuesta antes de enviar peticiones autenticadas.
            session_regenerate_id(true);
            unset(
                $_SESSION['admin_logged_in'], $_SESSION['admin_user'], $_SESSION['user_id'],
                $_SESSION['admin_user_name'], $_SESSION['user_name'], $_SESSION['admin_name']
            );
            $_SESSION['cajero'] = $foundCajero['nombre'];
            $_SESSION['cajero_id'] = (int)$foundCajero['id'];
            $_SESSION['cajero_appearance_id'] = $foundCajero['appearance_id'];
            $_SESSION['id_empresa'] = (int)$foundCajero['id_empresa'];
            $_SESSION['id_sucursal'] = (int)$foundCajero['id_sucursal'];
            $_SESSION['id_almacen'] = (int)$foundCajero['id_almacen'];
            $_SESSION['pos_rol'] = (string)$foundCajero['rol'];
            $_SESSION['pos_session_fingerprint'] = poscash_session_fingerprint();
            $_SESSION['pos_session_regenerated_at'] = time();
            pos_canon_touch_activity(true);
            $_SESSION['pos_csrf_token'] = bin2hex(random_bytes(32));
            $csrfToken = poscash_ensure_csrf_token();
            session_write_close();

            echo json_encode([
                'status' => 'success',
                'cajero' => $foundCajero['nombre'],
                'appearance_id' => $foundCajero['appearance_id'],
                'rol' => $foundCajero['rol'],
                'id_empresa' => (int)$foundCajero['id_empresa'],
                'id_sucursal' => (int)$foundCajero['id_sucursal'],
                'id_almacen' => (int)$foundCajero['id_almacen'],
                'csrf_token' => $csrfToken,
            ]);
        } else {
            echo json_encode(['status' => 'error', 'msg' => 'PIN incorrecto']);
        }
    }

    elseif ($action === 'status') {
        $sesion = poscash_find_open_session($pdo, $empresaID, $sucursalID, $almacenID);

        if ($sesion) {
            // RECTIFICACIÓN: Obtener desglose real desglosando pagos mixtos
            $sqlPagos = "SELECT metodo_pago, SUM(monto_ajustado) as total
                         FROM (
                            /* Caso A: Detalle de pagos mixtos/simples registrados */
                            SELECT p.metodo_pago, 
                                   (p.monto * v.total / NULLIF((SELECT SUM(m2.monto) FROM ventas_pagos m2 WHERE m2.id_venta_cabecera = v.id), 0)) as monto_ajustado
                            FROM ventas_pagos p
                            JOIN ventas_cabecera v ON p.id_venta_cabecera = v.id
                            WHERE v.id_caja = ?
                            
                            UNION ALL
                            
                            /* Las devoluciones heredadas usan la proporción de pagos de la venta original. */
                            SELECT p.metodo_pago,
                                   p.monto * v.total / NULLIF((SELECT SUM(p2.monto) FROM ventas_pagos p2 WHERE p2.id_venta_cabecera = v.id_venta_original), 0)
                            FROM ventas_cabecera v
                            JOIN ventas_pagos p ON p.id_venta_cabecera = v.id_venta_original
                            WHERE v.id_caja = ? AND v.tipo_servicio = 'devolucion'
                              AND NOT EXISTS (SELECT 1 FROM ventas_pagos p2 WHERE p2.id_venta_cabecera = v.id)
                            UNION ALL
                            SELECT CASE WHEN v.tipo_servicio = 'devolucion' AND v.metodo_pago = 'Devolución'
                                        THEN COALESCE(o.metodo_pago, v.metodo_pago) ELSE v.metodo_pago END,
                                   v.total
                            FROM ventas_cabecera v
                            LEFT JOIN ventas_cabecera o ON o.id = v.id_venta_original
                                AND o.id_empresa = v.id_empresa AND o.id_sucursal = v.id_sucursal
                            WHERE v.id_caja = ?
                              AND NOT EXISTS (SELECT 1 FROM ventas_pagos p2 WHERE p2.id_venta_cabecera = v.id)
                              AND NOT (COALESCE(v.tipo_servicio, '') = 'devolucion' AND EXISTS (SELECT 1 FROM ventas_pagos p3 WHERE p3.id_venta_cabecera = v.id_venta_original))
                         ) as desglose
                         WHERE metodo_pago != 'Mixto' AND metodo_pago IS NOT NULL
                         GROUP BY metodo_pago";
            
            $stmtV = $pdo->prepare($sqlPagos);
            $stmtV->execute([$sesion['id'], $sesion['id'], $sesion['id']]);
            $ventas = $stmtV->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['status' => 'open', 'data' => $sesion, 'ventas' => $ventas]);
        } else {
            echo json_encode(['status' => 'closed']);
        }
    } 
    
    elseif ($action === 'open') {
        poscash_require_auth();
        poscash_require_csrf($input);

        $cajero = trim((string)($_SESSION['cajero'] ?? $input['cajero'] ?? 'Admin'));
        if ($cajero === '') {
            $cajero = 'Admin';
        }

        $monto = isset($input['monto']) && is_numeric($input['monto']) ? (float)$input['monto'] : 0.0;
        if ($monto < 0) {
            poscash_error('El monto inicial no puede ser negativo.', 422);
        }

        $fechaContable = date('Y-m-d');
        if (!empty($input['fecha']) && is_string($input['fecha'])) {
            $fechaTmp = trim($input['fecha']);
            $dt = DateTime::createFromFormat('Y-m-d', $fechaTmp);
            if ($dt && $dt->format('Y-m-d') === $fechaTmp) {
                $fechaContable = $fechaTmp;
            }
        }

        $lockName = 'pos_cash_open_' . $empresaID . '_' . $sucursalID . '_' . $almacenID;
        $stmtLock = $pdo->prepare("SELECT GET_LOCK(?, 5)");
        $stmtLock->execute([$lockName]);
        if ((int)$stmtLock->fetchColumn() !== 1) {
            poscash_error('No se pudo validar la caja abierta. Intente nuevamente.', 409);
        }

        $lockAcquired = true;
        $openResponse = null;
        try {
            $sesionAbierta = poscash_find_open_session($pdo, $empresaID, $sucursalID, $almacenID);
            if ($sesionAbierta) {
                if (!empty($input['usar_existente'])) {
                    $openResponse = [
                        'status' => 'success',
                        'reused' => true,
                        'session_id' => (int)$sesionAbierta['id'],
                        'data' => $sesionAbierta,
                    ];
                } else {
                    $openResponse = [
                        'status' => 'already_open',
                        'msg' => 'Ya existe una sesion de caja abierta para esta sucursal y almacen.',
                        'data' => $sesionAbierta,
                    ];
                }
            } else {
                $stmt = $pdo->prepare("INSERT INTO caja_sesiones
                    (id_usuario, id_empresa, nombre_cajero, monto_inicial, fecha_contable, id_sucursal, id_almacen, estado, fecha_apertura)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'ABIERTA', NOW())");

                if ($stmt->execute([
                    (int)($_SESSION['cajero_id'] ?? 0) ?: null,
                    $empresaID,
                    $cajero,
                    $monto,
                    $fechaContable,
                    $sucursalID,
                    $almacenID
                ])) {
                    $sessionId = (int)$pdo->lastInsertId();
                    push_notify(
                        $pdo,
                        'operador',
                        '🟢 Sesión de caja abierta',
                        "{$cajero} — fondo inicial $" . number_format($monto, 2),
                        '/marinero/pos.php',
                        'cash_session_opened'
                    );
                    $openResponse = ['status' => 'success'];
                } else {
                    $openResponse = ['status' => 'error', 'msg' => 'No se pudo abrir el turno en la BD'];
                }
            }
        } finally {
            if (!empty($lockAcquired)) {
                $stmtRelease = $pdo->prepare("SELECT RELEASE_LOCK(?)");
                $stmtRelease->execute([$lockName]);
            }
        }

        echo json_encode($openResponse ?: ['status' => 'error', 'msg' => 'No se pudo procesar la apertura de caja']);
    } 

    elseif ($action === 'close') {
        poscash_require_auth();
        poscash_require_csrf($input);

        // RECTIFICACIÓN: Incluir columna 'nota' y validación de ejecución
        $sql = "UPDATE caja_sesiones SET 
                    fecha_cierre = NOW(), 
                    monto_final_sistema = ?, 
                    monto_final_real = ?, 
                    diferencia = ?, 
                    nota = ?, 
                    estado = 'CERRADA' 
                    WHERE id = ? AND id_empresa = ? AND id_sucursal = ? AND id_almacen = ?";
        
        $stmt = $pdo->prepare($sql);
        $sessionId = isset($input['id']) && is_numeric($input['id']) ? (int)$input['id'] : 0;
        if ($sessionId <= 0) {
            poscash_error('Sesion de caja invalida.', 422);
        }

        $montoSistema = null;
        if (array_key_exists('sistema', $input) && is_numeric($input['sistema'])) {
            $montoSistema = (float)$input['sistema'];
        }

        if ($montoSistema === null) {
            // Compatibilidad con clientes viejos: recalcular aquí el monto esperado.
            $stmtSesion = $pdo->prepare("SELECT monto_inicial FROM caja_sesiones WHERE id = ? LIMIT 1");
            $stmtSesion->execute([$sessionId]);
            $montoInicial = (float)($stmtSesion->fetchColumn() ?: 0);

            $sqlPagosCierre = "SELECT COALESCE(SUM(monto_ajustado), 0) FROM (
                                    SELECT p.metodo_pago,
                                           (p.monto * v.total / NULLIF((SELECT SUM(m2.monto) FROM ventas_pagos m2 WHERE m2.id_venta_cabecera = v.id), 0)) as monto_ajustado
                                    FROM ventas_pagos p
                                    JOIN ventas_cabecera v ON p.id_venta_cabecera = v.id
                                    WHERE v.id_caja = ?
                                      AND p.metodo_pago != 'Mixto'
                                      AND p.metodo_pago IS NOT NULL
                                    UNION ALL
                                    SELECT p.metodo_pago,
                                           p.monto * v.total / NULLIF((SELECT SUM(p2.monto) FROM ventas_pagos p2 WHERE p2.id_venta_cabecera = v.id_venta_original), 0)
                                    FROM ventas_cabecera v
                                    JOIN ventas_pagos p ON p.id_venta_cabecera = v.id_venta_original
                                    WHERE v.id_caja = ? AND v.tipo_servicio = 'devolucion'
                                      AND NOT EXISTS (SELECT 1 FROM ventas_pagos p2 WHERE p2.id_venta_cabecera = v.id)
                                    UNION ALL
                                    SELECT CASE WHEN v.tipo_servicio = 'devolucion' AND v.metodo_pago = 'Devolución'
                                                THEN COALESCE(o.metodo_pago, v.metodo_pago) ELSE v.metodo_pago END, v.total
                                    FROM ventas_cabecera v
                                    LEFT JOIN ventas_cabecera o ON o.id = v.id_venta_original
                                        AND o.id_empresa = v.id_empresa AND o.id_sucursal = v.id_sucursal
                                    WHERE v.id_caja = ?
                                      AND NOT EXISTS (SELECT 1 FROM ventas_pagos p2 WHERE p2.id_venta_cabecera = v.id)
                                      AND NOT (COALESCE(v.tipo_servicio, '') = 'devolucion' AND EXISTS (SELECT 1 FROM ventas_pagos p3 WHERE p3.id_venta_cabecera = v.id_venta_original))
                               ) AS desglose
                               WHERE metodo_pago = 'Efectivo'";
            $stmtCash = $pdo->prepare($sqlPagosCierre);
            $stmtCash->execute([$sessionId, $sessionId, $sessionId]);
            $cashVentas = (float)($stmtCash->fetchColumn() ?: 0);
            $montoSistema = $montoInicial + $cashVentas;
        }

        $montoReal = isset($input['real']) && is_numeric($input['real']) ? (float)$input['real'] : 0.0;
        $nota = trim((string)($input['nota'] ?? ''));
        if (strlen($nota) > 500) {
            $nota = substr($nota, 0, 500);
        }

        $diff = $montoReal - $montoSistema;
        
        if ($stmt->execute([
            $montoSistema, 
            $montoReal, 
            $diff, 
            $nota, 
            $sessionId,
            $empresaID,
            $sucursalID,
            $almacenID
        ])) {
            if ($stmt->rowCount() < 1) {
                poscash_error('No se encontro una caja abierta para esta sucursal y almacen.', 404);
            }
            push_notify(
                $pdo,
                'operador',
                '🔴 Sesión de caja cerrada',
                'Caja #' . $sessionId . ' — diferencia $' . number_format($diff, 2),
                '/marinero/pos.php',
                'cash_session_closed'
            );
            echo json_encode(['status' => 'success']);
        } else {
            echo json_encode(['status' => 'error', 'msg' => 'No se pudo actualizar la base de datos']);
        }
    }

} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'msg' => $e->getMessage()]);
}
