<?php
declare(strict_types=1);
function dulces_catalogo(): array {
    $rows = [
        ['dona-azucarada','Dona azucarada','Donas',200,14,'Dona frita de 11 cm con azúcar espolvoreada.'],
        ['dona-chocolate','Dona chocolate','Donas',250,15,'Dona frita de 11 cm con cobertura de chocolate oscuro y adornos.'],
        ['dona-blanco','Dona chocolate blanco','Donas',280,16,'Dona frita de 11 cm con cobertura de chocolate blanco, vainilla y adornos.'],
        ['mini-dona','Mini dona surtida','Donas',120,17,'Dona frita de 8 cm con chocolate oscuro, chocolate blanco o azúcar.'],
        ['dona-rellena','Dona rellena','Donas',270,18,'Dona frita de 11 cm con cobertura de chocolate oscuro y relleno de natilla.'],
        ['berlinesa-nutella','Berlinesa rellena de crema sabor Nutella','Donas',300,'assets/dulces_catalogo/berlinesa-nutella.png','Berlinesa rellena de crema sabor Nutella.'],
        ['eclair-chocolate','Eclair chocolate','Eclairs',220,19,'Eclair XL con cobertura de chocolate oscuro y relleno de natilla.'],
        ['eclair-blanco','Eclair chocolate blanco','Eclairs',280,20,'Eclair XL con cobertura de chocolate blanco y relleno de natilla.'],
        ['tartaleta-leche','Tartaleta dulce de leche','Tartaletas',180,21,'Tartaleta clásica rellena de dulce de leche.'],
        ['tartaleta-bombon','Tartaleta bombón','Tartaletas',150,22,'Tartaleta clásica rellena de bombón y decorada.'],
        ['tartaleta-crema','Tartaleta de crema','Tartaletas',150,26,'Tartaleta clásica rellena de crema de merengue y decorada con hilos de chocolate.'],
        ['tartaleta-limon','Tartaleta de limón','Tartaletas',150,25,'Tartaleta clásica rellena de crema de limón y adornada con merengue blanco.'],
        ['vaso-tres-leches','Vaso de tres leches','Tres leches',200,24,'Vaso de 7 oz con capas de panetela, merengue y leches.'],
        ['pote-tres-leches','Pote de tres leches','Tres leches',400,23,'Pote de 12 oz con tapa plástica en forma de domo.'],
        ['cake-sencillo','Cake sencillo 22 cm','Cakes',3400,29,'Cake de dos panetelas y un relleno, 22 cm de ancho y 10 cm de alto, con merengue y cobertura de chocolate blanco u oscuro.'],
        ['brazo-chocolate','Brazo gitano de chocolate','Cakes',2900,30,'Panetela enrollada con natilla de chocolate, cubierta de merengue y bombón.'],
        ['brazo-fresa','Brazo gitano de fresa','Cakes',3100,32,'Panetela enrollada con natilla de fresa, cubierta de merengue de fresa y adornos.'],
        ['cake-fresa','Cake sencillo de fresa','Cakes',3700,31,'Cake de dos panetelas y un relleno de fresa, 22 cm de ancho y 10 cm de alto, con merengue rosado.'],
        ['delicias','Delicias','Otros dulces',150,36,'Panetela rectangular cubierta con merengue y adornos de galleta Oreo y María molida.'],
        ['rollito','Rollito','Otros dulces',100,35,'Rollito de panetela relleno de natilla, espolvoreado con azúcar y decorado.'],
        ['pote-leche','Pote de dulce de leche','Otros dulces',450,37,'Pozuelo de 200 g de dulce de leche cortada.'],
        ['tortica-moron','Tortica de Morón','Otros dulces',20,'assets/dulces_catalogo/tortica-moron.jpg','Tradicional tortica de Morón, dulce cubano de textura suave y quebradiza.'],
        ['pionono','Pionono','Otros dulces',150,33,'Rollito de panetela relleno de natilla, espolvoreado con azúcar y decorado.'],
    ];
    $result=[];
    foreach ($rows as [$id,$name,$category,$price,$image,$description]) {
        $price += 100;
        $result[$id]=compact('id','name','category','price','description')+['image'=>is_int($image) ? 'assets/dulces_catalogo/'.$image.'.jpg' : $image];
    }
    return $result;
}

/** La reserva se registra a las 12:00; exige al menos 48 horas de antelación. */
function dulces_fecha_minima(?DateTimeImmutable $ahora = null): string {
    $limite = ($ahora ?? new DateTimeImmutable())->modify('+48 hours');
    $fecha = $limite->setTime(12, 0);
    if ($fecha < $limite) $fecha = $fecha->modify('+1 day');
    return $fecha->format('Y-m-d');
}
