<?php
require_once __DIR__ . '/../pos_lan_config.php';
function cfg_lan_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$archivo = tempnam(sys_get_temp_dir(), 'palweb-lan-cfg-');
register_shutdown_function(static function () use ($archivo): void { if (is_file($archivo)) unlink($archivo); });
$original = [
    'website' => 'https://tienda.example', 'ticket_qr_url_base' => '',
    'id_empresa' => 4, 'id_sucursal' => 7, 'id_almacen' => 9,
    'vapid_public_key' => 'dato de prueba conservado',
    'notification_type_settings' => ['purchase_new' => true],
    'cajeros' => [['nombre' => 'Cajero de prueba', 'verificador' => 'no modificar']],
];
file_put_contents($archivo, json_encode($original));
chmod($archivo, 0660);
$on = pos_lan_guardar_config($archivo, true, 'https://pos.lan/');
cfg_lan_assert($on['solo_lan'] === true && $on['lan_url_base'] === 'https://pos.lan', 'No activó LAN');
cfg_lan_assert($on['website'] === 'https://pos.lan' && $on['ticket_qr_url_base'] === 'https://pos.lan', 'Los enlaces no apuntan a LAN');
foreach (['id_empresa','id_sucursal','id_almacen','cajeros','vapid_public_key','notification_type_settings'] as $key) {
    cfg_lan_assert($on[$key] === $original[$key], 'Se modificó otro ajuste: ' . $key);
}
$on = pos_lan_guardar_config($archivo, true, 'https://192.168.1.20:8443');
cfg_lan_assert($on['lan_enlaces_anteriores']['website'] === $original['website'], 'Se perdió el sitio anterior al editar LAN');
$off = pos_lan_guardar_config($archivo, false, '');
cfg_lan_assert($off['solo_lan'] === false && $off['website'] === $original['website'] && $off['ticket_qr_url_base'] === '', 'No restauró los enlaces al desactivar');
cfg_lan_assert(($off['notification_type_settings']['purchase_new'] ?? false) === true, 'Se borraron preferencias de avisos');
cfg_lan_assert(!isset($off['lan_enlaces_anteriores']), 'No limpió el respaldo de enlaces ya restaurado');
foreach (['http://pos.lan','https://localhost','https://127.0.0.1:8443','https://[::1]','https://pos.lan/pos/','https://pos.lan?x=1','https://pos.lan#x','https://usuario:clave@pos.lan','javascript:alert(1)'] as $url) {
    $before = file_get_contents($archivo);
    try { pos_lan_guardar_config($archivo, true, $url); throw new RuntimeException('Se aceptó una dirección inválida'); }
    catch (InvalidArgumentException $e) {}
    cfg_lan_assert(file_get_contents($archivo) === $before, 'Una dirección rechazada modificó el archivo');
}
$custom = pos_lan_aplicar_config($original, true);
$custom['website'] = 'https://cambio-explicito.example';
$custom = pos_lan_aplicar_config($custom, false);
cfg_lan_assert($custom['website'] === 'https://cambio-explicito.example', 'Se sobreescribió un cambio explícito de sitio');
clearstatcache(true, $archivo);
cfg_lan_assert((fileperms($archivo) & 0777) === 0660, 'El guardado cambió los permisos');
file_put_contents($archivo, '{invalido');
try { pos_lan_guardar_config($archivo, true, 'https://pos.lan'); throw new RuntimeException('Se aceptó configuración rota'); }
catch (JsonException $e) {}
cfg_lan_assert(file_get_contents($archivo) === '{invalido', 'Se destruyó una configuración ilegible');
echo "Configuración LAN correcta: activación, cambios de dirección, desactivación, enlaces, permisos y datos conservados.\n";
