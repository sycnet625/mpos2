<?php
require_once __DIR__ . '/pos_sync_core.php';

const POS_SYNC_MAX_JSON = 4 * 1024 * 1024;

class PosSyncCorteRed extends RuntimeException {}

function pos_sync_empacar(string $json, bool $gzip = true): array
{
    if ($gzip && strlen($json) >= 512 && function_exists('gzencode')) {
        $comprimido = gzencode($json, 3);
        if ($comprimido !== false && strlen($comprimido) + 32 < strlen($json)) return [$comprimido, 'gzip'];
    }
    return [$json, 'identity'];
}

function pos_sync_desempacar(string $cuerpo, string $codificacion): string
{
    if (strlen($cuerpo) > POS_SYNC_MAX_JSON) throw new DomainException('La solicitud supera el límite de 4 MB.');
    if ($codificacion === 'gzip') {
        $cuerpo = function_exists('gzdecode') ? @gzdecode($cuerpo, POS_SYNC_MAX_JSON + 1) : false;
        if ($cuerpo === false) throw new DomainException('El envío comprimido está incompleto o supera el límite.');
    } elseif ($codificacion !== '' && $codificacion !== 'identity') {
        throw new DomainException('Codificación no admitida.');
    }
    if (strlen($cuerpo) > POS_SYNC_MAX_JSON) throw new DomainException('La solicitud supera el límite de 4 MB.');
    return $cuerpo;
}

function pos_sync_url_central(mixed $url): string
{
    if (!is_string($url) || strlen($url) > 512 || !filter_var($url,FILTER_VALIDATE_URL)) {
        throw new DomainException('Indique la URL HTTPS del servicio central.');
    }
    $partes = parse_url($url);
    if (!$partes || ($partes['scheme'] ?? '') !== 'https' || empty($partes['host'])
        || isset($partes['user']) || isset($partes['pass']) || isset($partes['fragment']) || isset($partes['query'])) {
        throw new DomainException('Use una URL HTTPS sin credenciales, parámetros ni fragmentos.');
    }
    return $url;
}

function pos_sync_transporte(array $cfg, int $timeout = 75): Closure
{
    $url = pos_sync_url_central($cfg['url_central'] ?? '');
    $clave = $cfg['clave'] ?? '';
    if (!is_string($clave) || !preg_match('/\A[0-9a-f]{64}\z/', $clave)) {
        throw new DomainException('Configure la clave de sincronización de la sucursal.');
    }
    $ch = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_ENCODING => 'gzip',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_LOW_SPEED_LIMIT => 32,
            CURLOPT_LOW_SPEED_TIME => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
    }
    return static function (array $peticion) use ($cfg,$url,$ch,$clave,$timeout): array {
        [$cuerpo,$codificacion] = pos_sync_empacar(pos_sync_json(['empresa'=>(int)$cfg['empresa']] + $peticion));
        $headers = ['Content-Type: application/json','Accept: application/json','Content-Encoding: ' . $codificacion,
            'X-Palweb-Sucursal: ' . (int)$cfg['sucursal'], 'X-Palweb-Clave: ' . $clave];
        if ($ch) {
            $respuesta = '';
            curl_setopt_array($ch, [
                CURLOPT_POSTFIELDS => $cuerpo,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$respuesta): int {
                    if (strlen($respuesta) + strlen($bytes) > POS_SYNC_MAX_JSON) return 0;
                    $respuesta .= $bytes;
                    return strlen($bytes);
                },
            ]);
            $resultado = curl_exec($ch);
            $status = curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
            $errno = curl_errno($ch);
            if ($resultado === false) {
                if (in_array($errno,[51,60,77,90],true)) throw new DomainException('El certificado HTTPS del central no es confiable.');
                throw new PosSyncCorteRed('Conexión interrumpida o muy lenta (código ' . $errno . ').');
            }
        } else {
            [$status,$respuesta] = pos_sync_https_nativo($url,$headers,$cuerpo,min(30,$timeout));
        }
        if (in_array($status,[408,425,429,502,503,504],true)) throw new PosSyncCorteRed("Central temporalmente indisponible (HTTP $status).");
        $datos = json_decode($respuesta,true,128);
        if ($status !== 200) {
            throw new DomainException("Central respondió HTTP $status. " . (is_string($datos['error'] ?? null) ? $datos['error'] : ''));
        }
        if (!is_array($datos)) throw new PosSyncCorteRed('La respuesta del central llegó incompleta.');
        return $datos;
    };
}

function pos_sync_https_nativo(string $url, array $headers, string $cuerpo, int $timeout = 30): array
{
    $opciones = stream_context_create([
        'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false],
        'http'=>['method'=>'POST','header'=>[...$headers,
            'Accept-Encoding: ' . (function_exists('gzdecode') ? 'gzip' : 'identity'),'Connection: close'],
            'content'=>$cuerpo,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>$timeout],
    ]);
    $flujo = @fopen($url,'rb',false,$opciones);
    if (!$flujo) throw new PosSyncCorteRed('No se pudo conectar por HTTPS con el servidor central.');
    try {
        $meta = stream_get_meta_data($flujo);
        $status = 0;
        $codificacion = '';
        $longitud = null;
        foreach ($meta['wrapper_data'] ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/',$header,$m)) $status = (int)$m[1];
            if (stripos($header,'Content-Encoding:') === 0) $codificacion = strtolower(trim(substr($header,17)));
            if (stripos($header,'Content-Length:') === 0) $longitud = (int)trim(substr($header,15));
        }
        $respuesta = stream_get_contents($flujo,POS_SYNC_MAX_JSON+1);
        if ($respuesta === false || stream_get_meta_data($flujo)['timed_out']
            || ($longitud !== null && strlen($respuesta) !== $longitud)) {
            throw new PosSyncCorteRed('La conexión se cortó al recibir la respuesta del central.');
        }
        try {
            return [$status,pos_sync_desempacar($respuesta,$codificacion)];
        } catch (DomainException $e) {
            throw new PosSyncCorteRed('La respuesta comprimida del central llegó incompleta o excedió el límite.',0,$e);
        }
    } finally {
        fclose($flujo);
    }
}
