<?php
declare(strict_types=1);
require_once __DIR__.'/../db.php';
require_once __DIR__.'/../pos_comandas_archivo.php';
function archivo_check(bool $ok, string $msg): void { if (!$ok) throw new RuntimeException($msg); }
$directorio=sys_get_temp_dir().'/comandas-archivo-prueba-'.bin2hex(random_bytes(6));
if (!mkdir($directorio,0700)) throw new RuntimeException('No se pudo crear el directorio de prueba.');
try {
    // Solo tabla temporal: todas las pruebas son independientes del historial real.
    $pdo->exec('CREATE TEMPORARY TABLE comandas (id INT AUTO_INCREMENT PRIMARY KEY,id_venta INT,items_json LONGBLOB,estado VARCHAR(20),fecha_creacion DATETIME,cliente_nombre VARCHAR(200)) ENGINE=InnoDB');
    $insert=$pdo->prepare('INSERT INTO comandas (id_venta,items_json,estado,fecha_creacion,cliente_nombre) VALUES (?,?,?,?,?)');
    $old=(string)$pdo->query('SELECT NOW() - INTERVAL 8 DAY')->fetchColumn();
    $recent=(string)$pdo->query('SELECT NOW() - INTERVAL 1 DAY')->fetchColumn();
    $boundary=(string)$pdo->query('SELECT NOW() - INTERVAL 7 DAY + INTERVAL 1 MINUTE')->fetchColumn();
    for ($i=0;$i<505;$i++) $insert->execute([$i+1,'[{"qty":2,"name":"Café de prueba"}]',$i%2?'entregado':'pendiente',$old,'Cliente de prueba']);
    $insert->execute([900,'[]','pendiente',$recent,null]);
    $insert->execute([901,'[]','pendiente',$boundary,null]);
    $insert->execute([902,'[]','pendiente',null,null]);
    $result=pos_archivar_comandas($pdo,$directorio);
    archivo_check($result['eliminadas']===505 && count($result['archivos'])===2,'Retención o procesamiento por lotes incorrectos.');
    archivo_check((int)$pdo->query('SELECT COUNT(*) FROM comandas')->fetchColumn()===3,'Se eliminaron comandas recientes o sin fecha.');
    $ids=[];
    foreach ($result['archivos'] as $path) {
        $lines=file($path,FILE_IGNORE_NEW_LINES); $header=json_decode(array_shift($lines),true,512,JSON_THROW_ON_ERROR);
        archivo_check(count($lines)===$header['cantidad'],'El TXT está incompleto.');
        archivo_check((fileperms($path)&0777)===0600,'El archivo no tiene permisos privados.');
        foreach ($lines as $line) {
            $row=json_decode($line,true,512,JSON_THROW_ON_ERROR)['datos'];
            archivo_check($row['items_json']==='[{"qty":2,"name":"Café de prueba"}]' && $row['cliente_nombre']==='Cliente de prueba','El TXT perdió contenido original.');
            $ids[]=$row['id'];
        }
    }
    archivo_check(count(array_unique($ids))===505,'Archivo repetido o incompleto.');
    archivo_check(pos_archivar_comandas($pdo,$directorio)['eliminadas']===0,'El reintento repitió la eliminación.');

    $insert->execute([999,"\xB1\x31",'pendiente',$old,null]);
    $before=count(glob($directorio.'/*.txt'));
    try { pos_archivar_comandas($pdo,$directorio); throw new RuntimeException('No falló al codificar un registro corrupto.'); }
    catch (JsonException $expected) {}
    archivo_check((int)$pdo->query('SELECT COUNT(*) FROM comandas')->fetchColumn()===4,'Un fallo de archivo borró datos.');
    archivo_check(count(glob($directorio.'/*.txt'))===$before && !glob($directorio.'/*.tmp'),'Un fallo dejó un TXT final o un temporal incompleto.');
    $pdo->exec("UPDATE comandas SET items_json='[]' WHERE id_venta=999");
    $lock=fopen($directorio.'/.rotacion.lock','c'); flock($lock,LOCK_EX);
    try { pos_archivar_comandas($pdo,$directorio); throw new LogicException('Aceptó dos rotaciones simultáneas.'); }
    catch (RuntimeException $expected) { archivo_check(str_contains($expected->getMessage(),'ejecución'),'Falló por un motivo distinto del bloqueo.'); }
    finally { flock($lock,LOCK_UN); fclose($lock); }
    $all=pos_archivar_comandas($pdo,$directorio,true);
    archivo_check($all['eliminadas']===4 && (int)$pdo->query('SELECT COUNT(*) FROM comandas')->fetchColumn()===0,'El vaciado completo no dejó la tabla vacía.');
    archivo_check(pos_archivar_comandas($pdo,$directorio,true)['eliminadas']===0,'El vaciado no es repetible.');
    echo "OK: retención de 7 días, lotes, TXT completo/privado, reintentos, bloqueo simultáneo, fallo sin pérdida y vaciado total. Solo tabla temporal.\n";
} finally {
    foreach (array_merge(glob($directorio.'/*'),glob($directorio.'/.*')) as $path) if (is_file($path)) unlink($path);
    rmdir($directorio);
}
