<?php
require_once dirname(__DIR__, 2) . '/combo_helper.php';

function bot_group_price_catalog(PDO $pdo, array $config): array {
    $empresa = (int)$config['id_empresa'];
    $sucursal = (int)$config['id_sucursal'];
    $almacen = (int)$config['id_almacen'];
    $ocultas = $config['categorias_ocultas'] ?? [];
    $params = [$almacen, $sucursal, $sucursal, $empresa];
    $filtro = '';
    if ($ocultas) {
        $filtro = " AND COALESCE(p.categoria, '') NOT IN (" . implode(',', array_fill(0, count($ocultas), '?')) . ")";
        $params = array_merge($params, array_values($ocultas));
    }

    // Mismo precio y disponibilidad de combos que en el terminal de venta.
    $st = $pdo->prepare("SELECT p.codigo, TRIM(p.nombre) AS nombre, p.es_combo,
                COALESCE(NULLIF(TRIM(p.categoria), ''), 'Sin categoría') AS categoria,
                COALESCE(ps.precio_venta, p.precio) AS precio, SUM(s.cantidad) AS stock
            FROM productos p
            JOIN stock_almacen s ON s.id_producto = p.codigo AND s.id_almacen = ? AND s.id_sucursal = ?
            LEFT JOIN productos_precios_sucursal ps ON ps.codigo_producto = p.codigo AND ps.id_sucursal = ?
            WHERE p.id_empresa = ? AND p.activo = 1 AND p.es_servicio = 0 AND p.es_materia_prima = 0
                $filtro
            GROUP BY p.codigo, p.nombre, p.es_combo, p.categoria, ps.precio_venta, p.precio
            HAVING SUM(s.cantidad) > 0 OR p.es_combo = 1
            ORDER BY categoria, nombre, p.codigo");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return combo_apply_product_rows($pdo, $rows, $empresa, $almacen, $sucursal);
}

function bot_price_label(string $label): string {
    return trim(preg_replace('/\s+/u', ' ', str_replace('`', '’', $label)));
}

function bot_price_table(array $products, string $currency): string {
    // Columnas dos caracteres más estrechas. Los nombres largos continúan debajo.
    $width = 26;
    $heading = 'P. ' . $currency;
    $priceWidth = max(8, max(array_map('strlen', array_column($products, 'price'))));
    $nameWidth = max(8, $width - $priceWidth - 1);
    $lines = [str_pad('Producto', $width - $priceWidth) . str_pad($heading, $priceWidth, ' ', STR_PAD_LEFT), str_repeat('-', $width)];
    foreach ($products as $product) {
        $name = $product['name'];
        $price = $product['price'];
        while ($name !== '') {
            $line = mb_strimwidth($name, 0, $nameWidth, '', 'UTF-8');
            $length = mb_strlen($line, 'UTF-8');
            if ($line !== $name && mb_substr($name, $length, 1, 'UTF-8') !== ' ') {
                $space = mb_strrpos($line, ' ', 0, 'UTF-8');
                if ($space !== false) {
                    $length = $space;
                    $line = mb_substr($line, 0, $length, 'UTF-8');
                }
            }
            $line = rtrim($line);
            $padding = $width - mb_strwidth($line, 'UTF-8') - strlen($price);
            $lines[] = $price === '' ? '  ' . $line : $line . str_repeat(' ', $padding) . $price;
            $name = ltrim(mb_substr($name, $length, null, 'UTF-8'));
            $price = '';
        }
    }
    return implode("\n", $lines);
}

function bot_group_price_lists(array $rows, string $currency): array {
    if (!in_array($currency, ['CUP', 'USD', 'MLC'], true)) $currency = 'CUP';
    $groups = [];
    $count = 0;
    foreach ($rows as $row) {
        if ((float)$row['stock'] <= 0 || !is_numeric($row['precio'])) continue;
        $name = bot_price_label((string)$row['nombre']);
        if ($name === '') continue;
        $category = bot_price_label((string)$row['categoria']);
        if ($category === '') $category = 'Sin categoría';
        $key = mb_strtolower($category, 'UTF-8');
        $groups[$key]['category'] ??= $category;
        $groups[$key]['products'][] = [
            'name' => $name,
            'price' => number_format((float)$row['precio'], 2, '.', ',')
        ];
        $count++;
    }

    $lists = [];
    foreach ($groups as $group) {
        $lists[] = [
            'category' => $group['category'],
            'table' => bot_price_table($group['products'], $currency)
        ];
    }
    return ['lists' => $lists, 'count' => $count, 'version' => hash('sha256', json_encode($lists, JSON_THROW_ON_ERROR))];
}
