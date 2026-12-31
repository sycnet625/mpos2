<?php

function pos_sync_config(?PDO $conexion = null, bool $recargar = false): array
{
    static $cache;
    $cache ??= new WeakMap();
    $conexion ??= $GLOBALS['pdo'] ?? null;
    if (!$recargar && $conexion && isset($cache[$conexion])) return $cache[$conexion];
    $data = null;
    if ($conexion) {
        try {
            $json = $conexion->query('SELECT datos FROM pos_sync_configuracion WHERE id=1')->fetchColumn();
            if (is_string($json)) $data = json_decode($json,true,512,JSON_THROW_ON_ERROR);
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '42S02') throw $e;
        }
    }
    if ($data === null) {
        $path = getenv('PALWEB_SYNC_CONFIG') ?: '/etc/palweb/sync-v2.json';
        $data = is_readable($path) ? json_decode(file_get_contents($path), true) : [];
    }
    if (!is_array($data) || !in_array($data['rol'] ?? '', ['lan', 'central'], true)
        || (int)($data['empresa'] ?? 0) < 1
        || ($data['rol'] === 'lan' && (int)($data['sucursal'] ?? 0) < 1)) $data = [];
    if ($conexion) $cache[$conexion] = $data;
    return $data;
}

function pos_sync_es_origen(int $empresa, int $sucursal): bool
{
    $cfg = pos_sync_config();
    return ($cfg['rol'] ?? '') === 'lan' && (int)$cfg['empresa'] === $empresa && (int)$cfg['sucursal'] === $sucursal;
}

function pos_sync_json(array $datos): string
{
    return json_encode($datos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function pos_sync_opciones_subida(): array
{
    return [
        'catalogo_lan'=>'Altas y cambios de productos simples y precios base',
        'precio_lan'=>'Precios específicos de mi sucursal',
        'imagen_lan'=>'Fotos de productos',
        'cierre_lan'=>'Cierres de caja',
        'estadistica_lan'=>'Estadísticas diarias de ventas y pagos',
    ];
}

function pos_sync_tipos_pausados(array $cfg): array
{
    $pausados = array_keys(array_diff_key(pos_sync_opciones_subida(),array_filter($cfg['subidas'] ?? [])));
    if (in_array('imagen_lan',$pausados,true)) $pausados[] = 'imagen_parte';
    return $pausados;
}

function pos_sync_filtro_subidas(array $cfg): array
{
    $pausados = pos_sync_tipos_pausados($cfg);
    return $pausados ? [' AND tipo NOT IN (' . implode(',',array_fill(0,count($pausados),'?')) . ')',$pausados] : ['',[]];
}

function pos_sync_operar(PDO $pdo, callable $fn): mixed
{
    $pdo->beginTransaction();
    try {
        $resultado = $fn();
        $pdo->commit();
        return $resultado;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function pos_sync_select(PDO $pdo, string $sql, array $params): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function pos_sync_outbox(PDO $pdo, int $empresa, int $sucursal, string $tipo, array $datos): void
{
    if (!pos_sync_es_origen($empresa, $sucursal)) return;
    if (!$pdo->inTransaction()) throw new LogicException('La cola de sincronización requiere una transacción de origen.');
    $pdo->prepare('INSERT INTO pos_sync_envios (empresa,sucursal,evento,tipo,datos) VALUES (?,?,?,?,?)')
        ->execute([$empresa, $sucursal, bin2hex(random_bytes(16)), $tipo, pos_sync_json($datos)]);
}

function pos_sync_venta(PDO $pdo, int $empresa, int $sucursal, int $idVenta, array $movimientos = []): void
{
    if (!pos_sync_es_origen($empresa, $sucursal)) return;
    $cabecera = pos_sync_select($pdo, 'SELECT * FROM ventas_cabecera WHERE id = ? AND id_empresa = ? AND id_sucursal = ?',
        [$idVenta, $empresa, $sucursal])[0] ?? null;
    if (!$cabecera || empty($cabecera['uuid_venta'])) throw new LogicException('Falta la referencia de venta para la sincronización.');
    $detalles = pos_sync_select($pdo, 'SELECT * FROM ventas_detalle WHERE id_venta_cabecera = ? ORDER BY id', [$idVenta]);
    $pagos = pos_sync_select($pdo, 'SELECT * FROM ventas_pagos WHERE id_venta_cabecera = ? ORDER BY id', [$idVenta]);
    pos_sync_outbox($pdo, $empresa, $sucursal, 'venta', compact('cabecera', 'detalles', 'pagos', 'movimientos'));
}

function pos_sync_instalar(PDO $pdo): void
{
    $ddl = [
        'pos_sync_configuracion' => 'id TINYINT UNSIGNED PRIMARY KEY, datos LONGTEXT NOT NULL',
        'pos_sync_fuentes' => 'empresa INT NOT NULL, sucursal INT NOT NULL,tipo VARCHAR(24) NOT NULL,
            referencia VARCHAR(80) NOT NULL, huella CHAR(64) NOT NULL, version BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (empresa,sucursal,tipo,referencia)',
        'pos_sync_escaneo' => 'empresa INT NOT NULL,sucursal INT NOT NULL,tipo VARCHAR(24) NOT NULL,
            posicion VARCHAR(80) NOT NULL, PRIMARY KEY (empresa,sucursal,tipo)',
        'pos_sync_aportes' => 'empresa INT NOT NULL,sucursal INT NOT NULL,tipo VARCHAR(24) NOT NULL,
            referencia VARCHAR(80) NOT NULL,version BIGINT UNSIGNED NOT NULL,datos LONGTEXT NOT NULL,
            estado VARCHAR(16) NOT NULL,motivo VARCHAR(255) NULL,actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (empresa,sucursal,tipo,referencia), INDEX revision (empresa,estado,actualizado)',
        'pos_sync_imagenes' => 'empresa INT NOT NULL,huella CHAR(64) NOT NULL,mime VARCHAR(32) NOT NULL,
            contenido MEDIUMBLOB NOT NULL,PRIMARY KEY (empresa,huella)',
        'pos_sync_imagen_partes' => 'empresa INT NOT NULL,huella CHAR(64) NOT NULL,
            parte SMALLINT UNSIGNED NOT NULL,contenido BLOB NOT NULL,PRIMARY KEY (empresa,huella,parte)',
        'pos_sync_control' => 'empresa INT NOT NULL, sucursal INT NOT NULL,
            solicitud BIGINT UNSIGNED NOT NULL DEFAULT 0, atendida BIGINT UNSIGNED NOT NULL DEFAULT 0,
            solicitada DATETIME NULL, atendida_en DATETIME NULL, cursor_informado BIGINT UNSIGNED NULL,
            pendientes_informados BIGINT UNSIGNED NULL, ultimo_contacto DATETIME NULL,
            revisado DATETIME NULL, revision LONGTEXT NULL, PRIMARY KEY (empresa,sucursal)',
        'pos_sync_en_vuelo' => 'empresa INT NOT NULL, sucursal INT NOT NULL, eventos TEXT NOT NULL, PRIMARY KEY (empresa,sucursal)',
        'pos_sync_envios' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, empresa INT NOT NULL, sucursal INT NOT NULL,
            evento CHAR(32) NOT NULL UNIQUE, tipo VARCHAR(24) NOT NULL, datos LONGTEXT NOT NULL,
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, confirmado DATETIME NULL,
            INDEX pendientes (empresa,sucursal,confirmado,id)',
        'pos_sync_estado' => 'empresa INT NOT NULL, sucursal INT NOT NULL,
            cursor_remoto BIGINT UNSIGNED NOT NULL DEFAULT 0, ultimo_intento DATETIME NULL,
            ultimo_exito DATETIME NULL, ultima_confirmacion DATETIME NULL, ultimo_error VARCHAR(500) NULL,
            PRIMARY KEY (empresa,sucursal)',
        'pos_sync_recibos' => 'empresa INT NOT NULL, sucursal INT NOT NULL, evento CHAR(32) NOT NULL,
            tipo VARCHAR(24) NOT NULL, datos LONGTEXT NOT NULL, recibido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (empresa,sucursal,evento), INDEX actividad (empresa,sucursal,recibido)',
        'pos_sync_ventas' => 'empresa INT NOT NULL, sucursal INT NOT NULL, uuid_venta VARCHAR(80) NOT NULL,
            evento CHAR(32) NOT NULL, fecha DATETIME NOT NULL, total DECIMAL(14,2) NOT NULL,
            PRIMARY KEY (empresa,sucursal,uuid_venta), INDEX ventas_fecha (empresa,fecha)',
        'pos_sync_saldos' => 'empresa INT NOT NULL, sucursal INT NOT NULL, almacen INT NOT NULL,
            sku VARCHAR(50) NOT NULL, movimiento BIGINT UNSIGNED NOT NULL, saldo DECIMAL(14,3) NOT NULL,
            recibido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (empresa,sucursal,almacen,sku)',
        'pos_sync_publicador' => 'empresa INT PRIMARY KEY',
        'pos_sync_publicaciones' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, empresa INT NOT NULL,
            sucursal INT NOT NULL, tipo VARCHAR(24) NOT NULL, datos LONGTEXT NOT NULL, INDEX flujo (empresa,sucursal,id)',
        'pos_sync_traslados' => 'empresa INT NOT NULL, referencia CHAR(32) NOT NULL,
            origen INT NOT NULL, almacen_origen INT NOT NULL, destino INT NOT NULL, almacen_destino INT NOT NULL,
            sku VARCHAR(50) NOT NULL, cantidad DECIMAL(12,3) NOT NULL, costo DECIMAL(12,2) NOT NULL,
            despachado DATETIME NOT NULL, recibido DATETIME NULL, PRIMARY KEY (empresa,referencia),
            INDEX entrada (empresa,destino,recibido), INDEX salida (empresa,origen,recibido)'
    ];
    foreach ($ddl as $tabla => $columnas) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `$tabla` ($columnas) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

function pos_sync_publicar(PDO $pdo, int $empresa, int $sucursal, string $tipo, array $datos): void
{
    // La fila de la empresa serializa las publicaciones hasta el COMMIT. Un lector
    // nunca avanza a una posición cuya predecesora aún no ha sido confirmada.
    if (!$pdo->inTransaction()) throw new LogicException('La publicación requiere una transacción.');
    $pdo->prepare('INSERT INTO pos_sync_publicador (empresa) VALUES (?) ON DUPLICATE KEY UPDATE empresa=VALUES(empresa)')
        ->execute([$empresa]);
    $pdo->prepare('INSERT INTO pos_sync_publicaciones (empresa,sucursal,tipo,datos) VALUES (?,?,?,?)')
        ->execute([$empresa, $sucursal, $tipo, pos_sync_json($datos)]);
}
