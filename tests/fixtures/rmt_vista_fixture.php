<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$terminal='12345678-1234-1234-1234-123456789abc';
$terminales=[['terminal_id'=>$terminal,'nombre'=>'Terminal <script>alert(1)</script>','modelo'=>'Android de prueba','fecha'=>'2026-12-22 13:10:00','registros'=>4],['terminal_id'=>'87654321-4321-4321-4321-cba987654321','nombre'=>'Segundo terminal','modelo'=>'Otro Android','fecha'=>'2026-12-22 12:00:00','registros'=>1]];
$terminales[0]['diagnostico']=json_encode(['bateria'=>75,'pendientes'=>2,'conflictos'=>1,'red'=>'wifi','internet'=>true,'permiso_ubicacion'=>'precisa','gps_activo'=>true]);
$terminalActual=$terminales[0]; $aviso=''; $ubicacionElegida=null;
$rows=[];
for($i=4;$i>=1;$i--) {
    $date='2026-12-22 '.str_pad((string)(9+$i),2,'0',STR_PAD_LEFT).':00:00';
    $rows[]=['id'=>100+$i,'terminal_id'=>$terminal,'nombre'=>$terminalActual['nombre'],'modelo'=>'Android','android_version'=>'14','app_version'=>'1.6','fecha'=>$date,'hora'=>$date,'latitud'=>$i===4?null:23.10+$i*0.01,'longitud'=>$i===4?null:-82.40+$i*0.01,'precision_m'=>$i===4?null:15.0,'ubicacion_estado'=>$i===4?'sin_permiso':($i===2?'ultima_conocida':'actual'),'ubicacion_fecha'=>$i===4?null:$date];
}
if(in_array('--empty',$argv,true)) { $rows=[]; $terminales=[]; $terminalActual=null; $terminal=''; }
require __DIR__.'/../../rmt_vista.php';
