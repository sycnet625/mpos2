<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../posbot_api/helpers/group_prices.php';

function verificarLista(bool $ok, string $mensaje): void {
    if (!$ok) throw new RuntimeException($mensaje);
}

$rows = [
    ['categoria' => 'Bebidas', 'nombre' => 'Agua', 'stock' => 3, 'precio' => '50.00'],
    ['categoria' => ' bebidas ', 'nombre' => "Café de montaña\nmolido 500 g", 'stock' => 1, 'precio' => '1250.50'],
    ['categoria' => 'Dulces', 'nombre' => 'Flan', 'stock' => 0, 'precio' => 70, 'es_reservable' => 1],
    ['categoria' => 'Dulces', 'nombre' => 'Tarta', 'stock' => -1, 'precio' => 20],
    ['categoria' => 'Frutas', 'nombre' => 'Piña', 'stock' => 0.5, 'precio' => 15, 'es_reservable' => 1],
    ['categoria' => '', 'nombre' => str_repeat('Á', 44), 'stock' => 1, 'precio' => 8],
];
$payload = bot_group_price_lists($rows, 'CUP');
$lists = $payload['lists'];
verificarLista($payload['count'] === 4, 'Incluir solo productos con existencias');
verificarLista(array_column($lists, 'category') === ['Bebidas', 'Frutas', 'Sin categoría'], 'Agrupar por categoría');
verificarLista(str_contains($lists[0]['table'], '1,250.50'), 'Mantener los centavos y separar millares');
verificarLista(str_contains($lists[0]['table'], 'molido 500 g'), 'Conservar el final del nombre');
verificarLista(str_contains($lists[1]['table'], 'Piña'), 'Incluir reservables con existencias');
verificarLista(substr_count($lists[2]['table'], 'Á') === 44, 'No cortar caracteres de nombres largos');
foreach ($lists as $list) {
    foreach (explode("\n", $list['table']) as $line) {
        verificarLista(mb_strwidth($line) <= 26, 'Exceso de ancho en la tabla');
        if (preg_match('/\.\d{2}$/', $line)) verificarLista(mb_strwidth($line) === 26, 'Precio desalineado');
    }
}
$rows[0]['precio'] = 55;
verificarLista(bot_group_price_lists($rows, 'CUP')['version'] !== $payload['version'], 'Detectar cambios de precio');
verificarLista(bot_group_price_lists([], 'CUP')['lists'] === [], 'No enviar categorías vacías');
echo "OK: disponibilidad, agrupación, formato y actualización de precios.\n";
