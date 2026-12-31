<?php
declare(strict_types=1);

function comparacion_diaria(float $hoy, float $base): array {
    $diferencia = $hoy - $base;
    $clase = $diferencia > 0 ? 'up' : ($diferencia < 0 ? 'down' : 'equal');
    $flecha = $diferencia > 0 ? '↑' : ($diferencia < 0 ? '↓' : '→');
    $porcentaje = abs($base) > 0.00001 ? number_format(abs($diferencia) / abs($base) * 100, 1) . '%' : ($diferencia == 0.0 ? '0.0%' : 'sin base porcentual');
    return [$clase, $flecha, $porcentaje, $diferencia];
}

function ide2_comparaciones_turno(DateTimeImmutable $apertura, float $venta, array $totalesDiarios): array {
    $diaTurno = $apertura->setTime(0, 0);
    $inicio = $diaTurno->modify('-15 days');
    $anterior = $diaTurno->modify('-1 day');
    $historico = [];
    for ($fecha = $inicio; $fecha < $diaTurno; $fecha = $fecha->modify('+1 day')) {
        $historico[$fecha->format('Y-m-d')] = (float)($totalesDiarios[$fecha->format('Y-m-d')] ?? 0);
    }
    $mejor = max($historico);
    $fechaMejor = new DateTimeImmutable(array_search($mejor, $historico, true));
    $referencias = [
        ['etiqueta' => 'Día anterior', 'detalle' => $anterior->format('d/m/Y'), 'base' => $historico[$anterior->format('Y-m-d')]],
        ['etiqueta' => 'Promedio de 15 días', 'detalle' => $inicio->format('d/m/Y') . ' al ' . $anterior->format('d/m/Y'), 'base' => array_sum($historico) / 15],
        ['etiqueta' => 'Mejor día de 15 días', 'detalle' => $fechaMejor->format('d/m/Y'), 'base' => $mejor],
    ];
    foreach ($referencias as &$referencia) {
        $referencia['variacion'] = comparacion_diaria($venta, $referencia['base']);
    }
    unset($referencia);
    return ['fecha' => $diaTurno->format('d/m/Y'), 'venta' => $venta, 'referencias' => $referencias];
}
