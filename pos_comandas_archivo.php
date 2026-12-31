<?php
declare(strict_types=1);

// Archivar antes de eliminar: un fallo de disco conserva las comandas en MySQL.
function pos_archivar_comandas(PDO $pdo, string $directorio, bool $vaciar = false): array
{
    if (!is_dir($directorio) || is_link($directorio) || !is_writable($directorio)) {
        throw new RuntimeException('El directorio privado de archivo no está disponible.');
    }
    $lock = fopen($directorio . '/.rotacion.lock', 'c');
    if ($lock === false) throw new RuntimeException('No se pudo abrir el bloqueo de rotación.');
    $bloqueado = false;
    $temporal = null;
    $resultado = ['eliminadas'=>0, 'archivos'=>[], 'dias'=>7];
    try {
        $bloqueado = flock($lock, LOCK_EX | LOCK_NB);
        if (!$bloqueado) throw new RuntimeException('Ya hay una rotación de comandas en ejecución.');
        $limite = (string)$pdo->query('SELECT DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn();
        $resultado['fecha_limite'] = $limite;
        $condicion = $vaciar ? '1=1' : 'fecha_creacion < ?';
        do {
            $pdo->beginTransaction();
            $st = $pdo->prepare("SELECT * FROM comandas WHERE {$condicion} ORDER BY id ASC LIMIT 500 FOR UPDATE");
            $st->execute($vaciar ? [] : [$limite]);
            $filas = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$filas) { $pdo->commit(); break; }

            $nombre = 'comandas-' . date('Y-m-d-His') . '-' . ($vaciar ? 'vaciado' : '7dias')
                . '-' . bin2hex(random_bytes(8)) . '.txt';
            $archivo = $directorio . '/' . $nombre;
            $temporal = $archivo . '.tmp';
            $out = fopen($temporal, 'xb');
            if ($out === false) throw new RuntimeException('No se pudo crear el TXT. No se eliminarán las comandas.');
            try {
                if (!chmod($temporal, 0600)) throw new RuntimeException('No se pudo proteger el TXT.');
                $cabecera = ['registro'=>'cabecera', 'fecha_archivo'=>date('Y-m-d H:i:s'),
                    'motivo'=>$vaciar ? 'vaciado_solicitado' : 'retencion_7_dias', 'fecha_limite'=>$vaciar ? null : $limite,
                    'cantidad'=>count($filas), 'tabla'=>'comandas'];
                foreach (array_merge([$cabecera], array_map(static fn(array $fila): array => ['registro'=>'comanda', 'datos'=>$fila], $filas)) as $registro) {
                    $linea = json_encode($registro, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                    $longitud = strlen($linea);
                    for ($offset = 0; $offset < $longitud;) {
                        $escritos = fwrite($out, substr($linea, $offset));
                        if ($escritos === false || $escritos === 0) throw new RuntimeException('Escritura incompleta del TXT.');
                        $offset += $escritos;
                    }
                }
                if (!fflush($out) || !fsync($out)) throw new RuntimeException('No se pudo guardar el TXT de forma duradera.');
            } finally { fclose($out); }
            if (!rename($temporal, $archivo)) throw new RuntimeException('No se pudo finalizar el archivo TXT.');
            $temporal = null;
            // Persistir también la entrada del directorio antes de confirmar cualquier eliminación.
            $dir = fopen($directorio, 'r');
            if ($dir === false) throw new RuntimeException('No se pudo verificar el directorio del archivo.');
            try { if (!fsync($dir)) throw new RuntimeException('No se pudo confirmar el archivo en disco.'); }
            finally { fclose($dir); }

            $ids = array_column($filas, 'id');
            $marcas = implode(',', array_fill(0, count($ids), '?'));
            $delete = $pdo->prepare("DELETE FROM comandas WHERE id IN ({$marcas})");
            $delete->execute($ids);
            if ($delete->rowCount() !== count($filas)) throw new RuntimeException('Cambió el lote de comandas; se cancela su eliminación.');
            $pdo->commit();
            $resultado['eliminadas'] += count($filas);
            $resultado['archivos'][] = $archivo;
        } while (true);
        return $resultado;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($temporal !== null && is_file($temporal)) unlink($temporal);
        // Un TXT finalizado se conserva incluso si MySQL falla: puede haber copias repetidas por ID,
        // pero nunca se elimina una comanda sin haber guardado primero su contenido completo.
        throw $e;
    } finally {
        if ($bloqueado) flock($lock, LOCK_UN);
        fclose($lock);
    }
}
