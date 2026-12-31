<?php
declare(strict_types=1);
require_once __DIR__ . '/push_schema.php';

function rm_notificaciones_eventos(): array
{
    return [
        'purchase_new'=>'Venta en el POS', 'reservation_new'=>'Nueva reserva',
        'reservation_manual_created'=>'Reserva manual', 'reservation_web_new'=>'Reserva web',
        'reservation_no_stock'=>'Reserva sin stock', 'payment_transfer_pending'=>'Transferencia pendiente',
        'self_order_new'=>'Autopedido',
        'shop_client_new'=>'Nuevo cliente web', 'bot_new_client'=>'Nuevo cliente del bot',
        'bot_first_reply_new_client'=>'Primer mensaje a cliente del bot',
        'bot_new_reservation'=>'Reserva del bot', 'bot_reservation_no_stock'=>'Reserva del bot sin stock',
        'bot_campaign_created'=>'Campaña del bot creada', 'bot_campaign_scheduler_queued'=>'Campaña programada en cola',
        'bot_campaign_failed'=>'Campaña del bot fallida',
        'cash_session_opened'=>'Apertura de caja', 'cash_session_closed'=>'Cierre de caja',
        'web_order_new'=>'Pedido web', 'kitchen_new_ticket'=>'Comanda de cocina',
        'cake_builder_new'=>'Pedido de cakes o dulces', '__sin_evento__'=>'Avisos sin clasificar y pruebas',
    ];
}

function rm_notificaciones_asegurar(PDO $pdo): void
{
    push_notifications_asegurar($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS reservas_movil_suscripciones (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, id_empresa INT NOT NULL, id_sucursal INT NOT NULL,
        usuario_id INT NOT NULL, terminal_id CHAR(36) NOT NULL, nombre VARCHAR(150) NOT NULL,
        activa TINYINT(1) NOT NULL DEFAULT 1, eventos TEXT NOT NULL, desde_id BIGINT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, ultima_consulta DATETIME NOT NULL,
        UNIQUE KEY uk_suscriptor (id_empresa,id_sucursal,usuario_id,terminal_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function rm_notificaciones_catalogo(PDO $pdo, int $empresa, int $sucursal): array
{
    $catalogo=rm_notificaciones_eventos();
    $st=$pdo->prepare("SELECT DISTINCT event_key FROM push_notifications WHERE id_empresa=? AND id_sucursal=? AND event_key<>'' LIMIT 200");
    $st->execute([$empresa,$sucursal]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $key) $catalogo[$key]=$catalogo[$key]??$key;
    return $catalogo;
}

function rm_notificaciones_validar(array $input): array
{
    $terminal=$input['terminal_id']??null;
    if (!is_string($terminal) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$terminal)) throw new InvalidArgumentException('Terminal no válido.');
    $eventos=$input['eventos']??null;
    if (!is_array($eventos) || !array_is_list($eventos) || count($eventos)>200) throw new InvalidArgumentException('Selecciona los eventos de notificación.');
    foreach ($eventos as $key) {
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_:-]{1,80}$/D',$key)) throw new InvalidArgumentException('Evento no válido.');
    }
    if (!is_bool($input['activa']??null)) throw new InvalidArgumentException('Suscripción no válida.');
    $cursor=$input['cursor']??null;
    if ($cursor!==null && (!is_int($cursor) || $cursor<0)) throw new InvalidArgumentException('Cursor no válido.');
    return [$terminal,array_values(array_unique($eventos)),$input['activa'],$cursor];
}

function rm_notificaciones_consultar(PDO $pdo, int $empresa, int $sucursal, int $usuario, array $input): array
{
    [$terminal,$eventos,$activa,$cursor]=rm_notificaciones_validar($input);
    $nombre=mb_substr(trim(is_string($input['nombre']??null)?$input['nombre']:'Android'),0,150);
    $st=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM push_notifications WHERE id_empresa=? AND id_sucursal=?');
    $st->execute([$empresa,$sucursal]); $max=(int)$st->fetchColumn();
    $st=$pdo->prepare('INSERT INTO reservas_movil_suscripciones
        (id_empresa,id_sucursal,usuario_id,terminal_id,nombre,activa,eventos,desde_id,ultima_consulta)
        VALUES (?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE nombre=VALUES(nombre),activa=VALUES(activa),eventos=VALUES(eventos),ultima_consulta=NOW()');
    $st->execute([$empresa,$sucursal,$usuario,$terminal,$nombre,(int)$activa,json_encode($eventos,JSON_THROW_ON_ERROR),$max]);
    $st=$pdo->prepare('SELECT desde_id FROM reservas_movil_suscripciones WHERE id_empresa=? AND id_sucursal=? AND usuario_id=? AND terminal_id=?');
    $st->execute([$empresa,$sucursal,$usuario,$terminal]); $desde=(int)$st->fetchColumn();
    // Al inscribirse, reinstalar o cambiar filtros, partir de ahora sin anunciar el historial.
    if ($cursor===null || !$activa || !$eventos) return ['notificaciones'=>[],'cursor'=>$max,'hay_mas'=>false];
    $cursor=max($desde,min($cursor,$max));
    $keys=array_map(static fn(string $key): string=>$key==='__sin_evento__'?'':$key,$eventos);
    $placeholders=implode(',',array_fill(0,count($keys),'?'));
    $st=$pdo->prepare("SELECT id,tipo,event_key,titulo,cuerpo,url,created_at FROM push_notifications
        WHERE id_empresa=? AND id_sucursal=? AND id>? AND id<=?
        AND tipo IN ('operador','cocina','todos','cliente') AND event_key IN ($placeholders)
        ORDER BY id ASC LIMIT 50");
    $st->execute(array_merge([$empresa,$sucursal,$cursor,$max],$keys));
    $rows=$st->fetchAll(PDO::FETCH_ASSOC); $lleno=count($rows)===50;
    return ['notificaciones'=>$rows,'cursor'=>$lleno?(int)$rows[count($rows)-1]['id']:$max,'hay_mas'=>$lleno];
}
