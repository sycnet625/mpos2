<?php
require_once __DIR__ . '/pos_sync_red.php';

function pos_sync_control(PDO $pdo, int $empresa, int $sucursal): array
{
    return pos_sync_select($pdo,'SELECT * FROM pos_sync_control WHERE empresa=? AND sucursal=?',[$empresa,$sucursal])[0] ?? [];
}

function pos_sync_solicitar(PDO $pdo, int $empresa, int $sucursal): void
{
    $pdo->prepare('INSERT INTO pos_sync_control (empresa,sucursal,solicitud,solicitada) VALUES (?,?,1,NOW())
        ON DUPLICATE KEY UPDATE solicitada=IF(solicitud=atendida,NOW(),solicitada),
        solicitud=IF(solicitud=atendida,solicitud+1,solicitud)')->execute([$empresa,$sucursal]);
}

function pos_sync_atender(PDO $pdo, int $empresa, int $sucursal, int $solicitud): void
{
    if (!$solicitud) return;
    $pdo->prepare('UPDATE pos_sync_control SET atendida=?, atendida_en=NOW()
        WHERE empresa=? AND sucursal=? AND atendida<? AND solicitud>=?')
        ->execute([$solicitud,$empresa,$sucursal,$solicitud,$solicitud]);
}

function pos_sync_recuperar_muestra(PDO $pdo, int $empresa, int $sucursal): int
{
    $fila = pos_sync_select($pdo,'SELECT revision FROM pos_sync_control
        WHERE empresa=? AND sucursal=? AND revisado>=NOW()-INTERVAL 1 HOUR FOR UPDATE',[$empresa,$sucursal])[0] ?? [];
    $revision = json_decode($fila['revision'] ?? 'null',true);
    $ids = $revision['ausentes_en_central'] ?? [];
    if (!$ids || !empty($revision['error']) || count($ids)>20) {
        throw new DomainException('Revise de nuevo los recibos antes de solicitar su reenvío.');
    }
    foreach ($ids as $id) {
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/',$id)) throw new DomainException('La revisión contiene un identificador inválido.');
    }
    $marcas = implode(',',array_fill(0,count($ids),'?'));
    $stmt = $pdo->prepare("UPDATE pos_sync_envios SET confirmado=NULL
        WHERE empresa=? AND sucursal=? AND confirmado IS NOT NULL AND evento IN ($marcas)");
    $stmt->execute([$empresa,$sucursal,...$ids]);
    return $stmt->rowCount();
}

function pos_sync_debe_ejecutar(array $estado, array $control): bool
{
    if ((int)($control['solicitud'] ?? 0) > (int)($control['atendida'] ?? 0)) return true;
    if (!isset($estado['edad_intento'])) return true;
    // MySQL calcula la edad con su propio reloj para respetar la zona de la BD.
    if (empty($estado['ciclo_completo'])) return (int)$estado['edad_intento'] >= 300;
    return (int)$estado['edad_intento'] >= 3600;
}

function pos_sync_pendientes_envio(PDO $pdo, int $empresa, int $sucursal, array $cfg = []): array
{
    [$filtro,$tipos] = pos_sync_filtro_subidas($cfg);
    return pos_sync_select($pdo,"SELECT tipo,COUNT(*) AS cantidad FROM pos_sync_envios
        WHERE empresa=? AND sucursal=? AND confirmado IS NULL $filtro GROUP BY tipo",[$empresa,$sucursal,...$tipos]);
}

function pos_sync_pendientes_publicados(PDO $pdo, int $empresa, int $sucursal, int $cursor): array
{
    return pos_sync_select($pdo,'SELECT tipo,COUNT(*) AS cantidad FROM pos_sync_publicaciones
        WHERE empresa=? AND sucursal IN (0,?) AND id>? GROUP BY tipo',[$empresa,$sucursal,$cursor]);
}

function pos_sync_informar_contacto(PDO $pdo, int $empresa, int $sucursal, ?int $cursor, ?int $pendientes): void
{
    $pdo->prepare('INSERT INTO pos_sync_control (empresa,sucursal,cursor_informado,pendientes_informados,ultimo_contacto)
        VALUES (?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE
        pendientes_informados=COALESCE(VALUES(pendientes_informados),pendientes_informados),
        cursor_informado=COALESCE(VALUES(cursor_informado),cursor_informado),
        ultimo_contacto=NOW()')->execute([$empresa,$sucursal,$cursor,$pendientes]);
}

function pos_sync_revisar_lan(PDO $pdo, array $cfg, ?callable $peticion = null): array
{
    $empresa = (int)$cfg['empresa'];
    $sucursal = (int)$cfg['sucursal'];
    [$filtro,$tipos] = pos_sync_filtro_subidas($cfg);
    $envio = pos_sync_pendientes_envio($pdo,$empresa,$sucursal,$cfg);
    $total = array_sum(array_column($envio,'cantidad'));
    $cursor = (int)(pos_sync_select($pdo,'SELECT cursor_remoto FROM pos_sync_estado WHERE empresa=? AND sucursal=?',[$empresa,$sucursal])[0]['cursor_remoto'] ?? 0);
    $pendientes = array_column(pos_sync_select($pdo,"SELECT evento FROM pos_sync_envios
        WHERE empresa=? AND sucursal=? AND confirmado IS NULL $filtro ORDER BY id LIMIT 50",[$empresa,$sucursal,...$tipos]),'evento');
    $confirmados = array_column(pos_sync_select($pdo,'SELECT evento FROM pos_sync_envios
        WHERE empresa=? AND sucursal=? AND confirmado IS NOT NULL ORDER BY confirmado DESC,id DESC LIMIT 20',[$empresa,$sucursal]),'evento');
    $revision = ['envio'=>$envio,'descarga'=>null,'error'=>null,'muestra_pendientes'=>count($pendientes),
        'muestra_confirmados'=>count($confirmados),'ya_en_central'=>null,'ausentes_en_central'=>null];
    try {
        $peticion ??= pos_sync_transporte($cfg,12);
        $datos = $peticion(['accion'=>'revisar','cursor'=>$cursor,'pendientes_lan'=>$total,
            'pendientes'=>$pendientes,'confirmados_locales'=>$confirmados]);
        if (!is_array($datos['descarga'] ?? null) || !is_array($datos['ya_en_central'] ?? null)
            || !is_array($datos['ausentes_en_central'] ?? null)) {
            throw new DomainException('El servidor central no devolvió una revisión válida.');
        }
        $revision['descarga'] = $datos['descarga'];
        $revision['ya_en_central'] = count($datos['ya_en_central']);
        $revision['ausentes_en_central'] = $datos['ausentes_en_central'];
    } catch (DomainException | PosSyncCorteRed $e) {
        $revision['error'] = $e->getMessage();
    }
    $pdo->prepare('INSERT INTO pos_sync_control (empresa,sucursal,revision,revisado) VALUES (?,?,?,NOW())
        ON DUPLICATE KEY UPDATE revision=VALUES(revision), revisado=VALUES(revisado)')
        ->execute([$empresa,$sucursal,pos_sync_json($revision)]);
    return $revision;
}

function pos_sync_revisar_central(PDO $pdo, int $empresa, int $sucursal, int $cursor, array $pendientes, array $confirmados): array
{
    if (!array_is_list($pendientes) || !array_is_list($confirmados) || count($pendientes)>50 || count($confirmados)>20) {
        throw new DomainException('Muestra de revisión inválida.');
    }
    $ids = array_values(array_unique([...$pendientes,...$confirmados],SORT_REGULAR));
    foreach ($ids as $id) {
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/',$id)) throw new DomainException('Identificador de revisión inválido.');
    }
    $presentes = [];
    if ($ids) {
        $marcas = implode(',',array_fill(0,count($ids),'?'));
        $presentes = array_column(pos_sync_select($pdo,"SELECT evento FROM pos_sync_recibos
            WHERE empresa=? AND sucursal=? AND evento IN ($marcas)",[$empresa,$sucursal,...$ids]),'evento');
    }
    return ['descarga'=>pos_sync_pendientes_publicados($pdo,$empresa,$sucursal,$cursor),
        'ya_en_central'=>array_values(array_intersect($pendientes,$presentes)),
        'ausentes_en_central'=>array_values(array_diff($confirmados,$presentes))];
}
