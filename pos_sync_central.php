<?php
require_once __DIR__ . '/pos_sync_operaciones.php';
require_once __DIR__ . '/pos_sync_aportes.php';

function pos_sync_almacen_autorizado(array $cfg, int $sucursal, int $almacen): void
{
    if (!in_array($almacen, $cfg['sucursales'][$sucursal]['almacenes'] ?? [], true)) {
        throw new DomainException('El almacén no está autorizado para esa sucursal.');
    }
}

function pos_sync_reflejar_movimiento(PDO $pdo, array $cfg, int $sucursal, array $mov): void
{
    $almacen = (int)($mov['id_almacen'] ?? 0);
    pos_sync_almacen_autorizado($cfg,$sucursal,$almacen);
    $sku = pos_sync_sku($mov['id_producto'] ?? null);
    $id = filter_var($mov['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$id || !preg_match('/\A-?\d{1,11}(?:\.\d{1,3})?\z/', (string)($mov['saldo_actual'] ?? ''))) {
        throw new DomainException('Movimiento o saldo inválido.');
    }
    // Es una proyección del saldo informado por el almacén propietario. Nunca
    // modifica el inventario operativo del servidor que recibe el evento.
    $pdo->prepare('INSERT INTO pos_sync_saldos (empresa,sucursal,almacen,sku,movimiento,saldo)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
        saldo=IF(VALUES(movimiento)>movimiento,VALUES(saldo),saldo),
        recibido=IF(VALUES(movimiento)>movimiento,NOW(),recibido),
        movimiento=GREATEST(movimiento,VALUES(movimiento))')
        ->execute([(int)$cfg['empresa'],$sucursal,$almacen,$sku,$id,$mov['saldo_actual']]);
}

function pos_sync_central_guardar(PDO $pdo, array $cfg, int $sucursal, array $evento): string
{
    $empresa = (int)$cfg['empresa'];
    $id = pos_sync_referencia($evento['evento'] ?? null);
    $tipo = $evento['tipo'] ?? '';
    $datos = $evento['datos'] ?? null;
    $tipos = ['venta','kardex','despacho','recepcion','imagen_parte',...array_keys(pos_sync_opciones_subida())];
    if (!is_array($datos) || !in_array($tipo,$tipos,true)) {
        throw new DomainException('Evento inválido.');
    }

    $json = pos_sync_json($datos);
    return pos_sync_operar($pdo, function () use ($pdo,$cfg,$empresa,$sucursal,$id,$tipo,$datos,$json) {
        try {
            $pdo->prepare('INSERT INTO pos_sync_recibos (empresa,sucursal,evento,tipo,datos) VALUES (?,?,?,?,?)')
                ->execute([$empresa,$sucursal,$id,$tipo,$json]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $previo = pos_sync_select($pdo, 'SELECT tipo,datos FROM pos_sync_recibos WHERE empresa=? AND sucursal=? AND evento=? FOR UPDATE',
                [$empresa,$sucursal,$id])[0];
            if ($previo['tipo'] !== $tipo || $previo['datos'] !== $json) throw new DomainException('El evento ya existe con otros datos.');
            return $id;
        }

        switch ($tipo) {
            case 'venta':
                $cab = $datos['cabecera'] ?? [];
                $uuid = $cab['uuid_venta'] ?? '';
                if ((int)($cab['id_empresa'] ?? 0) !== $empresa || (int)($cab['id_sucursal'] ?? 0) !== $sucursal
                    || !is_string($uuid) || $uuid === '' || strlen($uuid) > 80
                    || !is_array($datos['detalles'] ?? null) || !is_array($datos['pagos'] ?? null) || !is_array($datos['movimientos'] ?? null)) {
                    throw new DomainException('El ticket no pertenece a la sucursal o está incompleto.');
                }
                $almacen = (int)($cab['id_almacen'] ?? 0);
                pos_sync_almacen_autorizado($cfg,$sucursal,$almacen);
                $pdo->prepare('INSERT INTO pos_sync_ventas (empresa,sucursal,uuid_venta,evento,fecha,total) VALUES (?,?,?,?,?,?)')
                    ->execute([$empresa,$sucursal,$uuid,$id,$cab['fecha'],$cab['total']]);
                foreach ($datos['movimientos'] as $mov) {
                    if ((int)($mov['id_almacen'] ?? 0) !== $almacen) throw new DomainException('El movimiento no corresponde al almacén del ticket.');
                    pos_sync_reflejar_movimiento($pdo,$cfg,$sucursal,$mov);
                }
                break;
            case 'kardex':
                pos_sync_reflejar_movimiento($pdo,$cfg,$sucursal,$datos);
                break;
            case 'despacho':
                $datos = pos_sync_datos_traslado($datos);
                if ($datos['origen'] !== $sucursal) throw new DomainException('El traslado no pertenece al origen autenticado.');
                pos_sync_almacen_autorizado($cfg,$sucursal,$datos['almacen_origen']);
                pos_sync_almacen_autorizado($cfg,$datos['destino'],$datos['almacen_destino']);
                pos_sync_insertar_traslado($pdo,$empresa,$datos);
                pos_sync_publicar($pdo,$empresa,$datos['destino'],'despacho',$datos);
                break;
            case 'recepcion':
                $referencia = pos_sync_referencia($datos['referencia'] ?? null);
                $traslado = pos_sync_select($pdo, 'SELECT origen,recibido FROM pos_sync_traslados
                    WHERE empresa=? AND referencia=? AND destino=? FOR UPDATE', [$empresa,$referencia,$sucursal])[0] ?? null;
                if (!$traslado || $traslado['recibido']) throw new DomainException('El traslado no admite esta recepción.');
                $pdo->prepare('UPDATE pos_sync_traslados SET recibido=? WHERE empresa=? AND referencia=?')
                    ->execute([$datos['recibido'],$empresa,$referencia]);
                pos_sync_publicar($pdo,$empresa,(int)$traslado['origen'],'recepcion',$datos);
                break;
            default:
                pos_sync_registrar_aporte($pdo,$cfg,$sucursal,$tipo,$datos);
                break;
        }
        return $id;
    });
}

function pos_sync_central_descargar(PDO $pdo, int $empresa, int $sucursal, int $cursor): array
{
    $eventos = pos_sync_select($pdo, 'SELECT id,tipo,datos FROM pos_sync_publicaciones
        WHERE empresa=? AND sucursal IN (0,?) AND id>? ORDER BY id LIMIT 50', [$empresa,$sucursal,$cursor]);
    foreach ($eventos as &$evento) {
        $evento['id'] = (int)$evento['id'];
        $evento['datos'] = json_decode($evento['datos'], true, 512, JSON_THROW_ON_ERROR);
    }
    return $eventos;
}

function pos_sync_central_publicaciones(PDO $pdo, int $empresa, int $sucursal, int $cursor, int $limite): array
{
    $eventos = pos_sync_central_descargar($pdo,$empresa,$sucursal,$cursor);
    $bytes = 0;
    $lote = [];
    foreach ($eventos as $evento) {
        $peso = strlen(pos_sync_json($evento)) + 1;
        if ($lote && $bytes + $peso > $limite) break;
        $lote[] = $evento;
        $bytes += $peso;
    }
    return ['publicaciones'=>$lote,'mas'=>count($eventos) === 50 || count($lote) < count($eventos)];
}

function pos_sync_central_confirmados(PDO $pdo, int $empresa, int $sucursal, array $ids): array
{
    if (!$ids) return [];
    foreach ($ids as $id) pos_sync_referencia($id);
    $marcas = implode(',',array_fill(0,count($ids),'?'));
    $registrados = array_column(pos_sync_select($pdo,"SELECT evento FROM pos_sync_recibos
        WHERE empresa=? AND sucursal=? AND evento IN ($marcas)",[$empresa,$sucursal,...$ids]),'evento');
    $conjunto = array_fill_keys($registrados,true);
    $prefijo = [];
    foreach ($ids as $id) {
        if (!isset($conjunto[$id])) break;
        $prefijo[] = $id;
    }
    return $prefijo;
}
