<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
foreach (array_slice($argv, 1) as $opcion) {
    if (!in_array($opcion, ['--vaciar', '--simular'], true)) {
        fwrite(STDERR, "Uso: php migrations/archivar_comandas.php [--vaciar] [--simular]\n"); exit(1);
    }
}
umask(0077);
$conectado = false;
register_shutdown_function(static function () use (&$conectado): void {
    if (!$conectado) { fwrite(STDERR, "No se pudo conectar para archivar las comandas.\n"); exit(1); }
});
require_once __DIR__ . '/../db.php';
$conectado = true;
require_once __DIR__ . '/../pos_comandas_archivo.php';
try {
    $vaciar = in_array('--vaciar', $argv, true);
    if (in_array('--simular', $argv, true)) {
        $sql = $vaciar ? 'SELECT COUNT(*) FROM comandas' : 'SELECT COUNT(*) FROM comandas WHERE fecha_creacion < NOW() - INTERVAL 7 DAY';
        echo 'Comandas para archivar y retirar: ' . $pdo->query($sql)->fetchColumn() . "\n";
        exit;
    }
    $resultado = pos_archivar_comandas($pdo, '/var/log/palweb/comandas', $vaciar);
    echo json_encode($resultado, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Error al archivar comandas: ' . $e->getMessage() . "\n"); exit(1);
}
