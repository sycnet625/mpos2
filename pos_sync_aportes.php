<?php
require_once __DIR__ . '/pos_sync_fuentes.php';
require_once __DIR__ . '/pos_sync_operaciones.php';

function pos_sync_sha(mixed $valor): string
{
    if (!is_string($valor) || !preg_match('/\A[0-9a-f]{64}\z/',$valor)) throw new DomainException('Huella de origen inválida.');
    return $valor;
}

function pos_sync_guardar_parte(PDO $pdo, int $empresa, array $datos): void
{
    $huella = pos_sync_sha($datos['huella'] ?? null);
    $parte = filter_var($datos['parte'] ?? null,FILTER_VALIDATE_INT,[
        'options'=>['min_range'=>0,'max_range'=>(int)ceil(POS_SYNC_TAMANO_IMAGEN/POS_SYNC_TAMANO_PARTE)-1]
    ]);
    $b64 = $datos['contenido'] ?? '';
    if ($parte === false || !is_string($b64) || strlen($b64)>POS_SYNC_TAMANO_PARTE*2) {
        throw new DomainException('Bloque de imagen inválido.');
    }
    $contenido = base64_decode($b64,true);
    if ($contenido === false || $contenido === '' || strlen($contenido)>POS_SYNC_TAMANO_PARTE) {
        throw new DomainException('Tamaño de bloque de imagen inválido.');
    }
    if (pos_sync_select($pdo,'SELECT huella FROM pos_sync_imagenes WHERE empresa=? AND huella=?',[$empresa,$huella])) return;
    $pdo->prepare('INSERT INTO pos_sync_imagen_partes (empresa,huella,parte,contenido) VALUES (?,?,?,?)
        ON DUPLICATE KEY UPDATE parte=VALUES(parte)')->execute([$empresa,$huella,$parte,$contenido]);
}

function pos_sync_ensamblar_imagen(PDO $pdo, int $empresa, array $ficha): void
{
    $huella = pos_sync_sha($ficha['huella'] ?? null);
    $bytes = filter_var($ficha['bytes'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>POS_SYNC_TAMANO_IMAGEN]]);
    if ($bytes === false) throw new DomainException('Tamaño de imagen inválido.');
    if (pos_sync_select($pdo,'SELECT huella FROM pos_sync_imagenes WHERE empresa=? AND huella=? FOR UPDATE',[$empresa,$huella])) return;
    $partes = pos_sync_select($pdo,'SELECT parte,contenido FROM pos_sync_imagen_partes WHERE empresa=? AND huella=?
        ORDER BY parte FOR UPDATE',[$empresa,$huella]);
    $contenido = '';
    foreach ($partes as $indice=>$parte) {
        if ((int)$parte['parte'] !== $indice) throw new DomainException('Faltan bloques de la imagen.');
        $contenido .= $parte['contenido'];
        if (strlen($contenido)>$bytes) throw new DomainException('La imagen supera el tamaño anunciado.');
    }
    $mime = pos_sync_imagen_mime($contenido);
    if (strlen($contenido)!==$bytes || !hash_equals($huella,hash('sha256',$contenido)) || !$mime) {
        throw new DomainException('La imagen recibida está incompleta o no coincide con su huella.');
    }
    $pdo->prepare('INSERT INTO pos_sync_imagenes (empresa,huella,mime,contenido) VALUES (?,?,?,?)')
        ->execute([$empresa,$huella,$mime,$contenido]);
    $pdo->prepare('DELETE FROM pos_sync_imagen_partes WHERE empresa=? AND huella=?')->execute([$empresa,$huella]);
}

function pos_sync_instalar_imagen(PDO $pdo, int $empresa, string $sku, string $huella): void
{
    $foto = pos_sync_select($pdo,'SELECT contenido FROM pos_sync_imagenes WHERE empresa=? AND huella=?',[$empresa,$huella])[0] ?? null;
    if (!$foto) throw new DomainException('La foto aún no llegó completa.');
    $carpeta = PRODUCT_IMAGE_PIPELINE_DIR . 'sync-aprobadas';
    if (!is_dir($carpeta) && !@mkdir($carpeta,0755,true) && !is_dir($carpeta)) {
        throw new RuntimeException('El servidor no puede crear la carpeta de fotos aprobadas.');
    }
    // Se publica un solo archivo completo. El anterior sigue disponible si falla la escritura.
    $temporal = $carpeta . '/' . bin2hex(random_bytes(12)) . '.tmp';
    try {
        if (file_put_contents($temporal,$foto['contenido']) !== strlen($foto['contenido'])
            || !@rename($temporal,$carpeta . '/' . $sku . '.img')) {
            throw new RuntimeException('No se pudo publicar la foto en el servidor central.');
        }
    } finally {
        if (is_file($temporal)) @unlink($temporal);
    }
}

function pos_sync_registrar_aporte(PDO $pdo, array $cfg, int $sucursal, string $tipo, array $datos): void
{
    $empresa = (int)$cfg['empresa'];
    if ($tipo === 'imagen_parte') {
        pos_sync_guardar_parte($pdo,$empresa,$datos);
        return;
    }
    $ref = $datos['referencia'] ?? '';
    $version = filter_var($datos['version'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $ficha = $datos['ficha'] ?? null;
    if (!$version || !is_array($ficha) || !is_string($ref) || $ref === '' || strlen($ref)>80) {
        throw new DomainException('Datos de sucursal incompletos.');
    }
    $previo = pos_sync_select($pdo,'SELECT version FROM pos_sync_aportes WHERE empresa=? AND sucursal=?
        AND tipo=? AND referencia=? FOR UPDATE',[$empresa,$sucursal,$tipo,$ref])[0] ?? [];
    if ((int)($previo['version'] ?? 0)>=$version) return;

    $estado = 'recibido';
    $motivo = null;
    if (in_array($tipo,['catalogo_lan','precio_lan','imagen_lan'],true)) {
        $sku = pos_sync_sku($ficha['codigo'] ?? null);
        $referencia = $tipo === 'imagen_lan' ? pos_sync_ref_foto($sku,(string)($ficha['ranura'] ?? 'principal')) : $sku;
        if ($ref !== $referencia) throw new DomainException('El SKU no coincide con la referencia.');
        $producto = pos_sync_select($pdo,'SELECT id_empresa FROM productos WHERE codigo=? FOR UPDATE',[$sku])[0] ?? null;
        $esPropio = $producto && (int)$producto['id_empresa'] === $empresa;
        $estado = 'revision';
        if ($tipo === 'catalogo_lan') {
            if (!$producto) {
                pos_sync_aplicar_catalogo($pdo,$empresa,$ficha);
                $estado = 'aplicado';
            } elseif ($esPropio && pos_sync_catalogo_ficha($pdo,$empresa,$sku) === $ficha) {
                $estado = 'aplicado';
            } else {
                $motivo = 'El SKU ya existe. Revise la ficha y los precios base antes de sustituirlos.';
            }
        } elseif ($tipo === 'precio_lan') {
            if (!array_key_exists('precio',$ficha) || ($ficha['precio'] !== null && !is_array($ficha['precio']))) {
                throw new DomainException('Tarifa de sucursal inválida.');
            }
            if (!$esPropio) {
                $motivo = 'Falta la ficha de este producto en la empresa.';
            } else {
                $precioActual = pos_sync_precio_ficha($pdo,$sucursal,$sku);
                $anterior = $datos['anterior'] ?? null;
                if ($precioActual === $ficha || $anterior === pos_sync_huella_datos($precioActual)
                    || ($anterior === null && $precioActual['precio'] === null)) {
                    if ($precioActual !== $ficha) pos_sync_aplicar_precio($pdo,$empresa,$sucursal,$ficha);
                    $estado = 'aplicado';
                } else {
                    $motivo = 'El precio de esta sucursal también cambió en el central.';
                }
            }
        } else {
            pos_sync_ensamblar_imagen($pdo,$empresa,$ficha);
            $motivo = $esPropio ? 'La imagen está lista para revisión.' : 'Primero incorpore el producto al catálogo de la empresa.';
        }
    } else {
        $almacen = (int)($ficha['id_almacen'] ?? 0);
        pos_sync_almacen_autorizado($cfg,$sucursal,$almacen);
        if ($tipo === 'cierre_lan') {
            if ((string)($ficha['id'] ?? '') !== $ref || !preg_match('/\A[1-9]\d*\z/',$ref)
                || empty($ficha['fecha_cierre'])) throw new DomainException('Cierre inválido.');
        } elseif ($tipo === 'estadistica_lan') {
            if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',(string)($ficha['dia'] ?? ''))
                || $ref !== $ficha['dia'] . ':' . $almacen) throw new DomainException('Período de estadísticas inválido.');
        } else {
            throw new DomainException('Tipo de aporte no admitido.');
        }
    }
    $pdo->prepare('INSERT INTO pos_sync_aportes (empresa,sucursal,tipo,referencia,version,datos,estado,motivo)
        VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE version=VALUES(version),datos=VALUES(datos),
        estado=VALUES(estado),motivo=VALUES(motivo),actualizado=NOW()')
        ->execute([$empresa,$sucursal,$tipo,$ref,$version,pos_sync_json($ficha),$estado,$motivo]);
}

function pos_sync_resolver_aporte(PDO $pdo, int $empresa, int $sucursal, string $tipo, string $ref, int $version, bool $aceptar,
    ?string $visto = null): void
{
    $fila = pos_sync_select($pdo,'SELECT version,datos,estado FROM pos_sync_aportes
        WHERE empresa=? AND sucursal=? AND tipo=? AND referencia=? FOR UPDATE',[$empresa,$sucursal,$tipo,$ref])[0] ?? [];
    if (($fila['estado'] ?? '') !== 'revision' || (int)$fila['version'] !== $version) {
        throw new DomainException('La propuesta cambió. Abra la revisión actual del Dashboard.');
    }
    if ($aceptar) {
        $ficha = json_decode($fila['datos'],true,128,JSON_THROW_ON_ERROR);
        $sku = pos_sync_sku($ficha['codigo']);
        $producto = pos_sync_select($pdo,'SELECT id_empresa FROM productos WHERE codigo=? FOR UPDATE',[$sku])[0] ?? null;
        if ($producto && (int)$producto['id_empresa'] !== $empresa) throw new DomainException('Ese SKU pertenece a otra empresa.');
        if ($visto !== null && !hash_equals($visto,pos_sync_huella_revision($pdo,$empresa,$sucursal,$tipo,$ficha))) {
            throw new DomainException('El dato del máster cambió desde que se abrió la revisión. Compruebe la propuesta de nuevo.');
        }
        if ($tipo === 'catalogo_lan') {
            pos_sync_aplicar_catalogo($pdo,$empresa,$ficha);
        } elseif ($tipo === 'precio_lan') {
            pos_sync_aplicar_precio($pdo,$empresa,$sucursal,$ficha);
        } elseif ($tipo === 'imagen_lan' && $producto) {
            $archivo = pos_sync_archivo_foto($sku,(string)($ficha['ranura'] ?? 'principal'));
            if ($archivo !== $sku && pos_sync_select($pdo,'SELECT codigo FROM productos WHERE codigo=? FOR UPDATE',[$archivo])) {
                throw new DomainException('La ranura coincide con el SKU de otro producto.');
            }
            pos_sync_instalar_imagen($pdo,$empresa,$archivo,pos_sync_sha($ficha['huella']));
            $pdo->prepare('UPDATE productos SET updated_at=CURRENT_TIMESTAMP WHERE codigo=? AND id_empresa=?')->execute([$sku,$empresa]);
        } else {
            throw new DomainException('Primero necesita una ficha de producto de la empresa.');
        }
    }
    $pdo->prepare('UPDATE pos_sync_aportes SET estado=?,motivo=NULL,actualizado=NOW()
        WHERE empresa=? AND sucursal=? AND tipo=? AND referencia=?')
        ->execute([$aceptar ? 'aplicado' : 'rechazado',$empresa,$sucursal,$tipo,$ref]);
}

function pos_sync_huella_revision(PDO $pdo, int $empresa, int $sucursal, string $tipo, array $ficha): string
{
    $sku = pos_sync_sku($ficha['codigo'] ?? null);
    $vigente = null;
    if ($tipo === 'catalogo_lan') {
        $vigente = pos_sync_catalogo_ficha($pdo,$empresa,$sku);
    } elseif ($tipo === 'precio_lan') {
        $vigente = pos_sync_precio_ficha($pdo,$sucursal,$sku);
    } elseif ($tipo === 'imagen_lan') {
        $archivo = pos_sync_archivo_foto($sku,(string)($ficha['ranura'] ?? 'principal'));
        $ruta = product_image_pipeline_find_existing_path($archivo);
        $vigente = $ruta ? @hash_file('sha256',$ruta) : null;
    }
    return pos_sync_huella_datos(['vigente'=>$vigente]);
}
