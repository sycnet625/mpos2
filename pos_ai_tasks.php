<?php
// Ejecutor de alertas y resúmenes internos; no utiliza la API de IA.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/pos_ai_helpers.php';
require_once __DIR__ . '/pos_ai_data.php';
pos_ai_schema($pdo);
$ctx=['id_empresa'=>(int)$config['id_empresa'],'id_sucursal'=>(int)$config['id_sucursal'],'id_almacen'=>(int)$config['id_almacen']];
pos_ai_operations($pdo,$ctx,true);
$scopes=$pdo->query('SELECT o.* FROM pos_ai_operaciones o
    JOIN sucursales s ON s.id=o.id_sucursal AND s.id_empresa=o.id_empresa AND COALESCE(s.activo,1)=1
    JOIN almacenes a ON a.id=o.id_almacen AND a.id_sucursal=s.id AND COALESCE(a.activo,1)=1
    WHERE o.alertas_activas=1 OR o.resumen_activo=1 ORDER BY o.id_empresa,o.id_sucursal,o.id_almacen')->fetchAll();
$failed=0;
foreach ($scopes as $scope) {
    try {
        $result=pos_ai_refresh($pdo,$scope);
        echo json_encode(['empresa'=>(int)$scope['id_empresa'],'sucursal'=>(int)$scope['id_sucursal'],'almacen'=>(int)$scope['id_almacen']]+$result,JSON_UNESCAPED_UNICODE)."\n";
    } catch (Throwable $e) {
        $failed++;
        $pdo->prepare('UPDATE pos_ai_operaciones SET ultimo_error=? WHERE id_empresa=? AND id_sucursal=? AND id_almacen=?')
            ->execute(['La revisión falló. Consultar el registro del servicio.',$scope['id_empresa'],$scope['id_sucursal'],$scope['id_almacen']]);
        fwrite(STDERR,'Revisión IA fallida: empresa '.$scope['id_empresa'].', sucursal '.$scope['id_sucursal'].', '.get_class($e).': '.$e->getMessage()."\n");
    }
}
exit($failed?1:0);
