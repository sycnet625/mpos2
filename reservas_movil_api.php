<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
require_once __DIR__.'/pos_security.php';
if (($_SESSION['admin_logged_in']??false)!==true || (int)($_SESSION['user_id']??0)<=0) pos_security_error('Sesión administrativa requerida.',401);
require_once __DIR__.'/db.php'; require_once __DIR__.'/config_loader.php'; require_once __DIR__.'/reservas_movil_sync.php';
require_once __DIR__.'/reservas_movil_reparto.php';
require_once __DIR__.'/reservas_movil_notificaciones.php';
$empresa=(int)$config['id_empresa']; $sucursal=(int)$config['id_sucursal']; $almacen=(int)$config['id_almacen']; $usuario=(int)$_SESSION['user_id'];
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        $input=pos_security_json_input();
        pos_security_require_csrf($input);
        $contexto=rm_contexto($empresa,$sucursal,$usuario);
        if (($input['contexto']??'')!==$contexto) throw new InvalidArgumentException('La cuenta cambió.');
        $action=$input['action']??'';
        $result=['status'=>'success','contexto'=>$contexto];
        session_write_close();
        switch ($action) {
            case 'notificaciones':
                rm_notificaciones_asegurar($pdo);
                $result+=rm_notificaciones_consultar($pdo,$empresa,$sucursal,$usuario,$input);
                break;
            case 'notificaciones_catalogo':
                rm_notificaciones_asegurar($pdo);
                $result['eventos']=rm_notificaciones_catalogo($pdo,$empresa,$sucursal);
                break;
            case 'delta':
                $mes=rm_mes($pdo,$empresa,$sucursal,(int)$input['year'],(int)$input['month']);
                $result+=rm_delta($mes,$input['conocidas']??[]);
                break;
            case 'panel':
                $result['panel']=rm_panel($pdo,$empresa,$sucursal);
                break;
            case 'buscar':
                $result['reservas']=rm_buscar($pdo,$empresa,$sucursal,rm_texto($input,'texto',100,true));
                break;
            case 'generar':
                $result+=rm_generar_cake($pdo,$empresa,$sucursal,$usuario,$input['cake']??[]);
                break;
            case 'imagen':
                $result['imagen']=base64_encode(rm_imagen($pdo,$empresa,$sucursal,rm_texto($input,'referencia',32,true)));
                break;
            case 'ruta':
                $result+=rm_rutas($pdo,$empresa,$sucursal,rm_texto($input,'fecha',10,true));
                break;
            case 'alta': case 'baja': case 'asignar': case 'punto':
                $result+=rm_gestion_reparto($pdo,$empresa,$sucursal,$input);
                break;
            default:
                rm_asegurar_operaciones($pdo);
                $result=rm_aplicar($pdo,$input,$empresa,$sucursal,$almacen,$usuario,(string)($_SESSION['admin_user']??'reservas_movil'));
        }
    } else {
        $action=(string)($_GET['action']??'');
        if ($action==='catalogo') {
            $result=['status'=>'success','cakes'=>cake_options(),'zonas'=>rm_zonas($config),'productos'=>rm_catalogo($pdo,$empresa,$sucursal,$almacen)];
        } elseif ($action==='detalle') {
            $pdo->beginTransaction(); $result=['status'=>'success','reserva'=>rm_detalle($pdo,(int)($_GET['id']??0),$empresa,$sucursal)]; $pdo->commit();
        } elseif ($action==='mes') {
            $result=['status'=>'success','reservas'=>rm_mes($pdo,$empresa,$sucursal,(int)($_GET['year']??date('Y')),(int)($_GET['month']??date('n')))];
        } else throw new InvalidArgumentException('Consulta no válida.');
        $result['contexto']=rm_contexto($empresa,$sucursal,$usuario);
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch (ReservasMovilConflicto $e) {
    http_response_code(409); echo json_encode(['status'=>'conflict','msg'=>$e->getMessage(),'reserva'=>$e->reserva],JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack(); http_response_code(422); echo json_encode(['status'=>'error','msg'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack(); error_log('Reservas móvil: '.$e->getMessage()); http_response_code(500); echo json_encode(['status'=>'error','msg'=>'No se pudo completar la operación. Se volverá a intentar.']);
}
