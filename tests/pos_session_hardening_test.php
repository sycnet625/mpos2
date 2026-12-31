<?php
// Sin base de datos: los accesos denegados deben terminar antes de cargar db.php.
require_once dirname(__DIR__) . '/pos_security.php';
session_save_path(sys_get_temp_dir());
session_start();
$checks = 0;
function verificar(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}
function ejecutar(string $code): string
{
    $proc = proc_open([PHP_BINARY, '-d', 'session.save_path=/tmp', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($proc) !== 0) throw new RuntimeException($err);
    return $out;
}
$root = dirname(__DIR__);
$shutdown = 'register_shutdown_function(function(){echo "|HTTP:",http_response_code();});';
foreach (['pos_historial.php', 'modal_history.php'] as $file) {
    $out = ejecutar($shutdown . '$_GET["render_mode"]=1;require ' . var_export($root . '/' . $file, true) . ';');
    verificar(str_contains($out, '|HTTP:401'), 'El histórico debe exigir sesión: ' . $file);
}
$session = 'session_start();$_SESSION=["admin_logged_in"=>true,"user_id"=>5,"pos_csrf_token"=>"token-prueba","pos_authenticated_at"=>time(),"pos_last_activity_at"=>time()];';
foreach (['pos_config.php', 'pos_config2.php'] as $file) {
    foreach (['save_cashier', 'delete_cashier', 'save_empresa', 'save_user', 'save_lan_config'] as $action) {
        $out = ejecutar($shutdown . $session . '$_SERVER["REQUEST_METHOD"]="POST";$_POST=["form_action"=>' . var_export($action, true) . ',"csrf_token"=>"incorrecto"];require ' . var_export($root . '/' . $file, true) . ';');
        verificar(str_contains($out, '|HTTP:403') && str_contains($out, 'CSRF'), 'Configuración sin CSRF aceptada: ' . $file . '/' . $action);
    }
}
$_SESSION = ['cajero' => 'Prueba', 'pos_authenticated_at' => time() - 300, 'pos_last_activity_at' => time() - 200];
verificar(!pos_canon_session_expired(), 'Sesión activa rechazada.');
$last = $_SESSION['pos_last_activity_at'];
pos_security_enforce_session(false);
verificar($_SESSION['pos_last_activity_at'] === $last, 'Una consulta de fondo no debe prolongar la sesión.');
$_SESSION['pos_last_activity_at'] = time() - 901;
verificar(pos_canon_session_expired(), 'Debe caducar tras 15 minutos sin actividad.');
$_SESSION['pos_authenticated_at'] = time() - 43201;
$_SESSION['pos_last_activity_at'] = time();
verificar(pos_canon_session_expired(), 'La actividad no debe prolongar el límite absoluto.');
$_SESSION = ['cajero' => 'Prueba', 'admin_logged_in' => true, 'user_id' => 5, 'pos_rol' => 'admin', 'pos_csrf_token' => 'anterior', 'id_empresa' => 7, 'id_sucursal' => 8, 'id_almacen' => 9];
pos_canon_clear_authentication();
verificar($_SESSION === ['id_empresa' => 7, 'id_sucursal' => 8, 'id_almacen' => 9], 'El bloqueo debe eliminar identidad, permisos y CSRF.');
verificar(!pos_security_is_authenticated(), 'Una sesión bloqueada no puede seguir autenticada.');
$_SESSION = ['cajero' => 'Prueba', 'pos_csrf_token' => 'correcto', 'pos_authenticated_at' => time() - 100, 'pos_last_activity_at' => time() - 80];
pos_security_require_csrf(['csrf_token' => 'correcto']);
verificar(time() - $_SESSION['pos_last_activity_at'] < 2, 'La actividad válida debe actualizar el reloj.');
$expired = 'session_start();$_SESSION=["cajero"=>"Prueba","pos_authenticated_at"=>time()-1800,"pos_last_activity_at"=>time()-901];require ' . var_export($root . '/pos_security.php', true) . ';pos_security_enforce_session(false);';
$out = ejecutar($shutdown . $expired);
verificar(str_contains($out, '|HTTP:401'), 'El servidor debe rechazar sesiones caducadas.');
$api = var_export($root . '/pos_session_api.php', true);
$checkState = 'register_shutdown_function(function(){echo "|AUTH:", !empty($_SESSION["admin_logged_in"]) || !empty($_SESSION["cajero"]) ? "1" : "0";});';
$out = ejecutar($session . $checkState . '$_SERVER["REQUEST_METHOD"]="POST";$_SERVER["HTTP_X_CSRF_TOKEN"]="token-prueba";$_GET["action"]="lock";require ' . $api . ';');
verificar(str_contains($out, '"status":"success"') && str_contains($out, '|AUTH:0'), 'El bloqueo HTTP debe revocar la sesión del servidor.');
$out = ejecutar($shutdown . $session . '$_SERVER["REQUEST_METHOD"]="POST";$_GET["action"]="lock";require ' . $api . ';');
verificar(str_contains($out, '|HTTP:403'), 'Nadie debe poder bloquear sesiones mediante CSRF.');
$out = ejecutar($session . $checkState . '$_SERVER["REQUEST_METHOD"]="POST";$_SERVER["HTTP_X_CSRF_TOKEN"]="token-prueba";$_GET["action"]="activity";require ' . $api . ';');
verificar(str_contains($out, '"status":"success"') && str_contains($out, '|AUTH:1'), 'La actividad válida debe conservar la sesión.');
session_destroy();
echo "$checks comprobaciones correctas: histórico, CSRF de configuración y caducidad/bloqueo de sesión.\n";
