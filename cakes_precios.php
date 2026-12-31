<?php
declare(strict_types=1);
require_once __DIR__ . '/cakes_tartas.php';
require_once __DIR__ . '/dulces_catalogo_data.php';

function cake_options(): array
{
    return [
        'modelos'=>cake_catalog(),
        'panetelas'=>['Vainilla','Chocolate','Fresa','Mantecado'],
        'rellenos'=>['Vainilla','Chocolate','Fresa','Mantecado','Limón','Frutas mixtas'],
        'colores'=>['Blanco','Azul','Verde','Rojo','Rosado','Naranja','Amarillo','Morado','Celeste','Negro'],
        'recargo'=>['mini'=>200,'cake22'=>500,'cake22alto'=>1000,'two'=>1063,'three'=>2025,'large'=>1500],
    ];
}
function cake_catalog(): array { return [
    'mini'=>['nombre'=>'Minicake 18 cm','base'=>2500,'kind'=>'custom','coverage'=>['Merengue incluido'=>0,'Nata'=>4000,'Ganache de chocolate'=>4200],'extras'=>['Sin extra'=>0,'Cobertura de bombón'=>500,'Cobertura de chocolate blanco'=>938,'Fanguito'=>800,'Nutella'=>900,'Confituras mixtas'=>1000]],
    'cake22'=>['nombre'=>'Cake de 22 cm','base'=>4200,'kind'=>'custom','coverage'=>['Merengue incluido'=>0,'Nata'=>8000,'Ganache de chocolate'=>7000],'extras'=>['Sin extra'=>0,'Cobertura de bombón'=>800,'Cobertura de chocolate blanco'=>1500,'Fanguito'=>1200,'Nutella'=>1400,'Confituras mixtas'=>1500]],
    'cake22alto'=>['nombre'=>'Cake de 22 cm · 15 cm de alto · 2 capas de relleno','base'=>7500,'kind'=>'custom','coverage'=>['Merengue incluido'=>0,'Nata'=>16000,'Ganache de chocolate'=>14000],'extras'=>['Sin extra'=>0,'Cobertura de bombón'=>1600,'Cobertura de chocolate blanco'=>3000,'Fanguito'=>2400,'Nutella'=>2800,'Confituras mixtas'=>3000]],
    'two'=>['nombre'=>'Cake de 2 pisos','base'=>8500,'kind'=>'custom','coverage'=>['Merengue incluido'=>0,'Nata'=>12000,'Ganache de chocolate'=>11200],'extras'=>['Sin extra'=>0,'Cobertura de bombón'=>1400,'Cobertura de chocolate blanco'=>2625,'Fanguito'=>2100,'Nutella'=>2400,'Confituras mixtas'=>2600]],
    'three'=>['nombre'=>'Cake de 3 pisos','kind'=>'flavor','flavors'=>['Fresa'=>16200,'Vainilla'=>16600,'Vainilla chips'=>17100,'Chocolate'=>17500,'Chocomaní'=>18000,'Bombón'=>18600,'Fresa bombón'=>19000,'Tres delicias'=>19400]],
    'large'=>['nombre'=>'Cake 30 x 40 cm','base'=>12000,'kind'=>'custom','coverage'=>['Merengue incluido'=>0,'Nata'=>24000,'Ganache de chocolate'=>21000],'extras'=>['Sin extra'=>0,'Cobertura de bombón'=>2400,'Cobertura de chocolate blanco'=>4500,'Fanguito'=>3600,'Nutella'=>4200,'Confituras mixtas'=>4500]],
]; }
function quote_cake(array $item, array $catalog): array {
    $model=(string)($item['model']??'');
    if ($model==='dulce') {
        $catalogo=dulces_catalogo(); $id=(string)($item['preset_id']??'');
        if (!isset($catalogo[$id])) throw new InvalidArgumentException('Dulce no disponible.');
        $dulce=$catalogo[$id];
        return ['model'=>'dulce','preset_id'=>$id,'nombre'=>$dulce['name'],'flavor'=>null,'filling'=>null,'coverage'=>null,'meringue_color'=>null,'extra'=>null,'precio'=>(float)$dulce['price'],'descripcion'=>$dulce['name']];
    }
    if ($model==='tarta') {
        $presets=cakes_tartas(); $id=(string)($item['preset_id']??'');
        if (!isset($presets[$id])) throw new InvalidArgumentException('Cake no disponible.');
        $t=$presets[$id];
        return ['model'=>'tarta','preset_id'=>$id,'nombre'=>$t['name'],'flavor'=>null,'filling'=>null,'coverage'=>null,'meringue_color'=>null,'extra'=>null,'precio'=>(float)$t['price'],'descripcion'=>$t['name']];
    }
    if (!isset($catalog[$model])) throw new InvalidArgumentException('Modelo no disponible.');
    $def=$catalog[$model];
    $flavor=trim((string)($item['flavor']??'')); $filling=trim((string)($item['filling']??''));
    $coverage=trim((string)($item['coverage']??'')); $extra=trim((string)($item['extra']??''));
    $color=trim((string)($item['meringue_color']??'Blanco')) ?: 'Blanco';
    if ($def['kind']==='flavor') {
        if (!isset($def['flavors'][$flavor])) throw new InvalidArgumentException('Sabor no disponible.');
        $price=(float)$def['flavors'][$flavor];
    } else {
        if (!isset($def['coverage'][$coverage])) throw new InvalidArgumentException('Opción no disponible.');
        $extraParts=explode(' + ',$extra);
        if (count($extraParts)>2 || !isset($def['extras'][$extraParts[0]]) || (count($extraParts)===2 && (!in_array($extraParts[0],['Cobertura de bombón','Cobertura de chocolate blanco','Fanguito','Nutella'],true) || $extraParts[1]!=='Confituras mixtas'))) throw new InvalidArgumentException('Opción no disponible.');
        $extraPrice=array_sum(array_map(static fn($part) => $def['extras'][$part], $extraParts));
        if (!in_array($flavor,cake_options()['panetelas'],true)) throw new InvalidArgumentException('Panetela no disponible.');
        if (!in_array($filling,cake_options()['rellenos'],true)) throw new InvalidArgumentException('Relleno no disponible.');
        if ($coverage==='Merengue incluido' && !in_array($color,cake_options()['colores'],true)) throw new InvalidArgumentException('Color de merengue no disponible.');
        $price=(float)$def['base']+(float)$def['coverage'][$coverage]+(float)$extraPrice;
    }
    $chocolateExtra=cake_options()['recargo'];
    if ($flavor==='Chocolate') $price+=$chocolateExtra[$model];
    $description=$def['nombre'].' · Panetela: '.$flavor;
    if ($def['kind']==='custom') $description.=' · Relleno: '.$filling.' · Cobertura: '.$coverage.($coverage==='Merengue incluido'?' ('.$color.')':'').' · Extra: '.$extra;
    return ['model'=>$model,'nombre'=>$def['nombre'],'flavor'=>$flavor,'filling'=>$def['kind']==='custom'?$filling:null,'coverage'=>$def['kind']==='custom'?$coverage:null,'meringue_color'=>$def['kind']==='custom' && $coverage==='Merengue incluido'?$color:null,'extra'=>$def['kind']==='custom'?$extra:null,'precio'=>$price,'descripcion'=>$description];
}
