<?php
// La creación de comandas requiere una activación explícita en la configuración del POS.
function pos_comandas_cocina_activas(array $config): bool
{
    return filter_var($config['comandas_cocina_activas'] ?? false, FILTER_VALIDATE_BOOLEAN);
}

function pos_crear_comanda(PDO $pdo, array $config, int $venta, array $items, string $fecha): bool
{
    if (!pos_comandas_cocina_activas($config) || !$items) return false;
    $pdo->prepare("INSERT INTO comandas (id_venta, items_json, estado, fecha_creacion) VALUES (?, ?, 'pendiente', ?)")
        ->execute([$venta, json_encode($items, JSON_THROW_ON_ERROR), $fecha]);
    return true;
}
