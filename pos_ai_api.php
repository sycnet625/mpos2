<?php
ini_set('display_errors','0');
require_once __DIR__ . '/pos_security.php';
pos_security_bootstrap_session();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function pos_ai_json(array $data, int $code=200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (($_SESSION['admin_logged_in']??false)!==true) pos_ai_json(['status'=>'error','mensaje'=>'Inicia sesión como administrador.'],401);
pos_security_enforce_session(false);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); pos_ai_json(['status'=>'error','mensaje'=>'Método no permitido.'],405); }
try {
    $input = [];
    if ($method==='POST') {
        $raw = file_get_contents('php://input',false,null,0,24001);
        if (strlen($raw)>24000) throw new InvalidArgumentException('La solicitud es demasiado grande.');
        $input = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new InvalidArgumentException('Solicitud no válida.');
        pos_security_require_csrf($input);
    }
    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/config_loader.php';
    require_once __DIR__ . '/pos_ai_helpers.php';
    require_once __DIR__ . '/pos_ai_data.php';
    $ctx = ['id_empresa'=>(int)($config['id_empresa']??0),'id_sucursal'=>(int)($config['id_sucursal']??0),
        'id_almacen'=>(int)($config['id_almacen']??0),'id_usuario'=>(int)($_SESSION['user_id']??0),'comparar_sucursales'=>true];
    foreach (['id_empresa','id_sucursal','id_almacen'] as $field) if ($ctx[$field]<=0) throw new RuntimeException('No hay sucursal y almacén configurados.');
    $action = $input['accion'] ?? 'estado';
    if ($method==='POST' && $action==='preguntar') {
        if (time()-(int)($_SESSION['pos_ai_ultima_consulta']??0)<3) pos_ai_json(['status'=>'error','mensaje'=>'Espera unos segundos entre preguntas.'],429);
        $_SESSION['pos_ai_ultima_consulta']=time();
    }
    session_write_close();
    pos_ai_schema($pdo);
    pos_ai_operations($pdo,$ctx,true);
    if ($method==='GET') pos_ai_json(['status'=>'success','configuracion'=>pos_ai_public_settings($pdo,$ctx['id_empresa']),'contexto'=>pos_ai_scope($ctx),'analisis'=>pos_ai_automation_status($pdo,$ctx)]);
    if ($action==='configurar_analisis') {
        pos_ai_save_operations($pdo,$ctx,$input);
        pos_ai_json(['status'=>'success','analisis'=>pos_ai_automation_status($pdo,$ctx)]);
    }
    if ($action==='revisar_alerta') {
        pos_ai_acknowledge($pdo,$ctx,pos_ai_integer($input['id']??null,1,PHP_INT_MAX,'Identificador'));
        pos_ai_json(['status'=>'success','analisis'=>pos_ai_automation_status($pdo,$ctx)]);
    }
    if ($action==='actualizar_analisis') {
        $settings=pos_ai_operations($pdo,$ctx);
        if (empty($settings['ultima_ejecucion']) || time()-strtotime($settings['ultima_ejecucion'])>=30) pos_ai_refresh($pdo,$ctx);
        pos_ai_json(['status'=>'success','analisis'=>pos_ai_automation_status($pdo,$ctx)]);
    }
    if ($action==='configurar') {
        pos_ai_save_settings($pdo,$ctx['id_empresa'],$input);
        pos_ai_json(['status'=>'success','configuracion'=>pos_ai_public_settings($pdo,$ctx['id_empresa'])]);
    }
    if ($action==='informe') {
        $name = $input['consulta'] ?? 'resumen_periodo';
        if (!in_array($name,['resumen_periodo','gastos_casa','revisar_productos','inventario_actual','resumen_diario','recomendar_compras','auditar_caja','simular_precio','comparar_sucursales','consultar_alertas'],true)) throw new InvalidArgumentException('Informe no permitido.');
        if ($name==='simular_precio') $args=array_intersect_key($input,array_flip(['codigo','precio_propuesto','cantidad']));
        elseif ($name==='consultar_alertas') $args=[];
        elseif ($name==='inventario_actual') $args=['buscar'=>null];
        else $args=array_combine(['fecha_inicio','fecha_fin'],pos_ai_dates($input));
        if (in_array($name,['revisar_productos','recomendar_compras'],true)) $args['buscar']=$input['buscar']??null;
        if ($name==='recomendar_compras') {
            $ops=pos_ai_operations($pdo,$ctx);
            $args['dias_entrega']=$input['dias_entrega']??(int)$ops['dias_entrega'];
            $args['dias_cobertura']=$input['dias_cobertura']??(int)$ops['dias_cobertura'];
        }
        $pdo->exec('SET TRANSACTION READ ONLY'); $pdo->beginTransaction();
        try { $data=pos_ai_query($pdo,$ctx,$name,$args); }
        finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
        pos_ai_json(['status'=>'success','fuentes'=>[['consulta'=>$name,'parametros'=>$args,'datos'=>$data]]]);
    }
    if ($action!=='preguntar') throw new InvalidArgumentException('Acción no permitida.');
    $settings=pos_ai_settings($pdo,$ctx['id_empresa']);
    $publicSettings=pos_ai_public_settings($pdo,$ctx['id_empresa']);
    if (!$publicSettings['habilitado'] || !$publicSettings['clave_configurada']) {
        pos_ai_json(['status'=>'error','codigo'=>!$publicSettings['habilitado']?'ia_desactivada':'ia_sin_clave',
            'mensaje'=>!$publicSettings['habilitado']
                ? 'La IA está desactivada. Activa el asistente y guarda en Configuración de IA. Los informes directos siguen disponibles.'
                : 'Guarda una clave de API en Configuración de IA antes de hacer preguntas.',
            'configuracion'=>$publicSettings],409);
    }
    set_time_limit(60);
    $result=pos_ai_chat($pdo,$ctx,$settings,$input);
    pos_ai_json(['status'=>'success']+$result+['configuracion'=>pos_ai_public_settings($pdo,$ctx['id_empresa'])]);
} catch (JsonException $e) {
    pos_ai_json(['status'=>'error','mensaje'=>'El formato de la solicitud no es válido.'],400);
} catch (InvalidArgumentException $e) {
    pos_ai_json(['status'=>'error','mensaje'=>$e->getMessage()],422);
} catch (PDOException $e) {
    error_log('Asistente IA: error de base de datos, código '.$e->getCode());
    pos_ai_json(['status'=>'error','mensaje'=>'No se pudo consultar la base de datos. Inténtalo de nuevo.'],503);
} catch (RuntimeException $e) {
    pos_ai_json(['status'=>'error','mensaje'=>$e->getMessage()],409);
} catch (Throwable $e) {
    error_log('Asistente IA: fallo interno '.get_class($e));
    pos_ai_json(['status'=>'error','mensaje'=>'No se pudo completar la consulta. Inténtalo de nuevo.'],500);
}
