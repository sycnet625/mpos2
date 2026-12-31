<?php
$raizPrueba = sys_get_temp_dir() . '/palweb-red-local-' . bin2hex(random_bytes(6));
mkdir($raizPrueba, 0700);
$modulos = ['red_local.php','push_notify.php','push_manager.php','push_schema.php','pos_cocina_config.php','config_loader.php','simple_weather.php'];
foreach ($modulos as $modulo) copy(__DIR__ . '/../' . $modulo, $raizPrueba . '/' . $modulo);
file_put_contents($raizPrueba . '/pos.cfg', '{}');
register_shutdown_function(static function () use ($raizPrueba): void {
    foreach (glob($raizPrueba . '/*') as $archivo) unlink($archivo);
    rmdir($raizPrueba);
});
require_once $raizPrueba . '/red_local.php';
require_once $raizPrueba . '/push_notify.php';
function lan_assert(bool $ok, string $msg): void { if (!$ok) throw new RuntimeException($msg); }
$config = ['solo_lan' => true, 'id_empresa' => 1, 'id_sucursal' => 1];
lan_assert(palweb_solo_lan(), 'La configuración debe activar el modo LAN');
$_SERVER['PALWEB_SOLO_LAN'] = '0';
lan_assert(palweb_solo_lan(), 'La elección de Configuración debe prevalecer sobre el valor inicial de Nginx');
unset($config['solo_lan']);
lan_assert(!palweb_solo_lan(), 'Sin elección guardada debe aplicarse el valor inicial de Nginx');
$_SERVER['PALWEB_SOLO_LAN'] = '1';
lan_assert(palweb_solo_lan(), 'Nginx debe poder activar el modo LAN');
file_put_contents($raizPrueba . '/pos.cfg', '{"solo_lan":false}');
lan_assert(!palweb_solo_lan(), 'Desactivar en el panel debe prevalecer sobre Nginx');
file_put_contents($raizPrueba . '/pos.cfg', '{"solo_lan":true}');
$_SERVER['PALWEB_SOLO_LAN'] = '0';
lan_assert(palweb_solo_lan(), 'Activar en el panel debe prevalecer sobre Nginx');
$config['solo_lan'] = true;
class LanStatement extends PDOStatement {
    public function execute(?array $params = null): bool { return true; }
}
class LanPDO extends PDO {
    public array $prepared = [];
    public function __construct() {}
    public function exec(string $statement): int|false { return 0; }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->prepared[] = $query;
        return new LanStatement();
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        throw new RuntimeException('En LAN no se deben consultar destinos push externos');
    }
}
$fake = new LanPDO();
push_notify($fake, 'operador', 'Prueba LAN', 'Aviso local');
lan_assert(count($fake->prepared) === 1 && str_contains($fake->prepared[0], 'INSERT INTO push_notifications'), 'El aviso debe conservarse en la BD local');
lan_assert((new PushManager('', ''))->sendToAll([['endpoint' => 'https://destino-inexistente.invalid']]) === [], 'No se debe intentar un envío externo');
$comando = [PHP_BINARY, '-r', '$_SERVER["PALWEB_SOLO_LAN"]="1"; stream_wrapper_unregister("https"); stream_wrapper_unregister("http"); require $argv[1];', $raizPrueba . '/simple_weather.php'];
$process = proc_open($comando, [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
$raw = stream_get_contents($pipes[1]);
$error = stream_get_contents($pipes[2]);
fclose($pipes[1]); fclose($pipes[2]);
lan_assert(proc_close($process) === 0, 'Falló el clima LAN: ' . $error);
$weather = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
lan_assert(($weather['solo_lan'] ?? false) === true, 'El clima no debe consultar internet en LAN');
lan_assert(isset($weather['error']) || !empty($weather['stale']), 'No presentar una lectura guardada como actual');
echo "Modo LAN correcto: configuración, avisos locales sin push exterior y clima sin red.\n";
