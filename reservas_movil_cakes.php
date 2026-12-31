<?php
declare(strict_types=1);
require_once __DIR__.'/cakes_precios.php';
require_once __DIR__.'/shop_pricing.php';
require_once __DIR__.'/red_local.php';

function rm_zonas(array $config): array
{
    $zonas=[];
    foreach(shop_delivery_locations() as $municipio=>$barrios) {
        foreach($barrios as $barrio=>$distancia) {
            $zonas[$municipio.' · '.$barrio]=round(100+$distancia*(float)($config['mensajeria_tarifa_km']??150),2);
        }
    }
    return $zonas;
}

function rm_cake(array $datos): array
{
    $limpio=[];
    foreach(['model','flavor','filling','coverage','meringue_color','extra'] as $k) {
        $limpio[$k]=rm_texto($datos,$k,100);
    }
    if (!isset(cake_catalog()[$limpio['model']])) throw new InvalidArgumentException('Selecciona el modelo del cake.');
    $cotizacion=quote_cake($limpio,cake_catalog());
    foreach (['tema'=>180,'dedicatoria'=>80] as $k=>$max) {
        $cotizacion[$k]=rm_texto($datos,$k,$max);
    }
    return $cotizacion;
}

function rm_huella_cake(array $cake): string
{
    return hash('sha256',$cake['descripcion']."\n".$cake['tema']);
}

function rm_imagen(PDO $pdo,int $empresa,int $sucursal,string $ref,?array $cake=null): string
{
    if (!preg_match('/^[0-9a-f]{32}$/D',$ref)) throw new InvalidArgumentException('Referencia de diseño inválida.');
    $q=$pdo->prepare('SELECT receta,imagen FROM reservas_movil_imagenes WHERE id_empresa=? AND id_sucursal=? AND referencia=? AND imagen IS NOT NULL');
    $q->execute([$empresa,$sucursal,$ref]);
    $fila=$q->fetch(PDO::FETCH_ASSOC);
    if (!$fila || ($cake && $fila['receta']!==rm_huella_cake($cake))) throw new InvalidArgumentException('La imagen no corresponde al diseño seleccionado.');
    return $fila['imagen'];
}

function rm_pedir_imagen(string $key,array $payload): string
{
    if (palweb_solo_lan()) {
        throw new RuntimeException('La generación remota de imágenes está desactivada en la instalación LAN.');
    }
    $ctx=stream_context_create([
        'http'=>[
            'method'=>'POST','timeout'=>105,'follow_location'=>0,'max_redirects'=>0,
            'header'=>["Content-Type: application/json","Authorization: Bearer ".$key,"Connection: close"],
            'content'=>json_encode($payload,JSON_THROW_ON_ERROR),
        ],
        'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true],
    ]);
    $raw=@file_get_contents('https://api.openai.com/v1/images/generations',false,$ctx,0,6000000);
    if ($raw===false || !preg_match('/^HTTP\/\S+ 200\b/',$http_response_header[0]??'')) return '';
    return base64_decode(json_decode($raw,true)['data'][0]['b64_json']??'',true)?:'';
}

function rm_generar_cake(PDO $pdo,int $empresa,int $sucursal,int $usuario,array $datos,?callable $generador=null): array
{
    $cake=rm_cake($datos);
    $key=getenv('OPENAI_API_KEY');
    if (!$key && $generador===null) throw new InvalidArgumentException('Falta configurar la clave de imágenes en el servidor. Puedes guardar el diseño con su vista previa local.');
    $ref=bin2hex(random_bytes(16));
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT referencia FROM reservas_movil_imagenes WHERE id_empresa=? AND id_sucursal=? AND usuario=? AND creado>=CURDATE() FOR UPDATE');
        $q->execute([$empresa,$sucursal,$usuario]);
        if (count($q->fetchAll())>=10) throw new InvalidArgumentException('Se alcanzó el límite diario de diseños de esta cuenta.');
        $pdo->prepare('INSERT INTO reservas_movil_imagenes (id_empresa,id_sucursal,referencia,usuario,creado,receta) VALUES (?,?,?,?,NOW(),?)')
            ->execute([$empresa,$sucursal,$ref,$usuario,rm_huella_cake($cake)]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }

    // No enviar datos del cliente, notas, dedicatoria ni credenciales de la sucursal.
    $payload=['model'=>getenv('RESERVAS_IMAGE_MODEL')?:'gpt-image-2.5-sunburst','size'=>'1024x1024','quality'=>'low','output_format'=>'jpeg',
        'prompt'=>'Fotografía de pastelería para una propuesta al cliente. Solo el cake entero en tres cuartos, luz natural, fondo neutro. Respeta tamaño, pisos, color, cobertura y extras. Sin personas, letras, marcas ni velas encendidas. '.$cake['descripcion'].'. Decoración solicitada: '.$cake['tema']];
    $jpeg=$generador ? $generador($payload) : rm_pedir_imagen($key,$payload);
    if (!$jpeg || strlen($jpeg)>4000000 || (@getimagesizefromstring($jpeg)[2]??0)!==IMAGETYPE_JPEG) {
        throw new InvalidArgumentException('No se pudo generar la propuesta. Revisa la configuración, el saldo y el tema elegido.');
    }
    $pdo->prepare('UPDATE reservas_movil_imagenes SET imagen=? WHERE id_empresa=? AND id_sucursal=? AND referencia=?')->execute([$jpeg,$empresa,$sucursal,$ref]);
    return ['referencia'=>$ref,'imagen'=>base64_encode($jpeg)];
}
