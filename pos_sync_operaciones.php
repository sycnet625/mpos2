<?php
require_once __DIR__ . '/pos_sync_core.php';
require_once __DIR__ . '/pos_sync_fuentes.php';

function pos_sync_sku(mixed $valor): string
{
    if (!is_string($valor) || !preg_match('/\A[A-Za-z0-9_.-]{1,50}\z/', $valor)) throw new DomainException('SKU inválido.');
    return $valor;
}

function pos_sync_referencia(mixed $valor): string
{
    if (!is_string($valor) || !preg_match('/\A[0-9a-f]{32}\z/', $valor)) throw new DomainException('Referencia inválida.');
    return $valor;
}

function pos_sync_almacen(int $empresa, int $sucursal, int $almacen, PDO $pdo): void
{
    if (!pos_sync_select($pdo, 'SELECT id FROM almacenes WHERE id=? AND id_empresa=? AND id_sucursal=? AND COALESCE(activo,1)=1',
        [$almacen, $empresa, $sucursal])) throw new DomainException('El almacén no pertenece a la sucursal indicada o está inactivo.');
}

function pos_sync_catalogo(PDO $pdo, int $empresa, string $sku, int $destino): void
{
    if ($destino === 0) {
        $producto = pos_sync_select($pdo, 'SELECT codigo,nombre,categoria,precio,costo,precio_mayorista,activo,
            es_pos,es_servicio,es_cocina,es_materia_prima,es_elaborado,es_combo,unidad_medida,codigo_barra_1,codigo_barra_2
            FROM productos WHERE codigo=? AND id_empresa=?', [$sku,$empresa])[0] ?? null;
        if (!$producto) throw new DomainException('No existe el producto en esta empresa.');
        if ($producto['es_combo'] || $producto['es_elaborado']) {
            throw new DomainException('Los combos y elaborados requieren sincronizar su receta antes de publicar el catálogo.');
        }
        pos_sync_publicar($pdo, $empresa, 0, 'catalogo', $producto);
        return;
    }
    $cfg = pos_sync_config();
    if (!isset($cfg['sucursales'][$destino])) throw new DomainException('La sucursal no está autorizada para sincronizar.');
    if (!pos_sync_select($pdo, 'SELECT codigo FROM productos WHERE codigo=? AND id_empresa=?', [$sku,$empresa])) {
        throw new DomainException('No existe el producto en esta empresa.');
    }
    $precio = pos_sync_select($pdo, 'SELECT precio_costo,precio_venta,precio_mayorista FROM productos_precios_sucursal
        WHERE codigo_producto=? AND id_sucursal=?', [$sku,$destino])[0] ?? null;
    pos_sync_publicar($pdo, $empresa, $destino, 'precio', ['codigo'=>$sku, 'precio'=>$precio]);
}

function pos_sync_aplicar_catalogo(PDO $pdo, int $empresa, array $datos): void
{
    $codigo = pos_sync_sku($datos['codigo'] ?? null);
    $filas = pos_sync_select($pdo, 'SELECT id_empresa,es_combo,es_elaborado FROM productos WHERE codigo=? AND id_empresa=? FOR UPDATE',
        [$codigo, $empresa]);
    $campos = ['nombre','categoria','precio','costo','precio_mayorista','activo','es_pos','es_servicio','es_cocina',
        'es_materia_prima','unidad_medida','codigo_barra_1','codigo_barra_2'];
    $valores = [];
    foreach ($campos as $campo) {
        if (!array_key_exists($campo, $datos) || (!is_scalar($datos[$campo]) && $datos[$campo] !== null)) {
            throw new DomainException('Publicación de producto incompleta.');
        }
        $valores[] = $datos[$campo];
    }
    if ($filas) {
        if ($filas[0]['es_combo'] || $filas[0]['es_elaborado']) throw new DomainException('El SKU local tiene una receta o un combo.');
        $asignaciones = implode('=?,', $campos) . '=?';
        $pdo->prepare("UPDATE productos SET $asignaciones WHERE codigo=? AND id_empresa=?")
            ->execute([...$valores, $codigo, $empresa]);
    } else {
        $columnas = implode(',', $campos);
        $parametros = implode(',', array_fill(0, count($campos) + 2, '?'));
        $pdo->prepare("INSERT INTO productos (codigo,id_empresa,$columnas) VALUES ($parametros)")
            ->execute([$codigo, $empresa, ...$valores]);
    }
}

function pos_sync_aplicar_precio(PDO $pdo, int $empresa, int $sucursal, array $datos): void
{
    $sku = pos_sync_sku($datos['codigo'] ?? null);
    if (!pos_sync_select($pdo, 'SELECT codigo FROM productos WHERE codigo=? AND id_empresa=? FOR UPDATE', [$sku,$empresa])) {
        throw new DomainException('Publique el producto antes de publicar su precio de sucursal.');
    }
    $precio = $datos['precio'] ?? null;
    if ($precio === null) {
        $pdo->prepare('DELETE FROM productos_precios_sucursal WHERE codigo_producto=? AND id_sucursal=?')
            ->execute([$sku,$sucursal]);
    } else {
        foreach (['precio_costo','precio_venta','precio_mayorista'] as $campo) {
            if (!array_key_exists($campo, $precio) || ($precio[$campo] !== null && !is_numeric($precio[$campo]))) {
                throw new DomainException('Precio de sucursal inválido.');
            }
        }
        $pdo->prepare('INSERT INTO productos_precios_sucursal (codigo_producto,id_sucursal,precio_costo,precio_venta,precio_mayorista)
            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE precio_costo=VALUES(precio_costo),
            precio_venta=VALUES(precio_venta),precio_mayorista=VALUES(precio_mayorista)')
            ->execute([$sku,$sucursal,$precio['precio_costo'],$precio['precio_venta'],$precio['precio_mayorista']]);
    }
    $pdo->prepare('UPDATE productos SET updated_at=CURRENT_TIMESTAMP WHERE codigo=? AND id_empresa=?')->execute([$sku,$empresa]);
}

function pos_sync_datos_traslado(array $datos): array
{
    $datos = array_intersect_key($datos,array_flip([
        'referencia','sku','origen','destino','almacen_origen','almacen_destino','cantidad','costo','despachado'
    ]));
    $datos['referencia'] = pos_sync_referencia($datos['referencia'] ?? null);
    $datos['sku'] = pos_sync_sku($datos['sku'] ?? null);
    foreach (['origen','destino','almacen_origen','almacen_destino'] as $campo) {
        $datos[$campo] = filter_var($datos[$campo] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$datos[$campo]) throw new DomainException('Sucursal o almacén inválidos.');
    }
    if ($datos['origen'] === $datos['destino']) throw new DomainException('El traslado debe destinarse a otra sucursal.');
    $cantidad = (string)($datos['cantidad'] ?? '');
    if (!preg_match('/\A\d{1,9}(?:\.\d{1,3})?\z/', $cantidad) || (float)$cantidad <= 0) {
        throw new DomainException('Indique una cantidad positiva con hasta tres decimales.');
    }
    $datos['cantidad'] = $cantidad;
    return $datos;
}

function pos_sync_insertar_traslado(PDO $pdo, int $empresa, array $datos): void
{
    $pdo->prepare('INSERT INTO pos_sync_traslados (empresa,referencia,origen,almacen_origen,destino,almacen_destino,sku,cantidad,costo,despachado)
        VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$empresa,$datos['referencia'],$datos['origen'],$datos['almacen_origen'],
        $datos['destino'],$datos['almacen_destino'],$datos['sku'],$datos['cantidad'],$datos['costo'],$datos['despachado']]);
}

function pos_sync_stock_traslado(PDO $pdo, int $empresa, int $sucursal, int $almacen, string $sku): float
{
    $stock = pos_sync_select($pdo, 'SELECT cantidad FROM stock_almacen
        WHERE id_almacen=? AND id_sucursal=? AND id_producto=? FOR UPDATE', [$almacen,$sucursal,$sku]);
    $actual = (float)($stock[0]['cantidad'] ?? 0);
    $ultimo = pos_sync_select($pdo, 'SELECT saldo_actual FROM kardex WHERE id_empresa=? AND id_sucursal=?
        AND id_almacen=? AND id_producto=? ORDER BY id DESC LIMIT 1 FOR UPDATE', [$empresa,$sucursal,$almacen,$sku]);
    if (round($actual,3) !== round((float)($ultimo[0]['saldo_actual'] ?? 0),3)) {
        throw new DomainException('El saldo de inventario no coincide con el Kardex. Concilie el producto antes de registrar el traslado.');
    }
    return $actual;
}

function pos_sync_despachar(PDO $pdo, int $empresa, int $sucursal, array $input, string $usuario): void
{
    $input['origen'] = $sucursal;
    $datos = pos_sync_datos_traslado($input);
    pos_sync_almacen($empresa, $sucursal, $datos['almacen_origen'], $pdo);
    $mapa = pos_sync_config()['destinos'] ?? [];
    if (!in_array($datos['almacen_destino'], $mapa[$datos['destino']] ?? [], true)) {
        throw new DomainException('El destino no está configurado para despachar desde este servidor.');
    }

    $existente = pos_sync_select($pdo, 'SELECT referencia FROM pos_sync_traslados WHERE empresa=? AND referencia=? FOR UPDATE',
        [$empresa,$datos['referencia']]);
    if ($existente) return;

    $producto = pos_sync_select($pdo, 'SELECT costo FROM productos WHERE codigo=? AND id_empresa=? AND activo=1',
        [$datos['sku'],$empresa])[0] ?? null;
    if (!$producto) throw new DomainException('El SKU no está activo en esta empresa.');
    $stock = pos_sync_stock_traslado($pdo,$empresa,$sucursal,$datos['almacen_origen'],$datos['sku']);
    if ($stock < (float)$datos['cantidad']) throw new DomainException('Stock insuficiente para despachar.');
    $datos['despachado'] = date('Y-m-d H:i:s');
    $datos['costo'] = $producto['costo'] ?? '0';
    pos_sync_insertar_traslado($pdo, $empresa, $datos);
    require_once __DIR__ . '/kardex_engine.php';
    $kardex = new KardexEngine($pdo);
    $kardex->registrarMovimiento($datos['sku'],$datos['almacen_origen'],$sucursal,'AJUSTE',-(float)$datos['cantidad'],
        'Traslado salida ' . $datos['referencia'],$datos['costo'],$usuario,$datos['despachado'],$empresa);
    pos_sync_outbox($pdo, $empresa, $sucursal, 'despacho', $datos);
}

function pos_sync_recibir_traslado(PDO $pdo, int $empresa, int $sucursal, string $referencia, string $usuario): void
{
    $datos = pos_sync_select($pdo, 'SELECT * FROM pos_sync_traslados WHERE empresa=? AND destino=? AND referencia=? FOR UPDATE',
        [$empresa,$sucursal,$referencia])[0] ?? null;
    if (!$datos) throw new DomainException('No existe un traslado para esta sucursal.');
    if ($datos['recibido']) return;
    $almacen = (int)$datos['almacen_destino'];
    pos_sync_almacen($empresa, $sucursal, $almacen, $pdo);
    require_once __DIR__ . '/kardex_engine.php';
    $fecha = date('Y-m-d H:i:s');
    // Usa el mismo orden de bloqueo que una venta local.
    pos_sync_stock_traslado($pdo,$empresa,$sucursal,$almacen,$datos['sku']);
    $kardex = new KardexEngine($pdo);
    $kardex->registrarMovimiento($datos['sku'],$almacen,$sucursal,'ENTRADA',(float)$datos['cantidad'],
        'Traslado entrada ' . $referencia,$datos['costo'],$usuario,$fecha,$empresa);
    $pdo->prepare('UPDATE pos_sync_traslados SET recibido=? WHERE empresa=? AND referencia=?')->execute([$fecha,$empresa,$referencia]);
    pos_sync_outbox($pdo, $empresa, $sucursal, 'recepcion', ['referencia'=>$referencia, 'recibido'=>$fecha]);
}

function pos_sync_aplicar_publicacion(PDO $pdo, int $empresa, int $sucursal, array $evento): void
{
    $datos = $evento['datos'];
    $cfg = pos_sync_config($pdo);
    $desdeCentral = ($cfg['rol'] ?? '') === 'lan' && (int)$cfg['sucursal'] === $sucursal && (int)$cfg['empresa'] === $empresa;
    switch ($evento['tipo']) {
        case 'catalogo':
            $sku = pos_sync_sku($datos['codigo'] ?? null);
            if ($desdeCentral && !empty($cfg['subidas']['catalogo_lan'])) {
                $local = pos_sync_catalogo_ficha($pdo,$empresa,$sku);
                if ($local && array_intersect_key($datos,$local) != $local) {
                    pos_sync_fuente($pdo,$empresa,$sucursal,'catalogo_lan',$sku,$local);
                }
            }
            pos_sync_aplicar_catalogo($pdo, $empresa, $datos);
            if ($desdeCentral) pos_sync_fuente($pdo,$empresa,$sucursal,'catalogo_lan',$sku,pos_sync_catalogo_ficha($pdo,$empresa,$sku),false);
            break;
        case 'precio':
            $sku = pos_sync_sku($datos['codigo'] ?? null);
            if ($desdeCentral && !empty($cfg['subidas']['precio_lan'])) {
                $local = pos_sync_precio_ficha($pdo,$sucursal,$sku);
                if ($local != $datos) pos_sync_fuente($pdo,$empresa,$sucursal,'precio_lan',$sku,$local);
            }
            pos_sync_aplicar_precio($pdo, $empresa, $sucursal, $datos);
            if ($desdeCentral) pos_sync_fuente($pdo,$empresa,$sucursal,'precio_lan',$sku,pos_sync_precio_ficha($pdo,$sucursal,$sku),false);
            break;
        case 'despacho':
            $datos = pos_sync_datos_traslado($datos);
            if ($datos['destino'] !== $sucursal) throw new DomainException('El traslado tiene otro destino.');
            pos_sync_almacen($empresa, $sucursal, $datos['almacen_destino'], $pdo);
            pos_sync_insertar_traslado($pdo, $empresa, $datos);
            break;
        case 'recepcion':
            $pdo->prepare('UPDATE pos_sync_traslados SET recibido=? WHERE empresa=? AND origen=? AND referencia=?')
                ->execute([$datos['recibido'],$empresa,$sucursal,pos_sync_referencia($datos['referencia'])]);
            break;
        default:
            throw new DomainException('Publicación desconocida.');
    }
}
