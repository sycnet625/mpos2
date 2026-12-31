<?php
// Ejecutar únicamente desde el temporizador del sistema o por consola.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

register_shutdown_function(static function (): void {
    global $pdo;
    if (!($pdo instanceof PDO)) {
        fwrite(STDERR, "No se pudo conectar para purgar las métricas.\n");
        exit(1);
    }
});
require_once __DIR__ . '/../db.php';

try {
    $eliminadas = $pdo->exec('DELETE FROM metricas_web WHERE fecha < NOW() - INTERVAL 15 DAY');
    echo "Métricas anteriores a 15 días eliminadas: {$eliminadas}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Error al purgar métricas: " . $e->getMessage() . "\n");
    exit(1);
}
