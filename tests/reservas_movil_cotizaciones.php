<?php
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../cakes_precios.php';
$rules=cake_options();
$file=__DIR__.'/../apk/ReservasMovil/app/src/main/assets/cakes.json';
if ($rules!==json_decode(file_get_contents($file),true)) throw new RuntimeException('Regenera cakes.json');
echo json_encode($rules)."\n";
foreach ($rules['modelos'] as $model=>$def) {
    $flavors=isset($def['flavors'])?array_keys($def['flavors']):$rules['panetelas'];
    foreach ($flavors as $flavor) {
        foreach (array_keys($def['coverage']??[''=>0]) as $coverage) {
            foreach (array_keys($def['extras']??[''=>0]) as $extra) {
                if (in_array($extra,['Nutella','Fanguito'])) $extra.=' + Confituras mixtas';
                $i=['model'=>$model,'flavor'=>$flavor,'coverage'=>$coverage,'filling'=>'Limón','extra'=>$extra,'meringue_color'=>'Azul'];
                echo json_encode(quote_cake($i,$rules['modelos']))."\n";
            }
        }
    }
}
