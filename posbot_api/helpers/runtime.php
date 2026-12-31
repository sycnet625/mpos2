<?php
function bot_promo_job_defaults(array $job = []): array {
    return array_merge([
        'status' => 'scheduled',
        'last_schedule_key' => '',
        'next_run_at' => time() + 30,
        'current_index' => 0,
        'log' => [],
        'last_success_at' => '',
        'last_success_summary' => '',
        'last_error_at' => '',
        'last_error' => '',
        'last_error_verbose' => '',
        'last_run_started_at' => '',
        'last_run_finished_at' => '',
        'last_run_status' => '',
        'last_run_summary' => '',
        'current_run_started_at' => '',
        'current_run_success_count' => 0,
        'current_run_error_count' => 0,
        'total_success_runs' => 0,
        'total_failed_runs' => 0,
        'queue_note' => '',
    ], $job);
}

function bot_clone_promo_job(array $job): array {
    $now = time();
    $baseName = trim((string)($job['name'] ?? 'Campaña'));
    $newName = $baseName !== '' ? ($baseName . ' (Copia)') : ('Campaña ' . date('d/m H:i', $now) . ' (Copia)');
    return bot_promo_job_defaults([
        'id' => 'promo_' . date('Ymd_His', $now) . '_' . bin2hex(random_bytes(3)),
        'status' => !empty($job['schedule_enabled']) ? 'scheduled' : 'queued',
        'created_at' => date('c', $now),
        'created_by' => $_SESSION['admin_name'] ?? 'admin',
        'name' => mb_substr($newName, 0, 120),
        'campaign_group' => substr(trim((string)($job['campaign_group'] ?? 'General')), 0, 80) ?: 'General',
        'template_id' => substr(trim((string)($job['template_id'] ?? '')), 0, 80),
        'text' => trim((string)($job['text'] ?? '')),
        'banner_images' => array_values(is_array($job['banner_images'] ?? null) ? $job['banner_images'] : []),
        'outro_text' => trim((string)($job['outro_text'] ?? '')),
        'my_group_mode' => !empty($job['my_group_mode']),
        'include_reservables' => $job['include_reservables'] ?? true,
        'targets' => array_values(is_array($job['targets'] ?? null) ? $job['targets'] : []),
        'products' => array_values(is_array($job['products'] ?? null) ? $job['products'] : []),
        'min_seconds' => max(60, min(180, (int)($job['min_seconds'] ?? 60))),
        'max_seconds' => max(60, min(300, (int)($job['max_seconds'] ?? 120))),
        'schedule_enabled' => !empty($job['schedule_enabled']) ? 1 : 0,
        'schedule_time' => substr(trim((string)($job['schedule_time'] ?? '')), 0, 5),
        'schedule_days' => array_values(is_array($job['schedule_days'] ?? null) ? $job['schedule_days'] : []),
        'last_schedule_key' => '',
        'next_run_at' => !empty($job['schedule_enabled']) ? ($now + 30) : $now,
        'current_index' => 0,
        'log' => []
    ]);
}

function bot_require_admin_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'msg' => 'unauthorized']);
        exit;
    }
}

function bot_has_column(PDO $pdo, string $table, string $column): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->execute([$table, $column]);
    return (int)$st->fetchColumn() > 0;
}

function bot_table_exists(PDO $pdo, string $table): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $st->execute([$table]);
    return (int)$st->fetchColumn() > 0;
}

function bot_clean_wa_id(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') return '';
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if ($digits !== '') return substr($digits, 0, 40);
    $safe = preg_replace('/[^a-zA-Z0-9._-]/', '', $raw) ?? '';
    return substr($safe, 0, 40);
}

function bot_read_json_file(string $file, $default = []): array {
    if (!is_file($file)) return is_array($default) ? $default : [];
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') return is_array($default) ? $default : [];
    $json = json_decode($raw, true);
    return is_array($json) ? $json : (is_array($default) ? $default : []);
}

function bot_write_json_file(string $file, array $data): bool {
    $tmp = $file . '.tmp';

    // Codificar datos a JSON
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) return false;

    // Asegurarse que el directorio existe
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return false;
    }

    // Escribir a archivo temporal
    $bytesWritten = @file_put_contents($tmp, $json, LOCK_EX);
    if ($bytesWritten === false || $bytesWritten === 0) {
        @unlink($tmp);  // Limpiar archivo temporal si falló
        return false;
    }

    // Reemplazar archivo original con temporal
    if (!@rename($tmp, $file)) {
        @unlink($tmp);  // Limpiar archivo temporal si fallo el rename
        return false;
    }

    return true;
}

function bot_enqueue_bridge_job(array $job): bool {
    return bot_enqueue_bridge_jobs([$job]);
}

function bot_enqueue_bridge_jobs(array $jobs): bool {
    if (!$jobs) return false;
    $queue = bot_repo_read('bridge_outbox_file', ['jobs' => []]);
    $queue['jobs'] = is_array($queue['jobs'] ?? null) ? $queue['jobs'] : [];
    foreach ($jobs as $job) {
        $job['id'] = trim((string)($job['id'] ?? ('out_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)))));
        $job['created_at'] = $job['created_at'] ?? date('c');
        $job['status'] = $job['status'] ?? 'queued';
        $queue['jobs'][] = $job;
    }
    return bot_repo_write('bridge_outbox_file', $queue);
}

function bot_public_base_url(array $appCfg = []): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    $scheme = $https ? 'https' : 'http';
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''));
    if ($host === '') $host = trim((string)($_SERVER['SERVER_NAME'] ?? ''));
    $hostCheck = preg_replace('/:\d+$/', '', $host ?? '');
    if ($hostCheck !== '' && !in_array($hostCheck, ['127.0.0.1', 'localhost'], true)) {
        return $scheme . '://' . $host;
    }
    if ($appCfg === []) {
        global $config;
        $appCfg = is_array($config ?? null) ? $config : [];
    }
    $website = trim((string)($appCfg['website'] ?? ''));
    if ($website !== '') {
        if (!preg_match('~^https?://~i', $website)) $website = 'https://' . ltrim($website, '/');
        $parts = parse_url($website);
        if (!empty($parts['scheme']) && !empty($parts['host'])) {
            $origin = $parts['scheme'] . '://' . $parts['host'];
            if (!empty($parts['port'])) $origin .= ':' . (int)$parts['port'];
            return $origin;
        }
    }
    return function_exists('config_loader_public_origin')
        ? config_loader_public_origin($appCfg)
        : 'https://localhost';
}

function bot_public_product_image(string $sku): string {
    return bot_public_base_url() . "/image.php?code=" . rawurlencode($sku);
}

function bot_catalog_for_campaigns(PDO $pdo, array $config): array {
    $idEmpresa = (int)($config['id_empresa'] ?? 0);
    $idAlmacen = (int)($config['id_almacen'] ?? 1);
    $sql = "SELECT p.codigo, p.nombre, p.precio, p.es_reservable, COALESCE(SUM(s.cantidad),0) AS stock_total
            FROM productos p
            LEFT JOIN stock_almacen s ON s.id_producto = p.codigo AND s.id_almacen = ?
            WHERE p.activo = 1 AND p.id_empresa = ?
            GROUP BY p.codigo, p.nombre, p.precio, p.es_reservable
            ORDER BY p.nombre ASC
            LIMIT 500";
    $st = $pdo->prepare($sql);
    $st->execute([$idAlmacen, $idEmpresa]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function bot_my_group_campaign_payload(PDO $pdo, array $config, bool $includeReservables = true): array {
    $rows = bot_catalog_for_campaigns($pdo, $config);
    $products = [];
    $reservables = [];
    foreach ($rows as $r) {
        $sku = trim((string)($r['codigo'] ?? ''));
        if ($sku === '') continue;
        $name = trim((string)($r['nombre'] ?? $sku));
        $price = (float)($r['precio'] ?? 0);
        $stock = (float)($r['stock_total'] ?? 0);
        $isReservable = !empty($r['es_reservable']);
        if ($isReservable && !$includeReservables) continue;
        if ($stock > 0) {
            $products[] = [
                'id' => $sku,
                'name' => $name,
                'price' => $price,
                'image' => bot_public_product_image($sku),
                'stock' => $stock
            ];
        }
        if ($isReservable) {
            $reservables[] = $name;
        }
    }
    $outroLines = [];
    if ($reservables) {
        $outroLines[] = 'Productos reservables:';
        foreach ($reservables as $name) {
            $outroLines[] = '- ' . $name;
        }
    }
    $outroLines[] = 'En ' . preg_replace('#^https?://#i', '', rtrim(bot_public_base_url($config), '/')) . ' se pueden comprar automaticamente.';
    return [
        'products' => $products,
        'reservables' => $reservables,
        'outro_text' => implode("\n", $outroLines)
    ];
}

function bot_sanitize_shell_output(string $text): string {
    $lines = preg_split('/\R+/', trim($text)) ?: [];
    $clean = [];
    foreach ($lines as $line) {
        $l = trim($line);
        if ($l === '') continue;
        if (stripos($l, 'sudo: a password is required') !== false) continue;
        if (stripos($l, 'sudo: no tty present') !== false) continue;
        if (stripos($l, 'a terminal is required to read the password') !== false) continue;
        $clean[] = $l;
    }
    return trim(implode("\n", $clean));
}

function bot_is_bridge_process_running(): bool {
    $out = [];
    $code = 1;
    $pattern = escapeshellarg('wa_web_bridge/bridge.js');
    @exec('pgrep -f ' . $pattern . ' 2>/dev/null', $out, $code);
    return $code === 0 && !empty($out);
}

function bot_normalize_banner_images($input): array {
    $items = is_array($input) ? $input : [];
    $out = [];
    $hasSeen = [];
    foreach ($items as $img) {
        $url = trim((string)($img['url'] ?? $img));
        if ($url === '') continue;
        // Fix #19: validar URL — solo http/https
        if (!preg_match('~^https?://~i', $url)) continue;
        if (strlen($url) > 500) $url = substr($url, 0, 500);
        if (!empty($hasSeen[$url])) continue;
        $hasSeen[$url] = true;
        $out[] = [
            'url' => $url,
            'name' => substr(trim((string)($img['name'] ?? basename(parse_url($url, PHP_URL_PATH) ?: 'banner'))), 0, 180)
        ];
        if (count($out) >= 3) break;
    }
    return $out;
}

function bot_run_bridge_service_command(string $verb, ?string &$detail = null): bool {
    $verb = trim($verb);
    if ($verb === '') {
        $detail = 'Comando de servicio vacío.';
        return false;
    }
    $commands = [];
    foreach (bot_bridge_service_names() as $serviceName) {
        $commands[] = "/usr/bin/systemctl {$verb} {$serviceName} 2>&1";
        $commands[] = "/usr/bin/sudo -n /usr/bin/systemctl {$verb} {$serviceName} 2>&1";
    }
    $lastOut = '';
    foreach ($commands as $cmd) {
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);
        $lastOut = bot_sanitize_shell_output(implode("\n", $out));
        if ($code === 0) {
            $detail = $lastOut;
            return true;
        }
    }
    $detail = $lastOut !== '' ? $lastOut : 'Permisos insuficientes para systemctl desde PHP.';
    return false;
}

function bot_queue_bridge_control(array $command, ?string &$detail = null): bool {
    $controlFile = bot_repo_file('bridge_control_file');
    if ($controlFile === '') {
        $detail = 'No se encontró el archivo de control del bridge.';
        return false;
    }
    $command['requested_at'] = date('c');
    $command['request_id'] = substr(bin2hex(random_bytes(8)), 0, 16);
    $tmpFile = $controlFile . '.tmp';
    $json = json_encode($command, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        $detail = 'No se pudo serializar la orden al bridge.';
        return false;
    }
    if (@file_put_contents($tmpFile, $json) === false) {
        $detail = 'No se pudo escribir el archivo temporal de control del bridge.';
        return false;
    }
    if (!@rename($tmpFile, $controlFile)) {
        @unlink($tmpFile);
        $detail = 'No se pudo publicar la orden de control del bridge.';
        return false;
    }
    $detail = 'Orden enviada al bridge.';
    return true;
}

function bot_ensure_tables(PDO $pdo): void {
    global $config;
    $defaultBusinessName = trim((string)($config['marca_sistema_nombre'] ?? ''));
    if ($defaultBusinessName === '') {
        $defaultBusinessName = 'Sistema POS';
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_bot_config (
        id TINYINT PRIMARY KEY DEFAULT 1,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        auto_schedule_enabled TINYINT(1) NOT NULL DEFAULT 1,
        auto_off_start CHAR(5) NOT NULL DEFAULT '07:00',
        auto_off_end CHAR(5) NOT NULL DEFAULT '20:00',
        wa_mode ENUM('web','meta_api') NOT NULL DEFAULT 'web',
        bot_tone ENUM('premium','popular_cubano','formal_comercial','muy_cercano') NOT NULL DEFAULT 'muy_cercano',
        verify_token VARCHAR(120) DEFAULT NULL,
        wa_phone_number_id VARCHAR(80) DEFAULT NULL,
        wa_access_token TEXT DEFAULT NULL,
        business_name VARCHAR(120) DEFAULT 'Sistema POS',
        welcome_message TEXT,
        menu_intro TEXT,
        no_match_message TEXT,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_bot_sessions (
        wa_user_id VARCHAR(40) PRIMARY KEY,
        wa_name VARCHAR(120) DEFAULT NULL,
        cart_json TEXT,
        last_seen DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_bot_messages (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        wa_user_id VARCHAR(40) NOT NULL,
        direction ENUM('in','out') NOT NULL,
        msg_type VARCHAR(20) DEFAULT 'text',
        message_text TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_wa_created (wa_user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_bot_orders (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        id_pedido INT NOT NULL,
        wa_user_id VARCHAR(40) NOT NULL,
        total DECIMAL(10,2) NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pedido (id_pedido)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $seed = $pdo->prepare("INSERT IGNORE INTO pos_bot_config
        (id,enabled,verify_token,business_name,welcome_message,menu_intro,no_match_message)
        VALUES (1,0,'palweb_bot_verify',?,
        'Hola {{name}}. Bienvenido a {{business}}. Escribe MENU.',
        'Usa AGREGAR CODIGO CANTIDAD | CARRITO | CONFIRMAR',
        'No te entendi. Usa MENU, AGREGAR, CARRITO o CONFIRMAR')");
    $seed->execute([$defaultBusinessName]);

    if (!bot_has_column($pdo, 'pos_bot_config', 'wa_mode')) {
        $pdo->exec("ALTER TABLE pos_bot_config ADD COLUMN wa_mode ENUM('web','meta_api') NOT NULL DEFAULT 'web' AFTER enabled");
    }
    if (!bot_has_column($pdo, 'pos_bot_config', 'auto_schedule_enabled')) {
        $pdo->exec("ALTER TABLE pos_bot_config ADD COLUMN auto_schedule_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER enabled");
    }
    if (!bot_has_column($pdo, 'pos_bot_config', 'auto_off_start')) {
        $pdo->exec("ALTER TABLE pos_bot_config ADD COLUMN auto_off_start CHAR(5) NOT NULL DEFAULT '07:00' AFTER auto_schedule_enabled");
    }
    if (!bot_has_column($pdo, 'pos_bot_config', 'auto_off_end')) {
        $pdo->exec("ALTER TABLE pos_bot_config ADD COLUMN auto_off_end CHAR(5) NOT NULL DEFAULT '20:00' AFTER auto_off_start");
    }
    if (!bot_has_column($pdo, 'pos_bot_config', 'bot_tone')) {
        $pdo->exec("ALTER TABLE pos_bot_config ADD COLUMN bot_tone ENUM('premium','popular_cubano','formal_comercial','muy_cercano') NOT NULL DEFAULT 'muy_cercano' AFTER wa_mode");
    }
    $pdo->exec("UPDATE pos_bot_config SET wa_mode='web' WHERE wa_mode IS NULL OR wa_mode=''");
    $pdo->exec("UPDATE pos_bot_config SET bot_tone='muy_cercano' WHERE bot_tone IS NULL OR bot_tone=''");
    $pdo->exec("UPDATE pos_bot_config SET auto_off_start='07:00' WHERE auto_off_start IS NULL OR auto_off_start=''");
    $pdo->exec("UPDATE pos_bot_config SET auto_off_end='20:00' WHERE auto_off_end IS NULL OR auto_off_end=''");
}

function bot_cfg(PDO $pdo): array {
    try {
        $c = $pdo->query("SELECT * FROM pos_bot_config WHERE id=1")->fetch(PDO::FETCH_ASSOC);
        return $c ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function bot_session_exists(PDO $pdo, string $wa): bool {
    $st = $pdo->prepare("SELECT 1 FROM pos_bot_sessions WHERE wa_user_id=? LIMIT 1");
    $st->execute([$wa]);
    return (bool)$st->fetchColumn();
}

function bot_begin_autoreply_request(PDO $pdo, string $wa): void {
    bot_context_set('autoreply_request', true);
    if ($wa !== '' && !bot_session_exists($pdo, $wa)) {
        $pending = bot_context_get('new_client_notify', []);
        if (!is_array($pending)) $pending = [];
        $pending[$wa] = true;
        bot_context_set('new_client_notify', $pending);
    }
}

function bot_end_autoreply_request(string $wa = ''): void {
    bot_context_set('autoreply_request', false);
    if ($wa !== '') {
        $pending = bot_context_get('new_client_notify', []);
        if (!is_array($pending)) $pending = [];
        unset($pending[$wa]);
        bot_context_set('new_client_notify', $pending);
    }
}

function bot_valid_time_hhmm(string $value, string $fallback): string {
    $value = substr(trim($value), 0, 5);
    return preg_match('/^\d{2}:\d{2}$/', $value) ? $value : $fallback;
}

function bot_time_in_range(string $current, string $start, string $end): bool {
    if ($start === $end) {
        return true;
    }
    if ($start < $end) {
        return $current >= $start && $current < $end;
    }
    return $current >= $start || $current < $end;
}

function bot_autoreply_state(array $cfg, string $timezone = 'America/Havana'): array {
    $manualEnabled = !empty($cfg['enabled']);
    $scheduleEnabled = !empty($cfg['auto_schedule_enabled']);
    $start = bot_valid_time_hhmm((string)($cfg['auto_off_start'] ?? '07:00'), '07:00');
    $end = bot_valid_time_hhmm((string)($cfg['auto_off_end'] ?? '20:00'), '20:00');
    $tz = new DateTimeZone($timezone);
    $now = new DateTimeImmutable('now', $tz);
    $current = $now->format('H:i');
    $mutedBySchedule = $scheduleEnabled && bot_time_in_range($current, $start, $end);
    $effectiveEnabled = $manualEnabled && !$mutedBySchedule;
    $reason = $effectiveEnabled ? 'Autorepuesta activa.' : 'Autorepuesta desactivada manualmente.';
    if ($manualEnabled && $mutedBySchedule) {
        $reason = "Autorepuesta en apagado automatico de {$start} a {$end} (hora Habana).";
    } elseif ($manualEnabled && $scheduleEnabled && !$mutedBySchedule) {
        $reason = "Autorepuesta activa fuera de la franja {$start} a {$end} (hora Habana).";
    }
    return [
        'manual_enabled' => $manualEnabled ? 1 : 0,
        'schedule_enabled' => $scheduleEnabled ? 1 : 0,
        'auto_off_start' => $start,
        'auto_off_end' => $end,
        'timezone' => $timezone,
        'now_havana' => $now->format('Y-m-d H:i:s'),
        'now_havana_hm' => $current,
        'muted_by_schedule' => $mutedBySchedule ? 1 : 0,
        'effective_enabled' => $effectiveEnabled ? 1 : 0,
        'reason' => $reason,
    ];
}

function bot_log(PDO $pdo, string $wa, string $dir, string $txt, string $type='text'): void {
    $st = $pdo->prepare("INSERT INTO pos_bot_messages (wa_user_id,direction,msg_type,message_text) VALUES (?,?,?,?)");
    $st->execute([$wa,$dir,$type,$txt]);
}

function bot_queue_response(PDO $pdo, string $wa, string $type, array $payload): void {
    if ((bool)bot_context_get('autoreply_request', false)) {
        $liveCfg = bot_cfg($pdo);
        $liveReplyState = bot_autoreply_state($liveCfg);
        if (empty($liveReplyState['effective_enabled'])) {
            return;
        }
    }
    $row = ['wa_user_id' => $wa, 'type' => $type] + $payload;
    $outbox = bot_context_get('outbox', []);
    if (!is_array($outbox)) $outbox = [];
    $outbox[] = $row;
    bot_context_set('outbox', $outbox);
    $logText = trim((string)($payload['text'] ?? $payload['caption'] ?? $payload['url'] ?? ''));
    if ($logText !== '') bot_log($pdo, $wa, 'out', $logText, $type);
    $pending = bot_context_get('new_client_notify', []);
    if (!is_array($pending)) $pending = [];
    if (!empty($pending[$wa])) {
        $preview = trim((string)($payload['text'] ?? $payload['caption'] ?? ''));
        if ($preview === '') $preview = 'El bot respondió por primera vez a un cliente nuevo.';
        push_notify(
            $pdo,
            'operador',
            '🤖 Bot respondió a un cliente nuevo',
            "{$wa}" . ($preview !== '' ? " — " . mb_substr($preview, 0, 120) : ''),
            '/marinero/pos_bot.php',
            'bot_first_reply_new_client'
        );
        unset($pending[$wa]);
        bot_context_set('new_client_notify', $pending);
    }
}

function bot_send(PDO $pdo, array $cfg, string $wa, string $text): void {
    bot_queue_response($pdo, $wa, 'text', ['text' => $text]);
    // Modo local (si no hay token/phoneId). Integración Meta opcional.
}

function bot_take_outbox(): array {
    $out = bot_context_get('outbox', []);
    bot_context_set('outbox', []);
    return is_array($out) ? $out : [];
}

function bot_send_image(PDO $pdo, string $wa, string $url, string $caption=''): void {
    $url = trim($url);
    if ($url === '') return;
    bot_queue_response($pdo, $wa, 'image', ['url' => $url, 'caption' => trim($caption)]);
}

function bot_send_buttons(PDO $pdo, string $wa, string $body, array $buttons, string $title='', string $footer=''): void {
    $cleanButtons = [];
    foreach ($buttons as $b) {
        $txt = trim((string)$b);
        if ($txt === '') continue;
        $cleanButtons[] = $txt;
        if (count($cleanButtons) >= 3) break;
    }
    if (!$cleanButtons) {
        if (trim($body) !== '') bot_send($pdo, [], $wa, $body);
        return;
    }
    bot_queue_response($pdo, $wa, 'buttons', [
        'text' => trim($body),
        'buttons' => $cleanButtons,
        'title' => trim($title),
        'footer' => trim($footer)
    ]);
}

function bot_validate_bridge_for_campaign(): array {
    $running = bot_is_bridge_process_running();
    $statusFile = bot_bridge_status_file();
    $bridgeState = 'unknown';
    $bridgeMsg = 'Sin información';
    $sessionOk = false;
    $updatedAt = 0;
    if (is_file($statusFile)) {
        $raw = @file_get_contents($statusFile);
        $data = json_decode((string)$raw, true);
        if (is_array($data)) {
            $bridgeState = (string)($data['state'] ?? 'unknown');
            $bridgeMsg = (string)($data['msg'] ?? $data['message'] ?? $data['reason'] ?? $bridgeMsg);
            $sessionOk = !empty($data['session_ok']);
            $updatedAt = strtotime((string)($data['updated_at'] ?? '')) ?: 0;
            if ($updatedAt > 0 && (time() - $updatedAt) > 45) {
                $bridgeState = 'stale';
                $bridgeMsg = 'Estado desactualizado (>45s)';
            }
        }
    }
    $readyStates = ['ready', 'connected', 'authenticated'];
    $isStale = ($bridgeState === 'stale');
    $bridgeHealthy = $running && (
        in_array($bridgeState, $readyStates, true)
        || ($isStale && $sessionOk)
    );
    return [
        'ok' => $bridgeHealthy,
        'running' => $running,
        'state' => $bridgeState,
        'msg' => $bridgeMsg,
        'session_ok' => $sessionOk,
        'updated_at' => $updatedAt
    ];
}

function bot_update_job_product_data(PDO $pdo, array &$job): bool {
    if (empty($job['products']) || !is_array($job['products'])) return false;
    
    $skus = [];
    foreach ($job['products'] as $p) {
        if (!empty($p['id'])) $skus[] = $p['id'];
    }
    if (empty($skus)) return false;

    $placeholders = implode(',', array_fill(0, count($skus), '?'));
    $hasWholesale = bot_has_column($pdo, 'productos', 'precio_mayorista');
    // Fix #6: filtrar por id_empresa para multi-tenant
    global $config;
    $idEmpresa = (int)($config['id_empresa'] ?? 0);
    $sql = "SELECT codigo, precio " . ($hasWholesale ? ", COALESCE(precio_mayorista, 0) AS precio_mayorista" : "") . " 
            FROM productos 
            WHERE codigo IN ($placeholders)";
    $params = $skus;
    if ($idEmpresa > 0) {
        $sql .= " AND id_empresa = ?";
        $params[] = $idEmpresa;
    }
    
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $dbProducts = [];
    while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $dbProducts[$row['codigo']] = $row;
    }

    $changed = false;
    foreach ($job['products'] as &$p) {
        $sku = $p['id'] ?? '';
        if (isset($dbProducts[$sku])) {
            $dbP = $dbProducts[$sku];
            
            // Actualizar precio minorista si cambió
            $newRetail = (float)$dbP['precio'];
            if ($newRetail > 0 && abs(($p['retail_price'] ?? 0) - $newRetail) > 0.01) {
                $p['retail_price'] = $newRetail;
                $changed = true;
            }

            // Actualizar precio mayorista si cambió
            if ($hasWholesale) {
                $newWholesale = (float)$dbP['precio_mayorista'];
                if ($newWholesale > 0 && abs(($p['wholesale_price'] ?? 0) - $newWholesale) > 0.01) {
                    $p['wholesale_price'] = $newWholesale;
                    $changed = true;
                }
            }

            // El campo 'price' depende del 'price_mode'
            $mode = $p['price_mode'] ?? 'retail';
            $newPrice = ($mode === 'wholesale' && $hasWholesale) ? (float)$dbP['precio_mayorista'] : (float)$dbP['precio'];
            if ($newPrice > 0 && abs(($p['price'] ?? 0) - $newPrice) > 0.01) {
                $p['price'] = $newPrice;
                $changed = true;
            }
            
            // Actualizar imagen para forzar refresco de caché (mtime)
            $newImage = bot_public_product_image($sku);
            // Agregamos un timestamp para que el bridge descargue la versión más reciente
            $newImage .= "&t=" . time();
            if (($p['image'] ?? '') !== $newImage) {
                $p['image'] = $newImage;
                $changed = true;
            }
        }
    }
    return $changed;
}

function bot_process_scheduled_campaigns(PDO $pdo, array $cfg): array {
    $queue = bot_repo_read('promo_queue_file', ['jobs' => []]);
    $jobs = is_array($queue['jobs'] ?? null) ? $queue['jobs'] : [];
    $now = time();
    $today = (int)date('w');
    $processed = 0;
    $errors = [];
    $notifications = [];
    $bridgeStatus = bot_validate_bridge_for_campaign();
    $needsWrite = false;
    foreach ($jobs as &$job) {
        if ((string)($job['status'] ?? '') !== 'scheduled') continue;
        if (empty($job['schedule_enabled'])) continue;
        $scheduleDays = is_array($job['schedule_days'] ?? null) ? $job['schedule_days'] : [];
        if (!in_array($today, $scheduleDays, true)) continue;
        $scheduleTime = substr(trim((string)($job['schedule_time'] ?? '09:00')), 0, 5);
        if (!preg_match('/^\d{2}:\d{2}$/', $scheduleTime)) $scheduleTime = '09:00';
        $scheduledTs = strtotime(date('Y-m-d') . ' ' . $scheduleTime);
        $windowStart = $scheduledTs - 60;
        $windowEnd = $scheduledTs + 300;
        if ($now < $windowStart || $now > $windowEnd) {
            if ($now < $scheduledTs) continue;
            if (($now - $scheduledTs) > 3600) {
                $job['status'] = 'missed';
                $job['missed_at'] = date('c', $now);
                $job['log'] = is_array($job['log'] ?? null) ? $job['log'] : [];
                $job['log'][] = [
                    'at' => date('c', $now),
                    'type' => 'missed_window',
                    'ok' => false,
                    'target_id' => '',
                    'target_name' => '',
                    'messages_sent' => 0,
                    'error' => 'Ventana de horario perdida (>1h)'
                ];
                $needsWrite = true;
            }
            continue;
        }
        if (!empty($job['retry_count']) && $job['retry_count'] >= 3) continue;

        // ACTUALIZAR PRECIOS E IMÁGENES ANTES DE ENCOLAR
        bot_update_job_product_data($pdo, $job);

        $job['status'] = 'queued';
        $job['next_run_at'] = $now;
        $job['queue_note'] = 'Activada por scheduler';
        $job['log'] = is_array($job['log'] ?? null) ? $job['log'] : [];
        $job['log'][] = [
            'at' => date('c', $now),
            'type' => 'scheduler_queued',
            'ok' => true,
            'target_id' => '',
            'target_name' => '',
            'messages_sent' => 0,
            'error' => ''
        ];
        $needsWrite = true;
        $processed++;
        $notifications[] = [
            'id' => (string)($job['id'] ?? ''),
            'name' => (string)($job['name'] ?? 'Campaña sin nombre'),
            'group' => (string)($job['campaign_group'] ?? 'General')
        ];
    }
    unset($job);
    if ($needsWrite) {
        bot_repo_write('promo_queue_file', ['jobs' => $jobs]);
    }
    return [
        'processed' => $processed,
        'notifications' => $notifications,
        'bridge' => $bridgeStatus,
        'now' => date('c', $now),
        'today' => $today
    ];
}

function bot_retry_campaign_job(array &$job, int $now, int $maxRetries = 3): bool {
    $retryCount = (int)($job['retry_count'] ?? 0);
    if ($retryCount >= $maxRetries) return false;
    $job['retry_count'] = $retryCount + 1;
    $backoffSeconds = pow(2, $retryCount) * 60;
    $job['status'] = 'queued';
    $job['next_run_at'] = $now + $backoffSeconds;
    $job['log'] = is_array($job['log'] ?? null) ? $job['log'] : [];
    $job['log'][] = [
        'at' => date('c', $now),
        'type' => 'retry_scheduled',
        'ok' => true,
        'target_id' => '',
        'target_name' => '',
        'messages_sent' => 0,
        'error' => "Reintento {$job['retry_count']}/{$maxRetries} en {$backoffSeconds}s"
    ];
    return true;
}

function bot_mark_campaign_failed(PDO $pdo, array &$job, int $now, string $errorMsg): void {
    $job['status'] = 'failed';
    $job['last_error_at'] = date('c', $now);
    $job['last_error'] = mb_substr($errorMsg, 0, 200);
    $job['log'] = is_array($job['log'] ?? null) ? $job['log'] : [];
    $job['log'][] = [
        'at' => date('c', $now),
        'type' => 'failed',
        'ok' => false,
        'target_id' => '',
        'target_name' => '',
        'messages_sent' => 0,
        'error' => $errorMsg
    ];
    if (!empty($job['template_id'])) {
        push_notify(
            $pdo,
            'operador',
            '❌ Campaña fallida',
            "Campaña \"" . ($job['name'] ?? 'sin nombre') . "\" falló: {$errorMsg}",
            '/posbot/page.php',
            'bot_campaign_failed'
        );
    }
}
