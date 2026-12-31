<?php
ini_set('display_errors', '0');
require_once __DIR__ . '/pos_sync_central.php';
require_once __DIR__ . '/pos_sync_red.php';
require_once __DIR__ . '/pos_sync_control.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function pos_sync_api_responder(array $datos, int $codigo = 200): never
{
    http_response_code($codigo);
    $acepta = preg_match('/(?:^|,)\s*gzip\s*(?:,|$)/i',$_SERVER['HTTP_ACCEPT_ENCODING'] ?? '') === 1;
    [$cuerpo,$codificacion] = pos_sync_empacar(pos_sync_json($datos),$acepta);
    header('Vary: Accept-Encoding');
    if ($codificacion === 'gzip') header('Content-Encoding: gzip');
    echo $cuerpo;
    exit;
}

$sucursal = (int)($_SERVER['HTTP_X_PALWEB_SUCURSAL'] ?? 0);
$clave = $_SERVER['HTTP_X_PALWEB_CLAVE'] ?? '';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pos_sync_api_responder(['error'=>'Método no permitido'],405);
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' || $sucursal < 1
    || !preg_match('/\A[0-9a-f]{64}\z/',$clave)) pos_sync_api_responder(['error'=>'Origen no autorizado'],403);

try {
    require_once __DIR__ . '/db.php';
    $cfg = pos_sync_config($pdo);
    if (($cfg['rol'] ?? '') !== 'central') pos_sync_api_responder(['error'=>'Sincronización remota desactivada'],404);
    $empresa = (int)$cfg['empresa'];
    $hash = $cfg['sucursales'][$sucursal]['clave_sha256'] ?? '';
    if (!is_string($hash) || !hash_equals($hash,hash('sha256',$clave))) {
        pos_sync_api_responder(['error'=>'Origen no autorizado'],403);
    }
    $raw = file_get_contents('php://input',false,null,POS_SYNC_MAX_JSON + 1);
    $input = json_decode(pos_sync_desempacar($raw,strtolower(trim($_SERVER['HTTP_CONTENT_ENCODING'] ?? ''))),true,128,JSON_THROW_ON_ERROR);
    if (!is_array($input) || (isset($input['empresa']) && (int)$input['empresa'] !== $empresa)) {
        throw new DomainException('La solicitud no corresponde a esta empresa.');
    }

    $accion = $input['accion'] ?? '';
    $pendientesLan = isset($input['pendientes_lan'])
        ? filter_var($input['pendientes_lan'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]) : null;
    if ($pendientesLan === false) throw new DomainException('Total de pendientes inválido.');
    if ($accion === 'revisar') {
        $posicion = filter_var($input['cursor'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($posicion === false || !is_array($input['pendientes'] ?? null) || !is_array($input['confirmados_locales'] ?? null)) {
            throw new DomainException('Solicitud de revisión inválida.');
        }
        $revision = pos_sync_revisar_central($pdo,$empresa,$sucursal,$posicion,$input['pendientes'],$input['confirmados_locales']);
        pos_sync_informar_contacto($pdo,$empresa,$sucursal,$posicion,$pendientesLan);
        pos_sync_api_responder($revision);
    }
    if ($accion === 'comprobar') {
        pos_sync_api_responder(['servidor'=>'central','empresa'=>$empresa,'sucursal'=>$sucursal,
            'nombre'=>$cfg['nombre'] ?? 'Servidor central']);
    }
    if ($accion === 'confirmar') {
        $ids = $input['eventos'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 50) throw new DomainException('Lista de confirmaciones inválida.');
        pos_sync_api_responder(['confirmados'=>pos_sync_central_confirmados($pdo,$empresa,$sucursal,$ids)]);
    }

    $cursor = null;
    if ($accion === 'descargar' || ($accion === 'intercambiar' && isset($input['cursor']))) {
        $cursor = filter_var($input['cursor'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($cursor === false) throw new DomainException('Cursor inválido.');
        if ($accion === 'descargar') {
            pos_sync_api_responder(['publicaciones'=>pos_sync_central_descargar($pdo,$empresa,$sucursal,$cursor)]);
        }
    }
    $eventos = $input['eventos'] ?? null;
    if (!in_array($accion,['enviar','intercambiar'],true) || !is_array($eventos) || count($eventos) > 50) {
        throw new DomainException('Lote inválido.');
    }

    $confirmados = [];
    $error = null;
    foreach ($eventos as $evento) {
        try {
            if (!is_array($evento)) throw new DomainException('Evento inválido.');
            $confirmados[] = pos_sync_central_guardar($pdo,$cfg,$sucursal,$evento);
        } catch (DomainException $e) {
            $error = $e->getMessage();
            break;
        } catch (Throwable $e) {
            error_log('Sincronización central: ' . $e->getMessage());
            $error = 'El servidor central no pudo aplicar un evento. Consulte su registro.';
            break;
        }
    }
    $resultado = ['confirmados'=>$confirmados,'error'=>$error];
    if ($cursor !== null) {
        $limite = max(16 * 1024,min(512 * 1024,(int)($input['limite_descarga'] ?? 256 * 1024)));
        $resultado += pos_sync_central_publicaciones($pdo,$empresa,$sucursal,$cursor,$limite);
    }
    if ($accion === 'intercambiar' && $pendientesLan !== null) {
        $cursorAplicado = filter_var($input['cursor_aplicado'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        pos_sync_informar_contacto($pdo,$empresa,$sucursal,$cursorAplicado === false ? $cursor : $cursorAplicado,
            max(0,$pendientesLan-count($confirmados)));
    }
    pos_sync_api_responder($resultado);
} catch (DomainException | JsonException $e) {
    pos_sync_api_responder(['error'=>$e->getMessage()],400);
} catch (Throwable $e) {
    error_log('Sincronización central: ' . $e->getMessage());
    pos_sync_api_responder(['error'=>'El servicio central no pudo procesar la solicitud'],503);
}
