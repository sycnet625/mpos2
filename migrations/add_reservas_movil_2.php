<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../db.php';
require_once __DIR__.'/../config_loader.php';
require_once __DIR__.'/../reservas_movil_esquema.php';
rm_instalar($pdo);
echo "Tablas de personalización y reparto disponibles.\n";
