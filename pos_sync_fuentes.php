<?php
require_once __DIR__ . '/pos_sync_core.php';
require_once __DIR__ . '/product_image_pipeline.php';

const POS_SYNC_TAMANO_IMAGEN = 5 * 1024 * 1024;
const POS_SYNC_TAMANO_PARTE = 48 * 1024;

function pos_sync_huella_datos(array $datos): string
{
    return hash('sha256',pos_sync_json($datos));
}

function pos_sync_catalogo_ficha(PDO $pdo, int $empresa, string $sku): ?array
{
    $fila = pos_sync_select($pdo,'SELECT codigo,nombre,categoria,precio,costo,precio_mayorista,activo,
        es_pos,es_servicio,es_cocina,es_materia_prima,unidad_medida,codigo_barra_1,codigo_barra_2
        FROM productos WHERE id_empresa=? AND codigo=? AND COALESCE(es_combo,0)=0 AND COALESCE(es_elaborado,0)=0',
        [$empresa,$sku])[0] ?? null;
    if (!$fila) return null;
    foreach (['precio','costo','precio_mayorista'] as $campo) {
        if ($fila[$campo] !== null) $fila[$campo] = number_format((float)$fila[$campo],2,'.','');
    }
    foreach (['activo','es_pos','es_servicio','es_cocina','es_materia_prima'] as $campo) {
        if ($fila[$campo] !== null) $fila[$campo] = (int)$fila[$campo];
    }
    return $fila;
}

function pos_sync_precio_ficha(PDO $pdo, int $sucursal, string $sku): array
{
    $precio = pos_sync_select($pdo,'SELECT precio_costo,precio_venta,precio_mayorista FROM productos_precios_sucursal
        WHERE id_sucursal=? AND codigo_producto=?',[$sucursal,$sku])[0] ?? null;
    if ($precio) {
        foreach ($precio as &$importe) {
            if ($importe !== null) $importe = number_format((float)$importe,2,'.','');
        }
        unset($importe);
    }
    return ['codigo'=>$sku,'precio'=>$precio];
}

function pos_sync_imagen_mime(string $contenido): ?string
{
    $datos = @getimagesizefromstring($contenido);
    $mime = $datos['mime'] ?? '';
    if (!$datos || $datos[0] < 1 || $datos[1] < 1 || $datos[0] * $datos[1] > 16000000
        || !in_array($mime,['image/jpeg','image/png','image/webp','image/avif'],true)) return null;
    return $mime;
}

function pos_sync_leer_imagen(string $sku): ?string
{
    if (is_file(product_image_pipeline_base_path($sku) . '.placeholder')) return null;
    $ruta = product_image_pipeline_find_existing_path($sku);
    if ($ruta === null) {
        foreach ([dirname(__DIR__) . '/assets/product_images/',sys_get_temp_dir() . '/palweb_product_images/'] as $base) {
            foreach (['.jpg','.webp','.avif','.jpeg','.png'] as $extension) {
                if (is_file($base . $sku . $extension)) {
                    $ruta = $base . $sku . $extension;
                    break 2;
                }
            }
        }
    }
    if ($ruta === null) return null;
    $contenido = @file_get_contents($ruta,false,null,0,POS_SYNC_TAMANO_IMAGEN + 1);
    if ($contenido === false || strlen($contenido) > POS_SYNC_TAMANO_IMAGEN || !pos_sync_imagen_mime($contenido)) {
        throw new DomainException("La imagen de $sku no es válida o supera 5 MiB.");
    }
    return $contenido;
}

function pos_sync_fuente(PDO $pdo, int $empresa, int $sucursal, string $tipo, string $ref, array $datos,
    bool $publicar = true, ?string $imagen = null): void
{
    $huella = pos_sync_huella_datos($datos);
    $anterior = pos_sync_select($pdo,'SELECT huella,version FROM pos_sync_fuentes
        WHERE empresa=? AND sucursal=? AND tipo=? AND referencia=? FOR UPDATE',[$empresa,$sucursal,$tipo,$ref])[0] ?? [];
    if (($anterior['huella'] ?? '') === $huella) return;
    // Los precios que heredan del catálogo no generan una baja en el primer escaneo.
    if (!$anterior && $tipo === 'precio_lan' && $datos['precio'] === null) $publicar = false;
    $version = (int)($anterior['version'] ?? 0) + ($publicar ? 1 : 0);
    if ($publicar) {
        if ($imagen !== null) {
            foreach (str_split($imagen,POS_SYNC_TAMANO_PARTE) as $indice=>$parte) {
                pos_sync_outbox($pdo,$empresa,$sucursal,'imagen_parte',[
                    'huella'=>$datos['huella'],'parte'=>$indice,'contenido'=>base64_encode($parte)
                ]);
            }
        }
        pos_sync_outbox($pdo,$empresa,$sucursal,$tipo,[
            'referencia'=>$ref,'version'=>$version,'anterior'=>$anterior['huella'] ?? null,'ficha'=>$datos
        ]);
    }
    $pdo->prepare('INSERT INTO pos_sync_fuentes (empresa,sucursal,tipo,referencia,huella,version)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE huella=VALUES(huella),version=VALUES(version)')
        ->execute([$empresa,$sucursal,$tipo,$ref,$huella,$version]);
}

function pos_sync_escaneo_posicion(PDO $pdo, int $empresa, int $sucursal, string $tipo, ?string $nueva = null): string
{
    if ($nueva === null) {
        return (string)(pos_sync_select($pdo,'SELECT posicion FROM pos_sync_escaneo WHERE empresa=? AND sucursal=? AND tipo=?',
            [$empresa,$sucursal,$tipo])[0]['posicion'] ?? '');
    }
    $pdo->prepare('INSERT INTO pos_sync_escaneo (empresa,sucursal,tipo,posicion) VALUES (?,?,?,?)
        ON DUPLICATE KEY UPDATE posicion=VALUES(posicion)')->execute([$empresa,$sucursal,$tipo,$nueva]);
    return $nueva;
}

function pos_sync_ref_foto(string $sku, string $ranura): string
{
    if (!in_array($ranura,['principal','extra1','extra2'],true)) throw new DomainException('Ranura de foto inválida.');
    return $sku . ($ranura === 'principal' ? '' : ':' . $ranura);
}

function pos_sync_archivo_foto(string $sku, string $ranura): string
{
    return str_replace(':','_',pos_sync_ref_foto($sku,$ranura));
}

function pos_sync_recoger_fotos(PDO $pdo, int $empresa, int $sucursal, string $sku, int &$bytes, array &$avisos): bool
{
    foreach (['principal','extra1','extra2'] as $ranura) {
        $archivo = pos_sync_archivo_foto($sku,$ranura);
        if ($ranura !== 'principal' && pos_sync_select($pdo,'SELECT codigo FROM productos WHERE codigo=?',[$archivo])) continue;
        try {
            $imagen = pos_sync_leer_imagen($archivo);
        } catch (DomainException $e) {
            $avisos[] = $e->getMessage();
            continue;
        }
        if ($imagen === null) continue;
        $ref = pos_sync_ref_foto($sku,$ranura);
        $media = ['codigo'=>$sku,'ranura'=>$ranura,'huella'=>hash('sha256',$imagen),'bytes'=>strlen($imagen)];
        $anterior = pos_sync_select($pdo,"SELECT huella FROM pos_sync_fuentes
            WHERE empresa=? AND sucursal=? AND tipo='imagen_lan' AND referencia=?",[$empresa,$sucursal,$ref])[0]['huella'] ?? '';
        if (pos_sync_huella_datos($media) === $anterior) continue;
        $existe = pos_sync_select($pdo,"SELECT referencia FROM pos_sync_fuentes
            WHERE empresa=? AND sucursal=? AND tipo='imagen_archivo' AND referencia=?",[$empresa,$sucursal,$media['huella']]);
        if (!$existe && $bytes > 0 && $bytes + strlen($imagen) > 6 * 1024 * 1024) return false;
        pos_sync_operar($pdo,static function () use ($pdo,$empresa,$sucursal,$ref,$media,$imagen,$existe) {
            pos_sync_fuente($pdo,$empresa,$sucursal,'imagen_lan',$ref,$media,true,$existe ? null : $imagen);
            if (!$existe) pos_sync_fuente($pdo,$empresa,$sucursal,'imagen_archivo',$media['huella'],['bytes'=>$media['bytes']],false);
        });
        if (!$existe) $bytes += strlen($imagen);
    }
    return true;
}

function pos_sync_recoger_productos(PDO $pdo, int $empresa, int $sucursal, array $opciones, array &$avisos): bool
{
    $posicion = pos_sync_escaneo_posicion($pdo,$empresa,$sucursal,'productos');
    $filas = pos_sync_select($pdo,'SELECT codigo FROM productos WHERE id_empresa=? AND codigo>? ORDER BY codigo LIMIT 250',[$empresa,$posicion]);
    $bytes = 0;
    foreach ($filas as $fila) {
        $sku = $fila['codigo'];
        if (!preg_match('/\A[A-Za-z0-9_.-]{1,50}\z/',$sku)) {
            $avisos[] = 'Hay SKU con formato no admitido.';
            $posicion = $sku;
            continue;
        }
        if (!empty($opciones['catalogo_lan']) || !empty($opciones['precio_lan'])) {
            pos_sync_operar($pdo,static function () use ($pdo,$empresa,$sucursal,$opciones,$sku) {
                if (!empty($opciones['catalogo_lan'])) {
                    $datos = pos_sync_catalogo_ficha($pdo,$empresa,$sku);
                    if ($datos) pos_sync_fuente($pdo,$empresa,$sucursal,'catalogo_lan',$sku,$datos);
                }
                if (!empty($opciones['precio_lan'])) {
                    pos_sync_fuente($pdo,$empresa,$sucursal,'precio_lan',$sku,pos_sync_precio_ficha($pdo,$sucursal,$sku));
                }
            });
        }
        if (!empty($opciones['imagen_lan']) && !pos_sync_recoger_fotos($pdo,$empresa,$sucursal,$sku,$bytes,$avisos)) {
            pos_sync_escaneo_posicion($pdo,$empresa,$sucursal,'productos',$posicion);
            return true;
        }
        $posicion = $sku;
    }
    $mas = count($filas) === 250;
    pos_sync_escaneo_posicion($pdo,$empresa,$sucursal,'productos',$mas ? $posicion : '');
    return $mas;
}

function pos_sync_recoger_cierres(PDO $pdo, int $empresa, int $sucursal): bool
{
    $posicion = (int)pos_sync_escaneo_posicion($pdo,$empresa,$sucursal,'cierres');
    $filas = pos_sync_select($pdo,"SELECT id,id_almacen,nombre_cajero,fecha_apertura,fecha_cierre,fecha_contable,
        monto_inicial,monto_final_sistema,monto_final_real,diferencia,nota FROM caja_sesiones
        WHERE id_empresa=? AND id_sucursal=? AND id>? AND estado='CERRADA' AND fecha_cierre IS NOT NULL ORDER BY id LIMIT 250",
        [$empresa,$sucursal,$posicion]);
    foreach ($filas as $fila) {
        $posicion = (int)$fila['id'];
        pos_sync_operar($pdo,static fn()=>pos_sync_fuente($pdo,$empresa,$sucursal,'cierre_lan',(string)$fila['id'],$fila));
    }
    $mas = count($filas) === 250;
    pos_sync_escaneo_posicion($pdo,$empresa,$sucursal,'cierres',$mas ? (string)$posicion : '');
    return $mas;
}

function pos_sync_recoger_estadisticas(PDO $pdo, int $empresa, int $sucursal): void
{
    $desde = date('Y-m-d',strtotime('-30 days'));
    $hasta = date('Y-m-d',strtotime('+1 day'));
    $params = [$empresa,$sucursal,$desde,$hasta];
    [$ventas,$pagos] = pos_sync_operar($pdo,static function () use ($pdo,$params) {
        $ventas = pos_sync_select($pdo,"SELECT DATE(fecha) AS dia,id_almacen,COUNT(*) AS tickets,
        SUM(total<0) AS devoluciones,SUM(CASE WHEN total>0 THEN total ELSE 0 END) AS bruto,
        SUM(CASE WHEN total<0 THEN total ELSE 0 END) AS reintegros,SUM(total) AS neto
        FROM ventas_cabecera WHERE id_empresa=? AND id_sucursal=? AND fecha>=? AND fecha<?
        GROUP BY DATE(fecha),id_almacen ORDER BY dia,id_almacen",$params);
        $pagos = pos_sync_select($pdo,"SELECT DATE(v.fecha) AS dia,v.id_almacen,p.metodo_pago,SUM(p.monto) AS importe
        FROM ventas_cabecera v JOIN ventas_pagos p ON p.id_venta_cabecera=v.id
        WHERE v.id_empresa=? AND v.id_sucursal=? AND v.fecha>=? AND v.fecha<?
        GROUP BY DATE(v.fecha),v.id_almacen,p.metodo_pago ORDER BY dia,v.id_almacen,p.metodo_pago",$params);
        return [$ventas,$pagos];
    });
    $porAlmacen = [];
    foreach ($pagos as $pago) {
        $porAlmacen[$pago['dia'] . ':' . $pago['id_almacen']][] = ['metodo'=>$pago['metodo_pago'],'importe'=>$pago['importe']];
    }
    foreach ($ventas as $fila) {
        $clave = $fila['dia'] . ':' . $fila['id_almacen'];
        $fila['pagos'] = $porAlmacen[$clave] ?? [];
        pos_sync_operar($pdo,static fn()=>pos_sync_fuente($pdo,$empresa,$sucursal,'estadistica_lan',$clave,$fila));
    }
}

function pos_sync_recoger_aportes(PDO $pdo, array $cfg, array &$fallos): bool
{
    $opciones = $cfg['subidas'] ?? [];
    if (!$opciones) return false;
    $empresa = (int)$cfg['empresa'];
    $sucursal = (int)$cfg['sucursal'];
    $mas = false;
    $avisos = [];
    try {
        if (!empty($opciones['catalogo_lan']) || !empty($opciones['precio_lan']) || !empty($opciones['imagen_lan'])) {
            $mas = pos_sync_recoger_productos($pdo,$empresa,$sucursal,$opciones,$avisos);
        }
    } catch (Throwable $e) {
        error_log('Recogida de catálogo LAN: ' . $e->getMessage());
        $fallos[] = 'No se pudo preparar el catálogo de la LAN.';
    }
    try {
        if (!empty($opciones['cierre_lan'])) $mas = pos_sync_recoger_cierres($pdo,$empresa,$sucursal) || $mas;
        if (!empty($opciones['estadistica_lan'])) pos_sync_recoger_estadisticas($pdo,$empresa,$sucursal);
    } catch (Throwable $e) {
        error_log('Recogida de cierres y estadísticas LAN: ' . $e->getMessage());
        $fallos[] = 'No se pudieron preparar todos los cierres o estadísticas.';
    }
    if ($avisos) $fallos[] = implode(' ',array_slice(array_unique($avisos),0,3));
    return $mas;
}
