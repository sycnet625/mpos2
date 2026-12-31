<?php
// ARCHIVO: config_loader.php
// Carga centralizada de la configuración desde pos.cfg
// Uso: require_once 'config_loader.php'; (provee $config global)
require_once __DIR__ . '/red_local.php';

if (!function_exists('config_loader_apply_session_context')) {
    function config_loader_apply_session_context(array &$config): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $sessionSuc = (int)($_SESSION['id_sucursal'] ?? 0);
        $sessionAlm = (int)($_SESSION['id_almacen'] ?? 0);
        $sessionEmp = (int)($_SESSION['id_empresa'] ?? 0);

        if ($sessionSuc > 0) {
            $config['id_sucursal'] = $sessionSuc;
        }
        if ($sessionAlm > 0) {
            $config['id_almacen'] = $sessionAlm;
        }
        if ($sessionEmp > 0) {
            $config['id_empresa'] = $sessionEmp;
        }
    }
}

if (!function_exists('config_loader_apply_user_context')) {
    function config_loader_apply_user_context(array &$config): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (!isset($GLOBALS['pdo']) || !($GLOBALS['pdo'] instanceof PDO)) {
            return;
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }

        try {
            $stmt = $GLOBALS['pdo']->prepare("
                SELECT id_empresa, id_sucursal, id_almacen
                FROM pos_user_contexts
                WHERE user_id = ? AND COALESCE(activo, 1) = 1
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $ctx = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ctx) {
                return;
            }

            $emp = (int)($ctx['id_empresa'] ?? 0);
            $suc = (int)($ctx['id_sucursal'] ?? 0);
            $alm = (int)($ctx['id_almacen'] ?? 0);

            if ($emp > 0) {
                $config['id_empresa'] = $emp;
            }
            if ($suc > 0) {
                $config['id_sucursal'] = $suc;
            }
            if ($alm > 0) {
                $config['id_almacen'] = $alm;
            }

            // CARGAR INFO DINÁMICA DE SUCURSAL (BANNER)
            if ($suc > 0) {
                $stmtS = $GLOBALS['pdo']->prepare("SELECT imagen_banner FROM sucursales WHERE id = ? LIMIT 1");
                $stmtS->execute([$suc]);
                $sBanner = $stmtS->fetchColumn();
                if ($sBanner) {
                    $config['sucursal_banner'] = $sBanner;
                }
            }
        } catch (Throwable $e) {
            // Mantener fallback a pos.cfg si la tabla no existe o falla el query.
        }
    }
}

if (!function_exists('config_loader_apply_subdomain_context')) {
    function config_loader_apply_subdomain_context(array &$config): void
    {
        $map = $config['subdomain_sucursal_map'] ?? [];
        if (empty($map) || !is_array($map)) return;

        $host = strtolower(trim($_SERVER['HTTP_HOST'] ?? ''));
        // Strip port if present (e.g. localhost:8080)
        if (str_contains($host, ':')) $host = explode(':', $host)[0];

        foreach ($map as $entry) {
            $entryHost = strtolower(trim((string)($entry['host'] ?? '')));
            if ($entryHost === '' || $entryHost !== $host) continue;

            $suc = (int)($entry['id_sucursal'] ?? 0);
            $alm = (int)($entry['id_almacen'] ?? 0);
            if ($suc > 0) $config['id_sucursal'] = $suc;
            if ($alm > 0) $config['id_almacen']  = $alm;
            break;
        }
    }
}

if (!function_exists('config_loader_system_name')) {
    function config_loader_system_name(string $fallback = 'PalWeb POS Marinero'): string
    {
        global $config;
        $value = trim((string)($config['marca_sistema_nombre'] ?? ''));
        return $value !== '' ? $value : $fallback;
    }
}

if (!function_exists('config_loader_company_name')) {
    function config_loader_company_name(string $fallback = 'MI TIENDA'): string
    {
        global $config;
        $value = trim((string)($config['marca_empresa_nombre'] ?? ($config['tienda_nombre'] ?? '')));
        return $value !== '' ? $value : $fallback;
    }
}

if (!function_exists('config_loader_public_origin')) {
    /**
     * Obtiene el origen público sin depender de un dominio compilado.
     * En web usa el host actual; en CLI/cron usa website de pos.cfg.
     */
    function config_loader_public_origin(?array $appConfig = null): string
    {
        if ($appConfig === null) {
            global $config;
            $appConfig = is_array($config ?? null) ? $config : [];
        }

        $host = trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''));
        // Conservar el puerto y los accesos locales: en LAN pueden ser el único
        // origen accesible. El sitio público configurado solo es fallback de CLI.
        if ($host !== '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
                || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
            return ($https ? 'https' : 'http') . '://' . $host;
        }

        $website = trim((string)($appConfig['website'] ?? ($appConfig['sitio_web'] ?? '')));
        if ($website !== '' && !preg_match('~^https?://~i', $website)) {
            $website = 'https://' . ltrim($website, '/');
        }
        $parts = $website !== '' ? parse_url($website) : false;
        if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
            $origin = strtolower($parts['scheme']) . '://' . $parts['host'];
            if (!empty($parts['port'])) $origin .= ':' . (int)$parts['port'];
            return rtrim($origin, '/');
        }

        return 'https://localhost';
    }
}

if (!function_exists('config_loader_public_url')) {
    function config_loader_public_url(string $path = '', ?array $appConfig = null): string
    {
        $path = '/' . ltrim($path, '/');
        return rtrim(config_loader_public_origin($appConfig), '/') . ($path === '/' ? '' : $path);
    }
}

if (!isset($config)) {
    $configFile = __DIR__ . '/pos.cfg';
    $config = [
        "marca_sistema_nombre" => "PalWeb POS Marinero",
        "marca_sistema_logo" => "",
        "marca_empresa_nombre" => "MI TIENDA",
        "marca_empresa_logo" => "",
        "tienda_nombre" => "MI TIENDA",
        "direccion" => "",
        "telefono" => "",
        "email" => "",
        "website" => "",
        "shop_price_mode" => "normal",
        "shop_price_custom_pct" => 0,
        "shop_price_round_to_5" => true,
        "nit" => "",
        "cuenta_bancaria" => "",
        "banco" => "",
        "mensaje_final" => "¡Gracias por su compra!",
        "id_empresa" => 1,
        "id_sucursal" => 1,
        "id_almacen" => 1,
        "mostrar_materias_primas" => false,
        "mostrar_servicios" => true,
        "comandas_cocina_activas" => false,
        "categorias_ocultas" => [],
        "mensajeria_tarifa_km" => 150,
        "cajeros" => [],
        "numero_tarjeta" => "",
        "titular_tarjeta" => "",
        "banco_tarjeta" => "Bandec / BPA",
        // Diseño del ticket
        "ticket_logo" => "",
        "ticket_slogan" => "",
        "ticket_mostrar_uuid" => false,
        "ticket_mostrar_canal" => true,
        "ticket_mostrar_cajero" => true,
        "ticket_mostrar_qr" => true,
        "ticket_mostrar_items_count" => true,
        // Facturación
        "factura_pos_auto_registro" => true,
        // Multi-divisa y métodos de pago
        "tipo_cambio_usd"    => 385.00,
        "tipo_cambio_mlc"    => 310.00,
        "moneda_default_pos" => "CUP",
        "metodos_pago" => [
            ["id"=>"Efectivo",      "nombre"=>"Efectivo",      "icono"=>"fa-money-bill-wave","color_bootstrap"=>"success","activo"=>true,"requiere_codigo"=>false,"aplica_pos"=>true, "aplica_shop"=>true, "es_transferencia"=>false,"es_especial"=>false,"texto_especial"=>""],
            ["id"=>"Transferencia", "nombre"=>"Transferencia", "icono"=>"fa-university",     "color_bootstrap"=>"primary","activo"=>true,"requiere_codigo"=>true, "aplica_pos"=>true, "aplica_shop"=>true, "es_transferencia"=>true, "es_especial"=>false,"texto_especial"=>""],
            ["id"=>"Tarjeta",       "nombre"=>"Tarjeta/Gasto", "icono"=>"fa-credit-card",    "color_bootstrap"=>"warning","activo"=>true,"requiere_codigo"=>false,"aplica_pos"=>true, "aplica_shop"=>false,"es_transferencia"=>false,"es_especial"=>false,"texto_especial"=>""],
        ],
    ];

    if (file_exists($configFile)) {
        $loaded = json_decode(file_get_contents($configFile), true);
        if ($loaded) {
            $config = array_merge($config, $loaded);
        }
    }

    // Prioridad:
    // 1) Contexto guardado en sesión (PIN/cajero u otros flujos)
    // 2) Contexto dinámico por usuario ERP logueado
    $currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $isShop = in_array($currentScript, [
        'shop.php', 'shop2.php', 'shop_premium.php', 'ventas_api.php',
        'pos_config_premium.php',
        'manifest-shop.php', 'manifest-pos.php'
    ], true);

    if ($isShop) {
        config_loader_apply_subdomain_context($config);
    } else {
        config_loader_apply_user_context($config);
        config_loader_apply_session_context($config);
    }
}
