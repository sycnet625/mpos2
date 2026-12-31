<?php
require_once __DIR__ . '/pos_sync_red.php';

function pos_sync_id_config(mixed $valor): int
{
    $id = filter_var($valor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);
    if ($id === false) throw new DomainException('Indique un identificador positivo de sucursal o almacén.');
    return $id;
}

function pos_sync_config_lista(string $valor): array
{
    $partes = preg_split('/[\s,]+/',trim($valor),-1,PREG_SPLIT_NO_EMPTY);
    if (!$partes || count($partes) > 100) throw new DomainException('Indique entre 1 y 100 almacenes por sucursal.');
    return array_values(array_unique(array_map('pos_sync_id_config',$partes)));
}

function pos_sync_destinos_config(string $texto, int $sucursal): array
{
    if (strlen($texto) > 8192) throw new DomainException('La lista de destinos es demasiado extensa.');
    $destinos = [];
    foreach (preg_split('/\R/',trim($texto),-1,PREG_SPLIT_NO_EMPTY) as $linea) {
        $campos = explode(':',$linea,2);
        if (count($campos) !== 2) throw new DomainException('Escriba cada destino como sucursal: almacén, almacén.');
        $destino = pos_sync_id_config(trim($campos[0]));
        if ($destino === $sucursal || isset($destinos[$destino])) throw new DomainException('Cada destino debe ser otra sucursal y aparecer una sola vez.');
        $destinos[$destino] = pos_sync_config_lista($campos[1]);
    }
    return $destinos;
}

function pos_sync_guardar_configuracion(PDO $pdo, int $empresa, int $sucursal, array $input): array
{
    $accion = $input['accion'] ?? '';
    $anterior = pos_sync_config($pdo,true);
    if ($anterior && (int)$anterior['empresa'] !== $empresa) throw new DomainException('Otra empresa ya tiene configurada la sincronización de este servidor.');
    $rol = $input['rol'] ?? ($anterior['rol'] ?? '');
    if (!in_array($rol,['lan','central'],true) || ($anterior && $anterior['rol'] !== $rol)) {
        throw new DomainException('El rol de un servidor ya configurado se conserva para proteger sus colas y posiciones.');
    }
    if ($rol === 'lan' && (!$sucursal || ($anterior && (int)$anterior['sucursal'] !== $sucursal))) {
        throw new DomainException('Abra el Dashboard de la sucursal que pertenece a este servidor LAN.');
    }
    pos_sync_instalar($pdo);
    return pos_sync_operar($pdo,static function () use ($pdo,$empresa,$sucursal,$input,$accion,$anterior,$rol) {
        $fila = pos_sync_select($pdo,'SELECT datos FROM pos_sync_configuracion WHERE id=1 FOR UPDATE',[])[0] ?? null;
        $cfg = $fila ? json_decode($fila['datos'],true,512,JSON_THROW_ON_ERROR) : $anterior;
        if ($cfg && ($cfg['rol'] !== $rol || (int)$cfg['empresa'] !== $empresa
            || ($rol === 'lan' && (int)$cfg['sucursal'] !== $sucursal))) {
            throw new DomainException('La configuración cambió. Recargue el Dashboard.');
        }
        $cfg = array_replace($cfg,['rol'=>$rol,'empresa'=>$empresa]);
        $credencial = null;

        if ($accion === 'configurar') {
            $cfg['nombre'] = mb_substr(trim((string)($input['nombre'] ?? '')),0,80);
            $cfg['url_central'] = pos_sync_url_central(trim((string)($input['url_central'] ?? '')));
            if ($rol === 'lan') {
                $clave = trim((string)($input['clave'] ?? ''));
                $cfg['clave'] = $clave !== '' ? $clave : ($cfg['clave'] ?? '');
                if (!preg_match('/\A[0-9a-f]{64}\z/',$cfg['clave'])) throw new DomainException('Pegue la clave hexadecimal de 64 caracteres generada en el central.');
                $cfg['sucursal'] = $sucursal;
                $cfg['destinos'] = pos_sync_destinos_config((string)($input['destinos'] ?? ''),$sucursal);
            }
        } elseif ($accion === 'configurar_subidas' && $rol === 'lan' && !empty($cfg['sucursal'])) {
            $subidas = is_array($input['subidas'] ?? null) ? $input['subidas'] : [];
            $cfg['subidas'] = [];
            foreach (pos_sync_opciones_subida() as $tipo=>$etiqueta) {
                if (in_array($tipo,$subidas,true)) $cfg['subidas'][$tipo] = true;
            }
        } elseif ($accion === 'autorizar_sucursal' && $rol === 'central') {
            $id = pos_sync_id_config($input['sucursal_sync'] ?? null);
            $almacenes = pos_sync_config_lista((string)($input['almacenes_sync'] ?? ''));
            $registro = $cfg['sucursales'][$id] ?? [];
            if (empty($registro['clave_sha256']) || !empty($input['rotar_clave'])) {
                $credencial = bin2hex(random_bytes(32));
                $registro['clave_sha256'] = hash('sha256',$credencial);
            }
            $registro['nombre'] = mb_substr(trim((string)($input['nombre_sucursal'] ?? '')),0,80);
            $registro['almacenes'] = $almacenes;
            $cfg['sucursales'][$id] = $registro;
        } else {
            throw new DomainException('Acción de configuración inválida.');
        }

        $pdo->prepare('INSERT INTO pos_sync_configuracion (id,datos) VALUES (1,?)
            ON DUPLICATE KEY UPDATE datos=VALUES(datos)')->execute([pos_sync_json($cfg)]);
        return ['mensaje'=>$accion === 'autorizar_sucursal' ? 'Sucursal autorizada para intercambiar datos.' : 'Configuración guardada.',
            'credencial'=>$credencial];
    });
}
