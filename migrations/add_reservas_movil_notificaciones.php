<?php
// Preparar suscripciones Android sin enviar avisos ni modificar el historial anterior.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/../db.php';
require_once __DIR__.'/../config_loader.php';
require_once __DIR__.'/../reservas_movil_notificaciones.php';
rm_notificaciones_asegurar($pdo);
echo "Suscripciones Android y ámbito de notificaciones preparados.\n";
