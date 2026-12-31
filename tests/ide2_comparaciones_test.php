<?php
declare(strict_types=1);
require_once __DIR__ . '/../ide2_helpers.php';

function comprobar(bool $condicion, string $mensaje): void {
    if (!$condicion) throw new RuntimeException($mensaje);
}

// El turno anterior no debe usar hoy ni incluir su propia venta en el histórico.
$totales = ['2026-12-13' => 99999, '2026-12-14' => 150, '2026-12-28' => 50,
    '2026-12-29' => 200, '2026-12-30' => 99999];
$anterior = ide2_comparaciones_turno(new DateTimeImmutable('2026-12-29 08:58:17'), 200, $totales);
comprobar($anterior['fecha'] === '29/12/2026', 'Fecha del turno anterior incorrecta');
[$ayer, $promedio, $mejor] = $anterior['referencias'];
comprobar($ayer['base'] === 50.0 && $ayer['variacion'][2] === '300.0%', 'Día anterior o porcentaje incorrecto');
comprobar(abs($promedio['base'] - 200 / 15) < 0.000001, 'Promedio debe incluir exactamente quince días con ceros');
comprobar($mejor['base'] === 150.0 && $mejor['detalle'] === '14/12/2026', 'Mejor día debe excluir el propio turno y fechas fuera del intervalo');
$actual = ide2_comparaciones_turno(new DateTimeImmutable('2026-12-30 09:00:00'), 0, $totales);
comprobar($actual['referencias'][0]['base'] === 200.0, 'Cambiar turno debe cambiar el día de referencia');
comprobar($actual['referencias'][0]['variacion'][0] === 'down', 'Venta cero debe indicar caída');
$vacio = ide2_comparaciones_turno(new DateTimeImmutable('2026-01-01'), 0, []);
comprobar($vacio['referencias'][0]['detalle'] === '31/12/2025', 'Cambio de año incorrecto');
comprobar($vacio['referencias'][1]['base'] === 0.0, 'Histórico vacío incorrecto');
comprobar($vacio['referencias'][0]['variacion'][2] === '0.0%', 'Comparación sin ventas incorrecta');
comprobar(comparacion_diaria(10, 0)[2] === 'sin base porcentual', 'No dividir por cero');
echo "OK: comparativas por turno, quince días, límites, porcentajes y días sin ventas.\n";
