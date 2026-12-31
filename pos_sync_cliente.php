<?php
require_once __DIR__ . '/pos_sync_operaciones.php';
require_once __DIR__ . '/pos_sync_red.php';
require_once __DIR__ . '/pos_sync_control.php';
require_once __DIR__ . '/pos_sync_fuentes.php';

function pos_sync_lote(PDO $pdo, int $empresa, int $sucursal, int $limite = 256 * 1024, array $cfg = []): array
{
    [$filtro,$tipos] = pos_sync_filtro_subidas($cfg);
    $filas = pos_sync_select($pdo,"SELECT evento,tipo,datos FROM pos_sync_envios
        WHERE empresa=? AND sucursal=? AND confirmado IS NULL $filtro
        ORDER BY CASE
            WHEN tipo IN ('venta','kardex','despacho','recepcion') THEN 0
            WHEN tipo IN ('imagen_parte','imagen_lan') THEN 2 ELSE 1 END,id LIMIT 50",[$empresa,$sucursal,...$tipos]);
    $lote = [];
    $bytes = 0;
    foreach ($filas as $fila) {
        $longitud = strlen($fila['datos']) + 200;
        if ($lote && $bytes + $longitud > $limite) break;
        if ($longitud > 900 * 1024) throw new RuntimeException('Evento demasiado grande: ' . $fila['evento']);
        $bytes += $longitud;
        $fila['datos'] = json_decode($fila['datos'],true,128,JSON_THROW_ON_ERROR);
        $lote[$fila['evento']] = $fila;
    }
    return $lote;
}

function pos_sync_confirmar(PDO $pdo, int $empresa, int $sucursal, array $ids, mixed $ack): int
{
    if (!is_array($ack) || !array_is_list($ack) || $ack !== array_slice($ids,0,count($ack))) {
        throw new PosSyncCorteRed('La confirmación del central llegó incompleta o es inválida.');
    }
    pos_sync_operar($pdo,static function () use ($pdo,$empresa,$sucursal,$ack) {
        if ($ack) {
            $lista = implode(',',array_fill(0,count($ack),'?'));
            $pdo->prepare("UPDATE pos_sync_envios SET confirmado=NOW()
                WHERE empresa=? AND sucursal=? AND evento IN ($lista) AND confirmado IS NULL")
                ->execute([$empresa,$sucursal,...$ack]);
            $pdo->prepare('UPDATE pos_sync_estado SET ultima_confirmacion=NOW() WHERE empresa=? AND sucursal=?')
                ->execute([$empresa,$sucursal]);
        }
        $pdo->prepare('DELETE FROM pos_sync_en_vuelo WHERE empresa=? AND sucursal=?')->execute([$empresa,$sucursal]);
    });
    return count($ack);
}

function pos_sync_aplicar_lote(PDO $pdo, int $empresa, int $sucursal, array $publicaciones, int &$cursor, int &$aplicados): void
{
    foreach ($publicaciones as $evento) {
        $id = filter_var($evento['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$cursor+1]]);
        if (!$id || !is_array($evento['datos'] ?? null)) throw new RuntimeException('Publicación fuera de secuencia.');
        try {
            pos_sync_operar($pdo,static function () use ($pdo,$empresa,$sucursal,$evento,$id,$cursor) {
                $estado = $pdo->prepare('UPDATE pos_sync_estado SET cursor_remoto=? WHERE empresa=? AND sucursal=? AND cursor_remoto=?');
                $estado->execute([$id,$empresa,$sucursal,$cursor]);
                if ($estado->rowCount() !== 1) throw new RuntimeException('La posición cambió durante la descarga.');
                pos_sync_aplicar_publicacion($pdo,$empresa,$sucursal,$evento);
            });
        } catch (Throwable $e) {
            $detalle = $e instanceof DomainException ? $e->getMessage() : 'Consulte el registro de PHP.';
            error_log("Error al aplicar publicación $id: " . $e->getMessage());
            throw new RuntimeException("Publicación $id: $detalle",0,$e);
        }
        $cursor = $id;
        $aplicados++;
    }
}

function pos_sync_ejecutar(PDO $pdo, array $cfg, ?callable $peticion = null, ?callable $pausa = null): array
{
    $empresa = (int)$cfg['empresa'];
    $sucursal = (int)$cfg['sucursal'];
    $lock = 'palweb_sync_' . substr(hash('sha256',$pdo->query('SELECT DATABASE()')->fetchColumn() . "/$empresa/$sucursal"),0,32);
    $bloqueo = pos_sync_select($pdo,'SELECT GET_LOCK(?,0) AS adquirido',[$lock])[0];
    if ((int)$bloqueo['adquirido'] !== 1) return ['en_curso'=>true];
    $pausa ??= static fn(int $intento) => usleep((1 << ($intento - 1)) * 1000000 + random_int(0,500000));
    $salida = ['enviados'=>0,'recibidos'=>0,'reintentos'=>0,'error'=>null,'continuar'=>false];
    $fallos = [];
    try {
        $pdo->prepare('INSERT INTO pos_sync_estado (empresa,sucursal,ultimo_intento) VALUES (?,?,NOW())
            ON DUPLICATE KEY UPDATE ultimo_intento=NOW()')->execute([$empresa,$sucursal]);
        $masFuentes = pos_sync_recoger_aportes($pdo,$cfg,$fallos);
        $peticion ??= pos_sync_transporte($cfg);
        $cursor = (int)pos_sync_select($pdo,'SELECT cursor_remoto FROM pos_sync_estado WHERE empresa=? AND sucursal=?',[$empresa,$sucursal])[0]['cursor_remoto'];
        $totalInicial = array_sum(array_column(pos_sync_pendientes_envio($pdo,$empresa,$sucursal,$cfg),'cantidad'));
        $incierto = pos_sync_select($pdo,'SELECT eventos FROM pos_sync_en_vuelo WHERE empresa=? AND sucursal=?',[$empresa,$sucursal]);
        $enVuelo = $incierto ? json_decode($incierto[0]['eventos'],true,128,JSON_THROW_ON_ERROR) : [];
        $limite = 256 * 1024;
        $subir = true;
        $bajar = true;
        $cortes = 0;
        $fin = hrtime(true) + 660_000_000_000;
        for ($n = 0; $n < 20 && ($subir || $bajar) && hrtime(true) < $fin; $n++) {
            try {
                if ($enVuelo) {
                    // El servidor pudo confirmar eventos antes de perderse la respuesta.
                    // Se consulta solo sus identificadores, incluso tras reiniciar la tarea.
                    $consulta = $peticion(['accion'=>'confirmar','eventos'=>$enVuelo]);
                    $salida['enviados'] += pos_sync_confirmar($pdo,$empresa,$sucursal,$enVuelo,$consulta['confirmados'] ?? null);
                    $enVuelo = [];
                }

                $lote = [];
                if ($subir) {
                    try {
                        $lote = pos_sync_lote($pdo,$empresa,$sucursal,$limite,$cfg);
                        if (!$lote) $subir = false;
                    } catch (RuntimeException $e) {
                        $fallos[] = 'Envío: ' . $e->getMessage();
                        $subir = false;
                    }
                }
                if (!$lote && !$bajar) break;
                $ids = array_keys($lote);
                if ($ids) {
                    $pdo->prepare('INSERT INTO pos_sync_en_vuelo (empresa,sucursal,eventos) VALUES (?,?,?)
                        ON DUPLICATE KEY UPDATE eventos=VALUES(eventos)')->execute([$empresa,$sucursal,pos_sync_json($ids)]);
                    $enVuelo = $ids;
                }

                $cuerpo = ['accion'=>'intercambiar','eventos'=>array_values($lote),'cursor_aplicado'=>$cursor,
                    'pendientes_lan'=>max(count($lote),$totalInicial-$salida['enviados'])];
                if ($bajar) $cuerpo += ['cursor'=>$cursor,'limite_descarga'=>$limite];
                $respuesta = $peticion($cuerpo);
                if ($ids) {
                    $confirmados = pos_sync_confirmar($pdo,$empresa,$sucursal,$ids,$respuesta['confirmados'] ?? null);
                    $salida['enviados'] += $confirmados;
                    $enVuelo = [];
                    if ($confirmados !== count($ids)) {
                        $fallos[] = 'Envío ' . $ids[$confirmados] . ': ' . ($respuesta['error'] ?? 'sin confirmación central.');
                        $subir = false;
                    }
                }
                if ($bajar) {
                    $publicaciones = $respuesta['publicaciones'] ?? null;
                    if (!is_array($publicaciones) || count($publicaciones) > 50 || !is_bool($respuesta['mas'] ?? null)) {
                        throw new PosSyncCorteRed('La descarga del central llegó incompleta.');
                    }
                    try {
                        pos_sync_aplicar_lote($pdo,$empresa,$sucursal,$publicaciones,$cursor,$salida['recibidos']);
                        $bajar = $respuesta['mas'];
                    } catch (Throwable $e) {
                        $fallos[] = 'Descarga: ' . $e->getMessage();
                        $bajar = false;
                    }
                }
                $cortes = 0;
                $limite = min(512 * 1024,$limite + 32 * 1024);
            } catch (PosSyncCorteRed $e) {
                if (++$cortes > 2) {
                    $fallos[] = $e->getMessage();
                    break;
                }
                $salida['reintentos']++;
                $limite = max(16 * 1024,intdiv($limite,2));
                $pausa($cortes);
            }
        }
        $salida['continuar'] = $subir || $bajar || $masFuentes;
    } catch (Throwable $e) {
        error_log('Sincronización entre servidores: ' . $e->getMessage());
        $fallos[] = $e instanceof PDOException ? 'Error en la base local. Consulte el registro de PHP.' : $e->getMessage();
    } finally {
        try {
            if ($fallos) {
                $salida['error'] = mb_substr(implode(' · ',$fallos),0,500);
                $pdo->prepare('UPDATE pos_sync_estado SET ultimo_error=? WHERE empresa=? AND sucursal=?')
                    ->execute([$salida['error'],$empresa,$sucursal]);
            } elseif ($salida['continuar']) {
                $pdo->prepare('UPDATE pos_sync_estado SET ultimo_error=NULL WHERE empresa=? AND sucursal=?')->execute([$empresa,$sucursal]);
            } else {
                $pdo->prepare('UPDATE pos_sync_estado SET ultimo_exito=NOW(),ultimo_error=NULL WHERE empresa=? AND sucursal=?')
                    ->execute([$empresa,$sucursal]);
            }
        } finally {
            pos_sync_select($pdo,'SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
    return $salida;
}
