<?php
declare(strict_types=1);
// El código de reparto solo da acceso a la ruta asignada. No abre una sesión de administrador.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { http_response_code(405); exit; }
require_once __DIR__.'/db.php';
require_once __DIR__.'/config_loader.php';
require_once __DIR__.'/reservas_movil_sync.php';
require_once __DIR__.'/reservas_movil_reparto.php';
try {
    $in=json_decode(file_get_contents('php://input'),true);
    if (!is_array($in)) throw new InvalidArgumentException('Solicitud inválida.');
    $r=rm_repartidor($pdo,(int)$config['id_empresa'],(int)$config['id_sucursal'],(int)$config['id_almacen'],$in);
    echo json_encode(['status'=>'success']+$r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch(InvalidArgumentException $ex) {
    http_response_code(422); echo json_encode(['status'=>'error','msg'=>$ex->getMessage()]);
} catch(Throwable $ex) {
    http_response_code(500); echo json_encode(['status'=>'error','msg'=>'No se pudo completar la operación de reparto.']);
}
