<?php
require_once dirname(__DIR__) . '/pos_pin_helpers.php';
function pinCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
$legacy = ['id_empresa' => 7, 'ajuste_intacto' => 'valor de prueba', 'cajeros' => [['nombre' => 'A', 'pin' => '0012'], ['nombre' => 'B', 'pin' => password_hash('3456', PASSWORD_DEFAULT)]]];
$protected = pos_pin_protect_config($legacy);
pinCheck($protected['id_empresa'] === 7 && $protected['ajuste_intacto'] === 'valor de prueba', 'No deben cambiarse otros ajustes.');
pinCheck($protected['cajeros'][0]['pin'] !== '0012' && pos_pin_matches('0012', $protected['cajeros'][0]['pin']), 'La migración debe conservar ceros y acceso.');
pinCheck($protected['cajeros'][1]['pin'] === $legacy['cajeros'][1]['pin'], 'No debe cambiarse un hash existente.');
pinCheck(pos_pin_protect_config($protected) === $protected, 'La migración debe poder repetirse sin cambios.');
$rows = pos_pin_build_config_cashiers($protected['cajeros'], ['B nuevo', 'A'], ['', ''], ['1', '0'], ['supervisor', 'cajero']);
pinCheck(pos_pin_matches('3456', $rows[0]['pin']) && pos_pin_matches('0012', $rows[1]['pin']), 'Reordenar filas no debe intercambiar PIN.');
$changed = pos_pin_build_config_cashiers($protected['cajeros'], ['A'], ['7890'], ['0'], ['cajero']);
pinCheck(pos_pin_matches('7890', $changed[0]['pin']) && !pos_pin_matches('0012', $changed[0]['pin']), 'Debe cambiarse solamente el PIN solicitado.');
foreach ([
    [['Nuevo'], [''], [''], ['cajero']],
    [['A', 'B'], ['4567', '4567'], ['', ''], ['cajero', 'cajero']],
    [['A', 'B'], ['3456', ''], ['0', '1'], ['cajero', 'cajero']],
    [['A'], ['123'], ['0'], ['cajero']],
] as [$names, $pins, $refs, $roles]) {
    try {
        pos_pin_build_config_cashiers($protected['cajeros'], $names, $pins, $refs, $roles);
    } catch (RuntimeException $e) { continue; }
    throw new RuntimeException('No se rechazó un PIN ausente, repetido o inválido.');
}
echo "PIN protegidos, acceso legacy, referencias estables y cambios de PIN correctos.\n";
