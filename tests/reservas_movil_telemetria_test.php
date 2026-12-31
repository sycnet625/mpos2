<?php
declare(strict_types=1);
require_once __DIR__ . '/../reservas_movil_telemetria.php';
function telemetry_check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function telemetry_reject(array $input): void { try { reservas_movil_validar_terminal($input); } catch (InvalidArgumentException $e) { return; } throw new RuntimeException('Se aceptó un registro inválido.'); }
$base = ['terminal_id'=>'12345678-1234-1234-1234-123456789abc','nombre'=>'Terminal prueba','modelo'=>'Android de prueba','android'=>'14','app_version'=>'1.5','ubicacion_estado'=>'actual','latitud'=>23.1136,'longitud'=>-82.3666,'precision_m'=>12.5,'ubicacion_timestamp'=>time()];
$data = reservas_movil_validar_terminal($base);
telemetry_check($data[5]===23.1136 && $data[6]===-82.3666 && $data[8]==='actual','Coordenadas incorrectas.');
$old = $base; $old['ubicacion_timestamp']=time()-7200;
telemetry_check(reservas_movil_validar_terminal($old)[8]==='ultima_conocida','Se presentó una ubicación antigua como actual.');
$none = $base; unset($none['latitud'],$none['longitud'],$none['precision_m'],$none['ubicacion_timestamp']); $none['ubicacion_estado']='sin_permiso';
telemetry_check(reservas_movil_validar_terminal($none)[5]===null,'Coordenadas inventadas sin permiso.');
foreach ([['latitud'=>91],['longitud'=>181],['terminal_id'=>'otro'],['ubicacion_timestamp'=>time()+3600],['precision_m'=>-2],['ubicacion_estado'=>'sin_permiso']] as $invalid) telemetry_reject(array_merge($base,$invalid));
telemetry_reject(array_merge($none,['ubicacion_estado'=>'actual']));
$diagnostic = reservas_movil_validar_diagnostico(['bateria'=>75,'cargando'=>false,'red'=>'wifi','pendientes'=>3,'permiso_ubicacion'=>'precisa','ultimo_contacto'=>time()]);
telemetry_check(json_decode($diagnostic,true)['bateria']===75,'Batería no guardada.');
telemetry_reject(array_merge($base,['diagnostico'=>['bateria'=>101]]));
$samples=[];
$captureTime=strtotime(date('Y-m-d H:00:00'))-3600+17;
for ($i=0;$i<4;$i++) $samples[]=array_merge($base,['captura_timestamp'=>$captureTime+$i*300,'ubicacion_timestamp'=>$captureTime+$i*300]);
$batch=reservas_movil_validar_lote_terminal(['muestras'=>$samples]);
telemetry_check(count($batch)===4 && $batch[0][1]===$captureTime,'Se perdieron las fechas de captura del búfer.');
telemetry_check(reservas_movil_validar_lote_terminal($base)[0][1]===null,'Se rompió el formato de las APK anteriores.');
foreach ([[],array_fill(0,101,$samples[0]),['incorrecta'],[array_diff_key($samples[0],['captura_timestamp'=>true])],
    [array_merge($samples[0],['captura_timestamp'=>time()+3600])],
    [$samples[0],array_merge($samples[1],['terminal_id'=>'87654321-4321-4321-4321-cba987654321'])]] as $invalidBatch) {
    try { reservas_movil_validar_lote_terminal(['muestras'=>$invalidBatch]); }
    catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Se aceptó un lote inválido.');
}
echo "Validación: coordenadas, antigüedad, permisos y entradas inválidas OK.\n";
if (!in_array('--db',$argv,true)) exit;
require_once __DIR__ . '/../db.php';
// Solo tabla temporal: no crea ni escribe en el registro real.
$pdo->exec('CREATE TEMPORARY TABLE reservas_movil_terminal_log (id BIGINT AUTO_INCREMENT PRIMARY KEY,id_empresa INT,id_sucursal INT,terminal_id CHAR(36),nombre VARCHAR(150),modelo VARCHAR(100),android_version VARCHAR(30),app_version VARCHAR(20),latitud DECIMAL(10,7),longitud DECIMAL(10,7),precision_m DECIMAL(10,2),ubicacion_estado VARCHAR(30),ubicacion_fecha DATETIME,diagnostico LONGTEXT,fecha DATETIME,hora DATETIME,UNIQUE KEY(id_empresa,id_sucursal,terminal_id,hora)) ENGINE=InnoDB');
reservas_movil_guardar_terminal($pdo,10,6,$data);
reservas_movil_guardar_terminal($pdo,10,6,$data);
telemetry_check((int)$pdo->query('SELECT COUNT(*) FROM reservas_movil_terminal_log')->fetchColumn()===1,'Registro duplicado en la misma hora.');
reservas_movil_guardar_terminal($pdo,11,6,$data);
reservas_movil_guardar_terminal($pdo,10,7,$data);
telemetry_check((int)$pdo->query('SELECT COUNT(*) FROM reservas_movil_terminal_log')->fetchColumn()===3,'Se mezclaron empresas o sucursales.');
echo "Persistencia temporal: un registro por hora/terminal y aislamiento de empresa/sucursal OK.\n";
$otherTerminal = '87654321-4321-4321-4321-cba987654321';
$seed = $pdo->prepare('INSERT INTO reservas_movil_terminal_log (id_empresa,id_sucursal,terminal_id,nombre,modelo,android_version,app_version,latitud,longitud,precision_m,ubicacion_estado,ubicacion_fecha,diagnostico,fecha,hora) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
for ($i=1;$i<=120;$i++) {
    $hour = date('Y-m-d H:00:00',time()-$i*3600);
    $seed->execute(array_merge([10,6],$data,[$hour,$hour]));
    $second = $data; $second[0]=$otherTerminal;
    $seed->execute(array_merge([10,6],$second,[$hour,$hour]));
}
reservas_movil_guardar_terminal($pdo,10,6,$data);
$history = reservas_movil_historial_terminal($pdo,10,6,$data[0]);
telemetry_check(count($history)===121,'Se recortó el historial a 100 registros.');
telemetry_check($history[0]['hora']===date('Y-m-d H:00:00'),'Se perdió la ubicación más reciente.');
telemetry_check($history[120]['hora']===date('Y-m-d H:00:00',time()-120*3600),'No conservó varios días de historial.');
$counts = $pdo->query('SELECT id_empresa,id_sucursal,terminal_id,COUNT(*) AS total FROM reservas_movil_terminal_log GROUP BY id_empresa,id_sucursal,terminal_id')->fetchAll();
foreach ($counts as $row) {
    if ((int)$row['id_empresa']!==10 || (int)$row['id_sucursal']!==6) telemetry_check((int)$row['total']===1,'La limpieza afectó otra empresa o sucursal.');
    elseif ($row['terminal_id']===$otherTerminal) telemetry_check((int)$row['total']===120,'La limpieza afectó otro terminal.');
    else telemetry_check((int)$row['total']===121,'Se perdieron muestras dentro del período de retención.');
}
telemetry_check(reservas_movil_limitar_historial($pdo,10,6,$otherTerminal)===0,'Eliminó muestras de los últimos 30 días.');
telemetry_check(reservas_movil_historial_terminal($pdo,99,6,$data[0])===[],'Lectura de otra empresa.');
telemetry_check(reservas_movil_historial_terminal($pdo,10,99,$data[0])===[],'Lectura de otra sucursal.');
$summary = reservas_movil_resumen_terminales($pdo,10,6);
telemetry_check(count($summary)===2,'Resumen de terminales incorrecto.');
telemetry_check(array_sum(array_column($summary,'registros'))===241,'Resumen con muestras perdidas.');
$batchData=array_map(fn($sample)=>array_merge($sample,['terminal_id'=>'aaaaaaaa-1234-1234-1234-123456789abc']),$samples);
$batch=reservas_movil_validar_lote_terminal(['muestras'=>$batchData]);
reservas_movil_guardar_lote_terminal($pdo,10,6,$batch);
reservas_movil_guardar_lote_terminal($pdo,10,6,$batch);
$history=reservas_movil_historial_terminal($pdo,10,6,$batchData[0]['terminal_id']);
telemetry_check(count($history)===4,'Se descartaron muestras de la misma hora o se duplicaron al reintentar.');
telemetry_check($history[0]['hora']===date('Y-m-d H:i:s',$captureTime+900),'Se guardó la recepción en lugar de la captura.');
telemetry_check($history[3]['ubicacion_fecha']===date('Y-m-d H:i:s',$captureTime),'Se perdió la fecha GPS del búfer.');
reservas_movil_guardar_lote_terminal($pdo,11,6,$batch);
telemetry_check(count(reservas_movil_historial_terminal($pdo,11,6,$batchData[0]['terminal_id']))===4,'Lotes mezclados entre empresas.');
// Un lote atrasado conserva las muestras recientes del terminal.
for ($i=0;$i<120;$i++) reservas_movil_guardar_terminal($pdo,10,6,$batch[0][0],$captureTime+1000+$i);
reservas_movil_guardar_lote_terminal($pdo,10,6,$batch);
$history=reservas_movil_historial_terminal($pdo,10,6,$batchData[0]['terminal_id']);
telemetry_check(count($history)===124 && $history[0]['hora']===date('Y-m-d H:i:s',$captureTime+1119),'La retención eliminó muestras recientes al recibir un lote atrasado.');
echo "Búfer: cuatro muestras por hora, reintentos sin duplicados, fechas originales, aislamiento y retención OK.\n";
// Retención por antigüedad y cantidad, separada por empresa/sucursal/terminal.
$expired = date('Y-m-d H:i:s',time()-31*86400);
$second = $data; $second[0]=$otherTerminal;
$seed->execute(array_merge([10,6],$second,[$expired,$expired]));
$seed->execute(array_merge([11,6],$second,[$expired,$expired]));
telemetry_check(reservas_movil_limitar_historial($pdo,10,6,$otherTerminal)===1,'No eliminó la muestra de más de 30 días.');
telemetry_check((int)$pdo->query("SELECT COUNT(*) FROM reservas_movil_terminal_log WHERE id_empresa=11 AND terminal_id='$otherTerminal'")->fetchColumn()===1,'La limpieza afectó otra empresa.');
telemetry_check(reservas_movil_historial_terminal($pdo,11,6,$otherTerminal)===[],'Se mostraron posiciones caducadas de un terminal inactivo.');
$capData=$data; $capData[0]='bbbbbbbb-1234-1234-1234-123456789abc';
$pdo->beginTransaction();
for ($i=0;$i<10005;$i++) {
    $moment=date('Y-m-d H:i:s',time()-20000+$i);
    $seed->execute(array_merge([10,6],$capData,[$moment,$moment]));
}
$pdo->commit();
telemetry_check(reservas_movil_limitar_historial($pdo,10,6,$capData[0])===5,'No aplicó el límite de 10000 muestras.');
$limited=reservas_movil_historial_terminal($pdo,10,6,$capData[0]);
telemetry_check(count($limited)===3000 && $limited[0]['hora']>$limited[2999]['hora'],'La vista no limitó o no ordenó el historial grande.');
$today=date('Y-m-d');
$filtered=reservas_movil_historial_terminal($pdo,10,6,$batchData[0]['terminal_id'],$today,$today);
foreach ($filtered as $row) telemetry_check(substr($row['hora'],0,10)===$today,'El filtro devolvió otro día.');
$yesterday=date('Y-m-d',strtotime('-1 day'));
$period=reservas_movil_historial_terminal($pdo,10,6,$batchData[0]['terminal_id'],$yesterday,$today);
telemetry_check(count($period)===124,'El filtro perdió muestras del intervalo.');
telemetry_check(reservas_movil_historial_terminal($pdo,99,6,$batchData[0]['terminal_id'],$yesterday,$today)===[],'El filtro permitió leer otra empresa.');
foreach ([['desde'=>'2026-02-30','hasta'=>$today],['desde'=>$today,'hasta'=>$yesterday],['desde'=>[$today],'hasta'=>$today],['desde'=>'2026-01-01','hasta'=>'2026-03-01']] as $invalid) {
    try { reservas_movil_rango_historial($invalid); } catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Se aceptó un intervalo de fechas inválido.');
}
echo "Retención: 30 días, máximo 10000 muestras, filtros de fechas y aislamiento OK.\n";
