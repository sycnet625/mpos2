<?php
require_once __DIR__ . '/pos_security.php';
pos_security_bootstrap_session();
if (($_SESSION['admin_logged_in'] ?? false) !== true) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/pos_sync_operaciones.php';
require_once __DIR__ . '/pos_sync_configuracion.php';
require_once __DIR__ . '/pos_sync_control.php';
require_once __DIR__ . '/pos_sync_aportes.php';

$sync = pos_sync_config();
$empresa = (int)($config['id_empresa'] ?? 0);
$sucursal = (int)($config['id_sucursal'] ?? 0);
if ($empresa < 1 || ($sync && (int)$sync['empresa'] !== $empresa)) {
    http_response_code(404);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['foto_aporte']) && ($sync['rol'] ?? '') === 'central') {
    try {
        $huella = pos_sync_sha($_GET['foto_aporte']);
        $foto = pos_sync_select($pdo,'SELECT mime,contenido FROM pos_sync_imagenes WHERE empresa=? AND huella=?',[$empresa,$huella])[0] ?? null;
        if (!$foto) {
            http_response_code(404);
            exit;
        }
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $foto['mime']);
        echo $foto['contenido'];
    } catch (DomainException $e) {
        http_response_code(400);
    }
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['ticket']) && ($sync['rol'] ?? '') === 'central') {
    try {
        $evento = pos_sync_referencia($_GET['ticket']);
        $filas = pos_sync_select($pdo,'SELECT datos FROM pos_sync_recibos
            WHERE empresa=? AND sucursal=? AND evento=? AND tipo=?',[$empresa,(int)($_GET['origen'] ?? 0),$evento,'venta']);
        if (!$filas) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Content-Disposition: attachment; filename="ticket-' . $evento . '.json"');
        echo $filas[0]['datos'];
    } catch (DomainException $e) {
        http_response_code(400);
    }
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
pos_security_require_csrf($_POST);
$accion = $_POST['accion'] ?? '';
try {
    if (in_array($accion,['configurar','autorizar_sucursal','configurar_subidas'],true)) {
        $guardado = pos_sync_guardar_configuracion($pdo,$empresa,$sucursal,$_POST);
        if ($accion === 'configurar_subidas') pos_sync_solicitar($pdo,$empresa,$sucursal);
        $_SESSION['pos_sync_flash'] = ['clase'=>'success'] + $guardado;
        header('Location: dashboard.php#tab-sincronizacion',true,303);
        exit;
    }
    if ($accion === 'probar_conexion' && pos_sync_es_origen($empresa,$sucursal)) {
        $transporte = pos_sync_transporte($sync);
        $resultado = $transporte(['accion'=>'comprobar']);
        if (($resultado['servidor'] ?? '') !== 'central' || (int)($resultado['sucursal'] ?? 0) !== $sucursal
            || (int)($resultado['empresa'] ?? 0) !== $empresa) throw new DomainException('El servidor no confirmó esta empresa y sucursal.');
        $_SESSION['pos_sync_flash'] = ['clase'=>'success','mensaje'=>'El central autorizó la conexión para esta sucursal.'];
        header('Location: dashboard.php#tab-sincronizacion',true,303);
        exit;
    }
    if (in_array($accion,['revisar_pendientes','forzar_sincronizacion'],true) && pos_sync_es_origen($empresa,$sucursal)) {
        if ($accion === 'forzar_sincronizacion') {
            $recuperados = pos_sync_operar($pdo,static function () use ($pdo,$empresa,$sucursal) {
                $n = empty($_POST['reenviar_ausentes']) ? 0 : pos_sync_recuperar_muestra($pdo,$empresa,$sucursal);
                pos_sync_solicitar($pdo,$empresa,$sucursal);
                return $n;
            });
            $_SESSION['pos_sync_flash'] = ['clase'=>'success','mensaje'=>'Ciclo solicitado. La tarea programada de la LAN recoge la solicitud en su próxima comprobación.'
                . ($recuperados ? " Se devolvieron $recuperados eventos a la cola conservando su identificador." : '')];
        } else {
            $revision = pos_sync_revisar_lan($pdo,$sync);
            $_SESSION['pos_sync_flash'] = $revision['error']
                ? ['clase'=>'warning','mensaje'=>'Se revisó la cola local. El central no pudo ser verificado.']
                : ['clase'=>'success','mensaje'=>'Pendientes revisados en ambos servidores. La revisión no envió ni aplicó cambios.'];
        }
        header('Location: dashboard.php#tab-sincronizacion',true,303);
        exit;
    }
    $usuario = pos_security_clean_text($_SESSION['admin_user_name'] ?? 'Administrador',100);
    $mensaje = pos_sync_operar($pdo,function () use ($pdo,$empresa,$sucursal,$sync,$accion,$usuario) {
        if ($accion === 'resolver_aporte' && ($sync['rol'] ?? '') === 'central') {
            $tipo = $_POST['tipo'] ?? '';
            $ref = $_POST['referencia'] ?? '';
            $version = filter_var($_POST['version'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!in_array($tipo,['catalogo_lan','precio_lan','imagen_lan'],true) || !$version
                || !is_string($ref) || !preg_match('/\A[A-Za-z0-9_.-]{1,50}(?::extra[12])?\z/',$ref)) {
                throw new DomainException('Propuesta inválida.');
            }
            $aceptar = ($_POST['decision'] ?? '') === 'aceptar';
            if (!$aceptar && ($_POST['decision'] ?? '') !== 'rechazar') throw new DomainException('Elija una decisión.');
            $visto = $aceptar ? pos_sync_sha($_POST['visto'] ?? null) : null;
            pos_sync_resolver_aporte($pdo,$empresa,pos_sync_id_config($_POST['origen'] ?? null),$tipo,$ref,$version,$aceptar,$visto);
            return $aceptar ? 'Propuesta aplicada en el máster.' : 'Propuesta rechazada. Se conserva el dato del máster.';
        }
        if ($accion === 'publicar' && ($sync['rol'] ?? '') === 'central') {
            $destino = filter_var($_POST['destino'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if ($destino === false) throw new DomainException('Destino inválido.');
            pos_sync_catalogo($pdo,$empresa,pos_sync_sku($_POST['sku'] ?? null),$destino);
            return $destino ? 'Precio de sucursal publicado.' : 'Producto publicado para las sucursales.';
        }
        if (pos_sync_es_origen($empresa,$sucursal)) {
            if ($accion === 'despachar') {
                $destino = $_POST['destino'] ?? '';
                if (!is_string($destino) || !preg_match('/\A[1-9][0-9]*:[1-9][0-9]*\z/',$destino)) {
                    throw new DomainException('Elija una sucursal y un almacén de destino.');
                }
                [$idSucursalDestino,$idAlmacenDestino] = explode(':',$destino,2);
                $datos = array_replace($_POST,['destino'=>$idSucursalDestino,'almacen_destino'=>$idAlmacenDestino]);
                pos_sync_despachar($pdo,$empresa,$sucursal,$datos,$usuario);
                return 'Traslado despachado. El destino podrá confirmar la recepción al recibir la mercancía.';
            }
            if ($accion === 'recibir') {
                pos_sync_recibir_traslado($pdo,$empresa,$sucursal,pos_sync_referencia($_POST['referencia'] ?? null),$usuario);
                return 'Recepción confirmada. El stock local está actualizado.';
            }
        }
        throw new DomainException('La acción no está disponible en este servidor.');
    });
    $_SESSION['pos_sync_flash'] = ['clase'=>'success','mensaje'=>$mensaje];
} catch (Throwable $e) {
    if (!$e instanceof DomainException) error_log('Administración de sincronización: ' . $e->getMessage());
    $_SESSION['pos_sync_flash'] = ['clase'=>'danger','mensaje'=>$e instanceof DomainException || $e instanceof PosSyncCorteRed
        ? $e->getMessage() : 'La operación no pudo completarse. Consulte el registro del servidor.'];
}
header('Location: dashboard.php#tab-sincronizacion',true,303);
exit;
