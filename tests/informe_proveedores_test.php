<?php
require_once __DIR__ . '/../accounting_helpers.php';
require_once __DIR__ . '/../informe_proveedores_helper.php';
$tickets = [
    ['id'=>1, 'metodo_pago'=>'Efectivo'],
    ['id'=>2, 'metodo_pago'=>'Efectivo'],
    ['id'=>3, 'metodo_pago'=>'Tarjeta'],
];
$detalles = [
    ['id_venta_cabecera'=>1, 'codigo'=>'a', 'nombre'=>'A', 'proveedor'=>'Uno', 'cantidad'=>3, 'precio'=>10, 'costo_unitario'=>4],
    ['id_venta_cabecera'=>2, 'codigo'=>'a', 'nombre'=>'A', 'proveedor'=>'Uno', 'cantidad'=>-1, 'precio'=>10, 'costo_unitario'=>4],
    ['id_venta_cabecera'=>1, 'codigo'=>'b', 'nombre'=>'B', 'proveedor'=>'Dos', 'cantidad'=>1, 'precio'=>5, 'costo_unitario'=>2],
    ['id_venta_cabecera'=>3, 'codigo'=>'a', 'nombre'=>'A', 'proveedor'=>'Uno', 'cantidad'=>9, 'precio'=>10, 'costo_unitario'=>4],
    ['id_venta_cabecera'=>1, 'codigo'=>'c', 'nombre'=>'C', 'proveedor'=>null, 'cantidad'=>1, 'precio'=>3, 'costo_unitario'=>1],
];
$resultado = informe_proveedores_agrupar($detalles, $tickets);
if ($resultado['Uno']['venta'] !== 20.0 || $resultado['Uno']['costo'] !== 8.0 || $resultado['Uno']['cantidad'] !== 2.0 || $resultado["\0"]['venta'] !== 3.0) throw new RuntimeException('Cálculo incorrecto');
$filtrado = informe_proveedores_agrupar($detalles, $tickets, 'Dos');
if (count($filtrado) !== 1 || $filtrado['Dos']['venta'] !== 5.0) throw new RuntimeException('Filtro incorrecto');
echo "Cálculos y filtro correctos.\n";
