<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo CLI.'); }
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../config_loader.php';
require_once __DIR__ . '/../reservas_movil_telemetria.php';
reservas_movil_asegurar_log($pdo);
echo "Registro de terminales Android preparado.\n";
