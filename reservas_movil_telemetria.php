<?php
declare(strict_types=1);

const RMT_HISTORIAL_DIAS = 30;
const RMT_HISTORIAL_MAXIMO = 10000;
const RMT_VISTA_MAXIMO = 3000;

function reservas_movil_validar_diagnostico($raw): ?string
{
    if ($raw===null) return null;
    if (!is_array($raw)) throw new InvalidArgumentException('Diagnóstico inválido.');
    $data=[];
    foreach (['bateria'=>100,'pendientes'=>100000,'conflictos'=>100000,'errores'=>100000] as $key=>$max) {
        if (!isset($raw[$key])) continue;
        $value=filter_var($raw[$key],FILTER_VALIDATE_INT);
        if ($value===false || $value<0 || $value>$max) throw new InvalidArgumentException('Valor de diagnóstico inválido: '.$key);
        $data[$key]=$value;
    }
    foreach (['cargando','internet','ubicacion_fondo','gps_activo','notificaciones'] as $key) if (isset($raw[$key])) {
        if (!is_bool($raw[$key])) throw new InvalidArgumentException('Estado de diagnóstico inválido.');
        $data[$key]=$raw[$key];
    }
    foreach (['red'=>['wifi','movil','ethernet','otra','sin_red'],'permiso_ubicacion'=>['precisa','aproximada','sin_permiso']] as $key=>$allowed) {
        if (!isset($raw[$key])) continue;
        if (!in_array($raw[$key],$allowed,true)) throw new InvalidArgumentException('Permiso o red inválidos.');
        $data[$key]=$raw[$key];
    }
    foreach (['ultimo_contacto','ultima_sincronizacion'] as $key) {
        $value=filter_var($raw[$key]??0,FILTER_VALIDATE_INT);
        $data[$key]=$value!==false && $value>=946684800 && $value<=time()+300 ? date('Y-m-d H:i:s',$value) : null;
    }
    $error=$raw['error_sync']??''; if (!is_string($error)) throw new InvalidArgumentException('Error de diagnóstico inválido.');
    $data['error_sync']=mb_substr($error,0,255);
    return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
}

function reservas_movil_validar_terminal(array $input): array
{
    $id = (string)($input['terminal_id'] ?? '');
    if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $id)) throw new InvalidArgumentException('Terminal inválido.');
    $nombre = mb_substr(trim((string)($input['nombre'] ?? '')),0,150);
    if ($nombre === '') throw new InvalidArgumentException('Falta el nombre del terminal.');
    $estado = (string)($input['ubicacion_estado'] ?? 'sin_ubicacion');
    if (!in_array($estado,['actual','ultima_conocida','sin_permiso','ubicacion_desactivada','sin_ubicacion'],true)) throw new InvalidArgumentException('Estado de ubicación inválido.');
    $lat = $input['latitud'] ?? null;
    $lon = $input['longitud'] ?? null;
    $precision = $input['precision_m'] ?? null;
    $fechaUbicacion = null;
    if ($lat !== null || $lon !== null) {
        if (!is_numeric($lat) || !is_numeric($lon) || !is_finite((float)$lat) || !is_finite((float)$lon) || abs((float)$lat)>90 || abs((float)$lon)>180) throw new InvalidArgumentException('Coordenadas inválidas.');
        if (!in_array($estado,['actual','ultima_conocida'],true)) throw new InvalidArgumentException('Estado y coordenadas inconsistentes.');
        $timestamp = filter_var($input['ubicacion_timestamp'] ?? null,FILTER_VALIDATE_INT);
        if ($timestamp === false || $timestamp < 946684800 || $timestamp > time()+300) throw new InvalidArgumentException('Fecha de ubicación inválida.');
        if ($precision !== null && (!is_numeric($precision) || !is_finite((float)$precision) || (float)$precision<0 || (float)$precision>100000)) throw new InvalidArgumentException('Precisión inválida.');
        $fechaUbicacion = date('Y-m-d H:i:s',$timestamp);
        $lat = (float)$lat; $lon = (float)$lon;
        $precision = $precision !== null ? (float)$precision : null;
        if (time()-$timestamp>600) $estado = 'ultima_conocida';
    } else {
        if (in_array($estado,['actual','ultima_conocida'],true)) throw new InvalidArgumentException('Faltan las coordenadas.');
        $precision = null;
    }
    return [$id,$nombre,mb_substr((string)($input['modelo'] ?? ''),0,100),mb_substr((string)($input['android'] ?? ''),0,30),mb_substr((string)($input['app_version'] ?? ''),0,20),$lat,$lon,$precision,$estado,$fechaUbicacion,reservas_movil_validar_diagnostico($input['diagnostico']??null)];
}

function reservas_movil_asegurar_log(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS reservas_movil_terminal_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        id_empresa INT NOT NULL,
        id_sucursal INT NOT NULL,
        terminal_id CHAR(36) NOT NULL,
        nombre VARCHAR(150) NOT NULL,
        modelo VARCHAR(100) NOT NULL,
        android_version VARCHAR(30) NOT NULL,
        app_version VARCHAR(20) NOT NULL,
        latitud DECIMAL(10,7) NULL,
        longitud DECIMAL(10,7) NULL,
        precision_m DECIMAL(10,2) NULL,
        ubicacion_estado VARCHAR(30) NOT NULL,
        ubicacion_fecha DATETIME NULL,
        diagnostico LONGTEXT NULL,
        fecha DATETIME NOT NULL,
        hora DATETIME NOT NULL,
        UNIQUE KEY uq_terminal_hora (id_empresa,id_sucursal,terminal_id,hora),
        KEY idx_empresa_fecha (id_empresa,id_sucursal,fecha)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("ALTER TABLE reservas_movil_terminal_log ADD COLUMN IF NOT EXISTS diagnostico LONGTEXT NULL");
}

function reservas_movil_limitar_historial(PDO $pdo, int $empresa, int $sucursal, string $terminal): int
{
    $expire = $pdo->prepare('DELETE FROM reservas_movil_terminal_log WHERE id_empresa=? AND id_sucursal=? AND terminal_id=? AND hora<?');
    $expire->execute([$empresa,$sucursal,$terminal,date('Y-m-d H:i:s',time()-RMT_HISTORIAL_DIAS*86400)]);
    $deleted = $expire->rowCount();
    $offset = RMT_HISTORIAL_MAXIMO-1;
    $cutoff = $pdo->prepare('SELECT hora,id FROM reservas_movil_terminal_log WHERE id_empresa=? AND id_sucursal=? AND terminal_id=? ORDER BY hora DESC,id DESC LIMIT 1 OFFSET '.$offset);
    $cutoff->execute([$empresa,$sucursal,$terminal]);
    $row = $cutoff->fetch(PDO::FETCH_ASSOC);
    if (!$row) return $deleted;
    $delete = $pdo->prepare('DELETE FROM reservas_movil_terminal_log WHERE id_empresa=? AND id_sucursal=? AND terminal_id=? AND (hora<? OR (hora=? AND id<?))');
    $delete->execute([$empresa,$sucursal,$terminal,$row['hora'],$row['hora'],$row['id']]);
    return $deleted+$delete->rowCount();
}

function reservas_movil_rango_historial(array $input): array
{
    $desde = $input['desde'] ?? date('Y-m-d',strtotime('-6 days'));
    $hasta = $input['hasta'] ?? date('Y-m-d');
    foreach ([$desde,$hasta] as $value) {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$value)) throw new InvalidArgumentException('Fecha inválida.');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if (!$date || $date->format('Y-m-d')!==$value) throw new InvalidArgumentException('Fecha inválida.');
    }
    if ($desde>$hasta || strtotime($hasta)-strtotime($desde)>30*86400) throw new InvalidArgumentException('Selecciona un intervalo de hasta 31 días, con la fecha inicial anterior a la final.');
    return [$desde,$hasta];
}

function reservas_movil_historial_terminal(PDO $pdo, int $empresa, int $sucursal, string $terminal, ?string $desde=null, ?string $hasta=null): array
{
    $params = [$empresa,$sucursal,$terminal,date('Y-m-d H:i:s',time()-RMT_HISTORIAL_DIAS*86400)];
    $where = ' AND hora>=?';
    if ($desde!==null || $hasta!==null) {
        [$desde,$hasta] = reservas_movil_rango_historial(['desde'=>$desde,'hasta'=>$hasta]);
        $where .= ' AND hora>=? AND hora<?';
        $params[] = $desde.' 00:00:00';
        $params[] = date('Y-m-d',strtotime($hasta.' +1 day')).' 00:00:00';
    }
    $query = $pdo->prepare('SELECT id,terminal_id,nombre,modelo,android_version,app_version,fecha,hora,latitud,longitud,precision_m,ubicacion_estado,ubicacion_fecha,diagnostico FROM reservas_movil_terminal_log WHERE id_empresa=? AND id_sucursal=? AND terminal_id=?'.$where.' ORDER BY hora DESC,id DESC LIMIT '.RMT_VISTA_MAXIMO);
    $query->execute($params);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function reservas_movil_resumen_terminales(PDO $pdo, int $empresa, int $sucursal): array
{
    $query = $pdo->prepare('SELECT r.terminal_id,r.nombre,r.modelo,r.fecha,r.diagnostico,s.registros FROM reservas_movil_terminal_log r JOIN (SELECT terminal_id,MAX(hora) AS ultima_hora,COUNT(*) AS registros FROM reservas_movil_terminal_log WHERE id_empresa=? AND id_sucursal=? GROUP BY terminal_id) s ON s.terminal_id=r.terminal_id AND s.ultima_hora=r.hora WHERE r.id_empresa=? AND r.id_sucursal=? ORDER BY r.fecha DESC,r.id DESC');
    $query->execute([$empresa,$sucursal,$empresa,$sucursal]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function reservas_movil_validar_lote_terminal(array $input): array
{
    // Las APK anteriores siguen enviando un único registro horario.
    if (!array_key_exists('muestras',$input)) return [[reservas_movil_validar_terminal($input),null]];
    $samples = $input['muestras'];
    if (!is_array($samples) || !array_is_list($samples) || count($samples)<1 || count($samples)>100) throw new InvalidArgumentException('El lote debe contener entre 1 y 100 muestras.');
    $batch = [];
    $terminal = null;
    foreach ($samples as $sample) {
        if (!is_array($sample)) throw new InvalidArgumentException('Muestra inválida.');
        $timestamp = filter_var($sample['captura_timestamp'] ?? null,FILTER_VALIDATE_INT);
        if ($timestamp===false || $timestamp<946684800 || $timestamp>time()+300) throw new InvalidArgumentException('Fecha de captura inválida.');
        $data = reservas_movil_validar_terminal($sample);
        if ($terminal!==null && $terminal!==$data[0]) throw new InvalidArgumentException('El lote mezcla terminales.');
        $terminal = $data[0];
        $batch[] = [$data,$timestamp];
    }
    return $batch;
}

function reservas_movil_guardar_lote_terminal(PDO $pdo, int $empresa, int $sucursal, array $batch): void
{
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        foreach ($batch as [$data,$timestamp]) reservas_movil_guardar_terminal($pdo,$empresa,$sucursal,$data,$timestamp,false);
        reservas_movil_limitar_historial($pdo,$empresa,$sucursal,(string)$batch[0][0][0]);
        if ($ownTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function reservas_movil_guardar_terminal(PDO $pdo, int $empresa, int $sucursal, array $data, ?int $capturaTimestamp=null, bool $limitar=true): void
{
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare('INSERT INTO reservas_movil_terminal_log (id_empresa,id_sucursal,terminal_id,nombre,modelo,android_version,app_version,latitud,longitud,precision_m,ubicacion_estado,ubicacion_fecha,diagnostico,fecha,hora) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
        $momento = $capturaTimestamp===null ? date('Y-m-d H:00:00') : date('Y-m-d H:i:s',$capturaTimestamp);
        $insert->execute(array_merge([$empresa,$sucursal],$data,[date('Y-m-d H:i:s'),$momento]));
        if ($limitar) reservas_movil_limitar_historial($pdo,$empresa,$sucursal,(string)$data[0]);
        if ($ownTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

